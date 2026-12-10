<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Order;
use App\Models\TxContract;
use App\Models\XApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LicenseController extends Controller
{

    public function buy_license(Request $request, string $uuid, string $namespace, string $license_type, string $currency = 'NGN')
    {

        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated.',
            ], 401);
        }
        $client = Client::find(get_id($uuid, 'client'));
        if (!$client) {
            return response()->json([
                'success' => false,
                'message' => 'Store not found.' . $uuid

            ], 404);
        }


        $xapp = XApp::where('name', $namespace)->first();

        if (!$xapp) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid namespace.',
                'data' => ['xnamespace' => $namespace],
            ], 419);
        }

        $tx = generate_tx_ref();
        $user_id = make_uuid($user->id, 'user');
        $client_id = make_uuid($client->id, 'client');
        $message = "License purchase initiated by {$user->name} (@{$user_id}), client: {$client->name} (~{$client_id}), namespace: {$namespace}, license type: {$license_type}";



        DB::beginTransaction();
        try {
            $contract = new Contract();

            // $contract                   = new TxContract();
            // $contract->tx_ref           = $tx;
            // $contract->_tx_ref          = null;
            // $contract->model            = 'xapp';
            // $contract->model_id         = $xapp->id;
            // $contract->wallet_id        = $client->wallet->id;
            // $contract->_wallet_id       = Client::find(1)->wallet->id; // System wallet
            // $contract->asset_id         = Asset::where('code', $currency)->first()->id;
            // $contract->initiator_id     = $user->id;
            // $contract->counterparty_id  = $xapp->developer->user->id;
            // $contract->hash             = ;
            // $contract->amount = null;
            // $contract->description = null;
            // $contract->contract_type = null;
            // $contract->status = null;
            // $contract->deal_end_at = null;
            // $contract->on_deal_auto_end = null;
            // $contract->final_action = null;
            // $contract->requires_verification = null;
            // $contract->system_signature = null;
            // $contract->conditions = null;
            // $contract->verified = null;
            // $contract->events_log = null;
            // $contract->save();
        } catch (\Throwable $th) {
            //throw $th;
        }
    }
}
