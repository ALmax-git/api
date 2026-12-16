<?php

namespace App\Http\Controllers;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\TxContractStatus;
use App\Enums\WalletAssetStatus;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Contract;
use App\Models\License;
use App\Models\Transaction;
use App\Models\TxContract;
use App\Models\Wallet;
use App\Models\WalletAsset;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LicenseController extends Controller
{
    public function activate_license(Request $request, string $license_key)
    {
        $license = License::where('key', $license_key)->first();
        if (! $license || $license->activated_at !== null) {
            return redirect('/');
        }
        $user = $license->owner;

        return view('licenses_activate', compact('license', 'user'));
    }

    public function pay_license_activation_with_paystack(Request $request, string $tx)
    {
        $transction = Transaction::where('tx_ref', $tx)->first();
        if (! $transction) {
            return response()->json(['success' => false, 'message' => 'License transaction not found.'], 404);
        }
        $txContract = TxContract::where('tx_ref', $transction->id)->first();

        if (! $txContract) {
            return response()->json([
                'success' => false,
                'message' => 'License transaction reference not found.',
            ], 404);
        }

        if ($request->user() && (int) $request->user()->id !== (int) $txContract->initiator_id) {
            return response()->json(['success' => false, 'message' => 'You cannot pay this activation.'], 403);
        }

        $user = $request->user() ?? $txContract->initiator;
        $email = $user?->email;

        if (! $email) {
            return response()->json([
                'success' => false,
                'message' => 'Customer email is required for Paystack checkout.',
            ], 422);
        }

        // Paystack expects amount in kobo (NGN * 100)
        $amountInKobo = (int) round(((float) $txContract->amount) * 100);

        if ($amountInKobo <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid contract amount for checkout.',
            ], 422);
        }

        $tx_ref = 'COREX-'.Str::upper(Str::random(12)).'-'.now()->timestamp;
        $callbackUrl = "https://api.almaxcloud.com/api/v1/license/activation/with/paystack/callback/{$tx}/{$tx_ref}";
        $secretKey = config('services.paystack.secret_key');
        try {
            // Persist initialization event in events_log
            $events = $txContract->events_log ?? [];
            $events[] = [
                'event' => 'paystack_checkout_initialized',
                '_tx_ref' => $tx_ref,
                'tx_ref' => $txContract->tx_ref,
                'callback_url' => $callbackUrl,
                'timestamp' => now()->toIso8601String(),
            ];
            $txContract->update(['events_log' => $events]);
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => $email,
                    'amount' => $amountInKobo,
                    'reference' => $tx_ref,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'tx_ref' => $tx_ref,
                        '_tx_ref' => $txContract->tx_ref,
                        'tx_contract_id' => $txContract->id,
                        'user_id' => $user?->id,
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

        if (! $response->successful() || empty($body['status']) || empty($body['data']['authorization_url'])) {
            return response()->json([
                'success' => false,
                'message' => $body['message'] ?? 'Failed to initialize Paystack checkout.',
            ], 422);
        }

        $checkoutUrl = $body['data']['authorization_url'];

        Log::alert('inited paystack', []);
        $transction->wallet->history()->create([
            'amount' => $transction->amount,
            'tx_ref' => $transction->tx_ref,
            'status' => TransactionStatus::PENDING->value,
            'type' => TransactionType::DEPOSIT->value,
            'description' => 'Funding wallet',
        ]);

        Log::alert('init paystack', [$transction]);
        if ($request->has('no_redirect')) {
            return response()->json([
                'success' => true,
                'tx_ref' => $txContract->tx_ref,
                'callback_url' => $callbackUrl,
                'authorization_url' => $checkoutUrl,
                'url' => $checkoutUrl,
            ]);
        }

        return redirect()->away($checkoutUrl);
    }

    public function license_activation_with_paystack(Request $request, string $tx, string $tx_ref)
    {
        $paystackRef = $tx_ref;
        if ($request->query('reference') && ! hash_equals($paystackRef, (string) $request->query('reference'))) {
            return response()->json(['success' => false, 'message' => 'Payment reference does not match this activation.'], 422);
        }

        $transction = Transaction::where('tx_ref', $tx)->first();
        if (! $transction) {
            return response()->json(['success' => false, 'message' => 'License transaction not found.'], 404);
        }
        $txContract = TxContract::where('tx_ref', $transction->id)->first();

        if (! $txContract) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction Contract not found for the given references.',
            ], 404);
        }

        $referenceWasInitialized = collect($txContract->events_log ?? [])->contains(
            fn (array $event): bool => ($event['event'] ?? null) === 'paystack_checkout_initialized'
                && isset($event['_tx_ref'])
                && hash_equals($paystackRef, (string) $event['_tx_ref'])
        );
        if (! $referenceWasInitialized) {
            return response()->json(['success' => false, 'message' => 'Payment reference was not initialized for this activation.'], 422);
        }

        if ($request->user() && (int) $request->user()->id !== (int) $txContract->initiator_id) {
            return response()->json(['success' => false, 'message' => 'You cannot activate this license.'], 403);
        }

        $secretKey = config('services.paystack.secret_key');

        try {
            $verifyResponse = Http::withToken($secretKey)
                ->acceptJson()
                ->get('https://api.paystack.co/transaction/verify/'.urlencode($paystackRef));
        } catch (ConnectionException $e) {
            Log::error('Paystack verification connection failed', [
                'tx' => $tx,
                'tx_ref' => $tx_ref,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to verify payment with Paystack.',
            ], 502);
        }

        $verifyBody = $verifyResponse->json();
        $paidData = $verifyBody['data'] ?? [];

        if (! $verifyResponse->successful() || empty($verifyBody['status']) || (($paidData['status'] ?? null) !== 'success')) {
            return response()->json([
                'success' => false,
                'message' => $verifyBody['message'] ?? 'Paystack payment verification failed or was not successful.',
                'payment_status' => $paidData['status'] ?? 'failed',
            ], 422);
        }

        $expectedAmountInKobo = (int) round((float) $txContract->amount * 100);
        $expectedCurrency = strtoupper((string) (($txContract->conditions ?? [])['currency'] ?? 'NGN'));
        if ((string) ($paidData['reference'] ?? '') !== $paystackRef
            || (int) ($paidData['amount'] ?? 0) !== $expectedAmountInKobo
            || strtoupper((string) ($paidData['currency'] ?? '')) !== $expectedCurrency) {
            return response()->json([
                'success' => false,
                'message' => 'Verified payment details do not match the activation amount and currency.',
            ], 422);
        }

        // Convert Paystack kobo back to NGN
        $paidAmount = ((float) $paidData['amount']) / 100;
        $currencySign = $paidData['currency'] ?? 'NGN';
        $nowIso = now()->toIso8601String();

        // 1. Find related Contract (by model/model_id or conditions)
        $conditions = $txContract->conditions ?? [];
        $contract = null;
        if ($txContract->model === Contract::class && $txContract->model_id) {
            $contract = Contract::find($txContract->model_id);
        } elseif (! empty($conditions['contract_id'])) {
            $contract = Contract::find($conditions['contract_id']);
        }
        try {
            $result = DB::transaction(function () use ($txContract, $transction, $contract, $tx, $tx_ref, $paystackRef, $paidAmount, $currencySign, $paidData, $nowIso) {
                // Re-lock TxContract inside transaction for idempotency
                $contractTx = TxContract::where('id', $txContract->id)->lockForUpdate()->first();

                $conditions = $contractTx->conditions ?? [];
                $events = $contractTx->events_log ?? [];
                $isCoreXLicensePurchase = ($conditions['purpose'] ?? null) === 'corex_license_purchase';

                // Avoid double-crediting if already completed/verified for this payment ref
                $alreadyVerified = ($conditions['verified_paystack_ref'] ?? null) === $paystackRef
                    || ($contractTx->verified && (($contractTx->status instanceof TxContractStatus
                        ? $contractTx->status->value
                        : $contractTx->status) === 'success'));

                // 2. Resolve initiator wallet ($wallet) and source tracking wallet ($_wallet)
                $wallet = Wallet::find($contractTx->wallet_id);
                $_wallet = $isCoreXLicensePurchase ? null : Wallet::find($contractTx->_wallet_id ?? 1);

                if (! $wallet || (! $isCoreXLicensePurchase && ! $_wallet)) {
                    throw new Exception('Initiator wallet or source tracking wallet not found.');
                }

                // 3. Locate history record associated with original $tx on $_wallet (or $wallet)
                $historyRecord = $wallet->history()
                    ->where('tx_ref', $tx)
                    ->first();

                if (! $alreadyVerified) {
                    if (! $historyRecord) {
                        throw new Exception('Activation payment history was not found.');
                    }

                    if (! $isCoreXLicensePurchase) {
                        $this->credit_wallet($_wallet, $paidAmount, $currencySign, $wallet, 0.0);
                    }

                    // Update or record history entry tied to $tx
                    $historyRecord->update([
                        'status' => 'success',
                        'description' => ($historyRecord->description ?? "Activation {$tx}")." [Paystack Ref: {$paystackRef}]",
                    ]);
                    $his = $historyRecord->fresh();
                    $transction->update(['status' => TransactionStatus::SUCCESS->value]);

                    // 5. Update TxContract status with $tx
                    $conditions['original_tx_ref'] = $tx;
                    $conditions['paystack_tx_ref'] = $tx_ref;
                    $conditions['verified_paystack_ref'] = $paystackRef;
                    $conditions['paystack_gateway_response'] = $paidData['gateway_response'] ?? null;
                    $conditions['paid_at'] = $paidData['paid_at'] ?? $nowIso;

                    $events[] = [
                        'event' => 'paystack_payment_verified',
                        'tx' => $tx,
                        'tx_ref' => $tx_ref,
                        'paystack_reference' => $paystackRef,
                        'amount' => $paidAmount,
                        'timestamp' => $nowIso,
                    ];

                    $contractTx->update([
                        '_tx_ref' => $his->id ?? null,
                        'status' => TxContractStatus::SUCCESS->value ?? 'success',
                        'verified' => true,
                        'conditions' => $conditions,
                        'events_log' => $events,
                    ]);

                    // 6. Update Contract if found
                    if ($contract) {
                        $contractConditions = $contract->conditions ?? [];
                        $contractConditions['tx'] = $tx;
                        $contractConditions['tx_ref'] = $tx_ref;
                        $contractConditions['paystack_reference'] = $paystackRef;
                        $contractConditions['paid_amount'] = $paidAmount;
                        $contractConditions['activated_at'] = $nowIso;

                        $contractEvents = $contract->events_log ?? [];
                        $contractEvents[] = [
                            'event' => 'contract_activated',
                            'tx' => $tx,
                            'tx_ref' => $tx_ref,
                            'timestamp' => $nowIso,
                        ];

                        $contract->update([
                            'status' => Contract::STATUS_COMPLETED,
                            'verified' => true,
                            'conditions' => $contractConditions,
                            'events_log' => $contractEvents,
                        ]);
                    }
                }

                return [
                    'tx_contract' => $contractTx->fresh(),
                    'contract' => $contract?->fresh(),
                    'history_id' => $historyRecord?->id,
                    'paid_amount' => $paidAmount,
                    'currency' => $currencySign,
                ];
            });
        } catch (Exception $e) {
            Log::error('License activation callback processing error', [
                'tx' => $tx,
                'tx_ref' => $tx_ref,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Failed to process wallet credit and contract activation.',
            ], 500);
        }
        $user = $txContract->initiator;
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Activation owner not found.'], 404);
        }

        $conditions = $result['tx_contract']->conditions ?? [];

        $billingCycle = $conditions['billing_cycle'] ?? 'lifetime';
        $totalAmount = $conditions['total_amount'] ?? 0;
        $namespace = $conditions['application_namespace'] ?? null;
        $licenseWasAlreadyIssued = ! empty($conditions['license_id']);

        $now = now();

        $expiresAt = match ($billingCycle) {
            'monthly' => $now->copy()->addMonth(),
            'yearly' => $now->copy()->addYear(),
            'lifetime' => null,
            default => null,
        };

        $clientId = $result['contract']?->client_id ?? $conditions['client_id'] ?? $user->client_id;
        $license = DB::transaction(function () use ($txContract, $tx, $user, $clientId, $billingCycle, $totalAmount, $namespace, $now, $expiresAt): License {
            $lockedTxContract = TxContract::query()->lockForUpdate()->findOrFail($txContract->id);
            $lockedConditions = $lockedTxContract->conditions ?? [];

            if (! empty($lockedConditions['license_id'])) {
                return License::query()->findOrFail($lockedConditions['license_id']);
            }

            $existingLicense = License::query()
                ->where('certificate', 'like', '%Payment:: '.$tx.'%')
                ->first();

            if ($existingLicense) {
                $lockedConditions['license_id'] = $existingLicense->id;
                $lockedTxContract->update(['conditions' => $lockedConditions]);

                return $existingLicense;
            }

            $licenseKey = generate_wallet_address($user->id);
            $licenseHash = Hash::make($licenseKey.'|'.$tx);
            $expiryLabel = $expiresAt?->toDateTimeString() ?? 'Never';
            $licenseType = in_array($billingCycle, ['monthly', 'yearly'], true) ? 'subscription' : 'lifetime';
            $certificate = <<<EOT
                        -----BEGIN ALMAX LICENSE CERTIFICATE-----
                        Type:: {$billingCycle}
                        Active:: Yes
                        Issued:: {$now->toDateTimeString()}
                        Expire:: {$expiryLabel}
                        Price:: NGN {$totalAmount}
                        Payment:: {$tx}
                        Owner:: {$user->name}
                        Namespace:: {$namespace}
                        License Key:: {$licenseKey}
                        ------------------------------------
                        Hash:: {$licenseHash}
                        -----END ALMAX LICENSE CERTIFICATE-----
                        EOT;

            $license = License::create([
                'certificate' => $certificate,
                'user_id' => $user->id,
                'client_id' => $clientId,
                'software_id' => 1,
                'key' => $licenseKey,
                'type' => $licenseType,
                'status' => 'active',
                'activated_at' => $now,
                'expires_at' => $expiresAt,
            ]);

            $lockedConditions['license_id'] = $license->id;
            $lockedTxContract->update(['conditions' => $lockedConditions]);
            Client::query()->whereKey($clientId)->where('status', 'setup')->update(['status' => 'active']);

            return $license;
        });

        $license_key = $license->key;
        $activationUrl = 'https://api.almaxcloud.com/api/v1/license/actication/'.$license_key;
        $capabilitiesHtml = '';

        $initiatorContent = <<<HTML
                        <p>Hello {$user->name},</p>

                        <p>
                            Your activation is successful! You can now log in to your account and enjoy the service.
                            Please note that some services may take a few minutes before our team activates them for your account.
                        </p>

                        <p>
                            Thank you for choosing Core-X as your business infrastructure.
                            We're excited to have you on board and look forward to supporting
                            your business journey.
                        </p>
 

                        <h3 style="color:#0f172a;">Your License Key</h3>

                        <p>
                            <a href="{$activationUrl}"
                            style="display:inline-block; background:#0891b2; color:#ffffff;
                            padding:12px 24px; border-radius:6px; text-decoration:none; font-weight:bold;">
                                Activate Core-X
                            </a>
                        </p>

                        <p>
                            Thank you once again for choosing Core-X.
                        </p>

                        <p style="color:#64748b; font-size:13px;">
                            Powered by <strong>ALmax Cloud</strong><br>
                            Building the infrastructure for business.
                        </p>
                        HTML;

        $supportContent = <<<HTML
                                <div>
                                    <p>Hello Support Team,</p>

                                    <p>
                                        A module activation has been completed/requested for <strong>{$namespace}</strong>.
                                        Please review and complete manual activation for any modules that require team provisioning.
                                    </p>

                                    <p>
                                        <strong>Initiator:</strong> {$user->name} ({$user->email})<br>
                                        <strong>Transaction ID:</strong> {$tx}<br>
                                        <strong>Namespace:</strong> {$namespace}<br>
                                        <strong>Billing Cycle:</strong> {$billingCycle}<br>
                                        <strong>Total Amount:</strong> {$totalAmount}<br>
                                        <strong>Activation key:</strong>  {$license_key}<br>
                                    </p>

                                    {$capabilitiesHtml}

                                    <p style="color:#64748b; font-size:13px;">
                                        Powered by <strong>ALmax Cloud</strong>
                                    </p>
                                </div>
                            HTML;

        $initiatorSubject = 'Activation Successful — Welcome to Core-X';
        $supportSubject = "Module Activation Notice: {$namespace} ({$tx})";

        if (! $licenseWasAlreadyIssued) {
            email($user->email, $initiatorContent, $initiatorSubject);
            email('support@almaxcloud.com', $supportContent, $supportSubject);
        }

        if ($request->has('no_redirect')) {
            return response()->json([
                'success' => true,
                'message' => 'Payment verified, wallet credited, and contract activated.',
                'data' => [
                    'tx' => $tx,
                    'tx_ref' => $tx_ref,
                    'paystack_reference' => $paystackRef,
                    'amount' => $result['paid_amount'],
                    'currency' => $result['currency'],
                    'tx_contract_id' => $result['tx_contract']->id,
                    'tx_contract_status' => $result['tx_contract']->status,
                    'contract_id' => $result['contract']?->id,
                    'contract_status' => $result['contract']?->status,
                    'history_id' => $result['history_id'],
                ],
            ]);
        }

        return response()->make(
            "<!DOCTYPE html>
                <html lang='en'>
                <head>
                    <meta charset='UTF-8'>
                    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
                    <title>License Activated</title>
                    <style>
                        body { font-family: Arial, sans-serif; background: #f4f6f9; margin: 0; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
                        .card { background: #fff; border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,0.08); max-width: 520px; width: 90%; padding: 32px; text-align: center; }
                        .badge { display: inline-block; padding: 6px 12px; border-radius: 999px; background: #e8f7ee; color: #1d7b46; font-weight: 600; }
                        h1 { color: #1f2d3d; margin-top: 18px; }
                        p { color: #53627a; line-height: 1.6; }
                    </style>
                </head>
                <body>
                    <div class='card'>
                        <div class='badge'>Success</div>
                        <h1>License activated successfully</h1>
                        <p>Your License is now active and ready to use.</p>
                        <a href='https://api.almaxcloud.com/api/v1/license/actication/{$license->key}'> Click here to Continue</a>
                    </div>
                </body>
                </html>",
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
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
