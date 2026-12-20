<?php

namespace App\Http\Middleware;

use App\Models\XOAuthApplication;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class ValidateCoreXOAuthRequest
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $oauthPath = trim((string) config('passport.path', 'oauth'), '/');
        $authorizationPath = $oauthPath.'/authorize';
        $tokenPath = $oauthPath.'/token';

        if ($request->isMethod('GET') && $request->is($authorizationPath)) {
            $codeChallenge = $request->query('code_challenge');
            $state = $request->query('state');
            if (
                $request->query('response_type') !== 'code'
                || $request->query('code_challenge_method') !== 'S256'
                || ! is_string($codeChallenge)
                || preg_match('/^[A-Za-z0-9_-]{43}$/', $codeChallenge) !== 1
                || ! is_string($state)
                || strlen($state) < 16
                || strlen($state) > 256
            ) {
                return response()->view('oauth.error', [
                    'message' => 'Core-X sign-in requires Authorization Code, a valid state value, and PKCE using S256.',
                ], 400);
            }

            $scopeString = trim((string) $request->query('scope', ''));
            $requestedScopes = $scopeString === ''
                ? []
                : (preg_split('/\s+/', $scopeString) ?: []);
            if ($requestedScopes === []) {
                $requestedScopes = Passport::defaultScopes();
            }

            if (! $this->activeApplication((string) $request->query('client_id', ''), $requestedScopes)) {
                return response()->view('oauth.error', [
                    'message' => 'This application is unavailable for Core-X sign-in.',
                ], 403);
            }
        }

        // Re-check the client when the user submits consent. This closes the
        // window where an app or its developer is disabled after the consent
        // page was rendered but before Passport issues an authorization code.
        if ($request->isMethod('POST') && $request->is($authorizationPath)) {
            $clientId = $request->input('client_id');

            if (! is_string($clientId) || ! $this->activeApplication($clientId)) {
                return response()->view('oauth.error', [
                    'message' => 'This application is no longer available for Core-X sign-in.',
                ], 403);
            }
        }

        if ($request->isMethod('POST') && $request->is($tokenPath)) {
            $grantType = (string) $request->input('grant_type', '');
            if (! in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
                return response()->json([
                    'error' => 'unsupported_grant_type',
                    'error_description' => 'Core-X supports authorization_code and refresh_token grants only.',
                ], 400, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
            }

            $bodyClientId = $request->input('client_id');
            $basicClientId = $request->getUser();

            if (is_string($basicClientId) && $basicClientId !== '') {
                if (
                    is_string($bodyClientId)
                    && $bodyClientId !== ''
                    && ! hash_equals($basicClientId, $bodyClientId)
                ) {
                    return response()->json([
                        'error' => 'invalid_client',
                        'error_description' => 'The authenticated client does not match the requested client.',
                    ], 401, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
                }

                $clientId = $basicClientId;
            } else {
                $clientId = is_string($bodyClientId) ? $bodyClientId : '';
            }

            if (! $this->activeApplication($clientId)) {
                return response()->json([
                    'error' => 'invalid_client',
                    'error_description' => 'This application is unavailable for Core-X sign-in.',
                ], 401, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
            }
        }

        return $next($request);
    }

    /** @param list<string> $requestedScopes */
    private function activeApplication(string $clientId, array $requestedScopes = []): bool
    {
        if ($clientId === '') {
            return false;
        }

        $integration = XOAuthApplication::query()
            ->where('passport_client_id', $clientId)
            ->where('is_active', true)
            ->whereHas('app', function ($query): void {
                $query->where('status', 'published')
                    ->whereHas('developer', fn ($developerQuery) => $developerQuery->where('status', 'active'));
            })
            ->first();

        return $integration !== null
            && array_diff($requestedScopes, $integration->allowed_scopes ?? []) === [];
    }
}
