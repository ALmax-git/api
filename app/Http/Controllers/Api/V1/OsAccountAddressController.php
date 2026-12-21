<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AddressType;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Cart;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class OsAccountAddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $addresses = $user->shipping_addresses()
            ->with(['country:id,name', 'state:id,name', 'city:id,name'])
            ->orderByDesc('is_default')
            ->latest('id')
            ->get()
            ->map(fn (Address $address): array => $this->serializeAddress($address, $user))
            ->values();

        return response()->json([
            'success' => true,
            'addresses' => $addresses,
            'default_address_id' => $addresses->firstWhere('is_default', true)['id'] ?? null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $data = $request->validate($this->addressRules($request));

        $address = DB::transaction(function () use ($user, $data): Address {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $isDefault = (bool) ($data['is_default'] ?? false) || ! $user->shipping_addresses()->exists();

            if ($isDefault) {
                $user->shipping_addresses()->update(['is_default' => false]);
            }

            $address = $user->shipping_addresses()->create($this->addressAttributes($data) + [
                'type' => AddressType::SHIPPING->value,
                'is_default' => $isDefault,
            ]);

            if ($isDefault) {
                $this->assignAddressToUnassignedCartItems($user, $address);
            }

            return $address;
        });

        $address->load(['country:id,name', 'state:id,name', 'city:id,name']);

        return response()->json([
            'success' => true,
            'message' => 'Shipping address saved.',
            'address' => $this->serializeAddress($address, $user),
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, int $address): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $model = $user->shipping_addresses()->whereKey($address)->firstOrFail();
        $data = $request->validate($this->addressRules($request));

        DB::transaction(function () use ($user, $model, $data): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $address = $user->shipping_addresses()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $isDefault = (bool) ($data['is_default'] ?? $address->is_default);

            if ($isDefault) {
                $user->shipping_addresses()->whereKeyNot($address->getKey())->update(['is_default' => false]);
            }

            $address->fill($this->addressAttributes($data));
            $address->is_default = $isDefault;
            $address->save();

            if ($isDefault) {
                $this->assignAddressToUnassignedCartItems($user, $address);
            } else {
                $this->ensureDefaultAddress($user);
            }
        });

        $model->refresh()->load(['country:id,name', 'state:id,name', 'city:id,name']);

        return response()->json([
            'success' => true,
            'message' => 'Shipping address updated.',
            'address' => $this->serializeAddress($model, $user),
        ]);
    }

    public function setDefault(Request $request, int $address): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $model = $user->shipping_addresses()->whereKey($address)->firstOrFail();

        DB::transaction(function () use ($user, $model): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $user->shipping_addresses()->update(['is_default' => false]);
            $model->is_default = true;
            $model->save();
            $this->assignAddressToUnassignedCartItems($user, $model);
        });

        $model->refresh()->load(['country:id,name', 'state:id,name', 'city:id,name']);

        return response()->json([
            'success' => true,
            'message' => 'Default shipping address updated.',
            'address' => $this->serializeAddress($model, $user),
        ]);
    }

    public function destroy(Request $request, int $address): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $model = $user->shipping_addresses()->whereKey($address)->firstOrFail();

        DB::transaction(function () use ($user, $model): void {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $address = $user->shipping_addresses()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $addressIsUsedByOrder = Cart::query()
                ->where('address_id', $address->id)
                ->where(function (Builder $query): void {
                    $query->whereNotIn('status', [OrderStatus::PENDING->value, OrderStatus::CANCELLED->value])
                        ->orWhereHas('orders');
                })
                ->exists();

            abort_if($addressIsUsedByOrder, Response::HTTP_CONFLICT, 'This address is linked to an order and cannot be deleted.');

            Cart::query()->where('address_id', $address->id)->update(['address_id' => null]);
            $wasDefault = (bool) $address->is_default;
            $address->delete();

            if ($wasDefault) {
                $this->ensureDefaultAddress($user);
            }

            $defaultAddress = $user->shipping_addresses()->where('is_default', true)->first();

            if ($defaultAddress) {
                $this->assignAddressToUnassignedCartItems($user, $defaultAddress);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Shipping address deleted.',
        ]);
    }

    /** @return array<string, list<mixed>> */
    private function addressRules(Request $request): array
    {
        $countryId = $request->integer('country_id') ?: null;
        $stateId = $request->integer('state_id') ?: null;
        $stateRule = Rule::exists('states', 'id');
        $cityRule = Rule::exists('cities', 'id');

        if ($countryId) {
            $stateRule->where('country_id', $countryId);
        }

        if ($stateId) {
            $cityRule->where('state_id', $stateId);
        }

        return [
            'label' => ['required', 'string', 'max:255'],
            'address_line_1' => ['required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'phone_number' => ['required', 'string', 'max:32'],
            'whatsapp_contact' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'area_code' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:255'],
            'country_id' => ['nullable', 'integer', Rule::exists('countries', 'id')],
            'state_id' => ['nullable', 'integer', $stateRule],
            'city_id' => ['nullable', 'integer', $cityRule],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function addressAttributes(array $data): array
    {
        return [
            'label' => trim($data['label']),
            'street' => trim($data['address_line_1']),
            'address_line_1' => trim($data['address_line_1']),
            'address_line_2' => filled($data['address_line_2'] ?? null) ? trim($data['address_line_2']) : null,
            'phone_number' => trim($data['phone_number']),
            'whatsapp_contact' => filled($data['whatsapp_contact'] ?? null) ? trim($data['whatsapp_contact']) : null,
            'email' => filled($data['email'] ?? null) ? trim($data['email']) : null,
            'landmark' => filled($data['landmark'] ?? null) ? trim($data['landmark']) : null,
            'area_code' => filled($data['area_code'] ?? null) ? trim($data['area_code']) : null,
            'postal_code' => filled($data['postal_code'] ?? null) ? trim($data['postal_code']) : null,
            'country_id' => $data['country_id'] ?? null,
            'state_id' => $data['state_id'] ?? null,
            'city_id' => $data['city_id'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeAddress(Address $address, User $user): array
    {
        $parts = collect([
            $address->address_line_1 ?: $address->street,
            $address->address_line_2,
            $address->landmark,
            $address->city?->name,
            $address->state?->name,
            $address->country?->name,
            $address->postal_code,
        ])->filter(fn (?string $part): bool => filled($part));

        return [
            'id' => $address->id,
            'label' => $address->label ?: 'Shipping address',
            'recipient_name' => $user->name,
            'phone_number' => $address->phone_number,
            'address_line_1' => $address->address_line_1 ?: $address->street,
            'address_line_2' => $address->address_line_2,
            'landmark' => $address->landmark,
            'area_code' => $address->area_code,
            'postal_code' => $address->postal_code,
            'country_id' => $address->country_id,
            'country_name' => $address->country?->name,
            'state_id' => $address->state_id,
            'state_name' => $address->state?->name,
            'city_id' => $address->city_id,
            'city_name' => $address->city?->name,
            'formatted_address' => $parts->implode(', '),
            'is_default' => (bool) $address->is_default,
        ];
    }

    private function assignAddressToUnassignedCartItems(User $user, Address $address): void
    {
        Cart::query()
            ->where('user_id', $user->id)
            ->where('status', OrderStatus::PENDING->value)
            ->where('paid_amount', 0)
            ->whereNull('tx_ref')
            ->whereNull('address_id')
            ->whereDoesntHave('orders')
            ->update(['address_id' => $address->id]);
    }

    private function ensureDefaultAddress(User $user): void
    {
        if ($user->shipping_addresses()->where('is_default', true)->exists()) {
            return;
        }

        $address = $user->shipping_addresses()->latest('id')->first();

        if ($address) {
            $address->is_default = true;
            $address->save();
        }
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);

        return $user;
    }
}
