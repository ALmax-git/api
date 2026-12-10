<?php

namespace App\Http\Controllers;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Asset;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\TxContract;
use App\Models\XApp;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LicenseController extends Controller
{

    public function redirectToPaystack(Request $request, string $tx)
    {
        DB::beginTransaction();
        $transction = Transaction::where('tx_ref', $tx)->first();
        $txContract = TxContract::where('tx_ref', $transction->id)->first();

        if (! $txContract) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'License transaction reference not found.',
            ], 404);
        }

        $user = $request->user() ?? $txContract->initiator;
        $email = $user?->email;

        if (! $email) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Customer email is required for Paystack checkout.',
            ], 422);
        }

        // Paystack expects amount in kobo (NGN * 100)
        $amountInKobo = (int) round(((float) $txContract->amount) * 100);

        if ($amountInKobo <= 0) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Invalid contract amount for checkout.',
            ], 422);
        }

        $callbackUrl = url("/api/v1/paystack/callback/{$tx}");
        $secretKey = config('services.paystack.secret_key');
        $tx_ref = generate_tx_ref();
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
            Log::alert('init paystack', []);
            $response = Http::withToken($secretKey)
                ->acceptJson()
                ->post('https://api.paystack.co/transaction/initialize', [
                    'email' => $email,
                    'amount' => $amountInKobo,
                    'reference' => $txContract->tx_ref,
                    'callback_url' => $callbackUrl,
                    'metadata' => [
                        'tx_ref' => $$tx_ref,
                        '_tx_ref' => $txContract->tx_ref,
                        'tx_contract_id' => $txContract->id,
                        'user_id' => $user?->id,
                        'callback_url' => $callbackUrl,
                    ],
                ]);
            Log::alert('init paystack', [$response]);
        } catch (ConnectionException $e) {

            Log::alert('init paystack', [$e]);
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Unable to reach Paystack checkout service.',
            ], 502);
        }

        $body = $response->json();

        if (! $response->successful() || empty($body['status']) || empty($body['data']['authorization_url'])) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $body['message'] ?? 'Failed to initialize Paystack checkout.',
            ], 422);
        }

        $checkoutUrl = $body['data']['authorization_url'];


        Log::alert('inited paystack', []);
        $transction->wallet->history()->create([
            'amount'      => $transction->amount,
            'tx_ref'      => $transction->tx_ref,
            'status'      => TransactionStatus::PENDING->value,
            'type'        => TransactionType::DEPOSIT->value,
            'description' => "Funding wallet",
        ]);

        Log::alert('init paystack', [$transction]);
        DB::commit();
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
}
