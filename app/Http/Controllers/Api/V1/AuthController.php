<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Fortify\PasswordValidationRules;
use App\Enums\BotStatus;
use App\Enums\BranchStatus;
use App\Enums\DomainStatus;
use App\Enums\FacilityStatus;
use App\Enums\FacilityType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\Bot;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Facility;
use App\Models\Team;
use App\Models\User;
use App\Models\UserClient;
use App\Models\XApp;
use App\Models\XAppAuth;
use App\Models\XDeveloper;
use App\Services\WalletGuardService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Jetstream;

class AuthController extends Controller
{
    use PasswordValidationRules;

    public function register_user(Request $request)
    {
        $request->validate(
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
                'apply' => ['nullable', 'string'],
                'password' => $this->passwordRules(),
                'terms' => Jetstream::hasTermsAndPrivacyPolicyFeature() ? ['accepted', 'required'] : '',
            ]
        );

        $xnamespace = $request->header('Xsource');
        $xapp = XApp::where('name', $xnamespace)->first();

        if (! $xapp || $xapp->status !== 'published') {
            return response()->json([
                'success' => false,
                'message' => 'Invalid namespace.',
                'data' => ['xnamespace' => $xnamespace],
            ], 419);
        }

        if ($xapp->is_system && $xapp->name !== 'com.almaxcloud.corex') {
            return response()->json([
                'success' => false,
                'message' => 'New accounts can only be created through Core X.',
                'data' => ['xnamespace' => $xnamespace],
            ], 403);
        }

        $xsource = $request->header('xsource');
        $client = $xapp->is_system ? null : get_client_namespace($xsource);
        if (! $xapp->is_system && ! $client) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid namespace.',
                'data' => ['xnamespace' => $xsource],
            ], 419);
        }

        $user = User::create(
            [
                'username' => uniqid('alx_'),
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'client_id' => $client?->id ?? 1,
            ]
        );
        // referral
        if (isset($request->ref) || isset($_GET['ref'])) {
            $ref = $request->ref ?? $_GET['ref'];
            // if ref start with @
            if (str_starts_with($ref, '@')) {
                $user->set_meta('referral', $ref);
                $user->save();
                // remove the @ from the ref find the target user and set the referrals
                try {
                    $_ref = substr($ref, 1);
                    $target_user = User::find(get_id($_ref, 'user'))->first();
                    $target_user->set_meta('referrals[]', [
                        'code' => '@123abc',
                        'target' => '@456def',
                        'date' => now()->toISOString(),
                        'source' => 'invitation',
                    ]);
                } catch (Exception $e) {
                    Log::error('Referral user not found: '.$e->getMessage());
                }
            }
        }
        // return tap($user, function (User $user) {
        $this->createTeam($user);
        $abilities = user_access();

        $token = $user->createToken($xapp->tagline ?? $xapp->name, $abilities);

        return response()->json([
            'success' => true,
            'message' => 'Authentication successful.',
            'data' => [
                'user' => [
                    'id' => make_uuid($user->id, 'user'),
                    'client_id' => $user->client_id ? make_uuid($user->client_id, 'client') : null,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'first_name' => $user->first_name,
                    'surname' => $user->surname,
                    'last_name' => $user->last_name,
                    'phone_number' => $user->phone_number,
                    'country' => $user->country?->name,
                    'state' => $user->state?->name,
                    'city' => $user->city?->name,
                    'bio' => $user->bio,
                    'profile_photo_url' => $user->profile_photo_url ?? 'https://api.dicebear.com/10.x/planets/svg?seed=happy',
                    'language' => $user->language,
                    'gender' => $user->gender,
                    'address' => $user->address,
                    'date_of_birth' => $user->date_of_birth,
                    'status' => $user->status,
                    'preferences' => $user->preferences,
                    'timezone' => $user->timezone,
                    'trust_score' => $user->trust_score ?? 0,
                    'user_access' => user_access($user->id),
                    'has_pin' => $user->pin ? true : false,
                    'client' => [
                        'name' => $user->client?->name,
                    ],
                    'store' => ! $user->is_admin() ? null : [
                        'name' => $user->client->name,
                        'wallet' => [
                            'uuid' => make_uuid($user->client->wallet?->id, 'wallet'),
                            'label' => $user->client->wallet?->label ?? null,
                            'icon_url' => $user->client->wallet?->icon_url ?? null,
                            'address' => $user->client->wallet?->address ?? null,
                            'number' => $user->client->wallet?->number ?? null,
                            'locked_balance' => $user->client->wallet?->locked_balance ?? 0,
                            'balance' => $user->client->wallet?->balance ?? 0,
                            'available_balance' => $user->client->wallet?->available_balance ?? 0,
                            'created_by' => $user->client->wallet?->created_by ?? null,
                            'provider' => $user->client->wallet?->provider ?? 'com.almaxcloud.corex',
                            'tag' => $user->client->wallet?->tag ?? null,
                            'metadata' => $user->client->wallet?->metadata ?? null,
                            'is_default' => $user->client->wallet?->is_default ?? null,
                            'is_active' => $user->client->wallet?->is_active ?? null,
                            'status' => $user->client->wallet?->status ?? null,
                            'last_balance_sync' => $user->client->wallet?->last_balance_sync ?? null,
                            'activated_at' => $user->client->wallet?->activated_at ?? null,
                            'deactivated_at' => $user->client->wallet?->deactivated_at ?? null,
                            'account_number' => $user->client->wallet?->account_number ?? null,
                            'account_name' => $user->client->wallet?->account_name ?? null,
                            'bank_id' => $user->client->wallet?->bank_id ?? null,
                            'bank_name' => $user->client->wallet?->bank?->name ?? null,
                            'assets' => $user->client->wallet?->assets->map(
                                fn ($asset) => [
                                    'balance' => $asset->balance,
                                    'address' => $asset->address,
                                    'locked_balance' => $asset->locked_balance,
                                    'pending_balance' => $asset->pending_balance,
                                    'status' => $asset->status,
                                    'type' => $asset->asset?->type,
                                    'icon_url' => $asset->asset?->icon_url,
                                    'label' => $asset->asset?->label,
                                    'symbol' => $asset->asset?->symbol,
                                    'is_verified' => $asset->asset?->is_verified,
                                    'value' => $asset->asset?->value,
                                    'code' => $asset->asset?->code,
                                    'description' => $asset->asset?->description,
                                    'is_active' => $asset->asset?->is_active,
                                    'withdrawal_fee' => $asset->asset?->withdrawal_fee,
                                    'network_fee' => $asset->asset?->network_fee,
                                ]
                            ),
                        ],
                    ],
                    'wallet' => [
                        'uuid' => make_uuid($user->wallet?->id, 'wallet'),
                        'label' => $user->wallet?->label ?? null,
                        'icon_url' => $user->wallet?->icon_url ?? null,
                        'address' => $user->wallet?->address ?? null,
                        'number' => $user->wallet?->number ?? null,
                        'locked_balance' => $user->wallet?->locked_balance ?? 0,
                        'balance' => $user->wallet?->balance ?? 0,
                        'available_balance' => $user->wallet?->available_balance ?? 0,
                        'created_by' => $user->wallet?->created_by ?? null,
                        'provider' => $user->wallet?->provider ?? 'com.almaxcloud.corex',
                        'tag' => $user->wallet?->tag ?? null,
                        'metadata' => $user->wallet?->metadata ?? null,
                        'is_default' => $user->wallet?->is_default ?? null,
                        'is_active' => $user->wallet?->is_active ?? null,
                        'status' => $user->wallet?->status ?? null,
                        'last_balance_sync' => $user->wallet?->last_balance_sync ?? null,
                        'activated_at' => $user->wallet?->activated_at ?? null,
                        'deactivated_at' => $user->wallet?->deactivated_at ?? null,
                        'account_number' => $user->wallet?->account_number ?? null,
                        'account_name' => $user->wallet?->account_name ?? null,
                        'bank_id' => $user->wallet?->bank_id ?? null,
                        'bank_name' => $user->wallet?->bank?->name ?? null,
                        'assets' => $user->wallet?->assets->map(
                            fn ($asset) => [
                                'balance' => $asset->balance,
                                'address' => $asset->address,
                                'locked_balance' => $asset->locked_balance,
                                'pending_balance' => $asset->pending_balance,
                                'status' => $asset->status,
                                'type' => $asset->asset?->type,
                                'icon_url' => $asset->asset?->icon_url,
                                'label' => $asset->asset?->label,
                                'symbol' => $asset->asset?->symbol,
                                'is_verified' => $asset->asset?->is_verified,
                                'value' => $asset->asset?->value,
                                'code' => $asset->asset?->code,
                                'description' => $asset->asset?->description,
                                'is_active' => $asset->asset?->is_active,
                                'withdrawal_fee' => $asset->asset?->withdrawal_fee,
                                'network_fee' => $asset->asset?->network_fee,
                            ]
                        ),
                    ],
                ],
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'issued_at' => now()->toIso8601String(),
            ],
        ], 200);
    }

    /**
     * Create a personal team for the user with default client.
     */
    protected function createTeam(User $user): void
    {
        $user->ownedTeams()->save(Team::forceCreate(
            [
                'user_id' => $user->id,
                'name' => explode(' ', $user->name, 2)[0]."'s Team",
                'personal_team' => true,
            ]
        ));

        UserClient::create(
            [
                'user_id' => $user->id,
                'is_staff' => false,
                'client_id' => $user->client_id,
            ]
        );
    }

    public function create_user_pin(Request $request)
    {
        $validated = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'confirm_pin' => ['required', 'same:pin'],
        ]);

        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $user->update([
            'pin' => Hash::make($validated['pin']),
        ]);

        return response()->json([
            'status' => true,
            'success' => true,
            'message' => 'PIN created successfully.',
        ]);
    }

    public function verify_user_pin(Request $request, WalletGuardService $walletGuardService): JsonResponse
    {
        $validated = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'purpose' => ['sometimes', 'string', Rule::in(WalletGuardService::SUPPORTED_PURPOSES)],
        ]);

        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (! $user->pin || ! Hash::check($validated['pin'], $user->pin)) {
            return response()->json([
                'status' => false,
                'success' => false,
                'message' => 'Invalid PIN.',
            ], 422);
        }

        $response = [
            'status' => true,
            'success' => true,
            'message' => 'PIN verified successfully.',
        ];

        if (isset($validated['purpose'])) {
            $grant = $walletGuardService->issue($user, $validated['purpose']);
            $response['guard_token'] = $grant['token'];
            $response['guard_purpose'] = $validated['purpose'];
            $response['guard_expires_at'] = $grant['expires_at']->toIso8601String();
        }

        return response()->json($response);
    }

    /**
     * Verify a staff member's PIN for an active terminal under the signed-in client.
     */
    public function verify_staff_pin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'staff_id' => ['required', 'string'],
            'pin' => ['required', 'digits_between:4,6'],
            'terminal_token' => ['required', 'string'],
        ]);

        $account = $request->user();
        $clientId = $account?->client_id;

        if (! $clientId) {
            return response()->json([
                'success' => false,
                'message' => 'The signed-in account is not associated with a store.',
            ], 403);
        }

        try {
            $deviceKey = read($validated['terminal_token']);
        } catch (\Throwable) {
            $deviceKey = null;
        }

        $terminal = $deviceKey
            ? Bot::query()
                ->where('device_key', $deviceKey)
                ->where('client_id', $clientId)
                ->where('status', BotStatus::ACTIVE->value)
                ->first()
            : null;

        if (! $terminal) {
            return response()->json([
                'success' => false,
                'message' => 'The registered terminal is not active for this store.',
            ], 403);
        }

        $staffId = get_id($validated['staff_id'], 'user');
        $staff = $staffId === $account->id
            ? $account
            : User::query()
                ->whereKey($staffId)
                ->whereHas('user_clients', function ($query) use ($clientId) {
                    $query->where('client_id', $clientId)
                        ->where('is_staff', true);
                })
                ->first();

        if (! $staff || ! $staff->pin || ! Hash::check($validated['pin'], $staff->pin)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid staff PIN.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'status' => true,
            'message' => 'Staff PIN verified successfully.',
            'staff' => [
                'id' => make_uuid($staff->id, 'user'),
                'name' => $staff->name,
                'email' => $staff->email,
            ],
        ]);
    }

    public function verify_user_password(Request $request)
    {
        $validated = $request->validate([
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (! Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'status' => false,
                'success' => false,
                'message' => 'Invalid password.',
            ], 422);
        }

        return response()->json([
            'status' => true,
            'success' => true,
            'message' => 'Password verified successfully.',
        ]);
    }

    public function request_user_otp(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'status' => false,
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }
        $is_send = send_otp($user);

        if ($is_send) {
            return response()->json([
                'success' => true,
                'message' => 'Sent Successfull.',
            ], 200);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Something When Wrong.',
            ], 401);
        }
    }

    public function verify_user_otp(Request $request)
    {
        $validated = $request->validate([
            'otp' => ['required', 'digits:6'],
        ]);

        $user = $request->user();

        if (! $user) {
            return response()->json([
                'status' => false,
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $key = "user_otp:{$user->id}";
        $otp = Cache::get($key);

        if (! $otp || ! Hash::check($validated['otp'], $otp)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid or expired OTP.',
            ], 422);
        }

        // OTP is single-use.
        Cache::forget($key);

        return response()->json([
            'status' => true,
            'success' => true,
            'message' => 'OTP verified successfully.',
        ]);
    }

    public function email_device_activation(Request $request, string $device_key)
    {
        $bot = Bot::where('device_key', $device_key)->first();

        if (! $bot) {
            return response()->make(
                "<!DOCTYPE html>
                <html lang='en'>
                <head>
                    <meta charset='UTF-8'>
                    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
                    <title>Device Activation</title>
                    <style>
                        body { font-family: Arial, sans-serif; background: #f4f6f9; margin: 0; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
                        .card { background: #fff; border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,0.08); max-width: 520px; width: 90%; padding: 32px; text-align: center; }
                        .badge { display: inline-block; padding: 6px 12px; border-radius: 999px; background: #fbe7e7; color: #c0392b; font-weight: 600; }
                        h1 { color: #1f2d3d; margin-top: 18px; }
                        p { color: #53627a; line-height: 1.6; }
                    </style>
                </head>
                <body>
                    <div class='card'>
                        <div class='badge'>Error</div>
                        <h1>Device not found</h1>
                        <p>The activation link is invalid or expired.</p>
                    </div>
                </body>
                </html>",
                404,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        }

        if ($bot->status === BotStatus::PAIRING->value) {
            $bot->status = BotStatus::ACTIVE->value;
            $bot->save();

            return response()->make(
                "<!DOCTYPE html>
                <html lang='en'>
                <head>
                    <meta charset='UTF-8'>
                    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
                    <title>Device Activated</title>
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
                        <h1>Device activated successfully</h1>
                        <p>Your device is now active and ready to use.</p>
                    </div>
                </body>
                </html>",
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        }

        return response()->make(
            "<!DOCTYPE html>
            <html lang='en'>
            <head>
                <meta charset='UTF-8'>
                <meta name='viewport' content='width=device-width, initial-scale=1.0'>
                <title>Activation Error</title>
                <style>
                    body { font-family: Arial, sans-serif; background: #f4f6f9; margin: 0; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
                    .card { background: #fff; border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,0.08); max-width: 520px; width: 90%; padding: 32px; text-align: center; }
                    .badge { display: inline-block; padding: 6px 12px; border-radius: 999px; background: #fff4db; color: #a66b00; font-weight: 600; }
                    h1 { color: #1f2d3d; margin-top: 18px; }
                    p { color: #53627a; line-height: 1.6; }
                </style>
            </head>
            <body>
                <div class='card'>
                    <div class='badge'>Notice</div>
                    <h1>Activation unavailable</h1>
                    <p>This device is not in pairing status.</p>
                </div>
            </body>
            </html>",
            400,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    public function app_data(Request $request, string $xnamespace): JsonResponse
    {

        // 1. Validate application namespace
        $xapp = XApp::where('name', $xnamespace)->first();

        if (! $xapp || $xapp->status !== 'published') {
            return response()->json([
                'success' => false,
                'message' => 'Invalid namespace...',
                'data' => ['xnamespace' => $xnamespace],
            ], 419);
        }
        if ($xapp->is_system) {
            $developer = $xapp->developer;
            if (! $developer || $developer->status?->value !== 'active') {
                return response()->json([
                    'success' => false,
                    'message' => 'System app developer is unavailable.',
                    'data' => ['xnamespace' => $xnamespace],
                ], 503);
            }

            return response()->json([
                'developer' => $developer->name,
                'client_id' => null,
                'client_name' => $developer->name,
                'category_id' => $xapp->category_id,
                'xnamespace' => $xapp->name,
                'name' => $xapp->tagline,
                'description' => $xapp->description,
                'icon' => $xapp->icon_path,
                'requires_consent' => $xapp->requires_consent,
                'status' => $xapp->status,
            ]);
        }

        $client = get_client_namespace($xapp->name);
        if (! $client) {

            return response()->json([
                'success' => false,
                'message' => 'Client not found Invalid namespace.',
                'data' => ['xnamespace' => $xnamespace],
            ], 419);
        }

        return response()->json([
            'developer' => $xapp->developer->name,
            'client_id' => make_uuid($client->id, 'client'),
            'client_name' => $client->name,
            'category_id' => $xapp->category_id,
            'xnamespace' => $xapp->name,
            'name' => $xapp->tagline,
            'description' => $xapp->description,
            'icon' => $xapp->icon_path,
            'requires_consent' => $xapp->requires_consent,
            'status' => $xapp->status,
        ]);
    }

    public function boot_xapp(Request $request, string $xnamespace): JsonResponse
    {
        // 1. Validate application namespace
        $xapp = XApp::where('name', $xnamespace)->first();

        if (! $xapp) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid namespace.',
                'data' => ['xnamespace' => $xnamespace],
            ], 404);
        }

        if ($xapp->status !== 'published') {
            return response()->json([
                'success' => false,
                'message' => 'Application is not published.',
                'data' => ['xnamespace' => $xnamespace],
            ], 403);
        }

        // 2. Retrieve the application authorization token
        $token = $request->xtoken;

        if (empty($token)) {
            return response()->json([
                'success' => false,
                'message' => 'Application authorization token is required.',
            ], 401);
        }
        // 4. Verify the app belongs to a valid XDeveloper account
        $developer = XDeveloper::whereKey($xapp->developer_id)
            ->where('status', 'active')
            ->first();

        if (! $developer) {
            return response()->json([
                'success' => false,
                'message' => 'Application developer account is invalid or inactive.',
            ], 403);
        }

        $xAuth = null;
        if (auth()->check()) {
            $xAuth = XAppAuth::where('user_id', auth()->user->id)
                ->where('x_app_id', $xapp->id)
                ->where('status', 'active')
                ->first();
        } else {
            $xAuth = XAppAuth::create([
                'user_id' => null,
                'x_app_id' => $xapp->id,
                'status' => 'init',
                'token' => generate_wallet_address(0).rand(999, 999999),
            ]);
        }
        // 3. Validate application

        if (! $xAuth) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or inactive application token.',
            ], 401);
        }

        // 5. Update application authorization activity
        $xAuth->touchLastSeen();

        // 6. Return application authorization details
        return response()->json([
            'success' => true,
            'message' => 'Application authenticated successfully.',
            'data' => [
                'xnamespace' => $xapp->name,
                'app_id' => $xapp->uuid,
                'auth' => $xAuth,
            ],
        ], 200);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated.',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'user' => [
                'id' => make_uuid($user->id, 'user'),
                'uuid' => make_uuid($user->id, 'user'),
                'client_id' => $user->client_id ? make_uuid($user->client_id, 'client') : null,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'first_name' => $user->first_name,
                'surname' => $user->surname,
                'last_name' => $user->last_name,
                'phone_number' => $user->phone_number,
                'country' => $user->country?->name,
                'state' => $user->state?->name,
                'city' => $user->city?->name,
                'bio' => $user->bio,
                'profile_photo_url' => $user->profile_photo_url ?? 'default.png',
                'language' => $user->language,
                'gender' => $user->gender,
                'address' => $user->address,
                'date_of_birth' => $user->date_of_birth,
                'status' => $user->status,
                'preferences' => $user->preferences,
                'timezone' => $user->timezone,
                'trust_score' => $user->trust_score ?? 0,
                'has_pin' => $user->pin ? true : false,
                'wallet' => [
                    'uuid' => make_uuid($user->wallet?->id, 'wallet'),
                    'label' => $user->wallet?->label ?? null,
                    'icon_url' => $user->wallet?->icon_url ?? null,
                    'address' => $user->wallet?->address ?? null,
                    'number' => $user->wallet?->number ?? null,
                    'locked_balance' => $user->wallet?->locked_balance ?? 0,
                    'balance' => $user->wallet?->balance ?? 0,
                    'available_balance' => $user->wallet?->available_balance ?? 0,
                    'created_by' => $user->wallet?->created_by ?? null,
                    'provider' => $user->wallet?->provider ?? null,
                    'tag' => $user->wallet?->tag ?? null,
                    'metadata' => $user->wallet?->metadata ?? null,
                    'is_default' => $user->wallet?->is_default ?? null,
                    'is_active' => $user->wallet?->is_active ?? null,
                    'is_cold_storage' => $user->wallet?->is_cold_storage ?? null,
                    'status' => $user->wallet?->status ?? null,
                    'last_balance_sync' => $user->wallet?->last_balance_sync ?? null,
                    'activated_at' => $user->wallet?->activated_at ?? null,
                    'deactivated_at' => $user->wallet?->deactivated_at ?? null,
                    'account_number' => $user->wallet?->account_number ?? null,
                    'account_name' => $user->wallet?->account_name ?? null,
                    'bank_id' => $user->wallet?->bank_id ?? null,
                    'bank_name' => $user->wallet?->bank?->name ?? null,
                ],
            ],
        ], 200);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated.',
            ], 401);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'username' => [
                'sometimes',
                'nullable',
                'string',
                'min:3',
                'max:32',
                'alpha_dash',
                Rule::unique('users', 'username')->ignore($user->getKey()),
            ],
            'bio' => ['sometimes', 'nullable', 'string', 'max:500'],
            'profile_photo' => [
                'sometimes',
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
                'dimensions:max_width=3000,max_height=3000',
            ],
        ]);

        $user->fill(Arr::only($validated, ['name', 'username', 'bio']));
        $user->save();

        if ($request->hasFile('profile_photo')) {
            $user->updateProfilePhoto(
                $request->file('profile_photo'),
                'profile-photos/'.$user->getKey(),
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Profile updated.',
            'user' => [
                'id' => make_uuid($user->id, 'user'),
                'uuid' => make_uuid($user->id, 'user'),
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'phone_number' => $user->phone_number,
                'bio' => $user->bio,
                'profile_photo_url' => $user->profile_photo_url,
            ],
        ]);
    }

    public function clientConfig(Request $request): JsonResponse
    {
        $bot = Bot::where('device_key', $request->device_key)->first();

        return response()->json(
            [
                '',
            ]
        );
    }

    public function resolve(Request $request)
    {
        $namespace = $request->header('X-Namespace');
        $nodeId = $request->header('X-Node-Id');

        $domain = Domain::where('name_space', $namespace)
            ->where('status', true)
            ->where('is_live', true)
            ->first();

        if (! $domain) {
            return response()->json([
                'valid' => false,
                'message' => 'Namespace not found or inactive.',
            ], 404);
        }

        // Replace this with your actual node authorization logic.
        // $nodeAuthorized = $this->nodeBelongsToDomain(
        //     $nodeId,
        //     $domain
        // );

        if ($domain->status->value != DomainStatus::ACTIVE->value) {
            return response()->json([
                'valid' => false,
                'message' => 'Node is not authorized or inactive.',
            ], 403);
        }

        return response()->json([
            'valid' => true,
            'namespace' => $domain->name_space,
            'domain' => $domain->url,
            'node_id' => $nodeId,
        ]);
    }

    public function device_activation(Request $request): JsonResponse
    {

        try {
            $deviceKey = read((string) $request->input('terminal_token', ''));
        } catch (\Throwable) {
            $deviceKey = null;
        }

        $bot = $deviceKey ? Bot::where('device_key', $deviceKey)->first() : null;
        if (! $bot) {
            return response()->json([
                'success' => false,
                'status' => 419,
                'message' => 'Terminal key is invalid or the registered device no longer exists. Register the device again.',
            ], 200);
        }

        $bot->ip_address = $request->ip();
        $bot->save();
        last_seen([
            'bot_id' => $bot->id,
            'ip_address' => $request->ip(),
        ]);
        if ($bot?->status == BotStatus::ACTIVE->value) {
            $client = Client::find($bot->client_id);

            return response()->json([
                'success' => true,
                'status' => $bot->status,
                'staffs' => $this->get_client_staff($client),
                'key' => write($bot->device_key),
                'terminal_name' => $bot->name,
                'client' => $client,
                'client_name' => $client->name,
                'stores' => $this->get_client_stores($client),
                'branches' => $this->get_client_branches($client),
            ], 200);
        }
        if ($bot?->status == BotStatus::PAIRING->value) {
            return response()->json([
                'success' => false,
                'status' => $bot->status,
            ], 200);
        }
        if ($bot) {
            return response()->json([
                'success' => false,
                'status' => $bot->status,
            ], 500);
        }

        return response()->json([
            'success' => false,
        ], 419);
    }

    public function register_device(Request $request): JsonResponse
    {
        $code = trim((string) $request->input('code', ''));

        if ($code === '') {
            return response()->json([
                'success' => false,
                'message' => 'Device code is required.',
            ], 422);
        }

        $bot = Bot::where('device_key', $code)->first();

        if (! $bot) {
            return response()->json([
                'success' => false,
                'message' => 'Device code not found.',
            ], 404);
        }

        $content = <<<HTML
                <p>Hello,</p>
                <p>A new device pairing request has been initiated for your account.</p>
                <p>Device Name: {$bot->name}</p>
                <a href="https://api.almaxcloud.com/api/v1/device/email/activate/{$bot->device_key}">Device Key: {$bot->device_key}</a>
                <p>Please review and approve this request in your account settings.</p>
                <p>Thank you.</p>
                <p></p>
                <p>https://api.almaxcloud.com/api/v1/device/email/activate/{$bot->device_key}</p>
            HTML;
        email(
            $bot->client->email,
            $content,
            'New Device Pairing Request',

        );
        $inactiveStatus = BotStatus::INACTIVE->value ?? 'inactive';
        if ($bot->status == $inactiveStatus || $bot->status == 'inactive') {
            $bot->status = BotStatus::PAIRING->value;
            $bot->save();

            // email(
            //     $bot->client->email,
            //     $content,
            //     'New Device Pairing Request',

            // );
            return response()->json([
                'success' => true,
                'status' => $bot->status,
                'key' => write($bot->device_key),
            ], 200);
        }
        // email(
        //     $bot->client->email,
        //     $content,
        //     'New Device Pairing Request',

        // );

        if ($bot->status === BotStatus::ACTIVE->value) {
            return response()->json([
                'success' => true,
                'status' => $bot->status,
                'key' => write($bot->device_key),
                'message' => 'Device is already active.',
            ], 200);
        }

        return response()->json([
            'success' => false,
            'status' => $bot->status,
            'message' => 'Device is already paired or not inactive.',
        ], 409);
    }

    /**
     * Load the account, wallet, and permission relationships used by Core X auth responses.
     */
    private function loadCoreXUserContext(User $user): bool
    {
        $user->loadMissing([
            'country',
            'state',
            'city',
            'client.owner',
            'wallet.bank',
            'wallet.assets.asset',
            'roles.permissions',
        ]);

        $isAdmin = $user->is_admin();
        if ($isAdmin) {
            $user->loadMissing([
                'client.wallet.bank',
                'client.wallet.assets.asset',
            ]);
        }

        return $isAdmin;
    }

    /**
     * Authenticate user & issue a device-bound API token.
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string|min:8',
        ]);
        try {
            $xnamespace = $request->header('Xsource');
            $xapp = XApp::where('name', $xnamespace)->first();

            if (! $xapp || $xapp->status !== 'published') {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid namespace.',
                    'data' => ['xnamespace' => $xnamespace],
                ], 419);
            }

            $user = User::with([
                'country',
                'state',
                'city',
                'client.owner',
                'wallet.bank',
                'wallet.assets.asset',
                'roles.permissions',
            ])->where('email', $request->email)->first();

            $passwordHash = $user?->password ?? $user?->pin ?? null;
            $isValidPassword = $user
                && (
                    ($passwordHash && Hash::check($request->password, $passwordHash))
                );

            if (! $user || ! $isValidPassword) {
                throw ValidationException::withMessages([
                    'email' => ['An Invalid credentials provided for Core-X authentication...'],
                ]);
            }

            $isAdmin = $this->loadCoreXUserContext($user);
            $abilities = user_access($user);
            $token = $user->createToken($xapp->tagline ?? $xapp->name, $abilities);

            return response()->json([
                'success' => true,
                'message' => 'Authentication successful.',
                'data' => [
                    'user' => [
                        'id' => make_uuid($user->id, 'user'),
                        'client_id' => $user->client_id ? make_uuid($user->client_id, 'client') : null,
                        'name' => $user->name,
                        'username' => $user->username,
                        'email' => $user->email,
                        'first_name' => $user->first_name,
                        'surname' => $user->surname,
                        'last_name' => $user->last_name,
                        'phone_number' => $user->phone_number,
                        'country' => $user->country?->name,
                        'state' => $user->state?->name,
                        'city' => $user->city?->name,
                        'bio' => $user->bio,
                        'profile_photo_url' => $user->profile_photo_url ?? 'https://api.dicebear.com/10.x/planets/svg?seed=happy',
                        'language' => $user->language,
                        'gender' => $user->gender,
                        'address' => $user->address,
                        'date_of_birth' => $user->date_of_birth,
                        'status' => $user->status,
                        'preferences' => $user->preferences,
                        'timezone' => $user->timezone,
                        'trust_score' => $user->trust_score ?? 0,
                        'user_access' => $abilities,
                        'has_pin' => $user->pin ? true : false,
                        'client' => [
                            'name' => $user->client->name,
                        ],
                        'store' => ! $isAdmin ? null : [
                            'name' => $user->client->name,
                            'wallet' => [
                                'uuid' => make_uuid($user->client->wallet?->id, 'wallet'),
                                'label' => $user->client->wallet?->label ?? null,
                                'icon_url' => $user->client->wallet?->icon_url ?? null,
                                'address' => $user->client->wallet?->address ?? null,
                                'number' => $user->client->wallet?->number ?? null,
                                'locked_balance' => $user->client->wallet?->locked_balance ?? 0,
                                'balance' => $user->client->wallet?->balance ?? 0,
                                'available_balance' => $user->client->wallet?->available_balance ?? 0,
                                'created_by' => $user->client->wallet?->created_by ?? null,
                                'provider' => $user->client->wallet?->provider ?? 'com.almaxcloud.corex',
                                'tag' => $user->client->wallet?->tag ?? null,
                                'metadata' => $user->client->wallet?->metadata ?? null,
                                'is_default' => $user->client->wallet?->is_default ?? null,
                                'is_active' => $user->client->wallet?->is_active ?? null,
                                'status' => $user->client->wallet?->status ?? null,
                                'last_balance_sync' => $user->client->wallet?->last_balance_sync ?? null,
                                'activated_at' => $user->client->wallet?->activated_at ?? null,
                                'deactivated_at' => $user->client->wallet?->deactivated_at ?? null,
                                'account_number' => $user->client->wallet?->account_number ?? null,
                                'account_name' => $user->client->wallet?->account_name ?? null,
                                'bank_id' => $user->client->wallet?->bank_id ?? null,
                                'bank_name' => $user->client->wallet?->bank?->name ?? null,
                                'assets' => $user->client->wallet?->assets->map(
                                    fn ($asset) => [
                                        'balance' => $asset->balance,
                                        'address' => $asset->address,
                                        'locked_balance' => $asset->locked_balance,
                                        'pending_balance' => $asset->pending_balance,
                                        'status' => $asset->status,
                                        'type' => $asset->asset?->type,
                                        'icon_url' => $asset->asset?->icon_url,
                                        'label' => $asset->asset?->label,
                                        'symbol' => $asset->asset?->symbol,
                                        'is_verified' => $asset->asset?->is_verified,
                                        'value' => $asset->asset?->value,
                                        'code' => $asset->asset?->code,
                                        'description' => $asset->asset?->description,
                                        'is_active' => $asset->asset?->is_active,
                                        'withdrawal_fee' => $asset->asset?->withdrawal_fee,
                                        'network_fee' => $asset->asset?->network_fee,
                                    ]
                                ),
                            ],
                        ],
                        'wallet' => [
                            'uuid' => make_uuid($user->wallet?->id, 'wallet'),
                            'label' => $user->wallet?->label ?? null,
                            'icon_url' => $user->wallet?->icon_url ?? null,
                            'address' => $user->wallet?->address ?? null,
                            'number' => $user->wallet?->number ?? null,
                            'locked_balance' => $user->wallet?->locked_balance ?? 0,
                            'balance' => $user->wallet?->balance ?? 0,
                            'available_balance' => $user->wallet?->available_balance ?? 0,
                            'created_by' => $user->wallet?->created_by ?? null,
                            'provider' => $user->wallet?->provider ?? 'com.almaxcloud.corex',
                            'tag' => $user->wallet?->tag ?? null,
                            'metadata' => $user->wallet?->metadata ?? null,
                            'is_default' => $user->wallet?->is_default ?? null,
                            'is_active' => $user->wallet?->is_active ?? null,
                            'status' => $user->wallet?->status ?? null,
                            'last_balance_sync' => $user->wallet?->last_balance_sync ?? null,
                            'activated_at' => $user->wallet?->activated_at ?? null,
                            'deactivated_at' => $user->wallet?->deactivated_at ?? null,
                            'account_number' => $user->wallet?->account_number ?? null,
                            'account_name' => $user->wallet?->account_name ?? null,
                            'bank_id' => $user->wallet?->bank_id ?? null,
                            'bank_name' => $user->wallet?->bank?->name ?? null,
                            'assets' => $user->wallet?->assets->map(
                                fn ($asset) => [
                                    'balance' => $asset->balance,
                                    'address' => $asset->address,
                                    'locked_balance' => $asset->locked_balance,
                                    'pending_balance' => $asset->pending_balance,
                                    'status' => $asset->status,
                                    'type' => $asset->asset?->type,
                                    'icon_url' => $asset->asset?->icon_url,
                                    'label' => $asset->asset?->label,
                                    'symbol' => $asset->asset?->symbol,
                                    'is_verified' => $asset->asset?->is_verified,
                                    'value' => $asset->asset?->value,
                                    'code' => $asset->asset?->code,
                                    'description' => $asset->asset?->description,
                                    'is_active' => $asset->asset?->is_active,
                                    'withdrawal_fee' => $asset->asset?->withdrawal_fee,
                                    'network_fee' => $asset->asset?->network_fee,
                                ]
                            ),
                        ],
                    ],
                    'token' => $token->plainTextToken,
                    'token_type' => 'Bearer',
                    'issued_at' => now()->toIso8601String(),
                ],
            ], 200);
        } catch (Exception $e) {
            Log::error('Validation failed during login', [
                'message' => $e->getMessage(),
            ]);
            throw ValidationException::withMessages([
                'error' => ['Invalid credentials provided for Core-X authentication..'],
            ]);
        }
    }

    /**
     * Authenticate user & issue a device-bound API token.
     */
    public function login_with_device(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->email)->first();

        $passwordHash = $user?->password ?? $user?->pin ?? null;
        $isValidPassword = $user
            && (
                ($passwordHash && Hash::check($request->password, $passwordHash))
                || ($user->pin && $user->pin === $request->password)
            );

        if (! $user || ! $isValidPassword) {
            throw ValidationException::withMessages([
                'email' => ['An Invalid credentials provided for Core-X authentication.'],
            ]);
        }

        // Default abilities for POS terminals / frontend clients if none provided
        $abilities = $request->input('abilities', [
            'pos:access',
            'pos:transactions',
            'pos:offline-sync',
        ]);

        // Issue token tied to device name
        $bot = Bot::where('device_key', read($request->terminal_token))->first();
        $token = $user->createToken($bot->name, $abilities);

        return response()->json([
            'success' => true,
            'message' => 'Authentication successful.',
            'data' => [
                'user' => new UserResource($user),
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'abilities' => $token->accessToken->abilities,
                'user_access' => user_access($user->id),
                'issued_at' => now()->toIso8601String(),
            ],
        ], 200);
    }

    /**
     * Fetch current authenticated user context.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $this->loadCoreXUserContext($user);
        $userAccess = user_access($user);

        return response()->json([
            'success' => true,
            'message' => 'Authentication successful.',
            'data' => [
                'user' => [
                    'id' => make_uuid($user->id, 'user'),
                    'client_id' => $user->client_id ? make_uuid($user->client_id, 'client') : null,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'first_name' => $user->first_name,
                    'surname' => $user->surname,
                    'last_name' => $user->last_name,
                    'phone_number' => $user->phone_number,
                    'country' => $user->country?->name,
                    'state' => $user->state?->name,
                    'city' => $user->city?->name,
                    'bio' => $user->bio,
                    'profile_photo_url' => $user->profile_photo_url ?? 'https://api.dicebear.com/10.x/planets/svg?seed=happy',
                    'language' => $user->language,
                    'gender' => $user->gender,
                    'address' => $user->address,
                    'date_of_birth' => $user->date_of_birth,
                    'status' => $user->status,
                    'preferences' => $user->preferences,
                    'timezone' => $user->timezone,
                    'trust_score' => $user->trust_score ?? 0,
                    'user_access' => $userAccess,
                    'has_pin' => $user->pin ? true : false,
                    'client' => [
                        'name' => $user->client->name,
                    ],
                    'store' => ! $isAdmin ? null : [
                        'name' => $user->client->name,
                        'wallet' => [
                            'uuid' => make_uuid($user->client->wallet?->id, 'wallet'),
                            'label' => $user->client->wallet?->label ?? null,
                            'icon_url' => $user->client->wallet?->icon_url ?? null,
                            'address' => $user->client->wallet?->address ?? null,
                            'number' => $user->client->wallet?->number ?? null,
                            'locked_balance' => $user->client->wallet?->locked_balance ?? 0,
                            'balance' => $user->client->wallet?->balance ?? 0,
                            'available_balance' => $user->client->wallet?->available_balance ?? 0,
                            'created_by' => $user->client->wallet?->created_by ?? null,
                            'provider' => $user->client->wallet?->provider ?? 'com.almaxcloud.corex',
                            'tag' => $user->client->wallet?->tag ?? null,
                            'metadata' => $user->client->wallet?->metadata ?? null,
                            'is_default' => $user->client->wallet?->is_default ?? null,
                            'is_active' => $user->client->wallet?->is_active ?? null,
                            'status' => $user->client->wallet?->status ?? null,
                            'last_balance_sync' => $user->client->wallet?->last_balance_sync ?? null,
                            'activated_at' => $user->client->wallet?->activated_at ?? null,
                            'deactivated_at' => $user->client->wallet?->deactivated_at ?? null,
                            'account_number' => $user->client->wallet?->account_number ?? null,
                            'account_name' => $user->client->wallet?->account_name ?? null,
                            'bank_id' => $user->client->wallet?->bank_id ?? null,
                            'bank_name' => $user->client->wallet?->bank?->name ?? null,
                            'assets' => $user->client->wallet?->assets->map(
                                fn ($asset) => [
                                    'balance' => $asset->balance,
                                    'address' => $asset->address,
                                    'locked_balance' => $asset->locked_balance,
                                    'pending_balance' => $asset->pending_balance,
                                    'status' => $asset->status,
                                    'type' => $asset->asset?->type,
                                    'icon_url' => $asset->asset?->icon_url,
                                    'label' => $asset->asset?->label,
                                    'symbol' => $asset->asset?->symbol,
                                    'is_verified' => $asset->asset?->is_verified,
                                    'value' => $asset->asset?->value,
                                    'code' => $asset->asset?->code,
                                    'description' => $asset->asset?->description,
                                    'is_active' => $asset->asset?->is_active,
                                    'withdrawal_fee' => $asset->asset?->withdrawal_fee,
                                    'network_fee' => $asset->asset?->network_fee,
                                ]
                            ),
                        ],
                    ],
                    'wallet' => [
                        'uuid' => make_uuid($user->wallet?->id, 'wallet'),
                        'label' => $user->wallet?->label ?? null,
                        'icon_url' => $user->wallet?->icon_url ?? null,
                        'address' => $user->wallet?->address ?? null,
                        'number' => $user->wallet?->number ?? null,
                        'locked_balance' => $user->wallet?->locked_balance ?? 0,
                        'balance' => $user->wallet?->balance ?? 0,
                        'available_balance' => $user->wallet?->available_balance ?? 0,
                        'created_by' => $user->wallet?->created_by ?? null,
                        'provider' => $user->wallet?->provider ?? 'com.almaxcloud.corex',
                        'tag' => $user->wallet?->tag ?? null,
                        'metadata' => $user->wallet?->metadata ?? null,
                        'is_default' => $user->wallet?->is_default ?? null,
                        'is_active' => $user->wallet?->is_active ?? null,
                        'status' => $user->wallet?->status ?? null,
                        'last_balance_sync' => $user->wallet?->last_balance_sync ?? null,
                        'activated_at' => $user->wallet?->activated_at ?? null,
                        'deactivated_at' => $user->wallet?->deactivated_at ?? null,
                        'account_number' => $user->wallet?->account_number ?? null,
                        'account_name' => $user->wallet?->account_name ?? null,
                        'bank_id' => $user->wallet?->bank_id ?? null,
                        'bank_name' => $user->wallet?->bank?->name ?? null,
                        'assets' => $user->wallet?->assets->map(
                            fn ($asset) => [
                                'balance' => $asset->balance,
                                'address' => $asset->address,
                                'locked_balance' => $asset->locked_balance,
                                'pending_balance' => $asset->pending_balance,
                                'status' => $asset->status,
                                'type' => $asset->asset?->type,
                                'icon_url' => $asset->asset?->icon_url,
                                'label' => $asset->asset?->label,
                                'symbol' => $asset->asset?->symbol,
                                'is_verified' => $asset->asset?->is_verified,
                                'value' => $asset->asset?->value,
                                'code' => $asset->asset?->code,
                                'description' => $asset->asset?->description,
                                'is_active' => $asset->asset?->is_active,
                                'withdrawal_fee' => $asset->asset?->withdrawal_fee,
                                'network_fee' => $asset->asset?->network_fee,
                            ]
                        ),
                    ],
                ],
                'token' => $request->bearerToken(),
                'token_type' => 'Bearer',
                'issued_at' => now()->toIso8601String(),
            ],
        ], 200);
    }

    /**
     * Fast authentication verification ping for offline-first clients (e.g., X-POS).
     */
    public function verifyToken(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'status' => 'authenticated',
            'timestamp' => now()->toIso8601String(),
            'device_id' => $request->user()->currentAccessToken()->id,
        ], 200);
    }

    /**
     * Logout from current device (Revoke active token).
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'success' => true,
            'message' => 'Successfully logged out from current device.',
        ], 200);
    }

    /**
     * Revoke all active sessions across all devices for this user.
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();

        return response()->json([
            'success' => true,
            'message' => 'All active device tokens have been revoked.',
        ], 200);
    }

    /**
     * List all active devices/terminals logged into this account.
     */
    public function activeDevices(Request $request): JsonResponse
    {
        $devices = $request->user()->tokens()->get(['id', 'name', 'abilities', 'last_used_at', 'created_at']);

        return response()->json([
            'success' => true,
            'data' => $devices,
        ], 200);
    }

    /**
     * Revoke a specific device token by token ID.
     */
    public function revokeDevice(Request $request, string $tokenId): JsonResponse
    {
        $deleted = $request->user()->tokens()->where('id', $tokenId)->delete();

        if (! $deleted) {
            return response()->json([
                'success' => false,
                'message' => 'Device session not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => "Device token [{$tokenId}] revoked successfully.",
        ], 200);
    }

    /**
     * Fetch all products for the authenticated user.
     */
    public function getProducts(Request $request): JsonResponse
    {
        $user = $request->user();
        $client = $user->client;
        if (! $client) {
            return response()->json([
                'success' => false,
                'message' => 'No client associated with the authenticated user.',
            ], 404);
        }
        if (! $client->products()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'No products found for the associated client.',
            ], 404);
        }

        // if (can_access('products')) {
        return response()->json([
            'success' => true,
            'data' => $client->products->map(
                fn ($p) => [
                    'id' => $p->id,
                    'uuid' => '#'.make_uuid($p->id, 'product'),
                    'name' => $p->name,
                    'brand' => $p->brand,
                    'sub_title' => $p->sub_title,
                    'sold' => $p->sold,
                    'image_url' => $p->images->first()?->storage_path,
                    'emoji' => $p->emoji ?: '📦',
                    'color' => $p->color ?: '#6B7280',
                    'sale_price' => $p->sale_price,
                    'available_stock' => $p->is_non_stock_item ? 9999 : $p->available_stock,
                    'category' => $p->category?->title,
                    'discount' => $p->discount,
                    'margin' => $p->margin,

                    // IMPORTANT
                    'labels' => $p->labels
                        ->map(
                            fn ($label) => [
                                'id' => $label->id,
                                'status' => $label->status,
                                'uuid' => '#'.make_uuid($label->id, 'label'),
                            ],
                        )
                        ->values(),
                    'sale_units' => $p->sale_units
                        ->map(
                            fn ($sale_unit) => [
                                'quantity' => $sale_unit->quantity,
                                'label' => $sale_unit->label,
                                'price' => $sale_unit->price,
                                'code' => $sale_unit->code,
                            ]
                        )
                        ->values(),
                ],
            ),
        ], 200);
        // } else {
        //     return response()->json([
        //         'success' => false,
        //         'message' => 'You do not have permission to access products.',
        //     ], 403);
        // }
    }

    /**
     * Fetch all staff members for the authenticated user.
     */
    public function getStaffs(Request $request): JsonResponse
    {
        $user = $request->user();
        $client = $user->client;
        if (! $client) {
            return response()->json([
                'success' => false,
                'message' => 'No client associated with the authenticated user.',
            ], 404);
        }
        if (! $client->staffs()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'No staff members found for the associated client.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->get_client_staff($client),
        ], 200);
    }

    private function get_client_branches(Client $client)
    {
        $branches = Branch::where(
            'client_id',
            $client->id
        )
            ->where('status', '!=', BranchStatus::SUSPENDED->value)
            ->where('status', '!=', BranchStatus::TERMINATED->value)
            ->get()
            ->map(
                fn ($branche) => [
                    'id' => $branche->id,
                    'manager' => $branche->manager->name,
                    'address' => $branche->address->country->flag.$branche->address->country->name.' '.$branche->address->state->name.' '.$branche->address->city->name.' '.$branche->address->address_line_1 ?? $branche->address->street.' '.$branche->address->phone_number,
                    'name' => $branche->name,
                    'code' => $branche->code,
                    'email' => $branche->email,
                    'phone_number' => $branche->phone_number,
                    'status' => $branche->status,
                ]
            )
            ->values();

        return $branches;
    }

    private function get_client_stores(Client $client)
    {
        $stores = Facility::where(
            'client_id',
            $client->id
        )
            ->where('type', FacilityType::STORE->value)
            ->where('status', '!=', FacilityStatus::SETUP->value)
            ->get();

        return $stores;
    }

    private function get_client_staff(Client $client)
    {

        $staffs = $client->staffs()->map(
            fn ($user) => [
                'id' => make_uuid($user->id, 'user'),
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'first_name' => $user->first_name,
                'surname' => $user->surname,
                'last_name' => $user->last_name,
                'phone_number' => $user->phone_number,
                'country' => $user->country?->name,
                'state' => $user->state?->name,
                'city' => $user->city?->name,
                'bio' => $user->bio,
                'profile_photo_path' => $user->profile_photo_path,
                'language' => $user->language,
                'gender' => $user->gender,
                'address' => $user->address,
                'date_of_birth' => $user->date_of_birth,
                'status' => $user->status,
                'preferences' => $user->preferences,
                'timezone' => $user->timezone,
                'has_pin' => (bool) $user->pin,
            ]
        )
            ->values();

        return $staffs;
    }
}
