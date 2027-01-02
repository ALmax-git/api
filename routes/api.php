<?php

use App\Http\Controllers\AccountsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CoreXBrowserSessionController;
use App\Http\Controllers\Api\V1\OAuthApplicationController;
use App\Http\Controllers\Api\V1\OAuthUserInfoController;
use App\Http\Controllers\Api\V1\OsAccountAddressController;
use App\Http\Controllers\Api\V1\OsAppController;
use App\Http\Controllers\Api\V1\OsCalendarController;
use App\Http\Controllers\Api\V1\OsCircleController;
use App\Http\Controllers\Api\V1\OsCollectorController;
use App\Http\Controllers\Api\V1\OsConnectController;
use App\Http\Controllers\Api\V1\OsConnectPublicChannelController;
use App\Http\Controllers\Api\V1\OsFileMountController;
use App\Http\Controllers\Api\V1\OsFileShareLinkController;
use App\Http\Controllers\Api\V1\OsFileSystemController;
use App\Http\Controllers\Api\V1\OsGoogleDriveController;
use App\Http\Controllers\Api\V1\OsKycController;
use App\Http\Controllers\Api\V1\OsPosController;
use App\Http\Controllers\Api\V1\OsPublicStorefrontController;
use App\Http\Controllers\Api\V1\OsReferenceController;
use App\Http\Controllers\Api\V1\OsStoreCartController;
use App\Http\Controllers\Api\V1\OsStoreController;
use App\Http\Controllers\Api\V1\OsSystemAccessController;
use App\Http\Controllers\Api\V1\OsSystemAdminController;
use App\Http\Controllers\Api\V1\OsTaskController;
use App\Http\Controllers\Api\V1\OsWalletAirdropController;
use App\Http\Controllers\Api\V1\OsWalletController;
use App\Http\Controllers\Api\V1\OsWalletFundingController;
use App\Http\Controllers\Api\V1\SetupController;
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
use App\Http\Middleware\EnsureXAppInstalled;
use App\Http\Middleware\EnsureXConnectLicense;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/')->group(function () {
    Route::get('/license/activate/{tx}', [LicenseController::class, 'pay_license_activation_with_paystack'])->name('license.activate');
    Route::get('/license/activation/with/paystack/callback/{tx}/{tx_ref}', [LicenseController::class, 'license_activation_with_paystack'])->name('license.activation');
    Route::get('/license/actication/{license}', [LicenseController::class, 'activate_license'])->name('license.activate_license');

    Route::get('applications/{namespace}/service', [ApplicationController::class, 'services']);

    Route::post('/contract/new', [ContractController::class, 'store']);
    Route::post('/contract/promise', [ContractController::class, 'promise']);

    Route::get('/payments/callback/paystack/{tx_ref}/{action?}', [PaystackController::class, 'paystack_fund_callback'])->name('paystack.paystack_fund_callback');
    Route::post('/payments/paystack/init', [PaystackController::class, 'paystack_fund_wallet'])
        ->middleware('auth:sanctum')
        ->name('paystack.paystack_fund_wallet');
    Route::get('/payments/callback/paystack-window/{tx_ref}/{action?}', [PaystackController::class, 'paystack_fund_window_callback'])
        ->middleware('throttle:30,1')
        ->name('paystack.paystack_fund_window_callback');
    Route::post('/payments/paystack/webhook', [PaystackController::class, 'paystack_webhook'])
        ->middleware('throttle:60,1')
        ->name('paystack.paystack_webhook');

    Route::get('os/wallet/funding/{reference}/paystack/callback', [OsWalletFundingController::class, 'callback'])
        ->middleware('throttle:30,1')
        ->name('os.wallet.funding.paystack.callback');
    Route::get('os/wallet/funding/{reference}/paystack/return', [OsWalletFundingController::class, 'browserReturn'])
        ->middleware('throttle:30,1')
        ->name('os.wallet.funding.paystack.return');
    Route::post('os/wallet/funding/paystack/webhook', [OsWalletFundingController::class, 'webhook'])
        ->middleware('throttle:60,1')
        ->name('os.wallet.funding.paystack.webhook');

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
    Route::middleware('throttle:30,1')->group(function () {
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

    Route::middleware(['auth:passport', 'throttle:60,1'])->prefix('oauth')->group(function () {
        Route::get('userinfo', OAuthUserInfoController::class)->name('oauth.userinfo');
        Route::post('revoke', [OAuthUserInfoController::class, 'revoke'])->name('oauth.revoke');
    });

    Route::get('os/kyc/email/verify/{user}/{hash}', [OsKycController::class, 'verifyEmail'])
        ->whereNumber('user')
        ->where('hash', '[a-f0-9]{40}')
        ->middleware(['signed:relative', 'throttle:30,1'])
        ->name('api.v1.os.kyc.email.verify');

    Route::get('os/files/share/{token}', [OsFileShareLinkController::class, 'download'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:30,1')
        ->withoutMiddleware(['auth:sanctum', EnsureTokenIsValid::class])
        ->name('api.v1.os.files.share.download');

    Route::get('os/files/google/callback', [OsGoogleDriveController::class, 'callback'])
        ->middleware('throttle:30,1')
        ->withoutMiddleware(['auth:sanctum', EnsureTokenIsValid::class])
        ->name('api.v1.os.files.google.callback');

    Route::prefix('storefront')->middleware('throttle:60,1')->group(function (): void {
        Route::get('catalog', [OsPublicStorefrontController::class, 'catalog'])
            ->withoutMiddleware(['auth:sanctum', EnsureTokenIsValid::class])
            ->name('api.v1.storefront.catalog');
        Route::post('checkout', [OsPublicStorefrontController::class, 'checkout'])
            ->middleware('throttle:12,1')
            ->withoutMiddleware(['auth:sanctum', EnsureTokenIsValid::class])
            ->name('api.v1.storefront.checkout');
        Route::post('verify', [OsPublicStorefrontController::class, 'verify'])
            ->middleware('throttle:20,1')
            ->withoutMiddleware(['auth:sanctum', EnsureTokenIsValid::class])
            ->name('api.v1.storefront.verify');
        Route::get('paystack/callback/{reference}', [OsPublicStorefrontController::class, 'callback'])
            ->where('reference', '[A-Za-z0-9_-]{8,100}')
            ->middleware('throttle:30,1')
            ->withoutMiddleware(['auth:sanctum', EnsureTokenIsValid::class])
            ->name('api.v1.storefront.paystack.callback');
        Route::post('paystack/webhook', [OsPublicStorefrontController::class, 'webhook'])
            ->middleware('throttle:60,1')
            ->withoutMiddleware(['auth:sanctum', EnsureTokenIsValid::class])
            ->name('api.v1.storefront.paystack.webhook');
    });

    Route::post('products/store/{uuid}/all', [ProductController::class, 'get_my_products']);

    Route::prefix('os/connect/public')->middleware('throttle:30,1')->group(function () {
        Route::post('channels', [OsConnectPublicChannelController::class, 'openChannel'])
            ->middleware('throttle:30,1');
        Route::post('messages', [OsConnectPublicChannelController::class, 'sendMessage']);
    });

    Route::middleware('auth:sanctum')->group(function () {

        Route::post('applications/{namespace}/activation', [ApplicationController::class, 'activation']);
        Route::post('applications/membership/new/{uuid}', [AccountsController::class, 'join_circle'])->withoutMiddleware(EnsureTokenIsValid::class);

        Route::prefix('os/system')->group(function () {
            Route::get('kyc', [OsKycController::class, 'adminIndex'])->middleware('throttle:60,1');
            Route::get('kyc/users', [OsKycController::class, 'manualReviewUsers'])->middleware('throttle:60,1');
            Route::get('kyc/users/resolve', [OsKycController::class, 'resolveManualReviewUser'])->middleware('throttle:60,1');
            Route::put('kyc/users/{identifier}/manual-review', [OsKycController::class, 'approveUserManually'])
                ->middleware('throttle:30,1');
            Route::put('kyc/{application}', [OsKycController::class, 'review'])
                ->whereNumber('application')
                ->middleware('throttle:30,1');
            Route::get('kyc/{application}/documents/{side}', [OsKycController::class, 'downloadDocument'])
                ->whereNumber('application')
                ->middleware('throttle:30,1');
            Route::get('circles', [OsCircleController::class, 'adminIndex'])->middleware('throttle:60,1');
            Route::post('circles', [OsCircleController::class, 'store'])->middleware('throttle:20,1');
            Route::put('circles/{circle}', [OsCircleController::class, 'update'])->whereNumber('circle')->middleware('throttle:30,1');
            Route::get('circles/{circle}/members', [OsCircleController::class, 'members'])->whereNumber('circle');
            Route::post('circles/{circle}/members', [OsCircleController::class, 'addMember'])->whereNumber('circle')->middleware('throttle:30,1');
            Route::post('circles/{circle}/subcircles', [OsCircleController::class, 'storeSubcircle'])
                ->whereNumber('circle')
                ->middleware('throttle:20,1');
            Route::post('circles/{circle}/members/bulk-remove', [OsCircleController::class, 'bulkRemoveMembers'])
                ->whereNumber('circle')
                ->middleware('throttle:20,1');
            Route::put('circles/{circle}/members/{membership}', [OsCircleController::class, 'updateMember'])
                ->whereNumber('circle')
                ->whereNumber('membership')
                ->middleware('throttle:30,1');
            Route::delete('circles/{circle}/members/{membership}', [OsCircleController::class, 'removeMember'])
                ->whereNumber('circle')
                ->whereNumber('membership');
            Route::get('client-options', [OsSystemAdminController::class, 'clientOptions'])->middleware('throttle:60,1');
            Route::get('access-catalog', [OsSystemAccessController::class, 'accessCatalog'])->middleware('throttle:60,1');
            Route::post('features', [OsSystemAccessController::class, 'storeFeature'])->middleware('throttle:20,1');
            Route::put('features/{feature}', [OsSystemAccessController::class, 'updateFeature'])->whereNumber('feature')->middleware('throttle:30,1');
            Route::post('permissions', [OsSystemAccessController::class, 'storePermission'])->middleware('throttle:20,1');
            Route::put('permissions/{permission}', [OsSystemAccessController::class, 'updatePermission'])->whereNumber('permission')->middleware('throttle:30,1');
            Route::get('clients/{client}/roles', [OsSystemAccessController::class, 'clientRoles'])->whereNumber('client')->middleware('throttle:60,1');
            Route::post('clients/{client}/roles', [OsSystemAccessController::class, 'storeClientRole'])->whereNumber('client')->middleware('throttle:20,1');
            Route::put('clients/{client}/roles/{role}', [OsSystemAccessController::class, 'updateClientRole'])
                ->whereNumber('client')
                ->whereNumber('role')
                ->middleware('throttle:30,1');
            Route::get('clients/{client}/staff-access', [OsSystemAccessController::class, 'clientStaffAccess'])
                ->whereNumber('client')
                ->middleware('throttle:60,1');
            Route::put('clients/{client}/staff-access/{user}', [OsSystemAccessController::class, 'updateClientStaffRoles'])
                ->whereNumber('client')
                ->whereNumber('user')
                ->middleware('throttle:30,1');
            Route::get('clients', [OsSystemAdminController::class, 'clients'])->middleware('throttle:60,1');
            Route::put('clients/{client}', [OsSystemAdminController::class, 'updateClient'])->whereNumber('client')->middleware('throttle:30,1');
            Route::post('clients/{client}/licenses', [OsSystemAdminController::class, 'issueClientLicense'])->whereNumber('client')->middleware('throttle:30,1');
            Route::get('clients/{client}/apps', [OsSystemAdminController::class, 'clientApps'])->whereNumber('client')->middleware('throttle:60,1');
            Route::put('clients/{client}/apps', [OsSystemAdminController::class, 'updateClientApps'])->whereNumber('client')->middleware('throttle:30,1');
            Route::get('developers', [OsSystemAdminController::class, 'developers'])->middleware('throttle:60,1');
            Route::put('developers/{developer}', [OsSystemAdminController::class, 'updateDeveloper'])->whereNumber('developer')->middleware('throttle:30,1');
            Route::get('apps', [OsSystemAdminController::class, 'apps'])->middleware('throttle:60,1');
            Route::put('apps/{app}', [OsSystemAdminController::class, 'updateApp'])->whereNumber('app')->middleware('throttle:30,1');
            Route::get('domains', [OsSystemAdminController::class, 'domains'])->middleware('throttle:60,1');
            Route::post('domains', [OsSystemAdminController::class, 'storeDomain'])->middleware('throttle:20,1');
            Route::put('domains/{domain}', [OsSystemAdminController::class, 'updateDomain'])->whereNumber('domain')->middleware('throttle:30,1');
            Route::get('users', [OsSystemAdminController::class, 'users'])->middleware('throttle:60,1');
            Route::put('users/{user}/status', [OsSystemAdminController::class, 'updateUserStatus'])->whereNumber('user')->middleware('throttle:30,1');
            Route::put('users/{user}/pre-kyc', [OsSystemAdminController::class, 'reviewPreKyc'])->whereNumber('user')->middleware('throttle:30,1');
        });

        Route::prefix('os/apps')->group(function () {
            Route::get('bootstrap', [OsAppController::class, 'bootstrap']);
            Route::delete('{appId}/installation', [OsAppController::class, 'uninstall'])
                ->whereNumber('appId')
                ->middleware('throttle:30,1');
            Route::post('consent', [OsAppController::class, 'acceptConsent'])->middleware('throttle:20,1');
        });

        Route::prefix('os/browser')
            ->middleware(EnsureXAppInstalled::class.':com.almaxcloud.corex')
            ->group(function (): void {
                Route::post('session-ticket', [CoreXBrowserSessionController::class, 'ticket'])
                    ->middleware('throttle:10,1');
            });

        Route::prefix('os/developer')
            ->middleware(EnsureXAppInstalled::class.':com.almaxcloud.xdev')
            ->group(function () {
                Route::get('/', [OsAppController::class, 'developer']);
                Route::post('/', [OsAppController::class, 'saveDeveloper'])->middleware('throttle:30,1');
                Route::post('team', [OsAppController::class, 'addDeveloperTeamMember'])->middleware('throttle:20,1');
                Route::delete('team/{membershipId}', [OsAppController::class, 'removeDeveloperTeamMember'])
                    ->whereNumber('membershipId')
                    ->middleware('throttle:30,1');
                Route::post('apps', [OsAppController::class, 'storeDeveloperApp'])->middleware('throttle:20,1');
                Route::put('apps/{appId}', [OsAppController::class, 'updateDeveloperApp'])->whereNumber('appId');
                Route::post('apps/{appId}/submit', [OsAppController::class, 'submitDeveloperAppForReview'])
                    ->whereNumber('appId')
                    ->middleware('throttle:20,1');
                Route::post('apps/{appId}/policies', [OsAppController::class, 'storeDeveloperAppPolicy'])
                    ->whereNumber('appId')
                    ->middleware('throttle:30,1');
                Route::get('apps/{appId}/oauth', [OAuthApplicationController::class, 'show'])
                    ->whereNumber('appId');
                Route::put('apps/{appId}/oauth', [OAuthApplicationController::class, 'update'])
                    ->whereNumber('appId')
                    ->middleware('throttle:30,1');
                Route::post('apps/{appId}/oauth/webhook-secret', [OAuthApplicationController::class, 'rotateWebhookSecret'])
                    ->whereNumber('appId')
                    ->middleware('throttle:30,1');
                Route::delete('apps/{appId}/oauth', [OAuthApplicationController::class, 'destroy'])
                    ->whereNumber('appId')
                    ->middleware('throttle:30,1');
            });

        Route::prefix('os/wallet')
            ->middleware(EnsureXAppInstalled::class.':com.almaxcloud.corex')
            ->group(function (): void {
                Route::get('/', [OsWalletController::class, 'index'])->middleware('throttle:60,1');
                Route::get('transactions', [OsWalletController::class, 'transactions'])->middleware('throttle:60,1');
                Route::post('funding', [OsWalletFundingController::class, 'initialize'])->middleware('throttle:30,1');
                Route::get('funding/{reference}', [OsWalletFundingController::class, 'show'])->middleware('throttle:60,1');
                Route::post('transfers', [OsWalletController::class, 'transfer'])->middleware('throttle:30,1');
                Route::get('airdrop', [OsWalletAirdropController::class, 'index'])->middleware('throttle:60,1');
                Route::post('airdrop/claim', [OsWalletAirdropController::class, 'claim'])->middleware('throttle:5,1');
            });

        Route::prefix('os/pos')
            ->middleware(EnsureXAppInstalled::class.':com.almaxcloud.pos')
            ->group(function (): void {
                Route::post('terminals', [OsPosController::class, 'registerTerminal'])->middleware('throttle:10,1');
                Route::get('operators', [OsPosController::class, 'operators'])->middleware('throttle:60,1');
                Route::post('operators/session', [OsPosController::class, 'openOperatorSession'])->middleware('throttle:10,1');
                Route::delete('operators/session', [OsPosController::class, 'closeOperatorSession'])->middleware('throttle:20,1');
                Route::get('bootstrap', [OsPosController::class, 'bootstrap'])->middleware('throttle:60,1');
                Route::get('catalog', [OsPosController::class, 'catalog'])->middleware('throttle:120,1');
                Route::get('products/resolve', [OsPosController::class, 'resolveProduct'])->middleware('throttle:120,1');
                Route::post('sales', [OsPosController::class, 'checkout'])->middleware('throttle:30,1');
                Route::get('sales', [OsPosController::class, 'history'])->middleware('throttle:60,1');
                Route::post('sales/{cartId}/payment/initialize', [OsPosController::class, 'retryPayment'])->whereNumber('cartId')->middleware('throttle:20,1');
                Route::post('sales/{cartId}/payment/verify', [OsPosController::class, 'verifyPayment'])->whereNumber('cartId')->middleware('throttle:30,1');
                Route::post('sales/{cartId}/cancel', [OsPosController::class, 'cancelSale'])->whereNumber('cartId')->middleware('throttle:20,1');
            });

        Route::prefix('os/kyc')
            ->middleware(EnsureXAppInstalled::class.':com.almaxcloud.corex')
            ->group(function (): void {
                Route::get('/', [OsKycController::class, 'show'])->middleware('throttle:60,1');
                Route::post('email-verification', [OsKycController::class, 'sendEmailVerification'])->middleware('throttle:30,60');
                Route::put('profile', [OsKycController::class, 'updateCommunityProfile'])->middleware('throttle:30,1');
                Route::post('pre-approval', [OsKycController::class, 'requestCommunityPreApproval'])->middleware('throttle:30,1');
                Route::get('circles', [OsCircleController::class, 'explore'])->middleware('throttle:60,1');
                Route::post('circles/{circle}/join-requests', [OsCircleController::class, 'requestToJoin'])->whereNumber('circle')->middleware('throttle:30,1');
                Route::get('network', [OsConnectController::class, 'networkSettings'])->middleware('throttle:60,1');
                Route::put('network', [OsConnectController::class, 'setNetworkMode'])->middleware('throttle:20,1');
                Route::get('contacts', [OsConnectController::class, 'contacts'])->middleware('throttle:60,1');
                Route::post('contacts', [OsConnectController::class, 'addContact'])->middleware('throttle:30,1');
                Route::delete('contacts/{contact}', [OsConnectController::class, 'removeContact'])->middleware('throttle:30,1');
                Route::post('/', [OsKycController::class, 'store'])->middleware('throttle:3,60');
            });

        Route::prefix('os/account/addresses')
            ->middleware(EnsureXAppInstalled::class.':com.almaxcloud.corex')
            ->group(function (): void {
                Route::get('/', [OsAccountAddressController::class, 'index'])->middleware('throttle:60,1');
                Route::post('/', [OsAccountAddressController::class, 'store'])->middleware('throttle:30,1');
                Route::put('{address}', [OsAccountAddressController::class, 'update'])->whereNumber('address')->middleware('throttle:30,1');
                Route::patch('{address}/default', [OsAccountAddressController::class, 'setDefault'])->whereNumber('address')->middleware('throttle:30,1');
                Route::delete('{address}', [OsAccountAddressController::class, 'destroy'])->whereNumber('address')->middleware('throttle:30,1');
            });

        Route::prefix('os/settings/workspace/staff')
            ->middleware(EnsureXAppInstalled::class.':com.almaxcloud.corex')
            ->group(function (): void {
                Route::get('/', [OsStoreController::class, 'workspaceStaff'])->middleware('throttle:60,1');
                Route::post('/', [OsStoreController::class, 'createStaff'])->middleware('throttle:30,1');
                Route::put('{staff}/roles', [OsStoreController::class, 'updateWorkspaceStaffRoles'])
                    ->whereNumber('staff')
                    ->middleware('throttle:30,1');
                Route::delete('{staff}', [OsStoreController::class, 'removeWorkspaceStaff'])
                    ->whereNumber('staff')
                    ->middleware('throttle:30,1');
            });

        Route::middleware(EnsureXAppInstalled::class.':com.almaxcloud.corex')->group(function () {
            Route::get('os/setup', [SetupController::class, 'index']);
            Route::post('os/setup/clients', [SetupController::class, 'storeClient']);
            Route::post('os/setup/client/switch', [SetupController::class, 'switchClient']);
            Route::post('os/setup/license/activate', [SetupController::class, 'activateWithKey'])->middleware('throttle:30,1');
            Route::post('os/setup/license/purchase', [SetupController::class, 'purchaseLicense'])->middleware('throttle:30,1');
        });

        Route::prefix('os/connect')->middleware([
            // EnsureTokenIsValid::class,
            EnsureXConnectLicense::class,
            EnsureXAppInstalled::class.':com.almaxcloud.xconnect',
            'throttle:xconnect-api',
        ])->group(function () {
            Route::get('bootstrap', [OsConnectController::class, 'bootstrap']);
            Route::get('circles', [OsCircleController::class, 'index']);
            Route::get('circles/{circle}/messages', [OsCircleController::class, 'messages'])->whereNumber('circle');
            Route::post('circles/{circle}/messages', [OsCircleController::class, 'sendMessage'])
                ->whereNumber('circle')
                ->middleware('throttle:30,1');
            Route::put('network', [OsConnectController::class, 'setNetworkMode'])->middleware('throttle:20,1');
            Route::post('presence/heartbeat', [OsConnectController::class, 'heartbeat'])->middleware('throttle:12,1');
            Route::post('presence/offline', [OsConnectController::class, 'offline'])->middleware('throttle:12,1');

            Route::get('contacts', [OsConnectController::class, 'contacts']);
            Route::post('contacts', [OsConnectController::class, 'addContact'])->middleware('throttle:30,1');
            Route::delete('contacts/{contact}', [OsConnectController::class, 'removeContact']);
            Route::get('explore', [OsConnectController::class, 'explore'])->middleware('throttle:30,1');

            Route::post('resolve', [OsConnectController::class, 'resolve'])->middleware('throttle:30,1');
            Route::get('messages', [OsConnectController::class, 'directConversations']);
            Route::get('messages/{recipient}', [OsConnectController::class, 'directConversation']);
            Route::post('messages', [OsConnectController::class, 'sendDirectMessage'])->middleware('throttle:30,1');
            Route::get('conversations/{recipient}', [OsConnectController::class, 'workspaceConversation']);
            Route::post('conversations/{recipient}', [OsConnectController::class, 'sendWorkspaceMessage'])->middleware('throttle:30,1');

            Route::get('files', [OsConnectController::class, 'shareableFiles']);
            Route::get('files/shared/{token}/download', [OsConnectController::class, 'downloadSharedFile']);
            Route::get('files/{item}/download', [OsConnectController::class, 'downloadOwnedFile']);

            Route::post('calls/invite', [OsConnectController::class, 'inviteCall'])->middleware('throttle:xconnect-call-start');
            Route::post('calls/groups', [OsConnectController::class, 'createGroupCall'])->middleware('throttle:xconnect-call-start');
            Route::post('calls/groups/{callId}/join', [OsConnectController::class, 'joinGroupCall'])->middleware('throttle:xconnect-call-start');
            Route::post('calls/groups/{callId}/leave', [OsConnectController::class, 'leaveGroupCall'])->middleware('throttle:20,1');
            Route::post('calls/groups/{callId}/heartbeat', [OsConnectController::class, 'heartbeatGroupCall'])->middleware('throttle:12,1');
            Route::post('calls/groups/{callId}/signals', [OsConnectController::class, 'sendGroupCallSignal'])->middleware('throttle:xconnect-call-signals');
            Route::post('calls/{callId}/signals', [OsConnectController::class, 'sendCallSignal'])->middleware('throttle:xconnect-call-signals');
        });

        Route::middleware(EnsureXAppInstalled::class.':com.almaxcloud.files')->group(function () {
            Route::get('os/files/mounts', [OsFileMountController::class, 'index']);
            Route::post('os/files/mounts', [OsFileMountController::class, 'store'])->middleware('throttle:10,1');
            Route::post('os/files/google/authorize', [OsGoogleDriveController::class, 'authorize'])->middleware('throttle:10,1');
            Route::delete('os/files/mounts/{mount}', [OsFileMountController::class, 'destroy'])->whereNumber('mount');
            Route::get('os/files/mounts/{mount}/items', [OsFileMountController::class, 'items'])->whereNumber('mount');
            Route::get('os/files/mounts/{mount}/download', [OsFileMountController::class, 'download'])->whereNumber('mount');
            Route::post('os/files/mounts/{mount}/upload', [OsFileMountController::class, 'upload'])->whereNumber('mount')->middleware('throttle:30,1');
            Route::post('os/files/mounts/{mount}/folders', [OsFileMountController::class, 'storeFolder'])->whereNumber('mount')->middleware('throttle:30,1');
            Route::delete('os/files/mounts/{mount}/item', [OsFileMountController::class, 'destroyItem'])->whereNumber('mount')->middleware('throttle:30,1');
            Route::put('os/files/mounts/{mount}/item', [OsFileMountController::class, 'renameItem'])->whereNumber('mount')->middleware('throttle:30,1');
            Route::post('os/files/mounts/{mount}/import', [OsFileMountController::class, 'import'])->whereNumber('mount')->middleware('throttle:30,1');
            Route::post('os/files/mounts/{mount}/export', [OsFileMountController::class, 'export'])->whereNumber('mount')->middleware('throttle:30,1');
            Route::post('os/files/{item}/share-links', [OsFileShareLinkController::class, 'store'])->middleware('throttle:20,1');
            Route::delete('os/files/{item}/share-links', [OsFileShareLinkController::class, 'revoke'])->middleware('throttle:20,1');
            Route::get('os/files', [OsFileSystemController::class, 'index']);
            Route::get('os/folders', [OsFileSystemController::class, 'folders']);
            Route::get('os/trash', [OsFileSystemController::class, 'trash']);
            Route::post('os/files/folders', [OsFileSystemController::class, 'storeFolder']);
            Route::post('os/files/text', [OsFileSystemController::class, 'storeText']);
            Route::post('os/files', [OsFileSystemController::class, 'storeUpload']);
            Route::get('os/files/{item}/content', [OsFileSystemController::class, 'content']);
            Route::put('os/files/{item}/content', [OsFileSystemController::class, 'updateContent']);
            Route::get('os/files/{item}/download', [OsFileSystemController::class, 'download']);
            Route::put('os/files/{item}', [OsFileSystemController::class, 'update']);
            Route::post('os/files/{item}/copy', [OsFileSystemController::class, 'copy']);
            Route::delete('os/files/{item}', [OsFileSystemController::class, 'destroy']);
            Route::post('os/trash/{item}/restore', [OsFileSystemController::class, 'restore']);
            Route::delete('os/trash/{item}', [OsFileSystemController::class, 'purge']);
        });

        Route::prefix('os/notes')->middleware(EnsureXAppInstalled::class.':com.almaxcloud.notes')->group(function () {
            Route::post('files/text', [OsFileSystemController::class, 'storeText'])->middleware('throttle:60,1');
            Route::get('files/{item}/content', [OsFileSystemController::class, 'content']);
            Route::put('files/{item}/content', [OsFileSystemController::class, 'updateContent'])->middleware('throttle:60,1');
        });

        Route::prefix('os/photos')->middleware(EnsureXAppInstalled::class.':com.almaxcloud.photos')->group(function () {
            Route::get('images', [OsFileSystemController::class, 'index']);
            Route::get('images/{item}/download', [OsFileSystemController::class, 'download']);
        });

        Route::prefix('os/tasks')->middleware(EnsureXAppInstalled::class.':com.almaxcloud.tasks')->group(function () {
            Route::get('/', [OsTaskController::class, 'index']);
            Route::post('/', [OsTaskController::class, 'store'])->middleware('throttle:60,1');
            Route::put('{task}', [OsTaskController::class, 'update'])->where('task', '[A-Fa-f0-9]+')->middleware('throttle:60,1');
            Route::patch('{task}/status', [OsTaskController::class, 'updateStatus'])->where('task', '[A-Fa-f0-9]+')->middleware('throttle:60,1');
            Route::delete('{task}', [OsTaskController::class, 'destroy'])->where('task', '[A-Fa-f0-9]+')->middleware('throttle:30,1');
        });

        Route::prefix('os/calendar')->middleware(EnsureXAppInstalled::class.':com.almaxcloud.calendar')->group(function () {
            Route::get('/', [OsCalendarController::class, 'index']);
            Route::post('events', [OsCalendarController::class, 'storeEvent'])->middleware('throttle:60,1');
            Route::put('events/{calendarEvent}', [OsCalendarController::class, 'updateEvent'])->where('calendarEvent', '[A-Fa-f0-9]+')->middleware('throttle:60,1');
            Route::delete('events/{calendarEvent}', [OsCalendarController::class, 'destroyEvent'])->where('calendarEvent', '[A-Fa-f0-9]+')->middleware('throttle:30,1');
        });

        Route::prefix('os/store')->middleware(EnsureXAppInstalled::class.':com.almaxcloud.xstore')->group(function () {
            Route::get('bootstrap', [OsStoreController::class, 'bootstrap']);
            Route::get('analytics', [OsStoreController::class, 'analytics']);
            Route::get('cart', [OsStoreCartController::class, 'index'])->middleware('throttle:60,1');
            Route::post('cart/items', [OsStoreCartController::class, 'add'])->middleware('throttle:60,1');
            Route::put('cart/items/{cartItem}', [OsStoreCartController::class, 'update'])->middleware('throttle:60,1');
            Route::delete('cart/items/{cartItem}', [OsStoreCartController::class, 'remove'])->middleware('throttle:60,1');
            Route::delete('cart', [OsStoreCartController::class, 'clear'])->middleware('throttle:30,1');
            Route::put('cart/address', [OsStoreCartController::class, 'setAddress'])->middleware('throttle:30,1');
            Route::get('staff', [OsStoreController::class, 'staff']);
            Route::post('staff', [OsStoreController::class, 'createStaff'])->middleware('throttle:30,1');
            Route::get('products', [OsStoreController::class, 'products']);
            Route::get('marketplace', [OsStoreController::class, 'marketplace']);
            Route::put('products/listing', [OsStoreController::class, 'updateProductListing'])->middleware('throttle:60,1');
            Route::post('products/{product}/like', [OsStoreController::class, 'toggleProductLike'])->middleware('throttle:30,1');
            Route::post('products', [OsStoreController::class, 'storeProduct'])->middleware('throttle:60,1');
            Route::get('products/{product}', [OsStoreController::class, 'showProduct']);
            Route::put('products/{product}', [OsStoreController::class, 'updateProduct'])->middleware('throttle:60,1');
            Route::delete('products/{product}', [OsStoreController::class, 'destroyProduct'])->middleware('throttle:30,1');
            Route::post('products/{product}/media', [OsStoreController::class, 'uploadProductMedia'])->middleware('throttle:12,1');
            Route::delete('products/{product}/media/{media}', [OsStoreController::class, 'deleteProductMedia'])->middleware('throttle:30,1');
            Route::post('categories', [OsStoreController::class, 'storeCategory'])->middleware('throttle:30,1');
            Route::get('procurements', [OsStoreController::class, 'procurements']);
            Route::post('procurements', [OsStoreController::class, 'storeProcurement'])->middleware('throttle:30,1');
            Route::post('procurements/{stock}/receive', [OsStoreController::class, 'receiveProcurement'])->middleware('throttle:30,1');
            Route::get('expenditures', [OsStoreController::class, 'expenditures']);
            Route::post('expenditures', [OsStoreController::class, 'storeExpenditure'])->middleware('throttle:30,1');
            Route::post('expenditures/{journal}/amend', [OsStoreController::class, 'amendExpenditure'])->middleware('throttle:30,1');
        });

        Route::prefix('os/collector')->middleware(EnsureXAppInstalled::class.':com.almaxcloud.collector')->group(function (): void {
            Route::get('bootstrap', [OsCollectorController::class, 'bootstrap'])->middleware('throttle:60,1');
            Route::post('vehicles', [OsCollectorController::class, 'storeVehicle'])->middleware('throttle:30,1');
            Route::put('vehicles/{vehicle}', [OsCollectorController::class, 'updateVehicle'])->where('vehicle', '[A-Fa-f0-9]+')->middleware('throttle:30,1');
            Route::post('vehicles/{vehicle}/assignment', [OsCollectorController::class, 'assignDriver'])->where('vehicle', '[A-Fa-f0-9]+')->middleware('throttle:30,1');
            Route::delete('vehicles/{vehicle}/assignment', [OsCollectorController::class, 'unassignDriver'])->where('vehicle', '[A-Fa-f0-9]+')->middleware('throttle:30,1');
            Route::post('drivers', [OsCollectorController::class, 'createDriver'])->middleware('throttle:30,1');
            Route::get('daily', [OsCollectorController::class, 'daily'])->middleware('throttle:60,1');
            Route::post('daily', [OsCollectorController::class, 'saveDaily'])->middleware('throttle:60,1');
            Route::get('expenses', [OsCollectorController::class, 'expenses'])->middleware('throttle:60,1');
            Route::post('expenses', [OsCollectorController::class, 'storeExpense'])->middleware('throttle:30,1');
            Route::get('expenses/{expense}/receipt', [OsCollectorController::class, 'downloadReceipt'])->whereNumber('expense')->middleware('throttle:30,1');
            Route::get('reports/monthly', [OsCollectorController::class, 'monthlyReport'])->middleware('throttle:60,1');
            Route::get('reports/monthly/export', [OsCollectorController::class, 'exportMonthlyReport'])->middleware('throttle:30,1');
        });

        Route::prefix('os/parser')->middleware(EnsureXAppInstalled::class.':com.almaxcloud.corex')->group(function () {
            Route::post('resolve', [OsReferenceController::class, 'resolve'])->middleware('throttle:120,1');
        });

        Route::post('auth/me', [AuthController::class, 'me']);
        Route::post('auth/user/profile', [AuthController::class, 'profile'])->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/profile/update', [AuthController::class, 'updateProfile'])
            ->middleware('throttle:30,1')
            ->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/create', [AuthController::class, 'create_user_pin'])
            ->middleware('throttle:30,1')
            ->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/pin', [AuthController::class, 'verify_user_pin'])
            ->middleware('throttle:30,1')
            ->withoutMiddleware(EnsureTokenIsValid::class);
        Route::post('auth/user/guard/staff-pin', [AuthController::class, 'verify_staff_pin'])
            ->middleware('throttle:30,12')
            ->withoutMiddleware(EnsureTokenIsValid::class);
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
