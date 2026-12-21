<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class OsStoreCartController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->cartResponse($this->authenticatedUser($request));
    }

    public function add(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $data = $request->validate([
            'product_id' => ['required', 'string', 'max:80'],
            'variant_id' => ['nullable', 'string', 'max:80'],
            'address_id' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ]);
        $productId = $this->resolveId($data['product_id'], 'product');
        $variantId = isset($data['variant_id']) ? $this->resolveId($data['variant_id'], 'variant') : null;

        if (! $productId || (isset($data['variant_id']) && ! $variantId)) {
            throw ValidationException::withMessages([
                'product_id' => ['The selected product or variant is invalid.'],
            ]);
        }

        $quantityToAdd = (int) ($data['quantity'] ?? 1);

        DB::transaction(function () use ($user, $productId, $variantId, $quantityToAdd, $data): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $product = Product::query()
                ->with(['variants', 'client'])
                ->whereKey($productId)
                ->lockForUpdate()
                ->first();

            if (! $product || ! $this->isPurchasable($product)) {
                throw ValidationException::withMessages([
                    'product_id' => ['This product is no longer available. Refresh the catalog and try again.'],
                ]);
            }

            $variant = $this->resolveVariant($product, $variantId);
            $price = $this->currentPrice($product, $variant);
            $existingItem = $this->editableCartQuery($user)
                ->where('product_id', $product->id)
                ->when(
                    $variant,
                    fn (Builder $query) => $query->where('variant_id', $variant->id),
                    fn (Builder $query) => $query->whereNull('variant_id')
                )
                ->lockForUpdate()
                ->first();
            $address = ! empty($data['address_id'])
                ? $user->shipping_addresses()->whereKey($data['address_id'])->first()
                : null;

            if (! empty($data['address_id']) && ! $address) {
                throw ValidationException::withMessages([
                    'address_id' => ['Choose a shipping address saved to this account.'],
                ]);
            }

            $address ??= $existingItem?->address;
            $address ??= $user->shipping_addresses()->where('is_default', true)->first();
            $nextQuantity = ($existingItem?->quantity ?? 0) + $quantityToAdd;

            $this->assertStockAvailable($product, $variant, $nextQuantity);

            $item = $existingItem ?? new Cart;
            $item->user_id = $user->id;
            $item->client_id = $product->client_id;
            $item->product_id = $product->id;
            $item->variant_id = $variant?->id;
            $item->address_id = $address?->id;
            $item->quantity = $nextQuantity;
            $item->price = $price;
            $item->total = round($price * $nextQuantity, 2);
            $item->installment_balance = $item->total;
            $item->status = OrderStatus::PENDING;
            $item->save();
        });

        return $this->cartResponse($user, 'Added to your cart.', Response::HTTP_CREATED);
    }

    public function update(Request $request, string $cartItem): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);
        $cartId = $this->resolveId($cartItem, 'pos_cart');

        if (! $cartId) {
            abort(Response::HTTP_NOT_FOUND);
        }

        DB::transaction(function () use ($user, $cartId, $data): void {
            $item = $this->editableCartQuery($user)
                ->whereKey($cartId)
                ->lockForUpdate()
                ->firstOrFail();
            $product = Product::query()
                ->with(['variants', 'client'])
                ->whereKey($item->product_id)
                ->lockForUpdate()
                ->first();
            $variant = $item->variant_id
                ? ProductVariant::query()->whereKey($item->variant_id)->where('product_id', $item->product_id)->lockForUpdate()->first()
                : null;

            if (! $product || ! $this->isPurchasable($product) || ($item->variant_id && ! $variant)) {
                throw ValidationException::withMessages([
                    'quantity' => ['This item is no longer available. Remove it from your cart and refresh the catalog.'],
                ]);
            }

            $quantity = (int) $data['quantity'];
            $this->assertStockAvailable($product, $variant, $quantity);
            $price = $this->currentPrice($product, $variant);

            $item->quantity = $quantity;
            $item->price = $price;
            $item->total = round($price * $quantity, 2);
            $item->installment_balance = max(0, $item->total - (float) $item->paid_amount);
            $item->save();
        });

        return $this->cartResponse($user, 'Cart updated.');
    }

    public function remove(Request $request, string $cartItem): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $cartId = $this->resolveId($cartItem, 'pos_cart');

        if (! $cartId) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $item = $this->editableCartQuery($user)->whereKey($cartId)->firstOrFail();
        $item->status = OrderStatus::CANCELLED;
        $item->save();

        return $this->cartResponse($user, 'Item removed from your cart.');
    }

    public function clear(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $this->editableCartQuery($user)->update(['status' => OrderStatus::CANCELLED->value]);

        return $this->cartResponse($user, 'Your cart is clear.');
    }

    public function setAddress(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $data = $request->validate([
            'address_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $address = null;

        if (! empty($data['address_id'])) {
            $address = $user->shipping_addresses()->whereKey($data['address_id'])->first();

            if (! $address) {
                throw ValidationException::withMessages([
                    'address_id' => ['Choose a shipping address saved to this account.'],
                ]);
            }
        }

        $this->editableCartQuery($user)->update(['address_id' => $address?->id]);

        return $this->cartResponse($user, $address ? 'Delivery address updated.' : 'Delivery address cleared.');
    }

    private function cartResponse(User $user, string $message = '', int $status = Response::HTTP_OK): JsonResponse
    {
        $items = $this->editableCartQuery($user)
            ->with(['product.client', 'product.images', 'product.variants', 'variant', 'address'])
            ->latest('id')
            ->get()
            ->map(fn (Cart $item): array => $this->serializeCartItem($item))
            ->values();

        $cart = [
            'items' => $items,
            'item_count' => (int) $items->sum('qty'),
            'subtotal' => round((float) $items->sum('line_total'), 2),
        ];

        if ($message !== '') {
            $cart['message'] = $message;
        }

        return response()->json([
            'success' => true,
            'cart' => $cart,
        ], $status);
    }

    /** @return array<string, mixed> */
    private function serializeCartItem(Cart $item): array
    {
        $product = $item->product;
        $variant = $item->variant;
        $variantRequired = $product && $product->variants->isNotEmpty() && ! $variant;
        $isPurchasable = $product && $this->isPurchasable($product) && (! $item->variant_id || $variant) && ! $variantRequired;
        $currentPrice = $isPurchasable ? $this->currentPrice($product, $variant) : (float) $item->price;
        $availableStock = $this->availableStock($product, $variant);
        $isAvailable = (bool) $isPurchasable && ($availableStock === null || $availableStock >= $item->quantity);
        $availabilityMessage = null;

        if (! $isPurchasable) {
            $availabilityMessage = 'This item is no longer available.';
        } elseif (! $isAvailable) {
            $availabilityMessage = 'Only '.max(0, $availableStock ?? 0).' available. Reduce the quantity or remove this item.';
        }

        $variantLabel = $variant?->label ?: collect([$variant?->size, $variant?->color])->filter()->implode(' · ');

        return [
            'cart_id' => make_uuid($item->id, 'pos_cart'),
            'id' => $product ? make_uuid($product->id, 'product') : make_uuid($item->product_id, 'product'),
            'product_id' => $product ? make_uuid($product->id, 'product') : make_uuid($item->product_id, 'product'),
            'variant_id' => $variant ? make_uuid($variant->id, 'variant') : null,
            'name' => $product?->name ?? 'Unavailable product',
            'image_url' => $product?->images?->first()?->storage_path,
            'variant' => $variantLabel ?: ($variantRequired ? 'Choose an option' : 'Standard item'),
            'sale_price' => $currentPrice,
            'saved_price' => (float) $item->price,
            'price_changed' => abs($currentPrice - (float) $item->price) >= 0.01,
            'qty' => (int) $item->quantity,
            'line_total' => round($currentPrice * $item->quantity, 2),
            'available_stock' => $availableStock,
            'is_non_stock_item' => (bool) ($product?->is_non_stock_item && ! $variant),
            'is_available' => $isAvailable,
            'availability_message' => $availabilityMessage,
            'address_id' => $item->address_id,
        ];
    }

    private function editableCartQuery(User $user): Builder
    {
        return Cart::query()
            ->where('user_id', $user->id)
            ->where('status', OrderStatus::PENDING->value)
            ->where('paid_amount', 0)
            ->whereNull('tx_ref')
            ->whereDoesntHave('orders');
    }

    private function resolveVariant(Product $product, ?int $variantId): ?ProductVariant
    {
        if ($variantId) {
            $variant = $product->variants->firstWhere('id', $variantId);

            if (! $variant) {
                throw ValidationException::withMessages([
                    'variant_id' => ['Choose a variant belonging to this product.'],
                ]);
            }

            return ProductVariant::query()->whereKey($variant->id)->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
        }

        if ($product->variants->count() > 1) {
            throw ValidationException::withMessages([
                'variant_id' => ['Choose a product option before adding this item to your cart.'],
            ]);
        }

        if ($product->variants->count() === 1) {
            return ProductVariant::query()->whereKey($product->variants->first()->id)->lockForUpdate()->firstOrFail();
        }

        return null;
    }

    private function currentPrice(Product $product, ?ProductVariant $variant): float
    {
        return (float) ($variant?->sale_price ?? $product->sale_price);
    }

    private function availableStock(?Product $product, ?ProductVariant $variant): ?int
    {
        if (! $product) {
            return 0;
        }

        if ($variant) {
            return (int) $variant->available_stock;
        }

        return $product->is_non_stock_item ? null : (int) $product->available_stock;
    }

    private function assertStockAvailable(Product $product, ?ProductVariant $variant, int $quantity): void
    {
        $availableStock = $this->availableStock($product, $variant);

        if ($availableStock !== null && $availableStock < $quantity) {
            throw ValidationException::withMessages([
                'quantity' => ['Only '.max(0, $availableStock).' available. Please update the quantity.'],
            ]);
        }
    }

    private function isPurchasable(Product $product): bool
    {
        return $product->status === ProductStatus::ACTIVE
            && (bool) $product->is_index_able
            && $product->client?->status === 'active';
    }

    private function resolveId(string $identifier, string $type): ?int
    {
        if (ctype_digit($identifier)) {
            $id = (int) $identifier;

            return $id > 0 ? $id : null;
        }

        $identifier = ltrim(trim($identifier), '#');

        if ($identifier === '' || strlen($identifier) > 15 || ! ctype_xdigit($identifier)) {
            return null;
        }

        $modelConstant = match ($type) {
            'product' => 7,
            'variant' => 1,
            'pos_cart' => 31,
            default => null,
        };

        if (! $modelConstant) {
            return null;
        }

        $encodedId = hexdec($identifier);

        if (! is_int($encodedId) || $encodedId <= 0 || $encodedId % $modelConstant !== 0) {
            return null;
        }

        $root = sqrt($encodedId / $modelConstant);

        if (! is_int($root) && abs($root - round($root)) > 0.000001) {
            return null;
        }

        $id = (int) round($root) - 1012;

        return $id > 0 && hash_equals(make_uuid($id, $type), strtolower($identifier)) ? $id : null;
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);

        return $user;
    }
}
