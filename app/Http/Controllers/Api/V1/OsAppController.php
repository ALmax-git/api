<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\WalletPaymentUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\License;
use App\Models\User;
use App\Models\UserClient;
use App\Models\XApp;
use App\Models\XAppPolicy;
use App\Models\XDeveloper;
use App\Models\XUserInstallation;
use App\Services\AppInstallPaymentService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
            'installations' => fn(Relation $query) => $query->where('user_id', $user->id),
        ]);
        $apps = XApp::query()
            ->with([
                'activePolicy',
                'installations' => fn(Relation $query) => $query->where('user_id', $user->id),
            ])
            ->where('is_system', true)
            ->where('status', 'published')
            ->where('name', '!=', self::CoreXNamespace)
            ->where('name', '!=', self::WalletServiceNamespace)
            ->orderBy('tagline')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => [
                'corex' => $this->serializeInstallation($coreX),
                'apps' => $apps->map(fn(XApp $app): array => $this->serializeInstallation($app))->values(),
            ],
        ]);
    }

    public function acceptConsent(Request $request, AppInstallPaymentService $appPayments): JsonResponse
    {
        $validated = $request->validate([
            'accept_corex' => ['required', 'accepted'],
            'recommended_app_ids' => ['sometimes', 'array', 'max:50'],
            'recommended_app_ids.*' => ['integer', 'distinct', 'exists:x_apps,id'],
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
                    ->where('is_system', true)
                    ->where('status', 'published')
                    ->where('name', '!=', self::CoreXNamespace)
                    ->where('name', '!=', self::WalletServiceNamespace)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                abort_unless($apps->count() === count($recommendedIds), 422, 'One or more selected apps are unavailable.');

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
                    abort_unless(! $app->requires_consent || $policy, 409, "{$app->tagline} has no active consent policy.");
                    $this->installForUser(
                        $user,
                        $app,
                        $policy,
                        requireConsent: $app->requires_consent,
                        ipAddress: $request->ip(),
                        purchaseReceipt: $purchaseReceipts[$app->getKey()] ?? null,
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

        return response()->json([
            'data' => [
                'developer' => $developer,
                'apps' => $developer?->apps()
                    ->with('activePolicy')
                    ->orderByDesc('id')
                    ->get()
                    ->map(fn(XApp $app): array => $this->serializeDeveloperApp($app))
                    ->values() ?? [],
            ],
        ]);
    }

    public function saveDeveloper(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $this->ensureDeveloperAppAccess($user);
        $developer = $this->developerFor($user);
        $this->ensureDeveloperCanManage($developer);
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
            $this->ensureDeveloperCanManage($developer);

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
        $this->ensureDeveloperCanManage($developer);
        abort_unless($developer, 409, 'Create a developer account before registering an app.');
        $validated = $this->validateDeveloperApp($request);
        $namespace = mb_strtolower(trim($validated['namespace']));
        abort_if(str_starts_with($namespace, 'com.almaxcloud.'), 422, 'The com.almaxcloud namespace is reserved for Core X system apps.');

        $app = $developer->apps()->create([
            'name' => $namespace,
            'tagline' => trim($validated['tagline'] ?? '') ?: trim($validated['name']),
            'description' => trim($validated['description']),
            'category_id' => $validated['category_id'] ?? null,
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
        $this->ensureDeveloperCanManage($developer);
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
            'category_id' => $validated['category_id'] ?? null,
        ]);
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
        $this->ensureDeveloperCanManage($developer);
        abort_unless($developer, 404, 'Developer account not found.');
        $app = $developer->apps()->whereKey($appId)->firstOrFail();
        abort_if($app->is_system, 403, 'System consent policies are managed by Core X.');

        $validated = $request->validate([
            'version' => [
                'required',
                'string',
                'max:50',
                Rule::unique('x_app_policies', 'version')->where(fn(QueryBuilder $query) => $query->where('x_app_id', $app->id)),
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

        $installation->save();
    }

    private function serializeInstallation(XApp $app): array
    {
        $installation = $app->installations->first();
        $policy = $app->activePolicy;
        $installed = $installation?->is_active === true;
        $consented = $installed
            && (! $app->requires_consent
                || ($policy !== null
                    && (int) $installation->agreed_policy_id === (int) $policy->id
                    && $installation->consented_at !== null));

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
            'icon' => $app->icon_path,
            'status' => $app->status,
            'is_system' => $app->is_system,
            'requires_consent' => $app->requires_consent,
            'install_price_minor' => (int) $app->install_price_minor,
            'purchased' => $purchased,
            'grandfathered' => $grandfathered,
            'already_owned' => $purchased || $grandfathered,
            'purchase_amount_minor' => $installation?->purchase_amount_minor,
            'installed' => $installed,
            'consented' => $consented,
            'installed_and_consented' => $consented,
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
            'icon' => $app->icon_path,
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
        $query = XDeveloper::query()
            ->where('user_id', $user->id)
            ->where('is_internal', false);

        if ($user->client_id) {
            $query->where('client_id', $user->client_id);
        } else {
            $query->whereNull('client_id');
        }

        return $query->first();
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
            ->where(fn(Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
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

    private function ensureDeveloperCanManage(?XDeveloper $developer): void
    {
        if (! $developer) {
            return;
        }

        $status = $developer->status?->value ?? (string) $developer->status;
        abort_unless(
            in_array($status, ['active', 'pending_verification', 'under_review'], true),
            403,
            'This developer account cannot manage apps in its current status.',
        );
    }

    /** @return array{name: string, namespace: string, tagline?: string|null, description: string, category_id?: int|null} */
    private function validateDeveloperApp(Request $request, ?XApp $app = null): array
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'namespace' => mb_strtolower(trim((string) $request->input('namespace'))),
            'tagline' => trim((string) $request->input('tagline')),
            'description' => trim((string) $request->input('description')),
        ]);

        return $request->validate([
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
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('x_categories', 'id')
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
        ]);
    }
}
