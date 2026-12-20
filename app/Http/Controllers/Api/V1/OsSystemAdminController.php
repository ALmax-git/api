<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ClientStatus;
use App\Enums\DomainStatus;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Domain;
use App\Models\License;
use App\Models\User;
use App\Models\XDeveloper;
use BackedEnum;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OsSystemAdminController extends Controller
{
    private const int CoreXSoftwareId = 1;

    private const int PageSize = 30;

    public function clients(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(ClientStatus::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Client::query()->with([
            'owner:id,name,email',
            'category:id,title',
        ]);

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $query->where(function (Builder $clientQuery) use ($search): void {
                $clientQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%")
                    ->orWhereHas('owner', function (Builder $ownerQuery) use ($search): void {
                        $ownerQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }

        $clients = $query->orderByDesc('id')->paginate($validated['per_page'] ?? self::PageSize);
        $licenseByClientId = License::query()
            ->whereIn('client_id', $clients->getCollection()->modelKeys())
            ->where('software_id', self::CoreXSoftwareId)
            ->whereNotNull('activated_at')
            ->orderByDesc('id')
            ->get(['id', 'client_id', 'status', 'type', 'activated_at', 'expires_at'])
            ->unique('client_id')
            ->keyBy('client_id');

        return response()->json([
            'data' => [
                'clients' => $clients->getCollection()
                    ->map(fn (Client $client): array => $this->serializeClient($client, $licenseByClientId->get($client->id)))
                    ->values(),
                'pagination' => $this->paginationData($clients),
            ],
        ]);
    }

    public function clientOptions(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'selected_id' => ['nullable', 'integer', 'exists:clients,id'],
        ]);

        $query = Client::query()->select(['id', 'name'])->orderBy('name');

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $query->where(function (Builder $clientQuery) use ($search): void {
                $clientQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $clients = $query->limit(25)->get();
        $selectedId = isset($validated['selected_id']) ? (int) $validated['selected_id'] : null;

        if ($selectedId && ! $clients->contains('id', $selectedId)) {
            $selectedClient = Client::query()->select(['id', 'name'])->find($selectedId);
            if ($selectedClient) {
                $clients->push($selectedClient);
            }
        }

        return response()->json([
            'data' => [
                'clients' => $clients->values(),
            ],
        ]);
    }

    public function updateClient(Request $request, Client $client): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'status' => ['sometimes', 'required', Rule::enum(ClientStatus::class)],
            'is_verified' => ['sometimes', 'required', 'boolean'],
            'is_registered' => ['sometimes', 'required', 'boolean'],
            'accept_e_payments' => ['sometimes', 'required', 'boolean'],
        ]);
        abort_if($validated === [], 422, 'Choose a client status or verification value to update.');

        DB::transaction(function () use ($client, $validated): void {
            $lockedClient = Client::query()->lockForUpdate()->findOrFail($client->id);
            $lockedClient->fill($validated)->save();
        });

        return response()->json([
            'data' => [
                'client' => $this->serializeClient(
                    $client->fresh(['owner:id,name,email', 'category:id,title']),
                    License::query()
                        ->where('client_id', $client->id)
                        ->where('software_id', self::CoreXSoftwareId)
                        ->whereNotNull('activated_at')
                        ->orderByDesc('id')
                        ->first(['id', 'client_id', 'status', 'type', 'activated_at', 'expires_at']),
                ),
            ],
        ]);
    }

    public function issueClientLicense(Request $request, Client $client): JsonResponse
    {
        $this->authorizeSystemAdmin($request);

        $validated = $request->validate([
            'type' => ['required', Rule::in(['trial', 'subscription', 'lifetime'])],
            'expires_at' => [
                'nullable',
                'date',
                'after:today',
                Rule::requiredIf(fn (): bool => in_array($request->input('type'), ['trial', 'subscription'], true)),
                Rule::prohibitedIf(fn (): bool => $request->input('type') === 'lifetime'),
            ],
        ]);

        $license = DB::transaction(function () use ($client, $validated): License {
            $lockedClient = Client::query()->lockForUpdate()->findOrFail($client->getKey());
            $activeLicense = License::query()
                ->where('client_id', $lockedClient->getKey())
                ->where('software_id', self::CoreXSoftwareId)
                ->where('status', 'active')
                ->whereNotNull('activated_at')
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->lockForUpdate()
                ->first();

            abort_if($activeLicense, 409, 'This client already has an active Core X license.');

            $owner = User::query()->findOrFail($lockedClient->user_id);
            $issuedAt = now();
            $expiresAt = $validated['expires_at'] ?? null;
            do {
                $licenseKey = Str::upper(Str::random(48));
            } while (License::withTrashed()->where('key', $licenseKey)->exists());

            $expiryLabel = $expiresAt ?? 'Never';
            $licenseHash = Hash::make($licenseKey.'|'.$lockedClient->getKey().'|'.$issuedAt->timestamp);
            $certificate = <<<CERTIFICATE
                -----BEGIN ALMAX LICENSE CERTIFICATE-----
                Type:: {$validated['type']}
                Active:: Yes
                Issued:: {$issuedAt->toDateTimeString()}
                Expire:: {$expiryLabel}
                Payment:: Manual Core X admin issuance
                Owner:: {$owner->name}
                Client:: {$lockedClient->name}
                Namespace:: com.almaxcloud.corex
                License Key:: {$licenseKey}
                Hash:: {$licenseHash}
                -----END ALMAX LICENSE CERTIFICATE-----
                CERTIFICATE;

            $license = License::query()->create([
                'certificate' => $certificate,
                'user_id' => $owner->getKey(),
                'client_id' => $lockedClient->getKey(),
                'software_id' => self::CoreXSoftwareId,
                'key' => $licenseKey,
                'type' => $validated['type'],
                'status' => 'active',
                'activated_at' => $issuedAt,
                'expires_at' => $expiresAt,
            ]);

            $lockedClient->status = ClientStatus::ACTIVE;
            $lockedClient->save();

            return $license;
        }, attempts: 3);

        return response()->json([
            'data' => [
                'license' => [
                    'id' => $license->getKey(),
                    'type' => $license->type,
                    'status' => $license->status,
                    'activated_at' => $license->activated_at?->toISOString(),
                    'expires_at' => $license->expires_at?->toISOString(),
                ],
                'client' => $this->serializeClient(
                    $client->fresh(['owner:id,name,email', 'category:id,title']),
                    $license,
                ),
            ],
        ], 201);
    }

    public function developers(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = XDeveloper::query()
            ->with(['user:id,name,email', 'client:id,name'])
            ->withCount('apps');

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $query->where(function (Builder $developerQuery) use ($search): void {
                $developerQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('support_email', 'like', "%{$search}%")
                    ->orWhereHas('user', function (Builder $userQuery) use ($search): void {
                        $userQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }

        $developers = $query->orderByDesc('id')->paginate($validated['per_page'] ?? self::PageSize);

        return response()->json([
            'data' => [
                'developers' => $developers->getCollection()
                    ->map(fn (XDeveloper $developer): array => $this->serializeDeveloper($developer))
                    ->values(),
                'pagination' => $this->paginationData($developers),
            ],
        ]);
    }

    public function updateDeveloper(Request $request, XDeveloper $developer): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'status' => ['required', Rule::enum(UserStatus::class)],
        ]);

        $developer->status = $validated['status'];
        $developer->save();

        return response()->json([
            'data' => [
                'developer' => $this->serializeDeveloper($developer->fresh(['user:id,name,email', 'client:id,name'])->loadCount('apps')),
            ],
        ]);
    }

    public function domains(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(DomainStatus::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Domain::query()->with('client:id,name');

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $query->where(function (Builder $domainQuery) use ($search): void {
                $domainQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('url', 'like', "%{$search}%")
                    ->orWhereHas('client', fn (Builder $clientQuery) => $clientQuery->where('name', 'like', "%{$search}%"));
            });
        }

        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }

        $domains = $query->orderByDesc('id')->paginate($validated['per_page'] ?? self::PageSize);

        return response()->json([
            'data' => [
                'domains' => $domains->getCollection()
                    ->map(fn (Domain $domain): array => $this->serializeDomain($domain))
                    ->values(),
                'pagination' => $this->paginationData($domains),
            ],
        ]);
    }

    public function storeDomain(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $this->validateDomain($request);
        $client = Client::query()->findOrFail($validated['client_id']);

        $domain = Domain::query()->create([
            ...$validated,
            'user_id' => $client->user_id,
        ]);
        $domain->load('client:id,name');

        return response()->json([
            'data' => [
                'domain' => $this->serializeDomain($domain),
            ],
        ], 201);
    }

    public function updateDomain(Request $request, Domain $domain): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('domains', 'name')->ignore($domain->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'url' => ['sometimes', 'nullable', 'url', 'max:255', Rule::unique('domains', 'url')->ignore($domain->id)],
            'status' => ['sometimes', 'required', Rule::enum(DomainStatus::class)],
            'allow_almax_nodes' => ['sometimes', 'required', 'boolean'],
            'allow_guest' => ['sometimes', 'required', 'boolean'],
            'welcome_page' => ['sometimes', 'required', 'string', 'max:255'],
        ]);
        abort_if($validated === [], 422, 'Provide at least one domain setting to update.');

        $domain->fill($validated)->save();

        return response()->json([
            'data' => [
                'domain' => $this->serializeDomain($domain->fresh('client:id,name')),
            ],
        ]);
    }

    /**
     * @return array{name: string, description: string|null, url: string|null, status: DomainStatus, allow_almax_nodes: bool, allow_guest: bool, welcome_page: string, client_id: int}
     */
    private function validateDomain(Request $request): array
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);

        return $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'name' => ['required', 'string', 'max:255', Rule::unique('domains', 'name')],
            'description' => ['nullable', 'string', 'max:255'],
            'url' => ['nullable', 'url', 'max:255', Rule::unique('domains', 'url')],
            'status' => ['required', Rule::enum(DomainStatus::class)],
            'allow_almax_nodes' => ['required', 'boolean'],
            'allow_guest' => ['required', 'boolean'],
            'welcome_page' => ['required', 'string', 'max:255'],
        ]);
    }

    /** @return array<string, mixed> */
    private function serializeClient(Client $client, ?License $license = null): array
    {
        $licenseIsActive = $license !== null
            && $license->status === 'active'
            && ($license->expires_at === null || $license->expires_at->isFuture());
        $licenseStatus = $license?->status ?? 'not_issued';
        if ($licenseStatus === 'active' && ! $licenseIsActive) {
            $licenseStatus = 'expired';
        }

        return [
            'id' => $client->id,
            'name' => $client->name,
            'email' => $client->email,
            'phone_number' => $client->phone_number,
            'industry_sector' => $client->industry_sector,
            'status' => $this->enumValue($client->status),
            'is_verified' => (bool) $client->is_verified,
            'is_registered' => (bool) $client->is_registered,
            'accept_e_payments' => (bool) $client->accept_e_payments,
            'owner' => $client->owner ? [
                'id' => $client->owner->id,
                'name' => $client->owner->name,
                'email' => $client->owner->email,
            ] : null,
            'category' => $client->category ? [
                'id' => $client->category->id,
                'title' => $client->category->title,
            ] : null,
            'corex_license' => [
                'id' => $license?->getKey(),
                'active' => $licenseIsActive,
                'status' => $licenseStatus,
                'type' => $license?->type,
                'activated_at' => $license?->activated_at?->toISOString(),
                'expires_at' => $license?->expires_at?->toISOString(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function serializeDeveloper(XDeveloper $developer): array
    {
        return [
            'id' => $developer->id,
            'name' => $developer->name,
            'website' => $developer->website,
            'support_email' => $developer->support_email,
            'status' => $this->enumValue($developer->status),
            'is_internal' => (bool) $developer->is_internal,
            'apps_count' => (int) ($developer->apps_count ?? 0),
            'user' => $developer->user ? [
                'id' => $developer->user->id,
                'name' => $developer->user->name,
                'email' => $developer->user->email,
            ] : null,
            'client' => $developer->client ? [
                'id' => $developer->client->id,
                'name' => $developer->client->name,
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeDomain(Domain $domain): array
    {
        return [
            'id' => $domain->id,
            'name' => $domain->name,
            'description' => $domain->description,
            'url' => $domain->url,
            'status' => $this->enumValue($domain->status),
            'allow_almax_nodes' => (bool) $domain->allow_almax_nodes,
            'allow_guest' => (bool) $domain->allow_guest,
            'welcome_page' => $domain->welcome_page,
            'is_live' => (bool) $domain->is_live,
            'ssl_status' => $domain->ssl_status,
            'last_checked_at' => $domain->last_checked_at,
            'client' => $domain->client ? [
                'id' => $domain->client->id,
                'name' => $domain->client->name,
            ] : null,
        ];
    }

    /** @return array{current_page: int, last_page: int, per_page: int, total: int} */
    private function paginationData(LengthAwarePaginator $paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    private function enumValue(mixed $value): ?string
    {
        return $value instanceof BackedEnum ? (string) $value->value : ($value === null ? null : (string) $value);
    }

    private function authorizeSystemAdmin(Request $request): void
    {
        abort_unless((int) $request->user()?->getAuthIdentifier() === 1, 403, 'System settings are restricted to the primary administrator.');
    }
}
