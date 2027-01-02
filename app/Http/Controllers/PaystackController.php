<?php

namespace App\Http\Controllers;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\WalletAssetStatus;
use App\Http\Controllers\Api\V1\OsWalletFundingController;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Transaction;
use App\Models\TransactionHistory;
use App\Models\UserClient;
use App\Models\Wallet;
use App\Models\WalletAsset;
use App\Notifications\WalletActivityNotification;
use App\Services\WalletAmountService;
use App\Services\WalletAssetBalanceService;
use App\Services\WalletLedgerService;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaystackController extends Controller
{
    public function paystack_fund_wallet(Request $request, $action = ''): mixed
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'wallet_address' => ['required', 'string', 'max:255'],
        ]);
        $user = $request->user();
        abort_unless($user, 401);

        $wallet = Wallet::query()
            ->where('address', $validated['wallet_address'])
            ->first();

        if (! $wallet) {
            return response()->json([
                'success' => false,
                'message' => 'Wallet not found.',
            ], 404);
        }

        $isPersonalWallet = (int) $wallet->user_id === (int) $user->id;
        $hasClientAccess = $wallet->client_id !== null
            && (int) $wallet->client_id === (int) $user->client_id
            && Client::query()
                ->whereKey($wallet->client_id)
                ->whereNull('deleted_at')
                ->where(function (Builder $query) use ($user): void {
                    $query->where('user_id', $user->id)
                        ->orWhereIn('clients.id', UserClient::query()
                            ->select('client_id')
                            ->where('user_id', $user->id)
                            ->where('is_staff', true)
                            ->whereNull('deleted_at'));
                })
                ->exists();

        abort_unless($isPersonalWallet || $hasClientAccess, 403, 'You cannot fund this wallet.');

        $amountInKobo = (int) round(((float) $validated['amount']) * 100);
        $amount = $amountInKobo / 100;
        $tx_ref = generate_tx_ref();
        $callbackRouteParameters = ['tx_ref' => $tx_ref];

        if (filled($action)) {
            $callbackRouteParameters['action'] = $action;
        }

        $callbackRouteName = $request->boolean('no_redirect')
            ? 'paystack.paystack_fund_window_callback'
            : 'paystack.paystack_fund_callback';
        $callbackUrl = route($callbackRouteName, $callbackRouteParameters);
        $secretKey = config('services.paystack.secret_key');

        try {
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => ($wallet->user?->email ?? $wallet->client?->email) ?? 'support@almaxcloud.com',
                    'amount' => $amountInKobo,
                    'reference' => $tx_ref,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'tx_ref' => $tx_ref,
                        'callback_url' => $callbackUrl,
                    ],
                ]);
        } catch (ConnectionException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to reach Paystack checkout service.',
            ], 502);
        }

        $body = $response->json();
        $initializedReference = (string) ($body['data']['reference'] ?? '');
        $checkoutUrl = (string) ($body['data']['authorization_url'] ?? '');

        if (
            ! $response->successful()
            || empty($body['status'])
            || blank($checkoutUrl)
            || ! hash_equals($tx_ref, $initializedReference)
        ) {
            return response()->json([
                'success' => false,
                'message' => $body['message'] ?? 'Failed to initialize Paystack checkout.',
            ], 422);
        }

        DB::transaction(function () use ($wallet, $amount, $tx_ref): void {
            $wallet->history()->create([
                'amount' => $amount,
                'tx_ref' => $tx_ref,
                'status' => TransactionStatus::PENDING->value,
                'type' => TransactionType::DEPOSIT->value,
                'description' => 'Funding wallet',
            ]);
        });

        if ($request->boolean('no_redirect')) {
            return response()->json([
                'success' => true,
                'tx_ref' => $tx_ref,
                'callback_url' => $callbackUrl,
                'authorization_url' => $checkoutUrl,
                'url' => $checkoutUrl,
            ]);
        }

        return redirect()->away($checkoutUrl);
    }

    public function paystack_fund_callback(Request $request, ?string $tx_ref = null, string $action = '')
    {
        $validated = $request->validate([
            'reference' => ['nullable', 'string', 'max:255'],
            'trxref' => ['nullable', 'string', 'max:255'],
        ]);
        $reference = (string) ($validated['reference'] ?? $validated['trxref'] ?? $tx_ref ?? '');

        if (blank($tx_ref)) {
            return response()->json([
                'success' => false,
                'message' => 'Missing checkout reference.',
            ], 400);
        }

        $transactionHistory = TransactionHistory::query()
            ->where('tx_ref', $tx_ref)
            ->first();

        if (! $transactionHistory) {
            return response()->json([
                'success' => false,
                'message' => 'Wallet funding checkout was not found.',
            ], 404);
        }

        if (blank($reference)) {
            return response()->json([
                'success' => false,
                'message' => 'Missing payment reference.',
            ], 400);
        }

        if (! hash_equals((string) $transactionHistory->tx_ref, $reference)) {
            return response()->json([
                'success' => false,
                'message' => 'Payment reference does not match this checkout.',
            ], 422);
        }

        if ($transactionHistory->status === TransactionStatus::SUCCESS) {
            return response()->json([
                'success' => true,
                'tx_ref' => $transactionHistory->tx_ref,
                'message' => 'Payment was already processed.',
            ]);
        }

        if ($transactionHistory->status !== TransactionStatus::PENDING) {
            return response()->json([
                'success' => false,
                'message' => 'This wallet funding checkout is no longer pending.',
            ], 409);
        }

        $secretKey = config('services.paystack.secret_key');

        try {
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->timeout(15)
                ->get("https://api.paystack.co/transaction/verify/{$reference}");
        } catch (ConnectionException $e) {
            Log::warning('payment verification failed', [$e]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to verify payment with Paystack right now.',
            ], 502);
        }

        $body = $response->json();

        if (! $response->successful() || empty($body['status'])) {
            return response()->json([
                'success' => false,
                'message' => $body['message'] ?? 'Payment verification failed.',
            ], 422);
        }

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $verifiedReference = (string) ($data['reference'] ?? '');
        $paidAmountInKobo = filter_var($data['amount'] ?? null, FILTER_VALIDATE_INT);
        $expectedAmountInKobo = (int) round(((float) $transactionHistory->amount) * 100);
        $expectedCurrency = strtoupper((string) ($transactionHistory->currency ?: 'NGN'));
        $paidCurrency = strtoupper((string) ($data['currency'] ?? ''));

        if (($data['status'] ?? null) !== 'success'
            || ! is_int($paidAmountInKobo)
            || $paidAmountInKobo < $expectedAmountInKobo
            || ! hash_equals((string) $transactionHistory->tx_ref, $verifiedReference)
            || $paidCurrency !== $expectedCurrency
        ) {
            Log::alert('The verified payment does not match this wallet funding checkout: '.$transactionHistory->tx_ref, [$paidAmountInKobo, $expectedAmountInKobo]);

            return response()->json([
                'success' => false,
                'status' => $data['status'] ?? null,
                'message' => 'The verified payment does not match this wallet funding checkout.',
            ], 422);
        }

        $settlement = $this->processSuccessfulPayment($transactionHistory, $expectedAmountInKobo / 100);
        $settlementData = $settlement->getData(true);

        if ($settlement->isSuccessful() && ($settlementData['settled'] ?? false)) {
            $this->notifyFundingRecipient($transactionHistory);
        }

        return $settlement;
    }

    public function paystack_fund_window_callback(Request $request, string $tx_ref, string $action = ''): Response
    {
        $settlement = $this->paystack_fund_callback($request, $tx_ref, $action);
        $payload = $settlement->getData(true);

        return response()->view('api.wallet.funding-return', [
            'success' => $settlement->isSuccessful() && (bool) ($payload['success'] ?? false),
            'reference' => (string) ($payload['tx_ref'] ?? $tx_ref),
            'message' => (string) ($payload['message'] ?? 'Payment status checked.'),
        ]);
    }

    public function paystack_webhook(
        Request $request,
        OsWalletFundingController $osWalletFunding,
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
        $legacyFundingExists = TransactionHistory::query()
            ->where('tx_ref', $reference)
            ->exists();
        $settlement = $legacyFundingExists
            ? $this->paystack_fund_callback($callbackRequest, $reference)
            : $osWalletFunding->callback($callbackRequest, $reference, $ledger, $walletAssets, $amounts);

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

    private function notifyFundingRecipient(TransactionHistory $history): void
    {
        $history->loadMissing(['wallet.user', 'wallet.client.owner']);
        $wallet = $history->wallet;
        if ($wallet === null) {
            return;
        }

        $recipient = $wallet->client_id !== null
            ? $wallet->client?->owner
            : $wallet->user;

        if ($recipient === null) {
            return;
        }

        try {
            $recipient->notify(new WalletActivityNotification(
                'wallet.funded',
                $wallet->client_id !== null ? 'Business wallet funded' : 'Wallet funded',
                'Your Paystack payment was verified and credited to your wallet.',
                (string) $history->tx_ref,
                (string) (int) round(((float) $history->amount) * 100),
                $wallet->client_id !== null ? 'business' : 'personal',
            ));
        } catch (\Throwable $exception) {
            Log::warning('Wallet funding notification could not be stored.', [
                'reference' => $history->tx_ref,
                'user_id' => $recipient->getKey(),
                'exception' => $exception::class,
            ]);
        }
    }

    protected function processSuccessfulPayment(TransactionHistory $history, float|int $amount_settled)
    {
        DB::beginTransaction();

        try {
            $history = TransactionHistory::query()
                ->lockForUpdate()
                ->findOrFail($history->id);

            if ($history->status === TransactionStatus::SUCCESS) {
                DB::commit();

                return response()->json([
                    'success' => true,
                    'tx_ref' => $history->tx_ref,
                    'settled' => false,
                    'message' => 'Payment was already processed.',
                ]);
            }

            if ($history->status !== TransactionStatus::PENDING) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'This wallet funding checkout is no longer pending.',
                ], 409);
            }

            $expectedAmountInKobo = (int) round(((float) $history->amount) * 100);
            $settledAmountInKobo = (int) round(((float) $amount_settled) * 100);

            if ($settledAmountInKobo !== $expectedAmountInKobo) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'The settled amount does not match this wallet funding checkout.',
                ], 422);
            }

            $wallet = Wallet::query()
                ->with(['assets' => function ($query) {
                    $query->whereHas('asset', fn ($assetQuery) => $assetQuery->where('code', 'NGN'));
                }])
                ->lockForUpdate()
                ->findOrFail($history->wallet_id);

            $exchangeRateData = system_exchange_rate('NGN', 'NGN', $amount_settled);
            $fee = $exchangeRateData['fee'] ?? 0;

            $history->status = TransactionStatus::SUCCESS->value;
            $history->save();

            $_wallet = Wallet::with(['assets' => function ($query) {
                $query->whereHas('asset', fn ($assetQuery) => $assetQuery->where('code', 'NGN'));
            }])->findOrFail(1);

            $_wallet_asset = $this->getOrCreateWalletAsset($_wallet, 'NGN');
            $_wallet_asset = WalletAsset::where('id', $_wallet_asset->id)->lockForUpdate()->first();

            $_wallet_asset->balance += $amount_settled;
            $_wallet_asset->save();

            $payload = [
                'amount' => $amount_settled,
                'tx_ref' => $history->tx_ref,
                'status' => TransactionStatus::SUCCESS->value,
                'type' => TransactionType::DEPOSIT->value,
                'description' => "Credit to wallet Address: {$wallet->address}",
            ];

            Transaction::create([
                'wallet_id' => $_wallet->id,
                '_wallet_id' => $wallet->id,
                'asset_id' => $_wallet_asset->asset_id,
                'from_address' => $wallet->address,
                'to_address' => $_wallet->address,
                'status' => TransactionStatus::SUCCESS->value,
                'tx_ref' => $history->tx_ref,
                'hash' => Transaction::NewHash($payload),
                'description' => "Wallet DEPOSIT: {$wallet->address} via {$_wallet->address}",
                'type' => TransactionType::DEPOSIT->value,
                'amount' => $amount_settled,
                'network_fee' => $fee,
                'prev_hash' => Transaction::last_hash(),
                'metadata' => [
                    'status' => 'success',
                    'gateway' => 'Paystack',
                    'Action' => 'Wallet Funding',
                ],
            ]);

            $this->credit_wallet($wallet, $amount_settled, 'NGN', $_wallet, $fee);

            DB::commit();

            return response()->json([
                'success' => true,
                'tx_ref' => $history->tx_ref,
                'settled' => true,
                'message' => 'Payment verification successful.',
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error processing balancing operations trace:', ['error' => $e->getMessage(), 'tx_ref' => $history->tx_ref]);

            return response()->json([
                'success' => false,
                'tx_ref' => $history->tx_ref,
                'message' => 'Payment verification failed.',
            ], 500);
        }
    }

    protected function credit_wallet(Wallet $wallet, float $amount, string $currencySign, Wallet $_wallet, float $fee)
    {
        if (! $_wallet) {
            throw new Exception('Source tracking instance node configuration undefined.');
        }

        $walletAsset = $this->getOrCreateWalletAsset($wallet, $currencySign);
        $_walletAsset = $this->getOrCreateWalletAsset($_wallet, $currencySign);
        $fee_wallet_asset = $this->getOrCreateWalletAsset(Wallet::find(1), 'FD');

        $walletAsset = WalletAsset::where('id', $walletAsset->id)->lockForUpdate()->first();
        $_walletAsset = WalletAsset::where('id', $_walletAsset->id)->lockForUpdate()->first();
        $fee_wallet_asset = WalletAsset::where('id', $fee_wallet_asset->id)->lockForUpdate()->first();

        if ($walletAsset->status->value !== WalletAssetStatus::ACTIVE->value || $_walletAsset->status->value !== WalletAssetStatus::ACTIVE->value) {
            throw new Exception('Wallet asset state configuration is inactive.');
        }

        if ($fee <= 0) {
            $asset = Asset::where('code', $currencySign)->first();
            if ($asset && $asset->network_fee !== null && $asset->network_fee > 0) {
                $fee = $asset->network_fee;
                $amount = $amount - $fee;
            }
        } else {
            $amount = $amount - $fee;
        }

        $payload = [
            'amount' => $amount,
            'tx_ref' => generate_tx_ref(),
            'status' => TransactionStatus::SUCCESS->value,
            'type' => TransactionType::DEPOSIT->value,
            'description' => "Credit to wallet Address: {$wallet->address}",
        ];

        $_wallet->history()->create($payload);

        Transaction::create([
            'wallet_id' => $wallet->id,
            '_wallet_id' => $_wallet->id,
            'asset_id' => $walletAsset->asset_id,
            'from_address' => $wallet->address,
            'to_address' => $_wallet->address,
            'status' => TransactionStatus::SUCCESS->value,
            'tx_ref' => $payload['tx_ref'],
            'hash' => Transaction::NewHash($payload),
            'description' => "Credit to wallet ID: {$wallet->address}",
            'type' => TransactionType::DEPOSIT->value,
            'amount' => $amount,
            'network_fee' => $fee,
            'prev_hash' => Transaction::last_hash(),
        ]);

        $walletAsset->balance += $amount;
        $walletAsset->save();

        $_walletAsset->balance -= ($amount + $fee);
        $_walletAsset->save();

        $fee_wallet_asset->locked_balance += $fee;
        $fee_wallet_asset->save();

        if ($fee > 0) {
            $fee_value = $fee / 1000000;
            $fee_asset = Asset::where('code', 'FD')->first();
            if ($fee_asset && function_exists('asset_value')) {
                $fee_asset->value += asset_value($walletAsset->asset, $fee_value);
                $fee_asset->save();
            }
        }
    }

    protected function getOrCreateWalletAsset(Wallet $wallet, string $currencySign): WalletAsset
    {
        $walletAsset = $wallet->assets->firstWhere(function ($asset) use ($currencySign) {
            return $asset->asset->code === $currencySign;
        });

        if (! $walletAsset) {
            $asset = Asset::where('code', $currencySign)->firstOrFail();
            $walletAsset = $wallet->assets()->create([
                'asset_id' => $asset->id,
                'balance' => 0,
                'address' => generate_wallet_address($wallet->user->id ?? 1),
                'locked_balance' => 0,
                'pending_balance' => 0,
                'status' => WalletAssetStatus::ACTIVE->value,
            ]);
        }

        return $walletAsset;
    }
}
