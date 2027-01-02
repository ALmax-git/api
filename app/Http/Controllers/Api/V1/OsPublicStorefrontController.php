<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ClientStatus;
use App\Enums\DomainStatus;
use App\Enums\ProductStatus;
use App\Enums\StockStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\WalletStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockEntry;
use App\Models\StorefrontOrder;
use App\Models\StorefrontOrderItem;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\StorefrontOrderReceived;
use App\Services\WalletAmountService;
use App\Services\WalletAssetBalanceService;
use App\Services\WalletLedgerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class OsPublicStorefrontController extends Controller
{
    public function catalog(Request $request): JsonResponse
    {
        [$domain, $client] = $this->storefrontContext($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'string', 'max:80'],
            'store_id' => ['nullable', 'string', 'max:80'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0', 'gte:min_price'],
            'product_ids' => ['sometimes', 'array', 'max:80'],
            'product_ids.*' => ['required', 'string', 'max:80'],
            'available' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:48'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $pageSize = min(max((int) ($filters['per_page'] ?? 24), 1), 48);
        $products = $this->visibleProducts($domain, $client)
            ->when(filled($filters['search'] ?? null), function (Builder $query) use ($filters): void {
                $search = trim((string) $filters['search']);
                $query->where(function (Builder $searchQuery) use ($search): void {
                    $searchQuery->where('name', 'like', '%'.$search.'%')
                        ->orWhere('brand', 'like', '%'.$search.'%')
                        ->orWhere('sub_title', 'like', '%'.$search.'%')
                        ->orWhere('description', 'like', '%'.$search.'%');
                });
            })
            ->when(filled($filters['category_id'] ?? null), function (Builder $query) use ($filters): void {
                $categoryId = $this->resolveId($filters['category_id'], 'product_category');
                $query->where('category_id', $categoryId ?? 0);
            })
            ->when(filled($filters['store_id'] ?? null), function (Builder $query) use ($filters): void {
                $storeId = $this->resolveId($filters['store_id'], 'client');
                $query->where('client_id', $storeId ?? 0);
            })
            ->when(! empty($filters['product_ids']), function (Builder $query) use ($filters): void {
                $productIds = collect($filters['product_ids'])
                    ->map(fn (string $identifier): ?int => $this->resolveId($identifier, 'product'))
                    ->filter()
                    ->all();
                $query->whereIn('id', $productIds ?: [0]);
            })
            ->when(array_key_exists('min_price', $filters), fn (Builder $query) => $query->where('sale_price', '>=', $filters['min_price']))
            ->when(array_key_exists('max_price', $filters), fn (Builder $query) => $query->where('sale_price', '<=', $filters['max_price']))
            ->when(($filters['available'] ?? false) === true, function (Builder $query): void {
                $query->where(function (Builder $stockQuery): void {
                    $stockQuery->where('is_non_stock_item', true)
                        ->orWhere('available_stock', '>', 0)
                        ->orWhereHas('variants', fn (Builder $variants) => $variants->where('available_stock', '>', 0));
                });
            })
            ->orderByRaw('CASE WHEN client_id = ? THEN 0 ELSE 1 END', [$client->id])
            ->orderByDesc('updated_at')
            ->simplePaginate($pageSize);

        return response()->json([
            'success' => true,
            'store' => [
                'id' => make_uuid((int) $client->id, 'client'),
                'name' => $client->name,
                'accept_e_payments' => (bool) $client->accept_e_payments,
                'allow_guest' => (bool) $domain->allow_guest,
            ],
            'filters' => [
                'search' => $filters['search'] ?? null,
                'category_id' => $filters['category_id'] ?? null,
                'store_id' => $filters['store_id'] ?? null,
                'min_price' => $filters['min_price'] ?? null,
                'max_price' => $filters['max_price'] ?? null,
            ],
            'products' => $products->getCollection()->map(fn (Product $product): array => $this->productData($product, (int) $client->id))->values(),
            'pagination' => [
                'current_page' => $products->currentPage(),
                'per_page' => $products->perPage(),
                'has_more' => $products->hasMorePages(),
                'next_page' => $products->hasMorePages() ? $products->currentPage() + 1 : null,
            ],
        ]);
    }

    public function checkout(
        Request $request,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
        WalletLedgerService $ledger,
    ): JsonResponse {
        [$domain, $storefrontClient, $origin] = $this->storefrontContext($request);
        $user = Auth::guard('sanctum')->user();
        abort_unless((bool) $domain->allow_guest || $user instanceof User, Response::HTTP_FORBIDDEN, 'This store requires a signed-in Core X account to place orders.');

        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_.:-]{16,80}$/D'],
            'items' => ['required', 'array', 'min:1', 'max:80'],
            'items.*.product_id' => ['required', 'string', 'max:80'],
            'items.*.variant_id' => ['nullable', 'string', 'max:80'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'items.*.expected_unit_price' => ['required', 'numeric', 'min:0', 'max:999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'expected_total' => ['required', 'numeric', 'min:0.01', 'max:999999999.99', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'customer.name' => ['required', 'string', 'max:160'],
            'customer.email' => ['required', 'email:rfc', 'max:190'],
            'customer.phone' => ['required', 'string', 'max:40'],
            'return_path' => ['nullable', 'string', 'max:450'],
        ]);
        $returnPath = (string) ($data['return_path'] ?? '/');
        abort_unless(str_starts_with($returnPath, '/') && ! str_starts_with($returnPath, '//') && ! preg_match('/[\r\n]/', $returnPath), Response::HTTP_UNPROCESSABLE_ENTITY, 'The storefront return path is invalid.');

        $existing = StorefrontOrder::query()
            ->where('idempotency_key', $data['idempotency_key'])
            ->first();
        if ($existing) {
            abort_unless((int) $existing->domain_id === (int) $domain->id, Response::HTTP_CONFLICT, 'This checkout key belongs to another storefront.');
            abort_if(in_array($existing->status, ['cancelled', 'initialization_failed'], true), Response::HTTP_CONFLICT, 'This checkout attempt has ended. Start checkout again from the basket.');

            return $this->checkoutResponse($existing, Response::HTTP_OK);
        }

        abort_unless($walletAssets->isLedgerReady(), Response::HTTP_SERVICE_UNAVAILABLE, 'Store wallet settlement is temporarily unavailable.');

        $items = $this->normalizeRequestItems($data['items']);
        $order = DB::transaction(function () use ($data, $returnPath, $domain, $origin, $storefrontClient, $items, $user): StorefrontOrder {
            $existing = StorefrontOrder::query()
                ->where('idempotency_key', $data['idempotency_key'])
                ->lockForUpdate()
                ->first();
            if ($existing) {
                abort_unless((int) $existing->domain_id === (int) $domain->id, Response::HTTP_CONFLICT, 'This checkout key belongs to another storefront.');
                abort_if(in_array($existing->status, ['cancelled', 'initialization_failed'], true), Response::HTTP_CONFLICT, 'This checkout attempt has ended. Start checkout again from the basket.');

                return $existing;
            }

            $pricedItems = [];
            $seller = null;
            $totalMinor = 0;
            foreach ($items as $item) {
                $productId = $this->resolveId($item['product_id'], 'product');
                abort_unless($productId, Response::HTTP_UNPROCESSABLE_ENTITY, 'A product in this order is invalid. Refresh the catalog and try again.');
                $product = $this->visibleProducts($domain, $storefrontClient)
                    ->whereKey($productId)
                    ->lockForUpdate()
                    ->first();
                abort_unless($product instanceof Product, Response::HTTP_UNPROCESSABLE_ENTITY, 'A product in this order is no longer available. Refresh the catalog and try again.');

                $seller ??= Client::query()->whereKey($product->client_id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $seller->id === (int) $product->client_id, Response::HTTP_UNPROCESSABLE_ENTITY, 'Separate products from different stores before checkout.');

                $variantId = filled($item['variant_id'] ?? null) ? $this->resolveId($item['variant_id'], 'variant') : null;
                if ($product->variants->isNotEmpty() && $variantId === null) {
                    throw ValidationException::withMessages(['items' => ['Choose a product option before checkout.']]);
                }
                $variant = $variantId
                    ? ProductVariant::query()->where('product_id', $product->id)->whereKey($variantId)->whereNull('deleted_at')->lockForUpdate()->first()
                    : null;
                abort_if($variantId && ! $variant, Response::HTTP_UNPROCESSABLE_ENTITY, 'A selected product option is no longer available.');

                $quantity = (int) $item['quantity'];
                $target = $variant ?? $product;
                $unitMinor = $amounts->toMinorUnits('NGN', number_format((float) ($variant?->sale_price ?: $product->sale_price), 2, '.', ''), allowZero: true);
                $expectedUnitMinor = $amounts->toMinorUnits('NGN', number_format((float) $item['expected_unit_price'], 2, '.', ''), allowZero: true);
                abort_unless($expectedUnitMinor === $unitMinor, Response::HTTP_CONFLICT, 'A product price changed. Review the updated basket before paying.');
                $discountPercent = (float) ($product->discount ?? 0);
                abort_if($discountPercent < 0 || $discountPercent > 100, Response::HTTP_UNPROCESSABLE_ENTITY, 'A product has an invalid discount.');
                $grossMinor = $unitMinor * $quantity;
                $discountMinor = (int) round($grossMinor * $discountPercent / 100, 0, PHP_ROUND_HALF_UP);
                $lineMinor = $grossMinor - $discountMinor;
                $stockBefore = (int) ($target->available_stock ?? 0);
                if (! $product->is_non_stock_item) {
                    abort_if($stockBefore < $quantity, Response::HTTP_CONFLICT, 'There is not enough stock for this order. Refresh the catalog and try again.');
                    $stockAfter = $stockBefore - $quantity;
                    $target->available_stock = $stockAfter;
                    $target->save();
                    $stockEntry = StockEntry::query()->create([
                        'client_id' => $product->client_id,
                        'created_by_id' => $seller->user_id,
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'quantity' => $quantity,
                        'quantity_recieved' => 0,
                        'quantity_damage' => 0,
                        'available_stock_before' => $stockBefore,
                        'available_stock_after' => $stockAfter,
                        'unit_cost_price' => $variant?->stock_price ?? $product->stock_price ?? 0,
                        'sale_price' => $amounts->fromMinorUnits('NGN', $unitMinor),
                        'status' => StockStatus::PENDING->value,
                        'movement_type' => 'storefront_reserve',
                        'confirmed_at' => null,
                        'note' => 'Public storefront order inventory reservation.',
                    ]);
                } else {
                    $stockEntry = null;
                    $stockAfter = $stockBefore;
                }

                $pricedItems[] = [
                    'product' => $product,
                    'variant' => $variant,
                    'quantity' => $quantity,
                    'unit_minor' => $unitMinor,
                    'discount_minor' => $discountMinor,
                    'line_minor' => $lineMinor,
                    'stock_entry' => $stockEntry,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                ];
                $totalMinor += $lineMinor;
            }

            abort_unless($seller instanceof Client, Response::HTTP_UNPROCESSABLE_ENTITY, 'The store could not be resolved for this order.');
            abort_unless((bool) $seller->accept_e_payments, Response::HTTP_CONFLICT, 'Online payments are not enabled by the product seller.');
            abort_unless($this->activeClientWallet($seller) !== null, Response::HTTP_CONFLICT, 'The product seller needs an active business wallet before accepting online payments.');
            abort_if($totalMinor < 1, Response::HTTP_UNPROCESSABLE_ENTITY, 'The order total must be greater than zero.');
            $expectedTotalMinor = $amounts->toMinorUnits('NGN', number_format((float) $data['expected_total'], 2, '.', ''));
            abort_unless($expectedTotalMinor === $totalMinor, Response::HTTP_CONFLICT, 'The basket total changed. Review the updated basket before paying.');

            $reference = 'CXST-'.Str::upper(Str::random(40));
            $order = StorefrontOrder::query()->create([
                'uuid' => (string) Str::uuid(),
                'domain_id' => $domain->id,
                'client_id' => $seller->id,
                'user_id' => $user instanceof User ? $user->id : null,
                'idempotency_key' => $data['idempotency_key'],
                'customer_name' => $data['customer']['name'],
                'customer_email' => strtolower($data['customer']['email']),
                'customer_phone' => trim($data['customer']['phone']),
                'total' => $amounts->fromMinorUnits('NGN', $totalMinor),
                'currency' => 'NGN',
                'status' => 'awaiting_payment',
                'payment_reference' => $reference,
                'origin' => $origin,
                'expires_at' => now()->addMinutes(45),
                'metadata' => [
                    'storefront_client_id' => $storefrontClient->id,
                    'return_path' => $returnPath,
                ],
            ]);

            foreach ($pricedItems as $item) {
                StorefrontOrderItem::query()->create([
                    'storefront_order_id' => $order->id,
                    'product_id' => $item['product']->id,
                    'variant_id' => $item['variant']?->id,
                    'stock_entry_id' => $item['stock_entry']?->id,
                    'product_name' => $item['product']->name,
                    'variant_label' => $item['variant']?->label,
                    'sku' => $item['variant']?->sku ?: $item['product']->sku,
                    'quantity' => $item['quantity'],
                    'unit_price' => $amounts->fromMinorUnits('NGN', $item['unit_minor']),
                    'discount_amount' => $amounts->fromMinorUnits('NGN', $item['discount_minor']),
                    'line_total' => $amounts->fromMinorUnits('NGN', $item['line_minor']),
                ]);
            }

            return $order;
        }, attempts: 3);

        if (filled($order->authorization_url)) {
            return $this->checkoutResponse($order, Response::HTTP_OK);
        }

        return $this->initializePaystack($order);
    }

    public function verify(Request $request, WalletAssetBalanceService $walletAssets, WalletAmountService $amounts, WalletLedgerService $ledger): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:100'],
        ]);
        $order = StorefrontOrder::query()->where('payment_reference', $data['reference'])->firstOrFail();
        $this->verifyAndSettle($order, $walletAssets, $amounts, $ledger);

        return response()->json([
            'success' => $order->fresh()->status === 'paid',
            'order' => $this->orderData($order->fresh()),
        ], $order->fresh()->status === 'paid' ? Response::HTTP_OK : Response::HTTP_CONFLICT);
    }

    public function callback(Request $request, string $reference, WalletAssetBalanceService $walletAssets, WalletAmountService $amounts, WalletLedgerService $ledger): RedirectResponse
    {
        $order = StorefrontOrder::query()->where('payment_reference', $reference)->firstOrFail();
        $providedReference = (string) $request->query('reference', '');
        if (! hash_equals($order->payment_reference, $providedReference)) {
            return redirect()->away($this->returnUrl($order, 'failed'));
        }

        try {
            $this->verifyAndSettle($order, $walletAssets, $amounts, $ledger);
        } catch (Throwable $exception) {
            Log::warning('Public storefront Paystack callback could not settle an order.', [
                'order_uuid' => $order->uuid,
                'exception' => $exception::class,
            ]);
        }

        $status = match ($order->fresh()->status) {
            'paid' => 'success',
            'cancelled', 'initialization_failed' => 'failed',
            default => 'pending',
        };

        return redirect()->away($this->returnUrl($order, $status));
    }

    public function webhook(Request $request, WalletAssetBalanceService $walletAssets, WalletAmountService $amounts, WalletLedgerService $ledger): JsonResponse
    {
        $secret = (string) config('services.paystack.secret_key');
        $signature = (string) $request->header('x-paystack-signature', '');
        abort_if($secret === '' || $signature === '', Response::HTTP_UNAUTHORIZED, 'Paystack webhook authentication is unavailable.');
        abort_unless(hash_equals(hash_hmac('sha512', $request->getContent(), $secret), $signature), Response::HTTP_UNAUTHORIZED, 'The Paystack webhook signature is invalid.');

        $payload = $request->json()->all();
        $reference = (string) data_get($payload, 'data.reference', '');
        if (($payload['event'] ?? null) !== 'charge.success' || $reference === '') {
            return response()->json(['success' => true]);
        }

        $order = StorefrontOrder::query()->where('payment_reference', $reference)->first();
        if (! $order) {
            return response()->json(['success' => true]);
        }

        $this->verifyAndSettle($order, $walletAssets, $amounts, $ledger);

        return response()->json(['success' => true]);
    }

    private function storefrontContext(Request $request): array
    {
        $origin = trim((string) $request->header('origin', ''));
        $originParts = $origin !== '' ? parse_url($origin) : false;
        $host = is_array($originParts) ? (string) ($originParts['host'] ?? '') : '';
        $host = strtolower(preg_replace('/^www\./i', '', $host) ?: $host);

        if (app()->environment('local') && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            $host = strtolower((string) $request->query('store_domain', $host));
        } elseif ($host === '' && app()->environment('local')) {
            $localHost = strtolower($request->getHost());
            if (in_array($localHost, ['localhost', '127.0.0.1', '::1'], true)) {
                $host = strtolower((string) $request->query('store_domain', ''));
            }
        }

        abort_if($host === '', Response::HTTP_FORBIDDEN, 'A valid storefront origin is required.');
        $domain = Domain::query()->with('client')->where('name', $host)->first();
        abort_unless($domain instanceof Domain && $domain->client instanceof Client, Response::HTTP_NOT_FOUND, 'This storefront domain is not registered.');
        abort_unless($domain->status === DomainStatus::ACTIVE, Response::HTTP_FORBIDDEN, 'This storefront is not active.');
        abort_unless($domain->client->status === ClientStatus::ACTIVE, Response::HTTP_FORBIDDEN, 'This storefront account is not active.');

        $originUrl = is_array($originParts) && in_array(($originParts['scheme'] ?? ''), ['https', 'http'], true)
            ? $originParts['scheme'].'://'.($originParts['host'] ?? '').(isset($originParts['port']) ? ':'.$originParts['port'] : '')
            : 'https://'.$domain->name;

        return [$domain, $domain->client, $originUrl];
    }

    private function visibleProducts(Domain $domain, Client $storefrontClient): Builder
    {
        $query = Product::query()
            ->with(['category', 'images', 'variants', 'client'])
            ->where('status', ProductStatus::ACTIVE->value)
            ->where('is_index_able', true)
            ->whereNull('deleted_at')
            ->where(function (Builder $visible) use ($domain, $storefrontClient): void {
                $visible->where('client_id', $storefrontClient->id);
                if ($domain->allow_almax_nodes && $storefrontClient->save_as_gateway) {
                    $visible->orWhereHas('client', fn (Builder $source) => $source
                        ->where('status', ClientStatus::ACTIVE->value)
                        ->where('use_almax_gateways', true));
                }
            });

        return $query;
    }

    private function productData(Product $product, int $storefrontClientId): array
    {
        $images = $product->images->map(fn ($image): array => [
            'id' => make_uuid((int) $image->id, 'file'),
            'name' => $image->name,
            'url' => $image->storage_path,
        ])->values();

        return [
            'id' => make_uuid((int) $product->id, 'product'),
            'uuid' => '#'.make_uuid((int) $product->id, 'product'),
            'name' => $product->name,
            'brand' => $product->brand,
            'sub_title' => $product->sub_title,
            'description' => $product->description,
            'sale_price' => (float) $product->sale_price,
            'discount' => (float) $product->discount,
            'sold' => (int) $product->sold,
            'available_stock' => $product->is_non_stock_item ? null : (int) $product->available_stock,
            'is_non_stock_item' => (bool) $product->is_non_stock_item,
            'is_index_able' => (bool) $product->is_index_able,
            'category' => $product->category ? [
                'id' => make_uuid((int) $product->category->id, 'product_category'),
                'title' => $product->category->title,
            ] : null,
            'store' => $product->client ? [
                'id' => make_uuid((int) $product->client->id, 'client'),
                'name' => $product->client->name,
                'is_current_store' => (int) $product->client_id === $storefrontClientId,
                'accept_e_payments' => (bool) $product->client->accept_e_payments,
                'phone_number' => $product->client->telephone ?: $product->client->phone_number,
            ] : null,
            'image_url' => $images->first()['url'] ?? null,
            'images' => $images,
            'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                'id' => make_uuid((int) $variant->id, 'variant'),
                'sku' => $variant->sku,
                'label' => $variant->label,
                'sale_price' => (float) ($variant->sale_price ?: $product->sale_price),
                'available_stock' => (int) $variant->available_stock,
                'sold' => (int) $variant->sold,
            ])->values(),
        ];
    }

    private function normalizeRequestItems(array $items): array
    {
        $normalized = [];
        foreach ($items as $item) {
            $productId = $this->resolveId($item['product_id'] ?? null, 'product');
            $variantId = filled($item['variant_id'] ?? null) ? $this->resolveId($item['variant_id'], 'variant') : null;
            abort_unless($productId, Response::HTTP_UNPROCESSABLE_ENTITY, 'A product in this order is invalid.');
            $key = $productId.':'.($variantId ?? 'base');
            $expectedUnitPrice = number_format((float) ($item['expected_unit_price'] ?? 0), 2, '.', '');
            if (isset($normalized[$key])) {
                abort_unless($normalized[$key]['expected_unit_price'] === $expectedUnitPrice, Response::HTTP_CONFLICT, 'A product price changed. Review the updated basket before paying.');
            } else {
                $normalized[$key] = [
                    'product_id' => $item['product_id'],
                    'variant_id' => $item['variant_id'] ?? null,
                    'expected_unit_price' => $expectedUnitPrice,
                    'quantity' => 0,
                ];
            }
            $normalized[$key]['quantity'] += (int) $item['quantity'];
            abort_if($normalized[$key]['quantity'] > 1000, Response::HTTP_UNPROCESSABLE_ENTITY, 'Order quantity cannot exceed 1,000 per product option.');
        }

        return array_values($normalized);
    }

    private function resolveId(mixed $identifier, string $type): ?int
    {
        if (is_int($identifier) || (is_string($identifier) && ctype_digit($identifier))) {
            return (int) $identifier;
        }
        if (! is_string($identifier) || trim($identifier) === '') {
            return null;
        }

        $resolved = get_id(ltrim(trim($identifier), '#'), $type);

        return $resolved > 0 ? (int) $resolved : null;
    }

    private function initializePaystack(StorefrontOrder $order): JsonResponse
    {
        $secret = (string) config('services.paystack.secret_key');
        abort_if($secret === '', Response::HTTP_SERVICE_UNAVAILABLE, 'Paystack is not configured for this service.');
        $callbackUrl = route('api.v1.storefront.paystack.callback', ['reference' => $order->payment_reference]);

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(15)
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => $order->customer_email,
                    'amount' => (int) round((float) $order->total * 100),
                    'currency' => 'NGN',
                    'reference' => $order->payment_reference,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'corex_order_uuid' => $order->uuid,
                        'domain_id' => $order->domain_id,
                        'client_id' => $order->client_id,
                        'source' => 'corex_public_storefront',
                    ],
                ]);
        } catch (Throwable $exception) {
            Log::warning('Could not initialize public storefront Paystack checkout.', [
                'order_uuid' => $order->uuid,
                'exception' => $exception::class,
            ]);
            $this->releaseOrder($order, 'initialization_failed');

            return response()->json(['success' => false, 'message' => 'Payment could not be started. Your stock reservation has been released; please retry.'], Response::HTTP_BAD_GATEWAY);
        }

        $authorizationUrl = (string) $response->json('data.authorization_url', '');
        $reference = (string) $response->json('data.reference', '');
        if (! $response->successful() || $response->json('status') !== true || ! $this->isPaystackCheckoutUrl($authorizationUrl) || ! hash_equals($order->payment_reference, $reference)) {
            $this->releaseOrder($order, 'initialization_failed');

            return response()->json(['success' => false, 'message' => $response->json('message') ?: 'Payment could not be started. Your stock reservation has been released.'], Response::HTTP_BAD_GATEWAY);
        }

        $order->forceFill(['authorization_url' => $authorizationUrl])->save();

        return response()->json([
            'success' => true,
            'order' => $this->orderData($order->fresh()),
            'payment' => ['authorization_url' => $authorizationUrl, 'reference' => $reference],
        ], Response::HTTP_CREATED);
    }

    private function verifyAndSettle(StorefrontOrder $order, WalletAssetBalanceService $walletAssets, WalletAmountService $amounts, WalletLedgerService $ledger): void
    {
        if ($order->status === 'paid') {
            return;
        }

        $secret = (string) config('services.paystack.secret_key');
        abort_if($secret === '', Response::HTTP_SERVICE_UNAVAILABLE, 'Paystack verification is not configured.');
        try {
            $response = Http::withToken($secret)->acceptJson()->connectTimeout(3)->timeout(15)
                ->get('https://api.paystack.co/transaction/verify/'.rawurlencode($order->payment_reference));
        } catch (Throwable $exception) {
            Log::warning('Public storefront Paystack verification could not reach Paystack.', [
                'order_uuid' => $order->uuid,
                'exception' => $exception::class,
            ]);
            abort(Response::HTTP_SERVICE_UNAVAILABLE, 'Payment verification is temporarily unavailable. The order remains pending.');
        }

        $payment = $response->json('data');
        $validPayment = $response->successful()
            && $response->json('status') === true
            && is_array($payment)
            && ($payment['status'] ?? null) === 'success'
            && hash_equals($order->payment_reference, (string) ($payment['reference'] ?? ''))
            && strtoupper((string) ($payment['currency'] ?? '')) === 'NGN'
            && (int) ($payment['amount'] ?? -1) === (int) round((float) $order->total * 100)
            && (int) ($payment['fees'] ?? -1) >= 0
            && (int) ($payment['fees'] ?? -1) < (int) round((float) $order->total * 100);

        if (! $validPayment) {
            if (is_array($payment) && in_array((string) ($payment['status'] ?? ''), ['failed', 'abandoned'], true)) {
                $this->releaseOrder($order, 'cancelled');
            }
            abort(Response::HTTP_CONFLICT, 'Paystack has not confirmed this order. It remains pending until payment is verified.');
        }

        DB::transaction(function () use ($order, $payment, $walletAssets, $amounts, $ledger): void {
            $locked = StorefrontOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'paid') {
                return;
            }
            abort_unless($locked->status === 'awaiting_payment', Response::HTTP_CONFLICT, 'This storefront order cannot be settled in its current state.');

            $client = Client::query()->whereKey($locked->client_id)->lockForUpdate()->firstOrFail();
            $wallet = $this->activeClientWallet($client, true);
            abort_unless($wallet && $walletAssets->isLedgerReady(), Response::HTTP_SERVICE_UNAVAILABLE, 'The seller wallet is temporarily unavailable. The order remains pending.');

            $grossMinor = (int) round((float) $locked->total * 100);
            $providerFeeMinor = (int) ($payment['fees'] ?? 0);
            $netMinor = $grossMinor - $providerFeeMinor;
            abort_if($netMinor < 1, Response::HTTP_CONFLICT, 'Paystack returned an invalid settlement amount.');

            $baseWallet = $walletAssets->baseWallet(lockForUpdate: true);
            $ngnAsset = $walletAssets->asset('NGN', lockForUpdate: true);
            $walletAsset = $walletAssets->getOrCreate($wallet, $ngnAsset, lockForUpdate: true);
            $clearing = $ledger->createAccount(
                accountCode: 'system:paystack:clearing:ngn',
                assetCode: 'NGN',
                accountType: 'asset',
                normalBalance: 'debit',
                metadata: ['provider' => 'paystack'],
            );
            $walletAccount = $ledger->createAccount(
                accountCode: "wallet:{$wallet->id}:ngn",
                assetCode: 'NGN',
                accountType: 'liability',
                walletId: $wallet->id,
                normalBalance: 'credit',
            );
            $ledgerTransaction = $ledger->post(
                source: 'paystack.public_storefront',
                idempotencyKey: strtolower($locked->payment_reference),
                assetCode: 'NGN',
                transactionType: 'storefront_payment',
                postings: [
                    ['account_id' => $clearing->id, 'side' => 'debit', 'amount_minor' => $netMinor],
                    ['account_id' => $walletAccount->id, 'side' => 'credit', 'amount_minor' => $netMinor],
                ],
                description: 'Paystack public storefront order settlement',
                actorUserId: $client->user_id,
                metadata: [
                    'storefront_order_uuid' => $locked->uuid,
                    'client_id' => $client->id,
                    'wallet_id' => $wallet->id,
                    'paystack_reference' => $locked->payment_reference,
                    'provider_transaction_id' => (string) ($payment['id'] ?? ''),
                    'gross_minor' => $grossMinor,
                    'provider_fee_minor' => $providerFeeMinor,
                    'net_settlement_minor' => $netMinor,
                    'fee_bearer' => 'seller_wallet_credit',
                ],
            );
            $walletAssets->credit($walletAsset, 'NGN', $netMinor);
            $transactionReference = 'storefront-paystack-'.$locked->payment_reference;
            Transaction::query()->firstOrCreate(
                ['tx_ref' => $transactionReference],
                [
                    'wallet_id' => $baseWallet->id,
                    '_wallet_id' => $wallet->id,
                    'asset_id' => $ngnAsset->id,
                    'from_address' => 'paystack',
                    'to_address' => $wallet->address,
                    'status' => TransactionStatus::SUCCESS->value,
                    'hash' => hash('sha256', $transactionReference.'|'.$ledgerTransaction->uuid),
                    'description' => 'Paystack public storefront order settlement',
                    'network_fee' => $amounts->fromMinorUnits('NGN', $providerFeeMinor),
                    'type' => TransactionType::DEPOSIT->value,
                    'amount' => $amounts->fromMinorUnits('NGN', $netMinor),
                    'fiat_amount' => $amounts->fromMinorUnits('NGN', $netMinor),
                    'fiat_currency' => 'NGN',
                    'prev_hash' => null,
                    'metadata' => [
                        'wallet_operation' => 'storefront_payment',
                        'counterparty_label' => 'Paystack',
                        'storefront_order_uuid' => $locked->uuid,
                        'paystack_reference' => $locked->payment_reference,
                        'wallet_id' => $wallet->id,
                        'wallet_ledger_transaction_id' => $ledgerTransaction->id,
                        'gross_minor' => $grossMinor,
                        'provider_fee_minor' => $providerFeeMinor,
                        'net_settlement_minor' => $netMinor,
                        'fee_bearer' => 'seller_wallet_credit',
                    ],
                ],
            );

            foreach ($locked->items()->lockForUpdate()->get() as $item) {
                if ($item->stock_entry_id) {
                    StockEntry::query()->whereKey($item->stock_entry_id)->update([
                        'status' => StockStatus::CONFIRMED->value,
                        'movement_type' => 'storefront_sale',
                        'confirmed_by_id' => $client->user_id,
                        'confirmed_at' => now(),
                        'updated_at' => now(),
                    ]);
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
                    ['global_key' => 'STOREFRONT-'.$locked->id.'-'.$item->id],
                    [
                        'client_id' => $locked->client_id,
                        'user_id' => $client->user_id,
                        'product_id' => $item->product_id,
                        'variant_id' => $item->variant_id,
                        'quantity' => $item->quantity,
                        'price' => $item->unit_price,
                        'total' => $item->line_total,
                        'product_global_key' => $product?->global_key,
                        'discount' => $item->discount_amount,
                    ],
                );
            }

            $locked->forceFill([
                'status' => 'paid',
                'provider_fee_minor' => $providerFeeMinor,
                'wallet_credit_minor' => $netMinor,
                'paid_at' => now(),
            ])->save();

            $owner = $client->owner;
            if ($owner instanceof User) {
                $owner->notify(new StorefrontOrderReceived($locked->fresh(['items'])));
            }
        }, attempts: 3);
    }

    private function releaseOrder(StorefrontOrder $order, string $status): void
    {
        DB::transaction(function () use ($order, $status): void {
            $locked = StorefrontOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'awaiting_payment') {
                return;
            }
            foreach ($locked->items()->whereNotNull('stock_entry_id')->lockForUpdate()->get() as $item) {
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
                $entry->forceFill([
                    'status' => StockStatus::CANCELLED->value,
                    'movement_type' => 'storefront_release',
                    'available_stock_after' => (int) ($target?->available_stock ?? $entry->available_stock_after),
                    'note' => 'Released public storefront reservation '.$locked->uuid,
                ])->save();
            }
            $locked->forceFill(['status' => $status])->save();
        }, attempts: 3);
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

    private function checkoutResponse(StorefrontOrder $order, int $status): JsonResponse
    {
        return response()->json([
            'success' => true,
            'order' => $this->orderData($order->fresh()),
            'payment' => filled($order->authorization_url)
                ? ['authorization_url' => $order->authorization_url, 'reference' => $order->payment_reference]
                : null,
        ], $status);
    }

    private function orderData(StorefrontOrder $order): array
    {
        return [
            'uuid' => $order->uuid,
            'reference' => $order->payment_reference,
            'status' => $order->status,
            'total' => (float) $order->total,
            'currency' => $order->currency,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'items' => $order->items()->get()->map(fn (StorefrontOrderItem $item): array => [
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'total' => (float) $item->line_total,
            ])->values(),
        ];
    }

    private function returnUrl(StorefrontOrder $order, string $status): string
    {
        $returnPath = (string) ($order->metadata['return_path'] ?? '/');
        if (! str_starts_with($returnPath, '/') || str_starts_with($returnPath, '//')) {
            $returnPath = '/';
        }

        return $order->origin.$returnPath.(str_contains($returnPath, '?') ? '&' : '?').'store_order='.urlencode($status).'&reference='.urlencode($order->payment_reference);
    }

    private function isPaystackCheckoutUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'checkout.paystack.com';
    }
}
