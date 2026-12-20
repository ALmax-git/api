<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\XOAuthApplication;
use App\Support\OAuthSubject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

class OAuthUserInfoController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $accessToken = $user->currentAccessToken();
        abort_unless($accessToken instanceof AccessToken, 401);
        $integration = XOAuthApplication::query()
            ->where('passport_client_id', $accessToken->client_id)
            ->where('is_active', true)
            ->whereHas('app', function ($query): void {
                $query->where('status', 'published')
                    ->whereHas('developer', fn ($developerQuery) => $developerQuery->where('status', 'active'));
            })
            ->firstOrFail();

        $claims = [
            'sub' => app(OAuthSubject::class)->forUser($user, $integration),
        ];

        if ($user->tokenCan('profile')) {
            $claims += [
                'name' => $user->name,
                'preferred_username' => $user->username,
                'picture' => $user->profile_photo_url,
            ];
        }

        if ($user->tokenCan('email')) {
            $claims += [
                'email' => $user->email,
                'email_verified' => $user->email_verified_at !== null,
            ];
        }

        if ($user->tokenCan('phone')) {
            $claims['phone_number'] = $user->phone_number;
        }

        return response()->json($claims)->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $accessToken = $user->currentAccessToken();
        abort_unless($accessToken instanceof AccessToken, 401);

        DB::transaction(function () use ($accessToken): void {
            $accessToken->revoke();

            Passport::refreshToken()->newQuery()
                ->where('access_token_id', $accessToken->getKey())
                ->update(['revoked' => true]);
        });

        return response()->json(['revoked' => true])->header('Cache-Control', 'no-store');
    }
}
