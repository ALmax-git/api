<?php

use App\Http\Controllers\AccountsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\BotNetController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\FileSystemController;
use App\Http\Controllers\FundController;
use App\Http\Controllers\LicenseController;
use App\Http\Controllers\OsintController;
use App\Http\Controllers\PaystackController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RealtorController;
use App\Http\Controllers\ResolveController;
use App\Http\Controllers\RoleBaseController;
use App\Http\Controllers\SalesController;
use App\Http\Middleware\EnsureTokenIsValid;
use App\Models\User;
use Livewire\Attributes\Reactive;

Route::prefix('v1/')->group(function () {
    Route::get('/license/activate/{tx}', [LicenseController::class, 'pay_license_activation_with_paystack'])->name('license.activate');
    Route::get('/license/activation/with/paystack/callback/{tx}/{tx_ref}', [LicenseController::class, 'license_activation_with_paystack'])->name('license.activation');
    Route::get('/license/actication/{license}', [LicenseController::class, 'activate_license'])->name('license.activate_license');

    Route::get('applications/{namespace}/service', [ApplicationController::class, 'services']);

    Route::post('/contract/new', [ContractController::class, 'store']);
    Route::post('/contract/promise', [ContractController::class, 'promise']);

    Route::get('/payments/callback/paystack/{tx_ref}/{action?}', [PaystackController::class, 'paystack_fund_callback'])->name('paystack.paystack_fund_callback');
    Route::post('/payments/paystack/init', [PaystackController::class, 'paystack_fund_wallet'])->name('paystack.paystack_fund_wallet');

    Route::prefix('botnet')->group(function () {
        Route::get('/payload/{device_key}', [BotNetController::class, 'payload']);

        Route::get('/bots/{bot}/pairing-status', [BotNetController::class, 'status'])->name('api.v1.bots.pairing-status');
        Route::get('/xguard/{device_key}', [BotNetController::class, 'xguard']);
        Route::get('/device/commands/{device_key}', [BotNetController::class, 'commands']);

        Route::post('/device/ping/{device_key}', [BotNetController::class, 'heartbeat']);
        Route::post('/device/pairing/{device_key}', [BotNetController::class, 'init_pairing']);
        Route::post('/device/command-executed/{device_key}', [BotNetController::class, 'commandExecuted']);
        Route::post('/device/event/{device_key}', [BotNetController::class, 'event']);
    });
    Route::post('apps/data/{xnamespace}', [AuthController::class, 'app_data']);
    Route::get('geo/all', [BotNetController::class, 'get_geo']);
    // Public routes (throttled against brute force)
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('app/boot/{xnamespace}', [AuthController::class, 'boot_xapp']);
        Route::post('auth/login', [AuthController::class, 'login']);
        Route::post('auth/register', [AuthController::class, 'register_user'])->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('engine/resolve', [AuthController::class, 'resolve']);
        Route::POST('auth/register-device', [AuthController::class, 'register_device']);
        Route::get('device/email/activate/{device_key}', [AuthController::class, 'email_device_activation']);
        Route::POST('auth/device-activation', [AuthController::class, 'device_activation']);
        Route::post('client/store/{uuid}/devices/safecode', [BotNetController::class, 'store_find_bot']);
        Route::post('resolve/profile', [AccountsController::class, 'resoleve_profile']);
        Route::post('resolve/client/profile', [AccountsController::class, 'resoleve_client_profile']);
    });

    Route::post('products/store/{uuid}/all', [ProductController::class, 'get_my_products']);
    // Protected routes requiring a valid Sanctum Bearer token
    Route::middleware('auth:sanctum')->group(function () {


        Route::post('applications/{namespace}/activation', [ApplicationController::class, 'activation']);
        Route::post('applications/membership/new/{uuid}', [AccountsController::class, 'join_circle'])->withoutMiddleware(EnsureTokenIsValid::class);

        Route::post('auth/me', [AuthController::class, 'me']);
        Route::post('auth/user/profile', [AuthController::class, 'profile'])->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/create', [AuthController::class, 'create_user_pin'])->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/pin', [AuthController::class, 'verify_user_pin'])->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/password', [AuthController::class, 'verify_user_password'])->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/otp', [AuthController::class, 'verify_user_otp'])->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/verify', [AuthController::class, 'request_user_otp'])->withoutMiddleware(EnsureTokenIsValid::class);

        Route::post('products/upload/media/{uuid}', [ProductController::class, 'upload_product_media']);
        Route::post('products/get/all', [ProductController::class, 'get_all_products']);
        Route::post('products/save/{uuid}', [ProductController::class, 'save_products']);
        Route::post('products/find/{uuid}', [ProductController::class, 'find_product']);
        Route::post('products/delete/{uuid}', [ProductController::class, 'delete_product']);

        Route::post('client/public/index.json', [OsintController::class, 'xsearch_index_data']);

        Route::post('client/store/journals/{uuid}/all', [FundController::class, 'journals_all']);
        Route::post('client/store/sales/{uuid}/all', [SalesController::class, 'store_sales']);
        Route::post('client/store/procurement/new', [SalesController::class, 'new_procurement']);
        Route::post('client/store/procurement/load', [SalesController::class, 'load_procurement']);
        Route::post('client/staffs/{uuid}/all', [AccountsController::class, 'store_staffs']);

        Route::post('client/store/{uuid}/roles/get', [RoleBaseController::class, 'get_client_role']);
        Route::post('client/store/{uuid}/roles/permission/all', [RoleBaseController::class, 'get_all_permission_role']);
        Route::post('client/store/{uuid}/roles/add', [RoleBaseController::class, 'create_client_role']);
        Route::post('client/store/{uuid}/roles/remove', [RoleBaseController::class, 'remove_client_role']);
        Route::post('client/store/{uuid}/roles/permission/add', [RoleBaseController::class, 'create_client_permission']);
        Route::post('client/store/{uuid}/roles/permission/remove', [RoleBaseController::class, 'remove_client_permission']);
        Route::post('client/store/{uuid}/roles/add/user_role', [RoleBaseController::class, 'add_user_role']);
        Route::post('client/store/{uuid}/roles/remove/user_role', [RoleBaseController::class, 'remove_user_role']);

        Route::post('client/store/{uuid}/devices/create', [BotNetController::class, 'create_device']);
        Route::post('client/store/{uuid}/devices/all', [BotNetController::class, 'store_devices']);
        Route::post('client/store/devices/toggle/{device_id}/{payload_id}', [BotNetController::class, 'toggle_payload']);


        Route::get('auth/verify', [AuthController::class, 'verifyToken']); // Quick ping for X-POS connection checks
        Route::get('auth/devices', [AuthController::class, 'activeDevices']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::delete('auth/devices/{tokenId}', [AuthController::class, 'revokeDevice']);
        Route::post('auth/logout-all', [AuthController::class, 'logoutAll']);
        Route::post('user/new_signature', [FileSystemController::class, 'new_signature']);
        Route::post('user/new_signature/email', [FileSystemController::class, 'new_signature_email']);
        Route::get('products/all', [AuthController::class, 'getProducts']);
        Route::get('staffs/all', [AuthController::class, 'getStaffs']);
        Route::get('resolve/{model}/{uuid}', [ResolveController::class, 'show']);
        Route::POST('new-sale', [SalesController::class, 'sale_new'])->name('sale_new');
        Route::get('sales/{token}', [SalesController::class, 'sales'])->name('account.sales');


        Route::post('realtor/client/upload/media', [RealtorController::class, 'upload_client_media'])->name('realtor.client.upload');
        Route::post('realtor/client/save', [RealtorController::class, 'save_client'])->name('realtor.client.save');
        Route::get('realtor/rsa/{user}', function ($user) {
            $user = User::find(get_id(urldecode($user), 'user'));
            if ($user) {
                return view('api.resolve.rsa', [
                    'user' => $user,
                ]);
            } else {
                return 'Record Not Found';
            }
        })->name('api.v1.realtor.rsa');

        Route::get('realtor/pfa/{user}', function ($user) {
            $user = User::find(get_id(urldecode($user), 'user'));
            if ($user) {
                return view('api.resolve.pfa_galary', [
                    'user' => $user,
                ]);
            } else {
                return 'Record Not Found';
            }
        })->name('api.v1.realtor.pfa');
    });
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
