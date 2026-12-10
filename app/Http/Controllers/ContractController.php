<?php

namespace App\Http\Controllers;

use App\Models\TxContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ContractController extends Controller
{
    public function promise(Request $request)
    {
        $request->validate([
            'contract_id' => 'required|exists:tx_contracts,id',
        ]);

        $contract = TxContract::findOrFail(get_id($request->contract_id, 'contract'));

        if ($contract->status !== 'pending') {
            return response()->json(['message' => 'Contract is no longer payable.'], 422);
        }

        // Generate a tamper-proof hash tied to this contract
        $hash = hash_hmac('sha256', $contract->id . '|' . $contract->tx_ref, config('app.key'));

        // Save signature if not already set
        if (!$contract->system_signature) {
            $contract->update(['system_signature' => $hash]);
        }

        $callbackUrl = route('paystack.callback', [
            'contract_id' => $contract->id,
            'hash'        => $hash,
        ]);

        // Initialize Paystack server-side so amount cannot be spoofed
        $paystackResponse = Http::withToken(config('services.paystack.secret_key'))
            ->post('https://api.paystack.co/transaction/initialize', [
                'email'        => $request->user()?->email ?? 'billing@almaxcloud.com',
                'amount'       => (int) round($contract->amount * 100), // Convert NGN to Kobo
                'reference'    => $contract->tx_ref,
                'callback_url' => $callbackUrl,
                'metadata'     => [
                    'contract_id'   => $contract->id,
                    'hash'          => $hash,
                    'contract_type' => $contract->contract_type,
                    'cancel_action' => $callbackUrl . '&status=cancelled',
                ],
            ]);

        if (!$paystackResponse->successful()) {
            return response()->json(['message' => 'Paystack initialization failed.'], 502);
        }

        return response()->json([
            'contract_id'       => $contract->id,
            'tx_ref'            => $contract->tx_ref,
            'hash'              => $hash,
            'amount_kobo'       => (int) round($contract->amount * 100),
            'email'             => $request->user()?->email ?? 'billing@almaxcloud.com',
            'authorization_url' => $paystackResponse->json('data.authorization_url'),
            'access_code'       => $paystackResponse->json('data.access_code'),
            'callback_url'      => $callbackUrl,
        ]);
    }
}
