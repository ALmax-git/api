<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\UserStatus;
use App\Enums\WalletStatus;
use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletFundingIntent;
use App\Notifications\WalletActivityNotification;
use App\Services\WalletAmountService;
use App\Services\WalletAssetBalanceService;
use App\Services\WalletFeeCalculator;
use App\Services\WalletGuardService;
use App\Services\WalletLedgerService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;

class OsWalletFundingController extends Controller
{
    public function initialize(
        Request $request,
        WalletGuardService $walletGuard,
        WalletAmountService $amounts,
        WalletAssetBalanceService $walletAssets,
        WalletFeeCalculator $fees,
    ): JsonResponse {
        $validated = $request->validate([
            'amount_minor' => ['required', 'string', 'regex:/^[1-9]\d{0,18}$/D'],
            'wallet_scope' => ['nullable', 'string', 'in:personal,business'],
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_.=\-]{16,64}$/D'],
            'guard_token' => ['required', 'string', 'min:16', 'max:255'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $principalMinor = $amounts->parseMinorAmount($validated['amount_minor']);
            $feeMinor = $fees->serviceFeeMinorUnits($principalMinor);
            $vatMinor = $fees->vatMinorUnits($feeMinor);
            $totalMinor = $fees->totalMinorUnits($principalMinor, $feeMinor, $vatMinor);
        } catch (InvalidArgumentException|OverflowException) {
            throw ValidationException::withMessages([
                'amount_minor' => 'Enter a positive NGN amount in whole kobo within the supported range.',
            ]);
        }

        if (! $walletAssets->isFundingReady()) {
            return $this->walletServicesUnavailable();
        }

        if (! $this->userCanUseWallet($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Verify your email and phone number, and make sure your account is active before funding your wallet.',
                'data' => null,
            ], 409);
        }

        $walletScope = $validated['wallet_scope'] ?? 'personal';
        try {
            $wallet = $walletScope === 'business'
                ? $walletAssets->activeClientWallet($user)
                : $walletAssets->activeUserWallet($user);
        } catch (DomainException) {
            return response()->json([
                'success' => false,
                'message' => $walletScope === 'business'
                    ? 'An active workspace wallet is not available to this account.'
                    : 'An active personal wallet is required to fund your account.',
                'data' => null,
            ], $walletScope === 'business' ? 403 : 409);
        }

        $idempotencyKey = Str::lower($validated['idempotency_key']);
        $existingIntent = WalletFundingIntent::query()
            ->where('user_id', $user->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingIntent !== null) {
            return $this->respondToExistingIntent(
                $existingIntent,
                $principalMinor,
                $feeMinor,
                $vatMinor,
                $totalMinor,
                $wallet->id,
            );
        }

        if ($wallet->id === 1) {
            return response()->json([
                'success' => false,
                'message' => 'The system treasury wallet cannot be used as a personal wallet.',
                'data' => null,
            ], 409);
        }
        $secretKey = (string) config('services.paystack.secret_key');

        if ($secretKey === '') {
            return response()->json([
                'success' => false,
                'message' => 'Wallet funding is temporarily unavailable.',
                'data' => null,
            ], 503);
        }

        $intent = $this->createIntent(
            $user,
            $wallet,
            $idempotencyKey,
            $principalMinor,
            $feeMinor,
            $vatMinor,
            $totalMinor,
            $walletGuard,
            $validated['guard_token'],
            $walletScope,
        );

        if ($intent instanceof JsonResponse) {
            return $intent;
        }

        $callbackUrl = route('os.wallet.funding.paystack.return', [
            'reference' => $intent->reference,
        ]);

        try {
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(3)
                ->timeout(15)
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => $user->email,
                    'amount' => $intent->total_minor,
                    'currency' => $intent->currency_code,
                    'reference' => $intent->reference,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'funding_intent_uuid' => $intent->uuid,
                        'principal_minor' => $intent->principal_minor,
                        'fee_minor' => $intent->fee_minor,
                        'vat_minor' => $intent->vat_minor,
                        'total_minor' => $intent->total_minor,
                    ],
                ]);
        } catch (ConnectionException) {
            $intent = $this->markInitializationState(
                $intent,
                WalletFundingIntent::STATUS_INITIALIZATION_UNKNOWN,
                'provider_connection_unknown',
            );

            return response()->json([
                'success' => false,
                'message' => 'Paystack checkout status is uncertain. Do not retry this funding reference.',
                'data' => $this->intentResponseData($intent),
            ], 503);
        }

        $body = $response->json();
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $providerReference = (string) ($data['reference'] ?? '');
        $authorizationUrl = (string) ($data['authorization_url'] ?? '');

        if (
            $response->serverError()
            || ($response->successful() && (
                empty($body['status'])
                || ! hash_equals($intent->reference, $providerReference)
                || ! $this->isPaystackCheckoutUrl($authorizationUrl)
            ))
        ) {
            $intent = $this->markInitializationState(
                $intent,
                WalletFundingIntent::STATUS_INITIALIZATION_UNKNOWN,
                'provider_initialization_unknown',
            );

            return response()->json([
                'success' => false,
                'message' => 'Paystack checkout status is uncertain. Do not retry this funding reference.',
                'data' => $this->intentResponseData($intent),
            ], 502);
        }

        if (! $response->successful()) {
            $intent = $this->markInitializationState(
                $intent,
                WalletFundingIntent::STATUS_FAILED,
                'provider_initialization_failed',
            );

            return response()->json([
                'success' => false,
                'message' => 'Unable to initialize Paystack checkout.',
                'data' => $this->intentResponseData($intent),
            ], 502);
        }

        $intent = DB::transaction(function () use ($intent, $authorizationUrl): WalletFundingIntent {
            $lockedIntent = WalletFundingIntent::query()
                ->lockForUpdate()
                ->findOrFail($intent->id);

            if ($lockedIntent->status !== WalletFundingIntent::STATUS_INITIALIZING) {
                return $lockedIntent;
            }

            $lockedIntent->forceFill([
                'status' => WalletFundingIntent::STATUS_PENDING,
                'authorization_url' => $authorizationUrl,
                'initialized_at' => now(),
            ])->save();

            return $lockedIntent;
        });

        return $this->successfulFundingResponse(
            'Paystack checkout initialized.',
            $intent,
            includeAuthorizationUrl: true,
        );
    }

    public function show(
        Request $request,
        string $reference,
        WalletAssetBalanceService $walletAssets,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        if (! $walletAssets->isFundingReady()) {
            return $this->walletServicesUnavailable();
        }

        $intent = WalletFundingIntent::query()
            ->where('user_id', $user->id)
            ->where('reference', $reference)
            ->first();

        if ($intent === null) {
            return response()->json([
                'success' => false,
                'message' => 'Wallet funding intent was not found.',
                'data' => null,
            ], 404);
        }

        return $this->successfulFundingResponse(
            'Wallet funding status loaded.',
            $intent,
            includeAuthorizationUrl: $intent->status === WalletFundingIntent::STATUS_PENDING,
        );
    }

    public function callback(
        Request $request,
        string $reference,
        WalletLedgerService $ledger,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
    ): JsonResponse {
        if (! $walletAssets->isFundingReady()) {
            return $this->walletServicesUnavailable();
        }

        $validated = $request->validate([
            'reference' => ['required_without:trxref', 'nullable', 'string', 'max:64'],
            'trxref' => ['required_without:reference', 'nullable', 'string', 'max:64'],
        ]);
        $callbackReference = (string) ($validated['reference'] ?? $validated['trxref'] ?? '');

        if ($callbackReference === '' || ! hash_equals($reference, $callbackReference)) {
            return response()->json([
                'success' => false,
                'message' => 'The Paystack callback reference is invalid.',
                'data' => null,
            ], 422);
        }

        $intent = WalletFundingIntent::query()
            ->where('reference', $reference)
            ->first();

        if ($intent === null) {
            return response()->json([
                'success' => false,
                'message' => 'Wallet funding intent was not found.',
                'data' => null,
            ], 404);
        }

        if ($intent->status === WalletFundingIntent::STATUS_SUCCEEDED) {
            return $this->successfulFundingResponse('Wallet funding was already settled.', $intent);
        }

        if ($intent->status === WalletFundingIntent::STATUS_FAILED) {
            return response()->json([
                'success' => false,
                'message' => 'This Paystack funding attempt has failed.',
                'data' => $this->intentResponseData($intent),
            ], 409);
        }

        $secretKey = (string) config('services.paystack.secret_key');
        if ($secretKey === '') {
            return response()->json([
                'success' => false,
                'message' => 'Payment verification is temporarily unavailable.',
                'data' => $this->intentResponseData($intent),
            ], 503);
        }

        try {
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(15)
                ->get('https://api.paystack.co/transaction/verify/'.rawurlencode($reference));
        } catch (ConnectionException) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to verify this payment with Paystack right now.',
                'data' => $this->intentResponseData($intent),
            ], 502);
        }

        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || empty($body['status'])) {
            return response()->json([
                'success' => false,
                'message' => 'Paystack payment verification failed.',
                'data' => $this->intentResponseData($intent),
            ], 502);
        }

        $payment = is_array($body['data'] ?? null) ? $body['data'] : [];
        $providerReference = (string) ($payment['reference'] ?? '');
        $providerAmountMinor = $this->parseProviderAmountMinor($payment['amount'] ?? null);
        $providerCurrency = strtoupper((string) ($payment['currency'] ?? ''));
        $providerStatus = strtolower((string) ($payment['status'] ?? ''));

        if ($providerStatus !== 'success') {
            if (in_array($providerStatus, ['failed', 'abandoned', 'reversed', 'timeout'], true)) {
                $intent = $this->markInitializationState(
                    $intent,
                    WalletFundingIntent::STATUS_FAILED,
                    'provider_payment_'.$providerStatus,
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Paystack did not complete this payment.',
                    'data' => $this->intentResponseData($intent),
                ], 422);
            }

            return response()->json([
                'success' => false,
                'message' => 'Paystack payment is not complete yet.',
                'data' => $this->intentResponseData($intent),
            ], 202);
        }

        if (
            ! hash_equals($intent->reference, $providerReference)
            || $providerAmountMinor !== $intent->total_minor
            || $providerCurrency !== $intent->currency_code
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Verified payment details do not match this funding intent.',
                'data' => $this->intentResponseData($intent),
            ], 422);
        }

        $didSettle = false;
        try {
            $settledIntent = DB::transaction(function () use (
                $intent,
                $payment,
                $ledger,
                $walletAssets,
                $amounts,
                &$didSettle,
            ): WalletFundingIntent {
                $lockedIntent = WalletFundingIntent::query()
                    ->lockForUpdate()
                    ->findOrFail($intent->id);

                if ($lockedIntent->status === WalletFundingIntent::STATUS_SUCCEEDED) {
                    return $lockedIntent;
                }

                if ($lockedIntent->status === WalletFundingIntent::STATUS_FAILED) {
                    return $lockedIntent;
                }

                $lockedWallets = $walletAssets->lockWallets([$lockedIntent->wallet_id, 1]);
                $userWallet = $lockedWallets->firstWhere('id', $lockedIntent->wallet_id);
                $baseWallet = $lockedWallets->firstWhere('id', 1);
                $walletScope = (string) ($lockedIntent->metadata['wallet_scope'] ?? 'personal');
                $walletMatchesIntent = $walletScope === 'business'
                    ? $userWallet?->client_id !== null
                        && (int) $userWallet->client_id === (int) ($lockedIntent->metadata['client_id'] ?? 0)
                    : (int) $userWallet?->user_id === (int) $lockedIntent->user_id
                        && $userWallet?->client_id === null;

                if (
                    $userWallet === null
                    || $baseWallet === null
                    || ! $walletMatchesIntent
                    || ! $userWallet->is_active
                    || $userWallet->status !== WalletStatus::ACTIVE
                    || ! $baseWallet->is_active
                    || $baseWallet->status !== WalletStatus::ACTIVE
                ) {
                    throw new DomainException('A funding wallet is unavailable. Contact support before retrying.');
                }

                $ngnAsset = $walletAssets->asset('NGN', lockForUpdate: true);
                $userWalletAsset = $walletAssets->getOrCreate($userWallet, $ngnAsset, lockForUpdate: true);
                $treasuryWalletAsset = $walletAssets->getOrCreate($baseWallet, $ngnAsset, lockForUpdate: true);

                $clearingAccount = $ledger->createAccount(
                    accountCode: 'system:paystack:clearing:ngn',
                    assetCode: 'NGN',
                    accountType: 'asset',
                    normalBalance: 'debit',
                    metadata: ['provider' => 'paystack'],
                );
                $userWalletAccount = $ledger->createAccount(
                    accountCode: "wallet:{$userWallet->id}:ngn",
                    assetCode: 'NGN',
                    accountType: 'liability',
                    walletId: $userWallet->id,
                    normalBalance: 'credit',
                );
                $treasuryAccount = $ledger->createAccount(
                    accountCode: 'wallet:1:ngn',
                    assetCode: 'NGN',
                    accountType: 'liability',
                    walletId: 1,
                    normalBalance: 'credit',
                    metadata: ['role' => 'system_treasury'],
                );
                $vatAccount = $ledger->createAccount(
                    accountCode: 'system:vat-payable:ngn',
                    assetCode: 'NGN',
                    accountType: 'liability',
                    normalBalance: 'credit',
                );

                $ledgerTransaction = $ledger->post(
                    source: 'paystack.wallet_funding',
                    idempotencyKey: $lockedIntent->reference,
                    assetCode: 'NGN',
                    transactionType: 'wallet_funding',
                    postings: [
                        [
                            'account_id' => $clearingAccount->id,
                            'side' => 'debit',
                            'amount_minor' => $lockedIntent->total_minor,
                        ],
                        [
                            'account_id' => $userWalletAccount->id,
                            'side' => 'credit',
                            'amount_minor' => $lockedIntent->principal_minor,
                        ],
                        [
                            'account_id' => $treasuryAccount->id,
                            'side' => 'credit',
                            'amount_minor' => $lockedIntent->fee_minor,
                        ],
                        [
                            'account_id' => $vatAccount->id,
                            'side' => 'credit',
                            'amount_minor' => $lockedIntent->vat_minor,
                        ],
                    ],
                    description: 'NGN wallet funding through Paystack',
                    actorUserId: $lockedIntent->user_id,
                    metadata: [
                        'funding_intent_uuid' => $lockedIntent->uuid,
                        'paystack_reference' => $lockedIntent->reference,
                        'provider_transaction_id' => (string) ($payment['id'] ?? ''),
                        'wallet_id' => $userWallet->id,
                        'counterparty_label' => 'Paystack',
                        'treasury_wallet_id' => $baseWallet->id,
                        'principal_minor' => $lockedIntent->principal_minor,
                        'fee_minor' => $lockedIntent->fee_minor,
                        'vat_minor' => $lockedIntent->vat_minor,
                        'total_minor' => $lockedIntent->total_minor,
                        'fee_taxable' => true,
                    ],
                );

                $reference = 'wallet-fund-'.$lockedIntent->reference;
                $transaction = Transaction::query()->create([
                    'wallet_id' => $baseWallet->id,
                    '_wallet_id' => $userWallet->id,
                    'asset_id' => $ngnAsset->id,
                    'from_address' => 'paystack',
                    'to_address' => $userWallet->address,
                    'status' => TransactionStatus::SUCCESS->value,
                    'tx_ref' => $reference,
                    'hash' => hash('sha256', $reference.'|'.$ledgerTransaction->uuid),
                    'description' => 'NGN wallet funding through Paystack',
                    'network_fee' => $amounts->fromMinorUnits('NGN', $lockedIntent->fee_minor + $lockedIntent->vat_minor),
                    'type' => TransactionType::DEPOSIT->value,
                    'amount' => $amounts->fromMinorUnits('NGN', $lockedIntent->principal_minor),
                    'prev_hash' => null,
                    'metadata' => [
                        'wallet_operation' => 'funding',
                        'counterparty_label' => 'Paystack',
                        'funding_intent_uuid' => $lockedIntent->uuid,
                        'provider_transaction_id' => (string) ($payment['id'] ?? ''),
                        'fee_minor' => $lockedIntent->fee_minor,
                        'vat_minor' => $lockedIntent->vat_minor,
                        'total_minor' => $lockedIntent->total_minor,
                        'fee_taxable' => true,
                        'fada_value_increment_minor' => $lockedIntent->fee_minor,
                    ],
                ]);

                $walletAssets->credit($userWalletAsset, 'NGN', $lockedIntent->principal_minor);
                $walletAssets->credit($treasuryWalletAsset, 'NGN', $lockedIntent->fee_minor);
                $walletAssets->addFeeAmountToFadaAssetValue($lockedIntent->fee_minor);

                $lockedIntent->forceFill([
                    'status' => WalletFundingIntent::STATUS_SUCCEEDED,
                    'wallet_ledger_transaction_id' => $ledgerTransaction->id,
                    'transaction_id' => $transaction->id,
                    'provider_transaction_id' => isset($payment['id']) ? (string) $payment['id'] : null,
                    'settled_at' => now(),
                    'failed_at' => null,
                    'failure_code' => null,
                    'metadata' => [
                        ...($lockedIntent->metadata ?? []),
                        'provider_status' => 'success',
                        'provider_paid_at' => $payment['paid_at'] ?? null,
                    ],
                ])->save();

                $didSettle = true;

                return $lockedIntent;
            }, attempts: 3);
        } catch (DomainException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
                'data' => $this->intentResponseData($intent),
            ], 409);
        }

        if ($settledIntent->status !== WalletFundingIntent::STATUS_SUCCEEDED) {
            return response()->json([
                'success' => false,
                'message' => 'This funding intent can no longer be settled.',
                'data' => $this->intentResponseData($settledIntent),
            ], 409);
        }

        if ($didSettle) {
            $this->notifyFundingParties($settledIntent);
        }

        return $this->successfulFundingResponse('Wallet funding settled successfully.', $settledIntent);
    }

    public function browserReturn(
        Request $request,
        string $reference,
        WalletLedgerService $ledger,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
    ): Response {
        $result = $this->callback($request, $reference, $ledger, $walletAssets, $amounts);
        $payload = $result->getData(true);
        $funding = $payload['funding'] ?? $payload['data'] ?? [];

        return response()->view('api.wallet.funding-return', [
            'success' => $result->isSuccessful() && (bool) ($payload['success'] ?? false),
            'reference' => (string) ($funding['reference'] ?? $reference),
            'message' => (string) ($payload['message'] ?? 'Payment status checked.'),
        ]);
    }

    public function webhook(
        Request $request,
        WalletLedgerService $ledger,
        WalletAssetBalanceService $walletAssets,
        WalletAmountService $amounts,
    ): JsonResponse {
        $secretKey = (string) config('services.paystack.secret_key');
        $signature = (string) $request->header('x-paystack-signature', '');

        if ($secretKey === '') {
            return response()->json(['success' => false, 'message' => 'Payment verification is unavailable.'], 503);
        }

        $expectedSignature = hash_hmac('sha512', $request->getContent(), $secretKey);
        if ($signature === '' || ! hash_equals($expectedSignature, $signature)) {
            return response()->json(['success' => false, 'message' => 'Invalid Paystack webhook signature.'], 401);
        }

        if ($request->input('event') !== 'charge.success') {
            return response()->json(['success' => true, 'message' => 'Event ignored.']);
        }

        $reference = $request->input('data.reference');
        if (! is_string($reference) || trim($reference) === '') {
            return response()->json(['success' => false, 'message' => 'Payment reference is missing.'], 422);
        }

        $callbackRequest = Request::create('/', 'GET', ['reference' => $reference]);
        $settlement = $this->callback($callbackRequest, $reference, $ledger, $walletAssets, $amounts);

        if ($settlement->getStatusCode() >= 500) {
            return response()->json(['success' => false, 'message' => 'Wallet settlement will be retried.'], 503);
        }

        return response()->json([
            'success' => $settlement->isSuccessful(),
            'message' => $settlement->isSuccessful()
                ? 'Wallet payment verified.'
                : 'Wallet payment could not be settled yet.',
        ]);
    }

    private function notifyFundingParties(WalletFundingIntent $intent): void
    {
        $intent->loadMissing(['user', 'wallet.client:id,name,user_id']);
        $walletScope = (string) ($intent->metadata['wallet_scope'] ?? 'personal');
        $body = 'Your wallet funding payment was verified and credited.';

        $this->sendWalletNotification(
            $intent->user,
            'wallet.funded',
            $walletScope === 'business' ? 'Business wallet funded' : 'Wallet funded',
            $body,
            $intent->reference,
            (string) $intent->principal_minor,
            $walletScope,
        );

        if ($walletScope !== 'business') {
            return;
        }

        $owner = $intent->wallet?->client?->owner;
        if ($owner !== null && ! $owner->is($intent->user)) {
            $this->sendWalletNotification(
                $owner,
                'wallet.funded',
                'Business wallet funded',
                'A staff member funded your business wallet.',
                $intent->reference,
                (string) $intent->principal_minor,
                'business',
            );
        }
    }

    private function sendWalletNotification(
        User $user,
        string $event,
        string $title,
        string $body,
        string $reference,
        string $amountMinor,
        string $scope,
    ): void {
        try {
            $user->notify(new WalletActivityNotification(
                $event,
                $title,
                $body,
                $reference,
                $amountMinor,
                $scope,
            ));
        } catch (\Throwable $exception) {
            Log::warning('Wallet funding notification could not be stored.', [
                'reference' => $reference,
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
            ]);
        }
    }

    private function createIntent(
        User $user,
        Wallet $wallet,
        string $idempotencyKey,
        int $principalMinor,
        int $feeMinor,
        int $vatMinor,
        int $totalMinor,
        WalletGuardService $walletGuard,
        string $guardToken,
        string $walletScope,
    ): WalletFundingIntent|JsonResponse {
        try {
            return DB::transaction(function () use (
                $user,
                $wallet,
                $idempotencyKey,
                $principalMinor,
                $feeMinor,
                $vatMinor,
                $totalMinor,
                $walletGuard,
                $guardToken,
                $walletScope,
            ): WalletFundingIntent|JsonResponse {
                $existingIntent = WalletFundingIntent::query()
                    ->where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingIntent !== null) {
                    return $this->respondToExistingIntent(
                        $existingIntent,
                        $principalMinor,
                        $feeMinor,
                        $vatMinor,
                        $totalMinor,
                        $wallet->id,
                    );
                }

                if (! $walletGuard->consume($user, $guardToken, 'wallet.funding')) {
                    throw ValidationException::withMessages([
                        'guard_token' => 'Confirm this funding request with your PIN, then try again.',
                    ]);
                }

                return WalletFundingIntent::query()->create([
                    'uuid' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'wallet_id' => $wallet->id,
                    'idempotency_key' => $idempotencyKey,
                    'reference' => 'corex-'.Str::lower(str_replace('-', '', (string) Str::uuid())),
                    'currency_code' => 'NGN',
                    'principal_minor' => $principalMinor,
                    'fee_minor' => $feeMinor,
                    'vat_minor' => $vatMinor,
                    'total_minor' => $totalMinor,
                    'status' => WalletFundingIntent::STATUS_INITIALIZING,
                    'metadata' => [
                        'fee_taxable' => true,
                        'wallet_scope' => $walletScope,
                        'client_id' => $walletScope === 'business' ? $wallet->client_id : null,
                    ],
                ]);
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existingIntent = WalletFundingIntent::query()
                ->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingIntent === null) {
                throw $exception;
            }

            return $this->respondToExistingIntent(
                $existingIntent,
                $principalMinor,
                $feeMinor,
                $vatMinor,
                $totalMinor,
                $wallet->id,
            );
        }
    }

    private function respondToExistingIntent(
        WalletFundingIntent $intent,
        int $principalMinor,
        int $feeMinor,
        int $vatMinor,
        int $totalMinor,
        int $walletId,
    ): JsonResponse {
        if (
            $intent->wallet_id !== $walletId
            ||
            $intent->principal_minor !== $principalMinor
            || $intent->fee_minor !== $feeMinor
            || $intent->vat_minor !== $vatMinor
            || $intent->total_minor !== $totalMinor
        ) {
            return response()->json([
                'success' => false,
                'message' => 'This idempotency key was already used for a different funding amount.',
                'data' => null,
            ], 409);
        }

        if ($intent->status === WalletFundingIntent::STATUS_PENDING && filled($intent->authorization_url)) {
            return $this->successfulFundingResponse(
                'Returning the existing Paystack checkout.',
                $intent,
                includeAuthorizationUrl: true,
            );
        }

        if ($intent->status === WalletFundingIntent::STATUS_SUCCEEDED) {
            return $this->successfulFundingResponse('Wallet funding was already settled.', $intent);
        }

        $statusCode = in_array($intent->status, [
            WalletFundingIntent::STATUS_INITIALIZING,
            WalletFundingIntent::STATUS_INITIALIZATION_UNKNOWN,
        ], true) ? 202 : 409;

        return response()->json([
            'success' => false,
            'message' => 'This funding attempt cannot be initialized again with the same idempotency key.',
            'data' => $this->intentResponseData($intent),
        ], $statusCode);
    }

    private function markInitializationState(
        WalletFundingIntent $intent,
        string $status,
        string $failureCode,
    ): WalletFundingIntent {
        return DB::transaction(function () use ($intent, $status, $failureCode): WalletFundingIntent {
            $lockedIntent = WalletFundingIntent::query()
                ->lockForUpdate()
                ->findOrFail($intent->id);

            if ($lockedIntent->status === WalletFundingIntent::STATUS_SUCCEEDED) {
                return $lockedIntent;
            }

            $lockedIntent->forceFill([
                'status' => $status,
                'failure_code' => $failureCode,
                'failed_at' => $status === WalletFundingIntent::STATUS_FAILED ? now() : null,
            ])->save();

            return $lockedIntent;
        });
    }

    /**
     * @return array<string, int|string|bool|null|array<string, string>>
     */
    private function intentResponseData(
        WalletFundingIntent $intent,
        bool $includeAuthorizationUrl = false,
    ): array {
        $data = [
            'reference' => $intent->reference,
            'status' => $intent->status,
            'currency' => $intent->currency_code,
            'fee_taxable' => (bool) ($intent->metadata['fee_taxable'] ?? true),
            'wallet_scope' => (string) ($intent->metadata['wallet_scope'] ?? 'personal'),
            'principal_minor' => $intent->principal_minor,
            'amount_minor' => $intent->principal_minor,
            'fee_minor' => $intent->fee_minor,
            'vat_minor' => $intent->vat_minor,
            'total_minor' => $intent->total_minor,
            'principal_amount' => $this->formatMinorAmount($intent->principal_minor),
            'fee_amount' => $this->formatMinorAmount($intent->fee_minor),
            'vat_amount' => $this->formatMinorAmount($intent->vat_minor),
            'total_amount' => $this->formatMinorAmount($intent->total_minor),
        ];

        if ($includeAuthorizationUrl) {
            $data['authorization_url'] = $intent->authorization_url;
        }

        return $data;
    }

    private function successfulFundingResponse(
        string $message,
        WalletFundingIntent $intent,
        bool $includeAuthorizationUrl = false,
    ): JsonResponse {
        $funding = $this->intentResponseData($intent, $includeAuthorizationUrl);

        return response()->json([
            'success' => true,
            'message' => $message,
            'funding' => $funding,
            'data' => $funding,
        ]);
    }

    private function parseProviderAmountMinor(mixed $amount): ?int
    {
        if (is_int($amount) && $amount >= 0) {
            return $amount;
        }

        if (! is_string($amount) || ! ctype_digit($amount)) {
            return null;
        }

        $parsedAmount = filter_var($amount, FILTER_VALIDATE_INT);

        return is_int($parsedAmount) && $parsedAmount >= 0 ? $parsedAmount : null;
    }

    private function isPaystackCheckoutUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'checkout.paystack.com';
    }

    private function formatMinorAmount(int $amountMinor): string
    {
        return intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function userCanUseWallet(User $user): bool
    {
        return $user->status === UserStatus::ACTIVE
            && filled($user->email)
            && $user->email_verified_at !== null
            && filled($user->phone_number)
            && $user->phone_verified_at !== null;
    }

    private function walletServicesUnavailable(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Wallet funding is temporarily unavailable while NGN and FADA wallet services are being configured.',
            'data' => null,
        ], 503);
    }
}
