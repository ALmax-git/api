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

    private array $core_x_features = [
        'xpos' => [
            'name'              => 'XPOS',
            'id'                => 1,
            'namespace'         => 'com.almaxcloud.xpos',
            'price'             => 2000, //monthly subscription in NGN
            'description'       => 'Process in-store sales and digital transactions smoothly across checkout registers and handheld terminals with instant receipt generation..',
            'features'          => [
                'In Store Sales',
                'Customer Management',
                'Multi-Store Support',
                'Offline Mode',
            ]
        ],
        'website' => [
            'name'              => 'Website Builder',
            'id'                => 2,
            'namespace'         => 'com.almaxcloud.website',
            'price'             => 5000, //monthly subscription in NGN
            'description'       => 'Get a professional online presence with a fully responsive website and integrated well functionality.',
            'features'          => [
                'Drag-and-Drop Editor',
                'Responsive Templates',
                'SEO Tools',
                'E-commerce Support',
            ]
        ],
        'android_app' => [
            'name'              => 'Android App Builder',
            'id'                => 3,
            'namespace'         => 'com.almaxcloud.android_app',
            'price'             => 4000, //monthly subscription in NGN
            'description'       => 'Get a native Android app for your business with ease, complete with push notifications and app store deployment.',
            'features'          => [
                'Native Android App',
                'Push Notifications',
                'App Store Deployment',
                'Customizable UI',
            ]
        ],
        'corex' => [
            'name'              => 'CoreX',
            'id'                => 4,
            'namespace'         => 'com.almaxcloud.corex',
            'price'             => 3000, //monthly subscription in NGN
            'description'       => 'A comprehensive suite of tools for managing your business operations, including staffs, role, and .',
            'features'          => [
                'Inventory Management',
                'Sales Tracking',
                'Customer Relationship Management',
                'Analytics and Reporting',
            ]
        ],
    ];
    public function buy_license(Request $request, string $uuid, string $namespace, mixed $payload, string $currency = 'NGN')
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
        $message = "License purchase initiated by {$user->name} (@{$user_id}), client: {$client->name} (~{$client_id}), namespace: {$namespace}";



        DB::beginTransaction();
        try {
            $contract = new Contract();
            $contract->client_id = $client->id;
            $contract->user_id = $user->id;
            $contract->description = null;
            $contract->title = 'Purchase License';
            $contract->requires_verification = true;
            $contract->verified = false;
            $contract->conditions = [];

            $contract->conditions[] = [
                'type' => 'license_purchase',
                'namespace' => $namespace,
                // 'license_type' => $license_type,
                'currency' => $currency,
                'amount' => 0,
            ];
            $contract->events_log = null;
            $contract->system_signature = null;
            $contract->status = null;
            $contract->save();
        } catch (\Throwable $th) {
            //throw $th;
        }
    }
}
