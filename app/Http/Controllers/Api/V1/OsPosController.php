<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\StockStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\UserStatus;
use App\Enums\WalletStatus;
use App\Events\PosSaleUpdated;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Label;
use App\Models\PosCart;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserClient;
use App\Models\Wallet;
use App\Services\WalletAmountService;
use App\Services\WalletAssetBalanceService;
use App\Services\WalletLedgerService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class OsPosController extends Controller
{
    private const SESSION_HOURS = 10;

    public function registerTerminal(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120']]);
        $user = $this->user($request);
        $client = $this->activeClient($user);
        abort_unless($this->canAccessClient($user, $client), 403, 'You cannot register a POS terminal for this workspace.');

        $token = Str::random(64);
        $id = DB::table('pos_terminals')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'client_id' => $client->id,
            'registered_by_id' => $user->id,
            'name' => trim($data['name']),
            'token_hash' => hash('sha256', $token),
            'status' => 'active',
            'metadata' => json_encode(['version' => 1], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $terminal = DB::table('pos_terminals')->find($id);

        return response()->json([
            'success' => true,
            'terminal' => $this->terminalData($terminal, $client),
            'terminal_token' => $token,
            'operators' => $this->operatorsFor($client),
        ], 201);
    }

    public function operators(Request $request): JsonResponse
    {
        [$terminal, , $client] = $this->terminalContext($request);

        return response()->json(['success' => true, 'terminal' => $this->terminalData($terminal, $client), 'operators' => $this->operatorsFor($client)]);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        [$terminal] = $this->operatorSession($request);
        $connectionName = (string) config('broadcasting.default', 'reverb');
        abort_unless(in_array($connectionName, ['reverb', 'pusher'], true), 503, 'POS realtime is not configured.');
        $connection = config("broadcasting.connections.{$connectionName}", []);
        $options = $connection['options'] ?? [];

        return response()->json([
            'success' => true,
            'realtime' => [
                'broadcaster' => $connectionName,
                'key' => $connection['key'] ?? null,
                'host' => $connectionName === 'reverb' ? ($options['host'] ?? null) : null,
                'cluster' => $connectionName === 'pusher' ? ($options['cluster'] ?? null) : null,
                'port' => (int) ($options['port'] ?? 8080),
                'scheme' => strtolower((string) ($options['scheme'] ?? 'https')),
                'auth_endpoint' => '/api/broadcasting/auth',
            ],
            'client_uuid' => make_uuid((int) $terminal->client_id, 'client'),
            'terminal' => ['id' => $terminal->id, 'uuid' => $terminal->uuid, 'name' => $terminal->name],
        ]);
    }

    public function openOperatorSession(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_uuid' => ['required', 'string', 'min:4', 'max:32'],
            'password' => ['required', 'string', 'min:1', 'max:255'],
        ]);
        [$terminal, , $client] = $this->terminalContext($request);
        $operatorId = get_id($data['user_uuid'], 'user');
        abort_if($operatorId < 1, 422, 'Select a valid staff account.');
        $operator = User::query()->whereKey($operatorId)->whereNull('deleted_at')->first();
        abort_unless($operator && $this->canOperate($operator, $client), 403, 'This account is not an active staff member of this workspace.');
        abort_unless(Hash::check($data['password'], (string) $operator->password), 422, 'The password is incorrect.');

        $token = Str::random(64);
        $expiresAt = now()->addHours(self::SESSION_HOURS);
        DB::table('pos_operator_sessions')->where('terminal_id', $terminal->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
        DB::table('pos_operator_sessions')->insert([
            'terminal_id' => $terminal->id,
            'user_id' => $operator->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt,
            'last_seen_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['success' => true, 'operator_token' => $token, 'expires_at' => $expiresAt->toIso8601String(), 'operator' => $this->operatorData($operator)]);
    }

    public function closeOperatorSession(Request $request): JsonResponse
    {
        [, , , $session] = $this->operatorSession($request);
        DB::table('pos_operator_sessions')->where('id', $session->id)->update(['revoked_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true]);
    }

    public function catalog(Request $request): JsonResponse
    {
        [$terminal] = $this->operatorSession($request);
        $query = Product::query()->where('client_id', $terminal->client_id)->whereNull('deleted_at')->where('status', 'active')
            ->with([
                'category',
                'images',
                'variants' => fn ($variants) => $variants->whereNull('deleted_at')->orderBy('label'),
            ])->orderBy('name');
        if ($request->filled('q')) {
            $search = trim((string) $request->query('q'));
            $query->where(fn ($products) => $products->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%')->orWhere('brand', 'like', '%'.$search.'%'));
        }
        $page = $query->paginate(min(max((int) $request->query('per_page', 40), 1), 80));

        return response()->json([
            'success' => true,
            'products' => $page->getCollection()->map(fn (Product $product): array => $this->productData($product))->values(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'has_more' => $page->hasMorePages()],
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function resolveProduct(Request $request): JsonResponse
    {
        [$terminal] = $this->operatorSession($request);
        $data = $request->validate([
            'p' => ['required', 'string', 'max:32', 'regex:/^#?[a-f0-9]+$/i'],
            'l' => ['nullable', 'string', 'max:32', 'regex:/^#?[a-f0-9]+$/i'],
        ]);
        $productCode = ltrim($data['p'], '#');
        $productId = ctype_digit($productCode) ? (int) $productCode : get_id($productCode, 'product');
        abort_if($productId < 1, 404, 'The scanned product code is invalid.');

        $product = Product::query()
            ->where('client_id', $terminal->client_id)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->with([
                'category',
                'images',
                'variants' => fn ($variants) => $variants->whereNull('deleted_at')->orderBy('label'),
            ])
            ->find($productId);
        abort_unless($product, 404, 'This product is not available in the active workspace.');

        $label = null;
        if (filled($data['l'] ?? null)) {
            $labelCode = ltrim($data['l'], '#');
            $labelId = ctype_digit($labelCode) ? (int) $labelCode : get_id($labelCode, 'label');
            $label = $labelId > 0
                ? Label::query()->whereKey($labelId)->where('product_id', $product->id)->first()
                : null;
            abort_unless($label, 404, 'The scanned product label does not match this product.');
        }

        return response()->json([
            'success' => true,
            'product' => $this->productData($product),
            'label' => $label ? ['uuid' => make_uuid((int) $label->id, 'label'), 'variant_id' => $label->variant_id] : null,
        ]);
    }

    public function checkout(
        Request $request,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
        WalletLedgerService $ledger,
    ): JsonResponse {
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_.-]{16,64}$/D'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.variant_id' => ['nullable', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.manual_discount_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'payment_method' => ['required', 'in:cash,transfer,split'],
            'cash_amount' => ['required', 'numeric', 'min:0', 'max:999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'transfer_amount' => ['required', 'numeric', 'min:0', 'max:999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'customer_name' => ['nullable', 'string', 'max:160'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'customer_email' => ['nullable', 'email', 'max:255'],
        ]);
        [$terminal, $cashier] = $this->operatorSession($request);
        $client = Client::query()->findOrFail($terminal->client_id);
        $key = strtolower($data['idempotency_key']);
        $existing = PosCart::query()->where('client_id', $client->id)->where('idempotency_key', $key)->first();
        if ($existing) {
            return $this->existingCheckout($existing, $terminal, $client);
        }

        $items = $this->normalizeItems($data['items']);
        try {
            $result = DB::transaction(function () use ($data, $items, $terminal, $cashier, $client, $key, $walletAssets, $amounts, $ledger): array {
                $existing = PosCart::query()->where('client_id', $client->id)->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($existing) {
                    return ['cart' => $existing, 'created' => false];
                }

                $pricedItems = [];
                $totalMinor = 0;
                foreach ($items as $requestItem) {
                    $product = Product::query()->where('client_id', $client->id)->whereNull('deleted_at')->where('status', 'active')
                        ->whereKey($requestItem['product_id'])->lockForUpdate()->first();
                    abort_unless($product, 422, 'A product in this basket is no longer available. Refresh the catalog and try again.');
                    abort_if($requestItem['variant_id'] === null && $product->variants()->whereNull('deleted_at')->exists(), 422, 'Choose a product option before completing this sale.');
                    $variant = null;
                    if ($requestItem['variant_id'] !== null) {
                        $variant = ProductVariant::query()->where('product_id', $product->id)->whereNull('deleted_at')
                            ->whereKey($requestItem['variant_id'])->lockForUpdate()->first();
                        abort_unless($variant, 422, 'A product option in this basket is no longer available. Refresh the catalog and try again.');
                    }
                    $quantity = $requestItem['quantity'];
                    $unitMinor = $this->minor($variant?->sale_price ?? $product->sale_price);
                    abort_if($unitMinor < 0, 422, 'The product price is invalid.');
                    $discountPercent = (float) ($product->discount ?? 0);
                    abort_if($discountPercent < 0 || $discountPercent > 100, 422, 'The product discount is invalid.');
                    $target = $variant ?? $product;
                    $before = (int) ($target->available_stock ?? 0);
                    $nonStock = (bool) $product->is_non_stock_item;
                    abort_if(! $nonStock && $before < $quantity, 409, 'There is not enough stock to complete this sale.');
                    $grossLineMinor = $unitMinor * $quantity;
                    $productDiscountMinor = min($grossLineMinor, (int) round($grossLineMinor * $discountPercent / 100, 0, PHP_ROUND_HALF_UP));
                    $manualDiscountMinor = (int) ($requestItem['manual_discount_minor'] ?? 0);
                    abort_if($manualDiscountMinor > $grossLineMinor - $productDiscountMinor, 422, 'A manual discount cannot exceed the remaining value of its product line.');
                    $discountMinor = $productDiscountMinor + $manualDiscountMinor;
                    $lineMinor = $grossLineMinor - $discountMinor;
                    $pricedItems[] = [
                        'product' => $product,
                        'variant' => $variant,
                        'quantity' => $quantity,
                        'unit_minor' => $unitMinor,
                        'discount_percent' => $discountPercent,
                        'manual_discount_minor' => $manualDiscountMinor,
                        'gross_minor' => $grossLineMinor,
                        'discount_minor' => $discountMinor,
                        'line_minor' => $lineMinor,
                        'before' => $before,
                        'after' => $nonStock ? $before : $before - $quantity,
                        'non_stock' => $nonStock,
                    ];
                    $totalMinor += $lineMinor;
                }

                $cashMinor = $this->minor($data['cash_amount']);
                $transferMinor = $this->minor($data['transfer_amount']);
                abort_if($cashMinor + $transferMinor !== $totalMinor, 422, 'Cash and transfer amounts must add up to the checkout total.');
                if ($data['payment_method'] === 'cash') {
                    abort_if($cashMinor !== $totalMinor || $transferMinor !== 0, 422, 'Enter the full amount as cash.');
                } elseif ($data['payment_method'] === 'transfer') {
                    abort_if($cashMinor !== 0 || $transferMinor !== $totalMinor, 422, 'Enter the full amount as transfer.');
                } else {
                    abort_if($cashMinor <= 0 || $transferMinor <= 0, 422, 'A split payment requires a settled cash amount and a transfer amount.');
                }
                if ($transferMinor > 0) {
                    abort_unless((bool) $client->accept_e_payments, 409, 'Online payments are not enabled for this workspace.');
                    abort_unless($walletAssets->isLedgerReady(), 503, 'Workspace wallet settlement is temporarily unavailable.');
                    abort_unless($this->activeClientWallet($client), 409, 'An active workspace wallet is required before accepting POS transfers.');
                }

                $awaitingTransfer = $transferMinor > 0;
                $cart = PosCart::query()->create([
                    'client_id' => $client->id,
                    'user_id' => $cashier->id,
                    'pos_terminal_id' => $terminal->id,
                    'cashier_user_id' => $cashier->id,
                    'idempotency_key' => $key,
                    'status' => $awaitingTransfer ? 'awaiting_transfer' : 'draft',
                    'items' => array_map(fn (array $item): array => [
                        'product_id' => $item['product']->id,
                        'variant_id' => $item['variant']?->id,
                        'name' => $item['product']->name,
                        'variant' => $item['variant']?->label,
                        'quantity' => $item['quantity'],
                        'unit_price' => $this->major($item['unit_minor']),
                        'discount_percent' => $item['discount_percent'],
                        'manual_discount_amount' => $this->major($item['manual_discount_minor']),
                        'discount_amount' => $this->major($item['discount_minor']),
                        'gross_total' => $this->major($item['gross_minor']),
                        'total' => $this->major($item['line_minor']),
                    ], $pricedItems),
                    'customer_name' => $data['customer_name'] ?? null,
                    'customer_phone' => $data['customer_phone'] ?? null,
                    'customer_email' => $data['customer_email'] ?? null,
                    'total' => $this->major($totalMinor),
                    'cash_amount' => $this->major($cashMinor),
                    'transfer_amount' => $this->major($transferMinor),
                    'currency' => 'NGN',
                    'payment_status' => $awaitingTransfer ? 'pending' : 'not_required',
                    'expires_at' => $awaitingTransfer ? now()->addMinutes(30) : null,
                    'meta' => ['payment_method' => $data['payment_method'], 'source' => 'corex_pos'],
                ]);

                foreach ($pricedItems as $item) {
                    $stockEntry = null;
                    if (! $item['non_stock']) {
                        $target = $item['variant'] ?? $item['product'];
                        $target->available_stock = $item['after'];
                        $target->save();
                        $stockEntry = StockEntry::query()->create([
                            'client_id' => $client->id,
                            'created_by_id' => $cashier->id,
                            'confirmed_by_id' => $awaitingTransfer ? null : $cashier->id,
                            'product_id' => $item['product']->id,
                            'variant_id' => $item['variant']?->id,
                            'quantity' => $item['quantity'],
                            'quantity_recieved' => 0,
                            'quantity_damage' => 0,
                            'available_stock_before' => $item['before'],
                            'available_stock_after' => $item['after'],
                            'unit_cost_price' => $item['variant']?->stock_price ?? $item['product']->stock_price ?? 0,
                            'sale_price' => $this->major($item['unit_minor']),
                            'status' => $awaitingTransfer ? StockStatus::PENDING->value : StockStatus::CONFIRMED->value,
                            'movement_type' => $awaitingTransfer ? 'pos_reserve' : 'pos_sale',
                            'confirmed_at' => $awaitingTransfer ? null : now(),
                            'note' => 'Core X POS checkout '.$cart->id,
                        ]);
                    }
                    DB::table('pos_cart_items')->insert([
                        'pos_cart_id' => $cart->id,
                        'client_id' => $client->id,
                        'product_id' => $item['product']->id,
                        'variant_id' => $item['variant']?->id,
                        'stock_entry_id' => $stockEntry?->id,
                        'product_name' => $item['product']->name,
                        'variant_label' => $item['variant']?->label,
                        'sku' => $item['variant']?->sku ?? $item['product']->sku,
                        'quantity' => $item['quantity'],
                        'unit_price' => $this->major($item['unit_minor']),
                        'line_total' => $this->major($item['line_minor']),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                if (! $awaitingTransfer) {
                    $this->finalizeCart($cart, $cashier, $walletAssets, $amounts, $ledger);
                }

                return ['cart' => $cart->fresh(), 'created' => true];
            });
        } catch (QueryException $exception) {
            $existing = PosCart::query()->where('client_id', $client->id)->where('idempotency_key', $key)->first();
            if ($existing) {
                return $this->existingCheckout($existing, $terminal, $client);
            }
            throw $exception;
        }

        if (! $result['created']) {
            return $this->existingCheckout($result['cart'], $terminal, $client);
        }
        $cart = $result['cart'];
        $payment = (int) $cart->transfer_amount > 0 ? $this->initializePaystack($cart) : null;
        $cart->refresh();
        $this->broadcastSaleUpdate($client, $cart);

        return response()->json([
            'success' => true,
            'sale' => $this->cartData($cart, $terminal, $client),
            'payment' => $payment,
            'message' => $cart->status === 'completed' ? 'Sale completed and recorded.' : 'Cash amount recorded. Transfer payment is waiting for Paystack confirmation.',
        ], 201);
    }

    public function retryPayment(Request $request, int $cartId): JsonResponse
    {
        [$terminal] = $this->operatorSession($request);
        $client = Client::query()->findOrFail($terminal->client_id);
        $cart = PosCart::query()->where('client_id', $client->id)->findOrFail($cartId);
        $payment = $this->initializePaystack($cart);
        $cart->refresh();

        return response()->json(['success' => true, 'sale' => $this->cartData($cart, $terminal, $client), 'payment' => $payment]);
    }

    public function verifyPayment(
        Request $request,
        int $cartId,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
        WalletLedgerService $ledger,
    ): JsonResponse {
        [$terminal, $cashier] = $this->operatorSession($request);
        $client = Client::query()->findOrFail($terminal->client_id);
        $cart = PosCart::query()->where('client_id', $client->id)->findOrFail($cartId);
        if ($cart->status === 'completed') {
            return response()->json(['success' => true, 'sale' => $this->cartData($cart, $terminal, $client)]);
        }
        abort_unless($cart->status === 'awaiting_transfer' && filled($cart->payment_reference), 409, 'This sale has no active Paystack payment reference.');
        abort_unless($walletAssets->isLedgerReady() && $this->activeClientWallet($client) !== null, 503, 'Workspace wallet settlement is temporarily unavailable. The sale remains pending.');
        $secret = (string) config('services.paystack.secret_key');
        abort_if($secret === '', 503, 'Paystack verification is not configured.');
        try {
            $response = Http::withToken($secret)->acceptJson()->connectTimeout(3)->timeout(15)
                ->get('https://api.paystack.co/transaction/verify/'.rawurlencode((string) $cart->payment_reference));
        } catch (ConnectionException) {
            return response()->json(['success' => false, 'message' => 'Payment verification is unavailable. The sale remains pending.'], 503);
        }

        $provider = $response->json('data');
        $paid = $response->successful() && $response->json('status') === true && is_array($provider)
            && ($provider['status'] ?? null) === 'success'
            && hash_equals((string) $cart->payment_reference, (string) ($provider['reference'] ?? ''))
            && strtoupper((string) ($provider['currency'] ?? '')) === 'NGN'
            && (int) ($provider['amount'] ?? -1) === $this->minor($cart->transfer_amount)
            && (int) ($provider['fees'] ?? 0) >= 0
            && (int) ($provider['fees'] ?? 0) < $this->minor($cart->transfer_amount);
        if (! $paid) {
            if (in_array((string) ($provider['status'] ?? ''), ['failed', 'abandoned'], true)) {
                $this->releaseCart($cart, 'cancelled', 'failed');
            }

            return response()->json(['success' => false, 'message' => 'Paystack has not confirmed this transfer yet. The sale remains pending.', 'sale' => $this->cartData($cart->fresh(), $terminal, $client)], 409);
        }

        $this->finalizeCart($cart, $cashier, $walletAssets, $amounts, $ledger, $provider);
        $cart->refresh();
        $this->broadcastSaleUpdate($client, $cart);

        return response()->json(['success' => true, 'sale' => $this->cartData($cart, $terminal, $client), 'message' => 'Paystack transfer confirmed and the sale is complete.']);
    }

    public function cancelSale(Request $request, int $cartId): JsonResponse
    {
        [$terminal] = $this->operatorSession($request);
        $cart = PosCart::query()->where('client_id', $terminal->client_id)->findOrFail($cartId);
        abort_unless($cart->status === 'awaiting_transfer', 409, 'Only a pending transfer sale can be cancelled.');
        abort_if(
            filled($cart->authorization_url) && ! in_array($cart->payment_status, ['initialization_failed', 'failed'], true),
            409,
            'Check the Paystack status before cancelling this sale so a paid transfer is not lost.',
        );
        $this->releaseCart($cart, 'cancelled', 'cancelled');

        return response()->json(['success' => true, 'message' => 'Pending sale cancelled and reserved stock released.']);
    }

    public function history(Request $request): JsonResponse
    {
        [$terminal] = $this->operatorSession($request);
        $client = Client::query()->findOrFail($terminal->client_id);
        $query = PosCart::query()->where('client_id', $client->id)->whereIn('status', ['completed', 'awaiting_transfer', 'cancelled', 'expired'])->latest('id');
        if ($request->filled('q')) {
            $search = trim((string) $request->query('q'));
            $query->where(fn ($sales) => $sales->where('receipt_number', 'like', '%'.$search.'%')->orWhere('customer_name', 'like', '%'.$search.'%')->orWhere('customer_phone', 'like', '%'.$search.'%'));
        }
        $page = $query->paginate(min(max((int) $request->query('per_page', 30), 1), 80));

        return response()->json([
            'success' => true,
            'sales' => $page->getCollection()->map(fn (PosCart $cart): array => $this->cartData($cart, $terminal, $client))->values(),
            'pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'has_more' => $page->hasMorePages()],
        ]);
    }

    private function initializePaystack(PosCart $cart): array
    {
        if ($cart->status !== 'awaiting_transfer') {
            return ['status' => $cart->payment_status, 'authorization_url' => null];
        }
        if (filled($cart->authorization_url)) {
            return ['status' => $cart->payment_status, 'authorization_url' => $cart->authorization_url];
        }
        if ($cart->payment_status === 'initialization_unknown') {
            return ['status' => 'initialization_unknown', 'authorization_url' => null, 'message' => 'Verify this Paystack reference before trying another initialization.'];
        }

        $claimed = DB::table('pos_carts')
            ->where('id', $cart->id)
            ->where('status', 'awaiting_transfer')
            ->whereIn('payment_status', ['pending', 'initialization_failed'])
            ->update(['payment_status' => 'initializing', 'updated_at' => now()]);

        if ($claimed === 0) {
            $cart->refresh();
            if ($cart->payment_status === 'initializing') {
                if ($cart->updated_at && $cart->updated_at->lt(now()->subMinutes(2))) {
                    DB::table('pos_carts')->where('id', $cart->id)->where('payment_status', 'initializing')
                        ->update(['payment_status' => 'initialization_unknown', 'updated_at' => now()]);

                    return ['status' => 'initialization_unknown', 'authorization_url' => null, 'message' => 'Paystack initialization may have completed. Verify this reference before trying again.'];
                }

                return ['status' => 'initializing', 'authorization_url' => null, 'message' => 'Paystack checkout is already being prepared. Check the sale again in a moment.'];
            }

            return ['status' => $cart->payment_status, 'authorization_url' => $cart->authorization_url, 'message' => 'The payment state changed while checkout was being prepared. Refresh the sale before retrying.'];
        }

        $secret = (string) config('services.paystack.secret_key');
        if ($secret === '') {
            DB::table('pos_carts')->where('id', $cart->id)->update(['payment_status' => 'initialization_failed', 'updated_at' => now()]);

            return ['status' => 'initialization_failed', 'authorization_url' => null, 'message' => 'Paystack is not configured.'];
        }
        $reference = $cart->payment_reference ?: 'POS-'.strtoupper(Str::random(24));
        DB::table('pos_carts')->where('id', $cart->id)->update(['payment_reference' => $reference, 'updated_at' => now()]);
        $cart->refresh();
        $payerEmail = filled($cart->customer_email)
            ? $cart->customer_email
            : (User::query()->whereKey($cart->cashier_user_id)->value('email') ?: $client->email);
        if (blank($payerEmail)) {
            DB::table('pos_carts')->where('id', $cart->id)->update(['payment_status' => 'initialization_failed', 'updated_at' => now()]);

            return ['status' => 'initialization_failed', 'authorization_url' => null, 'message' => 'A customer or cashier email is needed to initialize Paystack.'];
        }
        try {
            $response = Http::withToken($secret)->acceptJson()->asJson()->connectTimeout(3)->timeout(15)
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => $payerEmail,
                    'amount' => $this->minor($cart->transfer_amount),
                    'currency' => 'NGN',
                    'reference' => $reference,
                    'channels' => ['bank_transfer'],
                    'metadata' => ['pos_cart_id' => $cart->id, 'pos_terminal_uuid' => DB::table('pos_terminals')->where('id', $cart->pos_terminal_id)->value('uuid'), 'workspace_id' => $client->id],
                ]);
        } catch (ConnectionException) {
            DB::table('pos_carts')->where('id', $cart->id)->update(['payment_status' => 'initialization_unknown', 'updated_at' => now()]);

            return ['status' => 'initialization_unknown', 'authorization_url' => null, 'message' => 'Paystack did not respond. Verify the same reference before retrying.'];
        }
        $body = $response->json();
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $url = (string) ($data['authorization_url'] ?? '');
        $returnedReference = (string) ($data['reference'] ?? '');
        if (! $response->successful() || ($body['status'] ?? false) !== true || ! hash_equals($reference, $returnedReference) || ! str_starts_with($url, 'https://checkout.paystack.com/')) {
            $status = $response->serverError() ? 'initialization_unknown' : 'initialization_failed';
            DB::table('pos_carts')->where('id', $cart->id)->update(['payment_status' => $status, 'updated_at' => now()]);

            return ['status' => $status, 'authorization_url' => null, 'message' => 'Paystack checkout could not be initialized.'];
        }
        DB::table('pos_carts')->where('id', $cart->id)->update(['payment_status' => 'pending', 'authorization_url' => $url, 'updated_at' => now()]);

        return ['status' => 'pending', 'authorization_url' => $url, 'reference' => $reference];
    }

    private function broadcastSaleUpdate(Client $client, PosCart $cart): void
    {
        try {
            PosSaleUpdated::dispatch($client->id, $cart->id, $cart->status, (float) $cart->total);
        } catch (\Throwable $exception) {
            Log::warning('POS realtime sale update could not be broadcast.', [
                'client_id' => $client->id,
                'pos_cart_id' => $cart->id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function finalizeCart(
        PosCart $cart,
        User $cashier,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
        WalletLedgerService $ledger,
        ?array $paystackPayment = null,
    ): void {
        DB::transaction(function () use ($cart, $cashier, $walletAssets, $amounts, $ledger, $paystackPayment): void {
            $locked = PosCart::query()->lockForUpdate()->findOrFail($cart->id);
            if ($locked->status === 'completed') {
                return;
            }
            abort_unless(in_array($locked->status, ['awaiting_transfer', 'draft'], true), 409, 'This sale can no longer be completed.');
            $items = DB::table('pos_cart_items')->where('pos_cart_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $cartSnapshot = is_array($locked->items) ? $locked->items : [];
            foreach ($items as $index => $item) {
                $snapshot = is_array($cartSnapshot[$index] ?? null) ? $cartSnapshot[$index] : [];
                if ($item->stock_entry_id) {
                    StockEntry::query()->whereKey($item->stock_entry_id)->update(['status' => StockStatus::CONFIRMED->value, 'movement_type' => 'pos_sale', 'confirmed_by_id' => $cashier->id, 'confirmed_at' => now(), 'updated_at' => now()]);
                }
                $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
                if ($product && ! $item->variant_id) {
                    $product->sold = (int) ($product->sold ?? 0) + (int) $item->quantity;
                    $product->save();
                }
                if ($item->variant_id) {
                    ProductVariant::query()->whereKey($item->variant_id)->increment('sold', (int) $item->quantity);
                }
                Sale::query()->firstOrCreate(
                    ['pos_cart_id' => $locked->id, 'product_id' => $item->product_id, 'variant_id' => $item->variant_id],
                    ['client_id' => $locked->client_id, 'user_id' => $locked->cashier_user_id ?: $cashier->id, 'quantity' => $item->quantity, 'price' => $item->unit_price, 'total' => $item->line_total, 'product_global_key' => $product?->global_key, 'discount' => (float) ($snapshot['discount_amount'] ?? 0), 'global_key' => 'POS-'.$locked->id.'-'.$item->id],
                );
            }

            if ((int) $locked->transfer_amount > 0) {
                abort_unless(is_array($paystackPayment), 409, 'Paystack confirmation details are required to settle this sale.');
                $walletSettlement = $this->creditClientWallet(
                    $locked,
                    Client::query()->findOrFail($locked->client_id),
                    $cashier,
                    $paystackPayment,
                    $walletAssets,
                    $amounts,
                    $ledger,
                );
                $meta = $locked->meta ?? [];
                $meta['wallet_settlement'] = $walletSettlement;
                $locked->meta = $meta;
            }

            $locked->forceFill([
                'status' => 'completed',
                'payment_status' => (int) $locked->transfer_amount > 0 ? 'paid' : 'not_required',
                'paid_at' => now(),
                'receipt_number' => $locked->receipt_number ?: 'POS-'.now()->format('Ymd').'-'.str_pad((string) $locked->id, 7, '0', STR_PAD_LEFT),
                'expires_at' => null,
            ])->save();
        });
    }

    /**
     * Credit the confirmed Paystack settlement to the workspace wallet after
     * deducting the provider's actual fee from the merchant credit.
     *
     * @param  array<string, mixed>  $payment
     * @return array<string, int|string>
     */
    private function creditClientWallet(
        PosCart $cart,
        Client $client,
        User $cashier,
        array $payment,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
        WalletLedgerService $ledger,
    ): array {
        $workspaceWallet = $this->activeClientWallet($client, lockForUpdate: true);
        abort_unless($workspaceWallet, 409, 'An active workspace wallet is required to settle this POS payment.');
        $baseWallet = $walletAssets->baseWallet(lockForUpdate: true);
        $ngnAsset = $walletAssets->asset('NGN', lockForUpdate: true);
        $walletAsset = $walletAssets->getOrCreate($workspaceWallet, $ngnAsset, lockForUpdate: true);

        $grossMinor = $this->minor($cart->transfer_amount);
        $providerFeeMinor = (int) ($payment['fees'] ?? 0);
        abort_if($providerFeeMinor < 0 || $providerFeeMinor >= $grossMinor, 409, 'Paystack returned an invalid processing fee for this sale.');
        $netSettlementMinor = $grossMinor - $providerFeeMinor;

        $clearingAccount = $ledger->createAccount(
            accountCode: 'system:paystack:clearing:ngn',
            assetCode: 'NGN',
            accountType: 'asset',
            normalBalance: 'debit',
            metadata: ['provider' => 'paystack'],
        );
        $workspaceWalletAccount = $ledger->createAccount(
            accountCode: "wallet:{$workspaceWallet->id}:ngn",
            assetCode: 'NGN',
            accountType: 'liability',
            walletId: $workspaceWallet->id,
            normalBalance: 'credit',
        );

        $postings = [
            [
                'account_id' => $clearingAccount->id,
                'side' => 'debit',
                'amount_minor' => $netSettlementMinor,
            ],
            [
                'account_id' => $workspaceWalletAccount->id,
                'side' => 'credit',
                'amount_minor' => $netSettlementMinor,
            ],
        ];
        $ledgerTransaction = $ledger->post(
            source: 'paystack.corex_pos',
            idempotencyKey: (string) $cart->payment_reference,
            assetCode: 'NGN',
            transactionType: 'pos_payment',
            postings: $postings,
            description: 'POS Paystack settlement credited to workspace wallet',
            actorUserId: $cashier->id,
            metadata: [
                'pos_cart_id' => $cart->id,
                'client_id' => $client->id,
                'wallet_id' => $workspaceWallet->id,
                'paystack_reference' => $cart->payment_reference,
                'provider_transaction_id' => (string) ($payment['id'] ?? ''),
                'gross_minor' => $grossMinor,
                'provider_fee_minor' => $providerFeeMinor,
                'net_settlement_minor' => $netSettlementMinor,
                'fee_bearer' => 'client',
            ],
        );

        $walletAssets->credit($walletAsset, 'NGN', $netSettlementMinor);
        $transactionReference = 'pos-paystack-'.$cart->payment_reference;
        $transaction = Transaction::query()->create([
            'wallet_id' => $baseWallet->id,
            '_wallet_id' => $workspaceWallet->id,
            'asset_id' => $ngnAsset->id,
            'from_address' => 'paystack',
            'to_address' => $workspaceWallet->address,
            'status' => TransactionStatus::SUCCESS->value,
            'tx_ref' => $transactionReference,
            'hash' => hash('sha256', $transactionReference.'|'.$ledgerTransaction->uuid),
            'description' => 'POS Paystack settlement credited to workspace wallet',
            'network_fee' => $amounts->fromMinorUnits('NGN', $providerFeeMinor),
            'type' => TransactionType::DEPOSIT->value,
            'amount' => $amounts->fromMinorUnits('NGN', $netSettlementMinor),
            'fiat_amount' => $amounts->fromMinorUnits('NGN', $netSettlementMinor),
            'fiat_currency' => 'NGN',
            'prev_hash' => null,
            'metadata' => [
                'wallet_operation' => 'pos_payment',
                'counterparty_label' => 'Paystack',
                'pos_cart_id' => $cart->id,
                'paystack_reference' => $cart->payment_reference,
                'provider_transaction_id' => (string) ($payment['id'] ?? ''),
                'wallet_id' => $workspaceWallet->id,
                'wallet_ledger_transaction_id' => $ledgerTransaction->id,
                'gross_minor' => $grossMinor,
                'provider_fee_minor' => $providerFeeMinor,
                'net_settlement_minor' => $netSettlementMinor,
                'fee_bearer' => 'client',
            ],
        ]);

        return [
            'wallet_id' => $workspaceWallet->id,
            'wallet_ledger_transaction_id' => $ledgerTransaction->id,
            'transaction_id' => $transaction->id,
            'provider_fee_minor' => $providerFeeMinor,
            'credited_minor' => $netSettlementMinor,
        ];
    }

    private function releaseCart(PosCart $cart, string $status, string $paymentStatus): void
    {
        DB::transaction(function () use ($cart, $status, $paymentStatus): void {
            $locked = PosCart::query()->lockForUpdate()->findOrFail($cart->id);
            if ($locked->status !== 'awaiting_transfer') {
                return;
            }
            $items = DB::table('pos_cart_items')->where('pos_cart_id', $locked->id)->lockForUpdate()->get();
            foreach ($items as $item) {
                if (! $item->stock_entry_id) {
                    continue;
                }
                $entry = StockEntry::query()->whereKey($item->stock_entry_id)->lockForUpdate()->first();
                if (! $entry || $entry->status !== StockStatus::PENDING) {
                    continue;
                }
                $target = $item->variant_id
                    ? ProductVariant::query()->whereKey($item->variant_id)->lockForUpdate()->first()
                    : Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
                if ($target) {
                    $target->available_stock = (int) $target->available_stock + (int) $item->quantity;
                    $target->save();
                }
                $entry->forceFill(['status' => StockStatus::CANCELLED, 'movement_type' => 'pos_release', 'available_stock_after' => (int) ($target?->available_stock ?? $entry->available_stock_after), 'note' => 'Released reserved stock for POS sale '.$locked->id])->save();
            }
            $locked->forceFill(['status' => $status, 'payment_status' => $paymentStatus, 'expires_at' => null])->save();
        });
    }

    private function existingCheckout(PosCart $cart, object $terminal, Client $client): JsonResponse
    {
        $payment = null;
        if ($cart->status === 'awaiting_transfer' && blank($cart->authorization_url) && $cart->payment_status === 'initialization_failed') {
            $payment = $this->initializePaystack($cart);
            $cart->refresh();
        }

        return response()->json(['success' => true, 'sale' => $this->cartData($cart, $terminal, $client), 'payment' => $payment, 'message' => 'Existing checkout recovered by idempotency key.']);
    }

    private function cartData(PosCart $cart, object $terminal, Client $client): array
    {
        $settlement = is_array($cart->meta['wallet_settlement'] ?? null) ? $cart->meta['wallet_settlement'] : null;
        $cartSnapshot = is_array($cart->items) ? $cart->items : [];
        $items = DB::table('pos_cart_items')->where('pos_cart_id', $cart->id)->orderBy('id')->get()->map(function (object $item, int $index) use ($cartSnapshot): array {
            $snapshot = is_array($cartSnapshot[$index] ?? null) ? $cartSnapshot[$index] : [];

            return [
                'product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'name' => $item->product_name,
                'variant' => $item->variant_label, 'sku' => $item->sku, 'quantity' => (int) $item->quantity,
                'unit_price' => (float) $item->unit_price, 'discount_percent' => (float) ($snapshot['discount_percent'] ?? 0),
                'manual_discount_amount' => (float) ($snapshot['manual_discount_amount'] ?? 0),
                'discount_amount' => (float) ($snapshot['discount_amount'] ?? 0), 'gross_total' => (float) ($snapshot['gross_total'] ?? $item->line_total),
                'total' => (float) $item->line_total,
            ];
        })->values()->all();

        return [
            'id' => $cart->id, 'receipt_number' => $cart->receipt_number, 'status' => $cart->status,
            'payment_status' => $cart->payment_status, 'payment_reference' => $cart->payment_reference,
            'authorization_url' => $cart->authorization_url, 'currency' => $cart->currency ?: 'NGN',
            'total' => (float) $cart->total, 'cash_amount' => (float) $cart->cash_amount,
            'transfer_amount' => (float) $cart->transfer_amount,
            'wallet_settlement' => $settlement ? [
                'wallet_id' => $settlement['wallet_id'] ?? null,
                'provider_fee' => ((int) ($settlement['provider_fee_minor'] ?? 0)) / 100,
                'credited_amount' => ((int) ($settlement['credited_minor'] ?? 0)) / 100,
            ] : null,
            'customer' => ['name' => $cart->customer_name, 'phone' => $cart->customer_phone, 'email' => $cart->customer_email],
            'cashier' => $cart->cashier_user_id ? $this->operatorData(User::query()->find($cart->cashier_user_id)) : null,
            'terminal' => ['id' => $terminal->id, 'uuid' => $terminal->uuid, 'name' => $terminal->name],
            'client' => ['id' => $client->id, 'name' => $client->name], 'items' => $items,
            'created_at' => $cart->created_at?->toIso8601String(), 'paid_at' => $cart->paid_at?->toIso8601String(),
        ];
    }

    private function productData(Product $product): array
    {
        return [
            'id' => $product->id, 'uuid' => make_uuid((int) $product->id, 'product'), 'sku' => $product->sku,
            'name' => $product->name, 'brand' => $product->brand, 'category_id' => $product->category_id,
            'category_name' => $product->category?->name,
            'sub_title' => $product->sub_title,
            'image_url' => $product->images->first()?->storage_path,
            'sale_price' => (float) $product->sale_price, 'discount' => (float) ($product->discount ?? 0), 'available_stock' => (int) $product->available_stock,
            'sold' => (int) $product->sold, 'is_non_stock_item' => (bool) $product->is_non_stock_item,
            'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id, 'sku' => $variant->sku, 'label' => $variant->label,
                'sale_price' => (float) ($variant->sale_price ?: $product->sale_price),
                'available_stock' => (int) $variant->available_stock, 'sold' => (int) $variant->sold,
            ])->values()->all(),
        ];
    }

    private function terminalData(object $terminal, Client $client): array
    {
        return ['id' => $terminal->id, 'uuid' => $terminal->uuid, 'name' => $terminal->name, 'status' => $terminal->status, 'client' => ['id' => $client->id, 'name' => $client->name, 'accept_e_payments' => (bool) $client->accept_e_payments, 'wallet_ready' => $this->activeClientWallet($client) !== null]];
    }

    private function activeClientWallet(Client $client, bool $lockForUpdate = false): ?Wallet
    {
        $query = Wallet::query()
            ->where('client_id', $client->id)
            ->where('is_default', true)
            ->where('is_active', true)
            ->where('status', WalletStatus::ACTIVE->value)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->limit(2);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $wallets = $query->get();

        return $wallets->count() === 1 ? $wallets->first() : null;
    }

    private function operatorsFor(Client $client): array
    {
        $ids = UserClient::query()->where('client_id', $client->id)->where('is_staff', true)->whereNull('deleted_at')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
        $ids[] = (int) $client->user_id;

        return User::query()->whereIn('id', array_unique($ids))->whereNull('deleted_at')->where('status', UserStatus::ACTIVE->value)->orderBy('name')->get(['id', 'name', 'email', 'username'])
            ->map(fn (User $operator): array => $this->operatorData($operator))->values()->all();
    }

    private function operatorData(?User $operator): ?array
    {
        return $operator ? ['id' => $operator->id, 'uuid' => make_uuid((int) $operator->id, 'user'), 'name' => $operator->name, 'email' => $operator->email] : null;
    }

    private function normalizeItems(array $items): array
    {
        $normalized = [];
        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $variantId = isset($item['variant_id']) ? (int) $item['variant_id'] : null;
            $key = $productId.':'.($variantId ?? 'base');
            if (isset($normalized[$key])) {
                $normalized[$key]['quantity'] += (int) $item['quantity'];
                $normalized[$key]['manual_discount_minor'] += $this->minor($item['manual_discount_amount'] ?? 0);
            } else {
                $normalized[$key] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity' => (int) $item['quantity'],
                    'manual_discount_minor' => $this->minor($item['manual_discount_amount'] ?? 0),
                ];
            }
        }

        return array_values($normalized);
    }

    private function terminalContext(Request $request): array
    {
        $user = $this->user($request);
        $rawToken = trim((string) $request->header('X-POS-Terminal'));
        abort_if($rawToken === '', 401, 'Register this POS terminal first.');
        $terminal = DB::table('pos_terminals')->where('token_hash', hash('sha256', $rawToken))->where('status', 'active')->first();
        abort_unless($terminal, 401, 'This POS terminal is no longer registered. Register it again.');
        $client = Client::query()->findOrFail($terminal->client_id);
        abort_unless($this->canAccessClient($user, $client), 403, 'Your Core X account cannot access this POS workspace.');

        return [$terminal, $user, $client];
    }

    private function operatorSession(Request $request): array
    {
        [$terminal, $workspaceUser, $client] = $this->terminalContext($request);
        $rawToken = trim((string) $request->header('X-POS-Session'));
        abort_if($rawToken === '', 401, 'Choose a cashier to open a POS session.');
        $session = DB::table('pos_operator_sessions')->where('terminal_id', $terminal->id)
            ->where('token_hash', hash('sha256', $rawToken))->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_unless($session, 401, 'The POS cashier session expired. Select a cashier and sign in again.');
        $cashier = User::query()->whereKey($session->user_id)->whereNull('deleted_at')->first();
        abort_unless($cashier && $this->canOperate($cashier, $client), 403, 'The cashier no longer has access to this workspace.');
        DB::table('pos_operator_sessions')->where('id', $session->id)->update(['last_seen_at' => now(), 'updated_at' => now()]);
        DB::table('pos_terminals')->where('id', $terminal->id)->update(['last_seen_at' => now(), 'updated_at' => now()]);

        return [$terminal, $cashier, $workspaceUser, $session];
    }

    private function canAccessClient(User $user, Client $client): bool
    {
        return (int) $client->user_id === (int) $user->id || UserClient::query()->where('client_id', $client->id)->where('user_id', $user->id)->exists();
    }

    private function canOperate(User $user, Client $client): bool
    {
        return $user->status?->value === UserStatus::ACTIVE->value
            && ((int) $client->user_id === (int) $user->id
                || UserClient::query()->where('client_id', $client->id)->where('user_id', $user->id)->where('is_staff', true)->whereNull('deleted_at')->exists());
    }

    private function activeClient(User $user): Client
    {
        abort_if(! $user->client_id, 409, 'Select an active workspace before registering a POS terminal.');

        return Client::query()->whereKey($user->client_id)->whereNull('deleted_at')->firstOrFail();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function minor(mixed $amount): int
    {
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    private function major(int $minor): float
    {
        return round($minor / 100, 2);
    }
}
