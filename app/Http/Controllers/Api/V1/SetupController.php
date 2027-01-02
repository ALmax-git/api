<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ClientStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\TxContractFinalAction;
use App\Enums\TxContractStatus;
use App\Enums\TxContractType;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Contract;
use App\Models\License;
use App\Models\Software;
use App\Models\Transaction;
use App\Models\TransactionHistory;
use App\Models\TxContract;
use App\Models\User;
use App\Models\UserClient;
use App\Models\Wallet;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SetupController extends Controller
{
    private const int CoreXSoftwareId = 1;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $clients = $this->accessibleClients($user);
        $client = $clients->first(fn (Client $candidate): bool => (int) $candidate->id === (int) $user->client_id);
        $license = $client ? $this->activeLicense($client) : null;
        $software = Software::query()->whereKey(self::CoreXSoftwareId)->where('status', 'approved')->first();
        $categories = ClientCategory::query()
            ->where('status', 'active')
            ->orderBy('title')
            ->get(['id', 'title']);
        $defaultCategoryId = $categories->firstWhere('title', 'Other')?->id;

        return response()->json([
            'data' => [
                'account' => [
                    'id' => make_uuid((int) $user->id, 'user'),
                    'name' => $user->name,
                    'email' => $user->email,
                ],
                'clients' => $clients->map(fn (Client $candidate): array => $this->serializeClient($candidate, $user))->values(),
                'categories' => $categories,
                'default_category_id' => $defaultCategoryId,
                'active_client' => $client ? $this->serializeClient($client, $user) : null,
                'license' => [
                    'required' => $client !== null,
                    'active' => $license !== null,
                    'type' => $license?->type,
                    'expires_at' => $license?->expires_at?->toISOString(),
                    'checkout_available' => $client !== null
                        && (int) $client->user_id === (int) $user->id
                        && $license === null
                        && $software !== null
                        && (float) $software->sale_price > 0
                        && filled(config('services.paystack.secret_key'))
                        && filter_var(config('services.paystack.callback_url'), FILTER_VALIDATE_URL),
                    'offer' => $software ? [
                        'name' => $software->title,
                        'amount' => (float) $software->sale_price,
                        'currency' => 'NGN',
                        'billing_cycle' => 'lifetime',
                    ] : null,
                ],
                'setup' => [
                    'needs_client' => $client === null,
                    'needs_license' => $client !== null && $license === null,
                    'complete' => $client !== null && $license !== null,
                ],
            ],
        ]);
    }

    public function storeClient(Request $request): JsonResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:clients,name'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone_number' => ['nullable', 'string', 'max:50'],
            'industry_sector' => ['nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'required', 'integer', Rule::exists('client_categories', 'id')->where('status', 'active')],
        ]);
        $userId = $request->user()->id;

        $client = DB::transaction(function () use ($userId, $validated): Client {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $categoryId = $validated['category_id'] ?? ClientCategory::query()
                ->where('status', 'active')
                ->where('title', 'Other')
                ->value('id');

            if (! $categoryId || ! ClientCategory::query()->whereKey($categoryId)->where('status', 'active')->exists()) {
                abort(422, 'Choose an active workspace category.');
            }

            $client = Client::create([
                'name' => trim($validated['name']),
                'email' => $validated['email'] ?? null,
                'phone_number' => $validated['phone_number'] ?? null,
                'industry_sector' => $validated['industry_sector'] ?? null,
                'category_id' => $categoryId,
                'user_id' => $user->id,
                'status' => ClientStatus::SETUP,
                'is_registered' => false,
                'is_verified' => false,
            ]);

            UserClient::create([
                'user_id' => $user->id,
                'client_id' => $client->id,
                'is_staff' => true,
                'is_beneficiary' => false,
                'enroll_by_id' => $user->id,
            ]);

            $user->client_id = $client->id;
            $user->save();

            return $client;
        });

        return response()->json([
            'data' => [
                'client' => $this->serializeClient($client, $request->user()),
                'active_client_id' => make_uuid((int) $client->id, 'client'),
            ],
        ], 201);
    }

    public function switchClient(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'client_id' => ['required', 'string', 'regex:/\A[0-9a-f]+\z/i'],
        ]);
        $clientId = get_id($validated['client_id'], 'client');
        $user = $request->user();

        abort_if($clientId < 1, 404);

        $client = DB::transaction(function () use ($user, $clientId): Client {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $client = Client::query()->with('category:id,title')->whereNull('deleted_at')->whereKey($clientId)->firstOrFail();
            $isMember = UserClient::query()
                ->where('user_id', $lockedUser->id)
                ->where('client_id', $client->id)
                ->whereNull('deleted_at')
                ->exists();

            abort_unless($isMember || (int) $client->user_id === (int) $lockedUser->id, 403);

            if (! $isMember) {
                UserClient::create([
                    'user_id' => $lockedUser->id,
                    'client_id' => $client->id,
                    'is_staff' => true,
                    'is_beneficiary' => false,
                    'enroll_by_id' => $lockedUser->id,
                ]);
            }

            $lockedUser->client_id = $client->id;
            $lockedUser->save();

            return $client;
        });

        $license = $this->activeLicense($client);

        return response()->json([
            'data' => [
                'active_client' => $this->serializeClient($client, $user),
                'license' => [
                    'required' => true,
                    'active' => $license !== null,
                    'type' => $license?->type,
                    'expires_at' => $license?->expires_at?->toISOString(),
                ],
            ],
        ]);
    }

    public function activateWithKey(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'license_key' => ['required', 'string', 'min:8', 'max:255'],
            'move_existing' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $client = $this->activeClient($user);
        abort_unless((int) $client->user_id === (int) $user->id, 403, 'Only the workspace owner can activate its license.');

        $license = DB::transaction(function () use ($validated, $user, $client): License {
            $license = License::query()
                ->where('key', trim($validated['license_key']))
                ->lockForUpdate()
                ->first();

            abort_unless($license && (int) $license->user_id === (int) $user->id, 422, 'This license key is invalid for this account.');
            abort_unless(
                (int) $license->software_id === self::CoreXSoftwareId
                    && $license->status === 'active'
                    && ($license->expires_at === null || $license->expires_at->isFuture()),
                422,
                'This license is expired, revoked, or not valid for Core X.'
            );

            $workspaceAlreadyLicensed = License::query()
                ->where('client_id', $client->id)
                ->where('software_id', self::CoreXSoftwareId)
                ->where('status', 'active')
                ->where('id', '!=', $license->id)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
            abort_if($workspaceAlreadyLicensed, 409, 'This workspace already has an active Core X license.');

            if ((int) $license->client_id !== (int) $client->id) {
                abort_unless((bool) ($validated['move_existing'] ?? false), 409, 'This license belongs to another workspace. Confirm the move to activate it here.');
                $license->client_id = $client->id;
            }

            $license->activated_at ??= now();
            $license->save();
            $client->status = ClientStatus::ACTIVE;
            $client->save();

            return $license;
        });

        return response()->json([
            'data' => [
                'active' => true,
                'type' => $license->type,
                'expires_at' => $license->expires_at?->toISOString(),
                'client_id' => make_uuid((int) $client->id, 'client'),
            ],
        ]);
    }

    public function purchaseLicense(Request $request): JsonResponse
    {
        $user = $request->user();
        $client = $this->activeClient($user);
        abort_unless((int) $client->user_id === (int) $user->id, 403, 'Only the workspace owner can purchase its license.');
        abort_if($this->activeLicense($client), 409, 'This workspace already has an active Core X license.');

        $software = Software::query()->whereKey(self::CoreXSoftwareId)->where('status', 'approved')->firstOrFail();
        $amount = (float) $software->sale_price;
        $amountInKobo = (int) round($amount * 100);
        $email = $user->email;
        $secretKey = config('services.paystack.secret_key');
        $callbackBaseUrl = rtrim((string) config('services.paystack.callback_url'), '/');
        abort_unless($amountInKobo > 0, 422, 'Core X license pricing is not configured.');
        abort_unless($email && filled($secretKey), 422, 'A customer email and Paystack configuration are required.');
        abort_unless(filter_var($callbackBaseUrl, FILTER_VALIDATE_URL), 503, 'Paystack callback URL is not configured.');

        $ngnAsset = Asset::query()->where('code', 'NGN')->firstOrFail();
        $wallet = $client->wallet;
        abort_unless($wallet instanceof Wallet, 422, 'A workspace wallet is required to record this purchase.');

        $pendingCheckout = TxContract::query()
            ->where('initiator_id', $user->id)
            ->where('status', TxContractStatus::PENDING->value)
            ->where('conditions->purpose', 'corex_license_purchase')
            ->where('conditions->client_id', (int) $client->id)
            ->latest('id')
            ->first();

        if ($pendingCheckout) {
            $checkout = collect($pendingCheckout->events_log ?? [])->last(
                fn (array $event): bool => ($event['event'] ?? null) === 'paystack_checkout_initialized'
                    && ! empty($event['authorization_url'])
            );

            if ($checkout) {
                return response()->json([
                    'data' => [
                        'authorization_url' => $checkout['authorization_url'],
                        'reference' => $checkout['_tx_ref'],
                        'amount' => (float) ($pendingCheckout->conditions['total_amount'] ?? $amount),
                        'currency' => 'NGN',
                        'reused' => true,
                    ],
                ]);
            }

            abort(409, 'A license checkout is already being prepared. Retry in a moment.');
        }

        $transaction = DB::transaction(function () use ($user, $client, $wallet, $ngnAsset, $amount, $software): Transaction {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $checkoutInProgress = TxContract::query()
                ->where('initiator_id', $user->id)
                ->where('status', TxContractStatus::PENDING->value)
                ->where('conditions->purpose', 'corex_license_purchase')
                ->where('conditions->client_id', (int) $client->id)
                ->exists();
            abort_if($checkoutInProgress, 409, 'A license checkout is already being prepared. Retry in a moment.');

            $tx = generate_tx_ref();
            $contract = Contract::create([
                'client_id' => $client->id,
                'user_id' => $user->id,
                'title' => 'Core X License Purchase',
                'description' => 'Lifetime Core X license for '.$client->name,
                'requires_verification' => true,
                'verified' => false,
                'conditions' => [
                    'application_namespace' => 'com.almaxcloud.corex',
                    'billing_cycle' => 'lifetime',
                    'currency' => 'NGN',
                    'total_amount' => $amount,
                ],
                'events_log' => [[
                    'event' => 'license_purchase_started',
                    'tx_ref' => $tx,
                    'actor_id' => $user->id,
                    'timestamp' => now()->toIso8601String(),
                ]],
                'system_signature' => hash('sha256', $tx.'|'.$user->id.'|'.$client->id),
                'status' => Contract::STATUS_SENT,
            ]);

            $transaction = Transaction::create([
                'wallet_id' => $wallet->id,
                '_wallet_id' => null,
                'asset_id' => $ngnAsset->id,
                'amount' => $amount,
                'status' => TransactionStatus::PENDING->value,
                'tx_ref' => $tx,
                'hash' => hash('sha256', $tx.'|'.$user->id.'|'.$client->id.'|'.$amount),
                'description' => 'Core X license purchase for '.$client->name,
                'type' => TransactionType::DEPOSIT->value,
                'network_fee' => 0,
            ]);

            $txContract = TxContract::create([
                'tx_ref' => $transaction->id,
                '_tx_ref' => null,
                'model' => Contract::class,
                'model_id' => $contract->id,
                'wallet_id' => $wallet->id,
                '_wallet_id' => null,
                'asset_id' => $ngnAsset->id,
                'initiator_id' => $user->id,
                'counterparty_id' => $user->id,
                'hash' => hash('sha256', $tx.'|'.$client->id.'|'.$amount),
                'amount' => $amount,
                'description' => 'Core X lifetime license for '.$client->name,
                'contract_type' => TxContractType::PURCHASE->value,
                'status' => TxContractStatus::PENDING->value,
                'deal_end_at' => now()->addDays(7),
                'on_deal_auto_end' => 'rollback',
                'final_action' => TxContractFinalAction::MANUAL->value,
                'requires_verification' => true,
                'system_signature' => hash('sha256', 'corex_license_purchase|'.$tx.'|'.$contract->id),
                'conditions' => [
                    'purpose' => 'corex_license_purchase',
                    'client_id' => (int) $client->id,
                    'software_id' => (int) $software->id,
                    'contract_id' => $contract->id,
                    'application_namespace' => 'com.almaxcloud.corex',
                    'billing_cycle' => 'lifetime',
                    'currency' => 'NGN',
                    'total_amount' => $amount,
                ],
                'verified' => false,
                'events_log' => [],
            ]);

            $wallet->history()->create([
                'amount' => $amount,
                'tx_ref' => $tx,
                'status' => TransactionStatus::PENDING->value,
                'type' => TransactionType::DEPOSIT->value,
                'currency' => 'NGN',
                'description' => 'Pending Core X license payment',
            ]);

            return $transaction->setRelation('txContract', $txContract);
        });

        $txContract = $transaction->getRelation('txContract');
        $reference = 'COREX-'.Str::upper(Str::random(12)).'-'.now()->timestamp;
        $callbackUrl = $callbackBaseUrl.route('license.activation', [
            'tx' => $transaction->tx_ref,
            'tx_ref' => $reference,
        ], false);
        $events = $txContract->events_log ?? [];
        $events[] = [
            'event' => 'paystack_checkout_initializing',
            '_tx_ref' => $reference,
            'callback_url' => $callbackUrl,
            'timestamp' => now()->toIso8601String(),
        ];
        $txContract->update(['events_log' => $events]);

        try {
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => $email,
                    'amount' => $amountInKobo,
                    'currency' => 'NGN',
                    'reference' => $reference,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'purpose' => 'corex_license_purchase',
                        'client_id' => $client->id,
                        'software_id' => $software->id,
                        'transaction_ref' => $transaction->tx_ref,
                    ],
                ]);
        } catch (ConnectionException) {
            $this->failCheckout($transaction, $txContract);

            return response()->json(['message' => 'Paystack checkout is unavailable right now. Retry this purchase.'], 502);
        }

        $body = $response->json();
        if (! $response->successful() || empty($body['status']) || empty($body['data']['authorization_url'])) {
            $this->failCheckout($transaction, $txContract);

            return response()->json(['message' => $body['message'] ?? 'Could not initialize Paystack checkout.'], 502);
        }

        $events[] = [
            'event' => 'paystack_checkout_initialized',
            '_tx_ref' => $reference,
            'authorization_url' => $body['data']['authorization_url'],
            'callback_url' => $callbackUrl,
            'timestamp' => now()->toIso8601String(),
        ];
        $txContract->update(['events_log' => $events]);

        return response()->json([
            'data' => [
                'authorization_url' => $body['data']['authorization_url'],
                'reference' => $reference,
                'amount' => $amount,
                'currency' => 'NGN',
                'product' => $software->title,
            ],
        ], 201);
    }

    /**
     * @return Collection<int, Client>
     */
    private function accessibleClients(User $user): Collection
    {
        return Client::query()
            ->whereNull('deleted_at')
            ->where(fn ($query) => $query
                ->where('user_id', $user->id)
                ->orWhereIn('id', UserClient::query()
                    ->select('client_id')
                    ->where('user_id', $user->id)
                    ->whereNull('deleted_at')))
            ->with('category:id,title')
            ->orderBy('name')
            ->get();
    }

    private function activeClient(User $user): Client
    {
        $client = $this->accessibleClients($user)
            ->first(fn (Client $candidate): bool => (int) $candidate->id === (int) $user->client_id);

        abort_unless($client, 409, 'Choose a workspace before continuing setup.');

        return $client;
    }

    private function failCheckout(Transaction $transaction, TxContract $txContract): void
    {
        DB::transaction(function () use ($transaction, $txContract): void {
            $lockedContract = TxContract::query()->lockForUpdate()->findOrFail($txContract->id);
            if ($lockedContract->status === TxContractStatus::PENDING) {
                $lockedContract->update(['status' => TxContractStatus::FAILED->value]);
                Transaction::query()->whereKey($transaction->id)->update(['status' => TransactionStatus::FAILED->value]);
                TransactionHistory::query()
                    ->where('wallet_id', $transaction->wallet_id)
                    ->where('tx_ref', $transaction->tx_ref)
                    ->update(['status' => TransactionStatus::FAILED->value]);
            }
        });
    }

    /**
     * @return array{id: string, name: string, email: ?string, phone_number: ?string, category_id: int, category: ?string, status: string, is_owner: bool}
     */
    private function serializeClient(Client $client, User $user): array
    {
        return [
            'id' => make_uuid((int) $client->id, 'client'),
            'name' => $client->name,
            'email' => $client->email,
            'phone_number' => $client->phone_number,
            'category_id' => (int) $client->category_id,
            'category' => $client->category?->title,
            'status' => $client->status?->value ?? (string) $client->status,
            'is_owner' => (int) $client->user_id === (int) $user->id,
            'can_manage_staff' => (int) $client->user_id === (int) $user->id
                || DB::table('user_roles')
                    ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                    ->join('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
                    ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                    ->where('user_roles.user_id', $user->id)
                    ->where('user_roles.client_id', $client->id)
                    ->where('roles.status', 'active')
                    ->where('permissions.status', 'active')
                    ->where('permissions.label', 'staff_management')
                    ->exists(),
        ];
    }

    private function activeLicense(Client $client): ?License
    {
        return License::query()
            ->where('client_id', $client->id)
            ->where('software_id', self::CoreXSoftwareId)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('activated_at')
            ->first();
    }
}
