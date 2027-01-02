<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\WalletPaymentUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\License;
use App\Models\User;
use App\Models\XApp;
use App\Models\XAppPolicy;
use App\Models\XDeveloper;
use App\Models\XDeveloperMember;
use App\Models\XUserInstallation;
use App\Services\AppInstallPaymentService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OsAppController extends Controller
{
    private const string CoreXNamespace = 'com.almaxcloud.corex';

    private const string XDevNamespace = 'com.almaxcloud.xdev';

    private const string WalletServiceNamespace = 'com.almaxcloud.wallet';

    public function bootstrap(Request $request, AppInstallPaymentService $appPayments): JsonResponse
    {
        $user = $this->currentUser($request);
        if (! $appPayments->isSchemaReady()) {
            return response()->json([
                'success' => false,
                'message' => 'App installation pricing is not configured yet.',
            ], 503);
        }
        $coreX = $this->systemApp(self::CoreXNamespace);
        $coreX->load([
            'activePolicy',
            'installations' => fn (Relation $query) => $query->where('user_id', $user->id),
        ]);
        $apps = XApp::query()
            ->with([
                'activePolicy',
                'installations' => fn (Relation $query) => $query->where('user_id', $user->id),
                'clientInstallations' => fn (Relation $query) => $query->where('client_id', $user->client_id),
            ])
            ->where('status', 'published')
            ->where(function (Builder $query): void {
                $query->where('is_system', true)
                    ->orWhere(function (Builder $developerApp): void {
                        $developerApp->where('app_type', 'web')
                            ->whereHas('developer', fn (Builder $developer) => $developer->where('status', 'active'));
                    });
            })
            ->where('name', '!=', self::CoreXNamespace)
            ->where('name', '!=', self::WalletServiceNamespace)
            ->orderBy('tagline')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => [
                'corex' => $this->serializeInstallation($coreX, $user),
                'apps' => $apps->map(fn (XApp $app): array => $this->serializeInstallation($app, $user))->values(),
            ],
        ]);
    }

    public function acceptConsent(Request $request, AppInstallPaymentService $appPayments): JsonResponse
    {
        $validated = $request->validate([
            'accept_corex' => ['required', 'accepted'],
            'recommended_app_ids' => ['sometimes', 'array', 'max:50'],
            'recommended_app_ids.*' => ['integer', 'distinct', 'exists:x_apps,id'],
            'app_permissions' => ['sometimes', 'array'],
            'app_permissions.*' => ['array'],
            'app_permissions.*.*' => ['string'],
            'expected_install_total_minor' => ['sometimes', 'integer', 'min:0'],
            'guard_token' => ['sometimes', 'nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $user = $this->currentUser($request);

        try {
            $installedNamespaces = DB::transaction(function () use ($request, $user, $validated, $appPayments): array {
                $coreX = $this->systemApp(self::CoreXNamespace, lockForUpdate: true);
                $corePolicy = $coreX->activePolicy()->lockForUpdate()->first();
                abort_unless($corePolicy, 409, 'Core X has no active consent policy.');
                $this->installForUser($user, $coreX, $corePolicy, requireConsent: true, ipAddress: $request->ip());

                $recommendedIds = array_map('intval', $validated['recommended_app_ids'] ?? []);
                if ($recommendedIds === []) {
                    return [$coreX->name];
                }

                abort_unless(
                    $this->hasLicensedWorkspace($user),
                    403,
                    'Complete workspace setup and activate its Core X license before installing apps.',
                );

                $apps = XApp::query()
                    ->with('activePolicy')
                    ->whereIn('id', $recommendedIds)
                    ->where('status', 'published')
                    ->where(function (Builder $query): void {
                        $query->where('is_system', true)
                            ->orWhere(function (Builder $developerApp): void {
                                $developerApp->where('app_type', 'web')
                                    ->whereHas('developer', fn (Builder $developer) => $developer->where('status', 'active'));
                            });
                    })
                    ->where('name', '!=', self::CoreXNamespace)
                    ->where('name', '!=', self::WalletServiceNamespace)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                abort_unless($apps->count() === count($recommendedIds), 422, 'One or more selected apps are unavailable.');
                abort_if(
                    $apps->contains(fn (XApp $app): bool => $app->account_scope === 'client'),
                    422,
                    'Workspace apps are managed by Core X for each client account.',
                );

                $purchaseReceipts = $appPayments->chargeForApps(
                    $user,
                    $apps,
                    $validated['guard_token'] ?? null,
                    isset($validated['expected_install_total_minor'])
                        ? (int) $validated['expected_install_total_minor']
                        : null,
                );

                foreach ($apps as $app) {
                    $policy = $app->activePolicy;
                    $permissionGroups = $validated['app_permissions'] ?? [];
                    $grantedPermissions = $permissionGroups[(string) $app->id] ?? [];
                    abort_if(
                        array_diff($grantedPermissions, $app->requested_permissions ?? []) !== [],
                        422,
                        'One or more requested app permissions are not valid for this app.',
                    );
                    abort_unless(! $app->requires_consent || $policy, 409, "{$app->tagline} has no active consent policy.");
                    $this->installForUser(
                        $user,
                        $app,
                        $policy,
                        requireConsent: $app->requires_consent,
                        ipAddress: $request->ip(),
                        purchaseReceipt: $purchaseReceipts[$app->getKey()] ?? null,
                        grantedPermissions: $grantedPermissions,
                    );
                }

                return [$coreX->name, ...$apps->pluck('name')->all()];
            }, attempts: 3);
        } catch (WalletPaymentUnavailableException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 503);
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => [
                'installed' => $installedNamespaces,
            ],
        ]);
    }

    public function uninstall(Request $request, int $appId): JsonResponse
    {
        $user = $this->currentUser($request);
        abort_unless(
            hash_equals(self::CoreXNamespace, (string) $request->header('XSource')),
            403,
            'Use app installation services through the authenticated Core X session.',
        );

        $app = XApp::query()->findOrFail($appId);
        abort_if($app->name === self::CoreXNamespace, 403, 'Core X is required to manage this account.');
        abort_if($app->name === self::WalletServiceNamespace, 403, 'Wallet is a Core X service and cannot be uninstalled.');
        abort_if($app->account_scope === 'client', 403, 'Workspace apps are managed for the whole client account.');

        $uninstalled = DB::transaction(function () use ($app, $user): bool {
            $installation = XUserInstallation::query()
                ->where('user_id', $user->id)
                ->where('x_app_id', $app->id)
                ->lockForUpdate()
                ->first();

            if (! $installation || ! $installation->is_active) {
                return false;
            }

            $installation->is_active = false;
            $installation->uninstalled_at = now();
            $installation->save();

            return true;
        });

        return response()->json([
            'data' => [
                'namespace' => $app->name,
                'installed' => false,
                'uninstalled' => $uninstalled,
            ],
        ]);
    }

    public function developer(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        $developer?->loadMissing('user:id,name,email');
        $developerData = $developer?->toArray();
        if ($developerData !== null) {
            $isOwner = (int) $developer->user_id === (int) $user->id;
            $developerData['is_owner'] = $isOwner;
            $developerData['current_role'] = $isOwner
                ? 'owner'
                : $developer->members()
                    ->where('user_id', $user->id)
                    ->where('is_active', true)
                    ->value('role');
        }

        return response()->json([
            'data' => [
                'developer' => $developerData,
                'apps' => $developer?->apps()
                    ->with('activePolicy')
                    ->orderByDesc('id')
                    ->get()
                    ->map(fn (XApp $app): array => $this->serializeDeveloperApp($app))
                    ->values() ?? [],
                'team' => $developer?->members()
                    ->with('user:id,name,email')
                    ->orderBy('id')
                    ->get()
                    ->map(fn (XDeveloperMember $member): array => [
                        'id' => $member->id,
                        'role' => $member->role,
                        'is_active' => $member->is_active,
                        'joined_at' => $member->joined_at?->toISOString(),
                        'user' => $member->user ? [
                            'id' => $member->user->id,
                            'name' => $member->user->name,
                            'email' => $member->user->email,
                        ] : null,
                    ])
                    ->values() ?? [],
            ],
        ]);
    }

    public function addDeveloperTeamMember(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        abort_unless($developer, 409, 'Create a developer account before managing its team.');
        abort_unless((int) $developer->user_id === (int) $user->id, 403, 'Only the developer account owner can manage team members.');
        $this->ensureDeveloperCanManage($developer, $user);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255', 'exists:users,email'],
            'role' => ['required', Rule::in(['admin', 'developer', 'viewer'])],
        ]);
        $memberUser = User::query()->where('email', $validated['email'])->firstOrFail();
        abort_if((int) $memberUser->id === (int) $developer->user_id, 422, 'The account owner is already part of this team.');

        $membership = XDeveloperMember::query()->updateOrCreate(
            [
                'x_developer_id' => $developer->id,
                'user_id' => $memberUser->id,
            ],
            [
                'role' => $validated['role'],
                'is_active' => true,
                'joined_at' => now(),
            ],
        );

        return response()->json([
            'data' => [
                'member' => [
                    'id' => $membership->id,
                    'role' => $membership->role,
                    'is_active' => $membership->is_active,
                    'joined_at' => $membership->joined_at?->toISOString(),
                    'user' => [
                        'id' => $memberUser->id,
                        'name' => $memberUser->name,
                        'email' => $memberUser->email,
                    ],
                ],
            ],
        ], 201);
    }

    public function removeDeveloperTeamMember(Request $request, int $membershipId): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        abort_unless($developer, 404, 'Developer account not found.');
        abort_unless((int) $developer->user_id === (int) $user->id, 403, 'Only the developer account owner can manage team members.');
        $this->ensureDeveloperCanManage($developer, $user);

        $membership = $developer->members()->whereKey($membershipId)->firstOrFail();
        $membership->delete();

        return response()->json(['data' => ['removed' => true]]);
    }

    public function saveDeveloper(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        abort_if($developer && (int) $developer->user_id !== (int) $user->id, 403, 'Only the developer account owner can update its profile.');
        $this->ensureDeveloperCanManage($developer, $user);
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'support_email' => trim((string) $request->input('support_email')),
        ]);
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('x_developers', 'name')->ignore($developer?->id),
            ],
            'website' => ['nullable', 'url', 'max:255'],
            'support_email' => ['required', 'email', 'max:255'],
        ]);

        $developer = DB::transaction(function () use ($user, $validated): XDeveloper {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $developer = $this->developerFor($lockedUser);
            $this->ensureDeveloperCanManage($developer, $lockedUser);

            if (! $developer) {
                return XDeveloper::query()->create([
                    ...$validated,
                    'user_id' => $lockedUser->id,
                    'client_id' => $lockedUser->client_id,
                    'is_internal' => false,
                    'status' => 'pending_verification',
                ]);
            }

            $developer->fill($validated);
            $developer->save();

            return $developer;
        });

        return response()->json([
            'data' => [
                'developer' => $developer->fresh(),
            ],
        ]);
    }

    public function storeDeveloperApp(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        $this->ensureDeveloperCanManage($developer, $user);
        abort_unless($developer, 409, 'Create a developer account before registering an app.');
        $validated = $this->validateDeveloperApp($request);
        $namespace = mb_strtolower(trim($validated['namespace']));
        abort_if(str_starts_with($namespace, 'com.almaxcloud.'), 422, 'The com.almaxcloud namespace is reserved for Core X system apps.');

        $app = $developer->apps()->create([
            'name' => $namespace,
            'tagline' => trim($validated['tagline'] ?? '') ?: trim($validated['name']),
            'description' => trim($validated['description']),
            'icon_url' => $validated['icon_url'] ?? null,
            'category_id' => $validated['category_id'] ?? null,
            'app_type' => $validated['app_type'],
            'launch_url' => $validated['launch_url'] ?? null,
            'requested_permissions' => $validated['requested_permissions'] ?? [],
            'is_system' => false,
            'requires_consent' => true,
            'status' => 'draft',
        ]);

        return response()->json([
            'data' => [
                'app' => $this->serializeDeveloperApp($app),
            ],
        ], 201);
    }

    public function updateDeveloperApp(Request $request, int $appId): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        $this->ensureDeveloperCanManage($developer, $user);
        abort_unless($developer, 404, 'Developer account not found.');
        $app = $developer->apps()->whereKey($appId)->firstOrFail();
        abort_if($app->is_system, 403, 'System app metadata cannot be changed from XDev.');

        $validated = $this->validateDeveloperApp($request, $app);
        $namespace = mb_strtolower(trim($validated['namespace']));
        abort_if(str_starts_with($namespace, 'com.almaxcloud.'), 422, 'The com.almaxcloud namespace is reserved for Core X system apps.');

        $app->fill([
            'name' => $namespace,
            'tagline' => trim($validated['tagline'] ?? '') ?: trim($validated['name']),
            'description' => trim($validated['description']),
            'icon_url' => $validated['icon_url'] ?? null,
            'category_id' => $validated['category_id'] ?? null,
            'app_type' => $validated['app_type'],
            'launch_url' => $validated['launch_url'] ?? null,
            'requested_permissions' => $validated['requested_permissions'] ?? [],
        ]);
        if (in_array($app->status, ['in_review', 'published'], true)) {
            $app->status = 'draft';
        }
        $app->save();

        return response()->json([
            'data' => [
                'app' => $this->serializeDeveloperApp($app->fresh('activePolicy')),
            ],
        ]);
    }

    public function storeDeveloperAppPolicy(Request $request, int $appId): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        $this->ensureDeveloperCanManage($developer, $user);
        abort_unless($developer, 404, 'Developer account not found.');
        $app = $developer->apps()->whereKey($appId)->firstOrFail();
        abort_if($app->is_system, 403, 'System consent policies are managed by Core X.');

        $validated = $request->validate([
            'version' => [
                'required',
                'string',
                'max:50',
                Rule::unique('x_app_policies', 'version')->where(fn (QueryBuilder $query) => $query->where('x_app_id', $app->id)),
            ],
            'terms_of_service' => ['required', 'string', 'min:20', 'max:50000'],
            'privacy_policy' => ['required', 'string', 'min:20', 'max:50000'],
        ]);

        $policy = DB::transaction(function () use ($app, $validated): XAppPolicy {
            $lockedApp = XApp::query()->lockForUpdate()->findOrFail($app->id);
            abort_if(
                $lockedApp->policies()->where('version', $validated['version'])->exists(),
                422,
                'A policy with this version already exists for the app.',
            );
            $lockedApp->policies()->update(['is_active' => false]);

            return $lockedApp->policies()->create([
                ...$validated,
                'is_active' => true,
                'published_at' => now(),
            ]);
        });

        return response()->json([
            'data' => [
                'policy' => $policy,
            ],
        ], 201);
    }

    public function submitDeveloperAppForReview(Request $request, int $appId): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        $this->ensureDeveloperCanManage($developer, $user);
        abort_unless($developer, 404, 'Developer account not found.');

        $app = $developer->apps()->with('activePolicy')->whereKey($appId)->firstOrFail();
        abort_if($app->is_system, 403, 'System apps cannot be submitted from XDev.');
        abort_unless($app->app_type === 'web', 422, 'Only web apps can be submitted to Apt until native package delivery is available.');
        abort_unless($app->activePolicy, 422, 'Publish an active consent policy before submitting this app.');
        abort_unless($app->status === 'draft', 409, 'Only draft apps can be submitted for review.');

        $app->status = 'in_review';
        $app->save();

        return response()->json([
            'data' => [
                'app' => $this->serializeDeveloperApp($app->fresh('activePolicy')),
            ],
        ]);
    }

    private function currentUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Sign in to continue.');

        return $user;
    }

    private function systemApp(string $namespace, bool $lockForUpdate = false): XApp
    {
        $query = XApp::query()
            ->where('name', $namespace)
            ->where('is_system', true)
            ->where('status', 'published');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function installForUser(
        User $user,
        XApp $app,
        ?XAppPolicy $policy,
        bool $requireConsent,
        ?string $ipAddress,
        ?array $purchaseReceipt = null,
        ?array $grantedPermissions = null,
    ): void {
        abort_unless(! $requireConsent || $policy, 409, "{$app->tagline} has no active consent policy.");

        $installation = XUserInstallation::query()
            ->where('user_id', $user->id)
            ->where('x_app_id', $app->id)
            ->lockForUpdate()
            ->first();

        if (! $installation) {
            $installation = new XUserInstallation([
                'user_id' => $user->id,
                'x_app_id' => $app->id,
            ]);
        }

        $alreadyConsented = $installation->is_active
            && (! $requireConsent
                || ((int) $installation->agreed_policy_id === (int) $policy?->id
                    && $installation->consented_at !== null));

        $installation->is_active = true;
        $installation->installed_at ??= now();
        $installation->uninstalled_at = null;

        if ($requireConsent && ! $alreadyConsented) {
            $installation->agreed_policy_id = $policy->id;
            $installation->consented_at = now();
            $installation->consent_ip_address = $ipAddress;
        }

        if ($purchaseReceipt !== null) {
            $installation->forceFill($purchaseReceipt);
        }

        if ($grantedPermissions !== null) {
            $installation->granted_permissions = array_values(array_unique($grantedPermissions));
        }

        $installation->save();
    }

    private function serializeInstallation(XApp $app, User $user): array
    {
        $installation = $app->account_scope === 'client'
            ? null
            : $app->installations->first();
        $policy = $app->activePolicy;
        $clientInstallation = $app->clientInstallations->first();
        $workspaceEnabled = $clientInstallation?->is_enabled === true;
        $installed = $app->account_scope === 'client'
            ? $workspaceEnabled
            : $installation?->is_active === true;
        $consented = $installed
            && ($app->account_scope === 'client'
                || ! $app->requires_consent
                || ($policy !== null
                    && (int) $installation->agreed_policy_id === (int) $policy->id
                    && $installation->consented_at !== null));

        $userAccessible = $app->account_scope !== 'client'
            || ($workspaceEnabled
                && $user->is_staff()
                && filled($app->feature_key)
                && can_use($app->feature_key)
                && filled($app->access_permission)
                && can_access($app->access_permission));

        $purchased = $installation?->purchase_transaction_id !== null
            || $installation?->purchase_ledger_transaction_id !== null
            || $installation?->purchased_at !== null;
        $grandfathered = $installation?->is_grandfathered === true;

        return [
            'id' => $app->id,
            'namespace' => $app->name,
            'display_name' => $app->tagline ?: Str::headline(Str::afterLast($app->name, '.')),
            'tagline' => $app->tagline,
            'description' => $app->description,
            'icon' => $app->icon_url ?: $app->icon_path,
            'icon_url' => $app->icon_url,
            'status' => $app->status,
            'account_scope' => $app->account_scope ?: 'user',
            'feature_key' => $app->feature_key,
            'access_permission' => $app->access_permission,
            'is_system' => $app->is_system,
            'app_type' => $app->app_type ?: 'native',
            'launch_url' => $app->app_type === 'web' ? $app->launch_url : null,
            'requested_permissions' => $app->requested_permissions ?? [],
            'granted_permissions' => $installation?->granted_permissions ?? [],
            'requires_consent' => $app->requires_consent,
            'install_price_minor' => (int) $app->install_price_minor,
            'purchased' => $purchased,
            'grandfathered' => $grandfathered,
            'already_owned' => $purchased || $grandfathered,
            'purchase_amount_minor' => $installation?->purchase_amount_minor,
            'installed' => $installed,
            'consented' => $consented,
            'installed_and_consented' => $consented && $userAccessible,
            'workspace_enabled' => $workspaceEnabled,
            'user_accessible' => $userAccessible,
            'policy' => $policy ? $this->serializePolicy($policy) : null,
        ];
    }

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
            'launch_url' => $app->app_type === 'web' ? $app->launch_url : null,
            'requested_permissions' => $app->requested_permissions ?? [],
            'status' => $app->status,
            'requires_consent' => $app->requires_consent,
            'active_policy' => $app->activePolicy ? $this->serializePolicy($app->activePolicy) : null,
        ];
    }

    private function serializePolicy(XAppPolicy $policy): array
    {
        return [
            'id' => $policy->id,
            'version' => $policy->version,
            'terms_of_service' => $policy->terms_of_service,
            'privacy_policy' => $policy->privacy_policy,
            'published_at' => $policy->published_at?->toISOString(),
        ];
    }

    private function developerFor(User $user): ?XDeveloper
    {
        return XDeveloper::query()
            // ->where('is_internal', false)
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhereHas('members', fn (Builder $members) => $members
                        ->where('user_id', $user->id)
                        ->where('is_active', true));
            })
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->orderByDesc('id')
            ->first();
    }

    private function hasLicensedWorkspace(User $user): bool
    {
        if (! $user->client_id) {
            return false;
        }

        return License::query()
            ->where('client_id', $user->client_id)
            ->where('software_id', 1)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    private function ensureDeveloperAppAccess(User $user): void
    {
        foreach ([self::CoreXNamespace, self::XDevNamespace] as $namespace) {
            $app = XApp::query()
                ->where('name', $namespace)
                ->where('is_system', true)
                ->where('status', 'published')
                ->first();
            abort_unless(
                $app && $app->isInstalledAndConsentedByUser($user),
                403,
                'Install XDev and accept its current policy before managing developer apps.',
            );
        }
    }

    private function ensureDeveloperCanManage(?XDeveloper $developer, User $user): void
    {
        if (! $developer) {
            return;
        }

        if ((int) $developer->user_id !== (int) $user->id) {
            $membership = $developer->members()
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->first();
            abort_unless($membership && in_array($membership->role, ['admin', 'developer'], true), 403, 'This team role cannot manage developer apps.');
        }

        $status = $developer->status?->value ?? (string) $developer->status;
        abort_unless(
            in_array($status, ['active', 'pending_verification', 'under_review'], true),
            403,
            'This developer account cannot manage apps in its current status.',
        );
    }

    /** @return array{name: string, namespace: string, tagline?: string|null, description: string, icon_url?: string|null, category_id?: int|null, app_type: string, launch_url: string|null, requested_permissions: array<int, string>} */
    private function validateDeveloperApp(Request $request, ?XApp $app = null): array
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'namespace' => mb_strtolower(trim((string) $request->input('namespace'))),
            'tagline' => trim((string) $request->input('tagline')),
            'description' => trim((string) $request->input('description')),
            'app_type' => trim((string) $request->input('app_type', 'native')),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'namespace' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9-]+(\.[a-zA-Z0-9-]+){2,}$/',
                Rule::unique('x_apps', 'name')->ignore($app?->id),
            ],
            'tagline' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'icon_url' => ['nullable', 'url', 'max:2048'],
            'app_type' => ['required', Rule::in(['native', 'web'])],
            'launch_url' => ['required_if:app_type,web', 'nullable', 'url', 'max:2048'],
            'requested_permissions' => ['sometimes', 'array', 'max:6'],
            'requested_permissions.*' => [
                'string',
                'distinct',
                Rule::in(['camera', 'microphone', 'geolocation', 'fullscreen', 'clipboard-read', 'clipboard-write']),
            ],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('x_categories', 'id')
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
        ]);

        if ($validated['app_type'] === 'web') {
            $parts = parse_url((string) $validated['launch_url']);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));
            $requestOrigin = (string) ($request->header('Origin') ?: $request->header('Referer'));
            $requestHost = strtolower((string) (parse_url($requestOrigin, PHP_URL_HOST) ?? ''));
            abort_if(
                ! is_array($parts)
                    || isset($parts['user'])
                    || isset($parts['pass'])
                    || ($requestHost !== '' && $requestHost === $host)
                    || ! ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true))),
                422,
                'Web app URLs must use a separate HTTPS origin, except for localhost development URLs.',
            );
        }

        if (! empty($validated['icon_url'])) {
            $iconParts = parse_url($validated['icon_url']);
            abort_unless(
                is_array($iconParts),
                422,
                'The app icon URL is invalid.',
            );
            $iconScheme = strtolower((string) ($iconParts['scheme'] ?? ''));
            $iconHost = strtolower((string) ($iconParts['host'] ?? ''));
            abort_if(
                isset($iconParts['user'])
                    || isset($iconParts['pass'])
                    || ! ($iconScheme === 'https' || ($iconScheme === 'http' && in_array($iconHost, ['localhost', '127.0.0.1', '::1'], true))),
                422,
                'App icon URLs must use HTTPS, except for localhost development URLs.',
            );
        }

        return [
            ...$validated,
            'launch_url' => $validated['app_type'] === 'web' ? $validated['launch_url'] : null,
            'requested_permissions' => $validated['app_type'] === 'web' ? ($validated['requested_permissions'] ?? []) : [],
        ];
    }
}
