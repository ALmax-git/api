<?php

namespace App\Http\Controllers;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Enums\WalletAssetStatus;
use App\Models\Asset;
use App\Models\Transaction;
use App\Models\TransactionHistory;
use App\Models\Wallet;
use App\Models\WalletAsset;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaystackController extends Controller
{
    public function paystack_fund_wallet(Request $request, $action = ''): Mixed
    {
        $request->validate(
            [
                'amount'                        => 'required|numeric|min:1',
                'wallet_address'                     => 'required|string',
            ]
        );

        $secretKey = config('services.paystack.secret_key');
        $wallet = Wallet::where('address', $request->wallet_address)->first(); // or by wallet_id
        if (! $wallet) {
            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['success' => false, 'message' => 'Wallet not found.'], 404)
                : redirect()->back()->with('error', 'Invalid context parameter definitions.');
        }
        $amount = $request->amount;
        if (!$wallet) {
            return redirect()->back()->with('error', 'Invalid context parameter definitions.');
        }

        $tx_ref  = generate_tx_ref();
        $callbackUrl = "https://api.almaxcloud.com/api/v1/payments/callback/paystack/{$tx_ref}/" . $action;

        $amountInKobo = (int) round(((float) $amount) * 100);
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

            DB::transaction(function () use ($wallet, $request, $tx_ref) {
                $wallet->history()->create([
                    'amount'      => $request->amount,
                    'tx_ref'      => $tx_ref,
                    'status'      => TransactionStatus::PENDING->value,
                    'type'        => TransactionType::DEPOSIT->value,
                    'description' => "Funding wallet",
                ]);
            });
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
        if ($request->has('no_redirect')) {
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
        $reference = $request->query('reference')
            ?? $request->query('trxref')
            ?? $tx_ref;

        $transaction_history = TransactionHistory::where('tx_ref', $tx_ref)->first();
        if (! $reference) {
            return response()->json([
                'success' => false,
                'message' => 'Missing payment reference.',
            ], 400);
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

        $data = $body['data'] ?? [];
        $paystackStatus = $data['status'] ?? 'failed';
        $paidAmount = isset($data['amount']) ? ((float) $data['amount']) / 100 : 0.0;

        if ($paystackStatus != 'failed' && $paidAmount > 0.0) {
            $this->processSuccessfulPayment($transaction_history, $paidAmount);
        } else {
            return response()->json([
                'success' => false,
                'message' => $body['message'] ?? 'Payment verification failed.',
            ], 422);
        }
    }
    protected function processSuccessfulPayment(TransactionHistory $history, float|int $amount_settled)
    {
        $walletId = $history->wallet_id;

        if (in_array($history->status, ['completed', 'successful', TransactionStatus::SUCCESS->value])) {
            return redirect()->away('https://almaxcloud.com')->with('info', 'This transaction has already been processed.');
        }

        $wallet = Wallet::with(['assets' => function ($query) {
            $query->whereHas('asset', fn($q) => $q->where('code', 'NGN'));
        }])->findOrFail($walletId);

        DB::beginTransaction();
        try {
            $exchangeRateData = system_exchange_rate('NGN', 'NGN', $amount_settled);
            $fee              = $exchangeRateData['fee'] ?? 0;

            $history->status = TransactionStatus::SUCCESS->value;
            $history->save();

            $_wallet = Wallet::with(['assets' => function ($query) {
                $query->whereHas('asset', fn($q) => $q->where('code', 'NGN'));
            }])->findOrFail(1);

            $_wallet_asset = $this->getOrCreateWalletAsset($_wallet, 'NGN');
            $_wallet_asset = WalletAsset::where('id', $_wallet_asset->id)->lockForUpdate()->first();

            $_wallet_asset->balance += $amount_settled;
            $_wallet_asset->save();

            $payload = [
                'amount'      => $amount_settled,
                'tx_ref'      => $history->tx_ref,
                'status'      => TransactionStatus::SUCCESS->value,
                'type'        => TransactionType::DEPOSIT->value,
                'description' => "Credit to wallet Address: {$wallet->address}",
            ];

            Transaction::create([
                'wallet_id'    => $_wallet->id,
                '_wallet_id'   => $wallet->id,
                'asset_id'     => $_wallet_asset->asset_id,
                'from_address' => $wallet->address,
                'to_address'   => $_wallet->address,
                'status'       => TransactionStatus::SUCCESS->value,
                'tx_ref'       => $history->tx_ref,
                'hash'         => Transaction::NewHash($payload),
                'description'  => "Wallet DEPOSIT: {$wallet->address} via {$_wallet->address}",
                'type'         => TransactionType::DEPOSIT->value,
                'amount'       => $amount_settled,
                'network_fee'  => $fee,
                'prev_hash'    => Transaction::last_hash(),
                'metadata'     => [
                    'status'  => 'success',
                    'gateway' => 'Flutterwave',
                    'Action'  => 'Wallet Funding',
                ],
            ]);

            $this->credit_wallet($wallet, $amount_settled, 'NGN', $_wallet, $fee);

            DB::commit();
            return response()->json([
                'success' => true,
                'tx_re'     => $history->tx_ref,
                'message' =>  'Payment verification successfull.',
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error processing balancing operations trace:', ['error' => $e->getMessage(), 'tx_ref' => $history->tx_ref]);
            return response()->json([
                'success' => false,
                'tx_re'     => $history->tx_ref,
                'message' =>  'Payment verification failed.',
            ], 500);
        }
    }
    protected function credit_wallet(Wallet $wallet, float $amount, string $currencySign, Wallet $_wallet, float $fee)
    {
        if (!$_wallet) {
            throw new Exception('Source tracking instance node configuration undefined.');
        }

        $walletAsset      = $this->getOrCreateWalletAsset($wallet, $currencySign);
        $_walletAsset     = $this->getOrCreateWalletAsset($_wallet, $currencySign);
        $fee_wallet_asset = $this->getOrCreateWalletAsset(Wallet::find(1), 'FD');

        $walletAsset      = WalletAsset::where('id', $walletAsset->id)->lockForUpdate()->first();
        $_walletAsset     = WalletAsset::where('id', $_walletAsset->id)->lockForUpdate()->first();
        $fee_wallet_asset = WalletAsset::where('id', $fee_wallet_asset->id)->lockForUpdate()->first();

        if ($walletAsset->status->value !== WalletAssetStatus::ACTIVE->value || $_walletAsset->status->value !== WalletAssetStatus::ACTIVE->value) {
            throw new Exception('Wallet asset state configuration is inactive.');
        }

        if ($fee <= 0) {
            $asset = Asset::where('code', $currencySign)->first();
            if ($asset && $asset->network_fee !== null && $asset->network_fee > 0) {
                $fee    = $asset->network_fee;
                $amount = $amount - $fee;
            }
        } else {
            $amount = $amount - $fee;
        }

        $payload = [
            'amount'      => $amount,
            'tx_ref'      => generate_tx_ref(),
            'status'      => TransactionStatus::SUCCESS->value,
            'type'        => TransactionType::DEPOSIT->value,
            'description' => "Credit to wallet Address: {$wallet->address}",
        ];

        $_wallet->history()->create($payload);

        Transaction::create([
            'wallet_id'    => $wallet->id,
            '_wallet_id'   => $_wallet->id,
            'asset_id'     => $walletAsset->asset_id,
            'from_address' => $wallet->address,
            'to_address'   => $_wallet->address,
            'status'       => TransactionStatus::SUCCESS->value,
            'tx_ref'       => $payload['tx_ref'],
            'hash'         => Transaction::NewHash($payload),
            'description'  => "Credit to wallet ID: {$wallet->address}",
            'type'         => TransactionType::DEPOSIT->value,
            'amount'       => $amount,
            'network_fee'  => $fee,
            'prev_hash'    => Transaction::last_hash(),
        ]);

        $walletAsset->balance  += $amount;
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

        if (!$walletAsset) {
            $asset       = Asset::where('code', $currencySign)->firstOrFail();
            $walletAsset = $wallet->assets()->create([
                'asset_id'        => $asset->id,
                'balance'         => 0,
                'address'         => generate_wallet_address($wallet->user->id ?? 1),
                'locked_balance'  => 0,
                'pending_balance' => 0,
                'status'          => WalletAssetStatus::ACTIVE->value,
            ]);
        }

        return $walletAsset;
    }
}
