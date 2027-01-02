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
use App\Models\XApp;
use App\Models\XClientInstallation;
use App\Models\XDeveloper;
use App\Notifications\CoDevReviewStatusNotification;
use App\Notifications\CoreXUserStatusNotification;
use BackedEnum;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class OsSystemAdminController extends Controller
{
    private const int CoreXSoftwareId = 1;

    private const int PageSize = 30;

    public function users(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'pre_kyc_status' => ['nullable', Rule::in(['not_requested', 'pending', 'approved', 'rejected'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = User::query();
        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $resolvedUserId = ctype_digit($search) ? (int) $search : (int) get_id($search, 'user');
            $query->where(function (Builder $userQuery) use ($search, $resolvedUserId): void {
                $userQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone_number', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%");
                if ($resolvedUserId > 0) {
                    $userQuery->orWhere('id', $resolvedUserId);
                }
            });
        }
        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }
        if (filled($validated['pre_kyc_status'] ?? null)) {
            $preKycStatus = $validated['pre_kyc_status'];
            if ($preKycStatus === 'not_requested') {
                $query->where(function (Builder $userQuery): void {
                    $userQuery->whereNull('meta->co_dev_pre_kyc->status')
                        ->orWhere('meta->co_dev_pre_kyc->status', 'not_requested');
                });
            } else {
                $query->where('meta->co_dev_pre_kyc->status', $preKycStatus);
            }
        }

        $users = $query->orderByDesc('id')->paginate($validated['per_page'] ?? self::PageSize);

        return response()->json([
            'data' => [
                'users' => $users->getCollection()->map(fn (User $user): array => $this->serializeSystemUser($user))->values(),
                'pagination' => $this->paginationData($users),
                'status_options' => UserStatus::options(),
            ],
        ]);
    }

    public function updateUserStatus(Request $request, User $user): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        abort_if(in_array((int) $user->getKey(), [1, 2], true), 403, 'The Core X system administrator accounts are protected from status changes.');

        $validated = $request->validate([
            'status' => ['required', Rule::enum(UserStatus::class)],
            'reason' => [
                Rule::requiredIf(fn (): bool => in_array($request->input('status'), [
                    UserStatus::SUSPENDED->value,
                    UserStatus::BANNED->value,
                    UserStatus::REJECTED->value,
                    UserStatus::UNDER_REVIEW->value,
                ], true)),
                'nullable',
                'string',
                'min:3',
                'max:500',
            ],
        ]);

        [$updatedUser, $statusChanged] = DB::transaction(function () use ($request, $user, $validated): array {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            abort_if(in_array((int) $lockedUser->getKey(), [1, 2], true), 403, 'The Core X system administrator accounts are protected from status changes.');
            $currentStatus = $lockedUser->status instanceof UserStatus
                ? $lockedUser->status->value
                : (string) $lockedUser->status;
            $statusChanged = $currentStatus !== $validated['status'];
            if (! $statusChanged) {
                return [$lockedUser, false];
            }

            $meta = is_array($lockedUser->meta) ? $lockedUser->meta : [];
            $history = is_array($meta['corex_admin_status_history'] ?? null)
                ? $meta['corex_admin_status_history']
                : [];
            $history[] = [
                'status' => $validated['status'],
                'reason' => filled($validated['reason'] ?? null) ? trim($validated['reason']) : null,
                'changed_by_id' => (int) $request->user()->getAuthIdentifier(),
                'changed_at' => now()->toIso8601String(),
            ];
            $meta['corex_admin_status_history'] = array_slice($history, -50);

            $lockedUser->forceFill([
                'status' => $validated['status'],
                'meta' => $meta,
            ])->save();
            if ($validated['status'] !== UserStatus::ACTIVE->value) {
                $lockedUser->tokens()->delete();
            }

            return [$lockedUser, true];
        });

        if ($statusChanged && filled($updatedUser->email)) {
            try {
                $updatedUser->notify(new CoreXUserStatusNotification(
                    $validated['status'],
                    filled($validated['reason'] ?? null) ? trim($validated['reason']) : null,
                ));
            } catch (Throwable $exception) {
                Log::warning('Core X account status notification could not be sent.', [
                    'user_id' => $updatedUser->getKey(),
                    'status' => $validated['status'],
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'User account status updated.',
            'data' => ['user' => $this->serializeSystemUser($updatedUser)],
        ]);
    }

    public function reviewPreKyc(Request $request, User $user): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        abort_if(in_array((int) $user->getKey(), [1, 2], true), 422, 'System administrators do not need community pre-approval.');

        $validated = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'review_note' => ['nullable', 'string', 'max:1000', 'required_if:status,rejected'],
        ]);
        abort_unless(data_get($user->meta, 'co_dev_pre_kyc.status') === 'pending', 409, 'This user does not have a pending community pre-KYC request.');
        if ($validated['status'] === 'approved') {
            abort_unless(filled($user->email_verified_at), 422, 'Verify the user’s email before approving community pre-KYC.');
            abort_if(blank($user->phone_number), 422, 'The user must add a phone number before community pre-KYC can be approved.');
            abort_if($user->status?->value !== UserStatus::ACTIVE->value, 422, 'Only active user accounts can receive community pre-approval.');
            $profile = data_get($user->meta, 'co_dev_profile', []);
            abort_if(blank($user->bio), 422, 'The user must complete a short community introduction before pre-approval.');
            abort_if(
                ! filled(data_get($profile, 'interests.0')) && ! filled(data_get($profile, 'skills.0')),
                422,
                'The user must add at least one interest or skill before pre-approval.',
            );
        }

        $updatedUser = DB::transaction(function () use ($request, $user, $validated): User {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $meta = is_array($lockedUser->meta) ? $lockedUser->meta : [];
            abort_unless(data_get($meta, 'co_dev_pre_kyc.status') === 'pending', 409, 'This user’s community pre-KYC request was already reviewed.');
            $meta['co_dev_pre_kyc'] = [
                'status' => $validated['status'],
                'requested_at' => data_get($meta, 'co_dev_pre_kyc.requested_at'),
                'reviewed_at' => now()->toIso8601String(),
                'reviewed_by_id' => (int) $request->user()->getAuthIdentifier(),
                'review_note' => filled($validated['review_note'] ?? null) ? trim($validated['review_note']) : null,
            ];
            $lockedUser->forceFill(['meta' => $meta])->save();

            return $lockedUser;
        });

        if (filled($updatedUser->email)) {
            try {
                $updatedUser->notify(new CoDevReviewStatusNotification('community', $validated['status']));
            } catch (Throwable $exception) {
                Log::warning('Co Dev community pre-approval notification could not be sent.', [
                    'user_id' => $updatedUser->getKey(),
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return response()->json([
            'message' => 'Community pre-KYC review saved.',
            'data' => ['user' => $this->serializeSystemUser($updatedUser)],
        ]);
    }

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

    public function apps(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['draft', 'in_review', 'published', 'suspended', 'deprecated'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = XApp::query()
            ->with(['developer.user:id,name,email', 'activePolicy'])
            ->where('is_system', false)
            ->whereNotNull('developer_id');

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $query->where(function (Builder $appQuery) use ($search): void {
                $appQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('tagline', 'like', "%{$search}%")
                    ->orWhereHas('developer', fn (Builder $developerQuery) => $developerQuery->where('name', 'like', "%{$search}%"));
            });
        }

        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }

        $apps = $query->orderByDesc('id')->paginate($validated['per_page'] ?? self::PageSize);

        return response()->json([
            'data' => [
                'apps' => $apps->getCollection()->map(fn (XApp $app): array => $this->serializeDeveloperApp($app))->values(),
                'pagination' => $this->paginationData($apps),
            ],
        ]);
    }

    public function updateApp(Request $request, XApp $app): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        abort_if($app->is_system, 403, 'System app status is managed through system release controls.');
        $validated = $request->validate([
            'status' => ['required', Rule::in(['draft', 'in_review', 'published', 'suspended', 'deprecated'])],
        ]);

        if ($validated['status'] === 'published') {
            abort_unless($app->app_type === 'web', 422, 'Only web apps can be published to Apt until native package delivery is available.');
            abort_unless($app->activePolicy()->exists(), 422, 'Publish an active consent policy before approving this app.');
            abort_unless(
                $app->developer()->where('status', UserStatus::ACTIVE->value)->exists(),
                422,
                'Activate the developer account before publishing its app.',
            );
        }

        $app->status = $validated['status'];
        $app->save();

        return response()->json([
            'data' => [
                'app' => $this->serializeDeveloperApp($app->fresh(['developer.user:id,name,email', 'activePolicy'])),
            ],
        ]);
    }

    public function clientApps(Request $request, Client $client): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $apps = XApp::query()
            ->where('is_system', true)
            ->where('account_scope', 'client')
            ->where('status', 'published')
            ->orderBy('tagline')
            ->get();
        $installations = XClientInstallation::query()
            ->where('client_id', $client->id)
            ->whereIn('x_app_id', $apps->modelKeys())
            ->get()
            ->keyBy('x_app_id');

        return response()->json([
            'data' => [
                'client' => ['id' => $client->id, 'name' => $client->name],
                'apps' => $apps->map(function (XApp $app) use ($installations): array {
                    $installation = $installations->get($app->id);

                    return [
                        'id' => $app->id,
                        'namespace' => $app->name,
                        'display_name' => $app->tagline ?: Str::headline(Str::afterLast($app->name, '.')),
                        'feature_key' => $app->feature_key,
                        'access_permission' => $app->access_permission,
                        'enabled' => $installation?->is_enabled === true,
                    ];
                })->values(),
            ],
        ]);
    }

    public function updateClientApps(Request $request, Client $client): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'app_ids' => ['present', 'array', 'max:100'],
            'app_ids.*' => ['integer', 'distinct'],
        ]);
        $requestedIds = array_map('intval', $validated['app_ids']);
        $apps = XApp::query()
            ->where('is_system', true)
            ->where('account_scope', 'client')
            ->where('status', 'published')
            ->whereIn('id', $requestedIds)
            ->get();

        abort_unless($apps->count() === count($requestedIds), 422, 'One or more selected workspace apps are unavailable.');

        DB::transaction(function () use ($request, $client, $requestedIds): void {
            Client::query()->lockForUpdate()->findOrFail($client->id);
            $managedApps = XApp::query()
                ->where('is_system', true)
                ->where('account_scope', 'client')
                ->where('status', 'published')
                ->lockForUpdate()
                ->get();

            foreach ($managedApps as $app) {
                $enabled = in_array((int) $app->id, $requestedIds, true);
                $installation = XClientInstallation::query()
                    ->where('client_id', $client->id)
                    ->where('x_app_id', $app->id)
                    ->lockForUpdate()
                    ->first() ?? new XClientInstallation([
                        'client_id' => $client->id,
                        'x_app_id' => $app->id,
                    ]);

                $installation->fill([
                    'is_enabled' => $enabled,
                    'enabled_by_user_id' => $enabled ? (int) $request->user()->getAuthIdentifier() : null,
                    'enabled_at' => $enabled ? ($installation->enabled_at ?? now()) : null,
                    'disabled_at' => $enabled ? null : now(),
                ])->save();
            }
        }, attempts: 3);

        return $this->clientApps($request, $client);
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
    private function serializeDeveloperApp(XApp $app): array
    {
        return [
            'id' => $app->id,
            'namespace' => $app->name,
            'display_name' => $app->tagline ?: Str::headline(Str::afterLast($app->name, '.')),
            'tagline' => $app->tagline,
            'description' => $app->description,
            'icon' => $app->icon_url ?: $app->icon_path,
            'icon_url' => $app->icon_url,
            'app_type' => $app->app_type ?: 'native',
            'launch_url' => $app->launch_url,
            'requested_permissions' => $app->requested_permissions ?? [],
            'status' => $app->status,
            'requires_consent' => $app->requires_consent,
            'active_policy' => $app->activePolicy ? [
                'version' => $app->activePolicy->version,
                'terms_of_service' => $app->activePolicy->terms_of_service,
                'privacy_policy' => $app->activePolicy->privacy_policy,
            ] : null,
            'developer' => $app->developer ? [
                'id' => $app->developer->id,
                'name' => $app->developer->name,
                'status' => $this->enumValue($app->developer->status),
                'owner' => $app->developer->user ? [
                    'name' => $app->developer->user->name,
                    'email' => $app->developer->user->email,
                ] : null,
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

    /** @return array<string, mixed> */
    private function serializeSystemUser(User $user): array
    {
        $history = data_get($user->meta, 'corex_admin_status_history', []);
        $latestStatusChange = is_array($history) ? end($history) : false;
        $communityProfile = data_get($user->meta, 'co_dev_profile', []);

        return [
            'id' => (int) $user->getKey(),
            'uuid' => make_uuid((int) $user->getKey(), 'user'),
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'phone_number' => $user->phone_number,
            'profile_photo_url' => $user->profile_photo_url,
            'status' => $this->enumValue($user->status),
            'email_verified' => filled($user->email_verified_at),
            'created_at' => $user->created_at?->toIso8601String(),
            'pre_kyc' => data_get($user->meta, 'co_dev_pre_kyc', ['status' => 'not_requested']),
            'community_profile' => [
                'bio' => $user->bio,
                'location' => data_get($communityProfile, 'location'),
                'occupation' => $user->occupation,
                'interests' => array_values(array_filter((array) data_get($communityProfile, 'interests', []), 'is_string')),
                'skills' => array_values(array_filter((array) data_get($communityProfile, 'skills', []), 'is_string')),
                'current_project' => data_get($communityProfile, 'current_project'),
                'years_experience' => data_get($communityProfile, 'years_experience'),
                'goals' => data_get($communityProfile, 'goals'),
                'mentorship_preference' => data_get($communityProfile, 'mentorship_preference'),
                'portfolio_url' => data_get($communityProfile, 'portfolio_url'),
            ],
            'latest_status_change' => is_array($latestStatusChange) ? $latestStatusChange : null,
            'protected' => in_array((int) $user->getKey(), [1, 2], true),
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
        abort_unless(in_array((int) $request->user()?->getAuthIdentifier(), [1, 2], true), 403, 'System settings are restricted to Core X administrators.');
    }
}
