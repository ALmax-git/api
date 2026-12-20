<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\XApp;
use App\Models\XDeveloper;
use App\Models\XOAuthApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Client as PassportClient;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

class OAuthApplicationController extends Controller
{
    private const ALLOWED_SCOPES = ['profile', 'email', 'phone'];

    private const ALLOWED_WEBHOOK_EVENTS = ['user.authorized'];

    public function show(Request $request, int $appId): JsonResponse
    {
        $app = $this->developerApp($request, $appId);
        $integration = XOAuthApplication::query()
            ->with('passportClient')
            ->where('x_app_id', $app->id)
            ->first();

        return response()->json([
            'data' => [
                'oauth' => $integration ? $this->serialize($integration) : null,
            ],
        ]);
    }

    public function update(Request $request, int $appId, ClientRepository $clients): JsonResponse
    {
        $app = $this->developerApp($request, $appId);
        $validated = $request->validate([
            'client_type' => ['required', Rule::in(['public', 'confidential'])],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:10'],
            'redirect_uris.*' => ['required', 'string', 'max:2048', 'distinct'],
            'allowed_scopes' => ['sometimes', 'array', 'min:1', 'max:3'],
            'allowed_scopes.*' => ['required', 'string', Rule::in(self::ALLOWED_SCOPES), 'distinct'],
            'webhook_url' => ['nullable', 'url', 'max:2048'],
            'webhook_events' => ['nullable', 'array', 'max:1'],
            'webhook_events.*' => ['required', 'string', Rule::in(self::ALLOWED_WEBHOOK_EVENTS), 'distinct'],
        ]);

        $this->validateRedirectUris($validated['redirect_uris'], $validated['client_type']);
        $this->validateWebhookUrl($validated['webhook_url'] ?? null);

        $validated['allowed_scopes'] ??= ['profile', 'email'];
        $validated['webhook_events'] = empty($validated['webhook_url'])
            ? []
            : ($validated['webhook_events'] ?? self::ALLOWED_WEBHOOK_EVENTS);

        $result = DB::transaction(function () use ($app, $validated, $clients): array {
            $lockedApp = XApp::query()->lockForUpdate()->findOrFail($app->id);
            $integration = XOAuthApplication::query()
                ->where('x_app_id', $lockedApp->id)
                ->lockForUpdate()
                ->first();
            $client = $integration?->is_active
                ? PassportClient::query()->find($integration->passport_client_id)
                : null;
            $creating = ! $client || $client->revoked;

            if (! $creating && $client->confidential() !== ($validated['client_type'] === 'confidential')) {
                throw ValidationException::withMessages([
                    'client_type' => ['Client type cannot be changed. Revoke this OAuth client and register a new one.'],
                ]);
            }

            if ($creating) {
                if ($client) {
                    $this->revokeClient($client);
                }

                $client = $clients->createAuthorizationCodeGrantClient(
                    $lockedApp->tagline ?: $lockedApp->name,
                    $validated['redirect_uris'],
                    $validated['client_type'] === 'confidential',
                );
            } else {
                $client->name = $lockedApp->tagline ?: $lockedApp->name;
                $client->redirect_uris = $validated['redirect_uris'];
                $client->save();
            }

            $webhookUrlChanged = $integration?->webhook_url !== ($validated['webhook_url'] ?? null);
            $plainWebhookSecret = null;
            if (! empty($validated['webhook_url']) && ($creating || $webhookUrlChanged || ! $integration?->webhook_secret)) {
                $plainWebhookSecret = Str::random(64);
            }

            $attributes = [
                'passport_client_id' => $client->getKey(),
                'subject_key' => $integration?->subject_key ?: Str::random(64),
                'allowed_scopes' => $validated['allowed_scopes'],
                'webhook_url' => $validated['webhook_url'] ?? null,
                'webhook_events' => $validated['webhook_events'],
                'is_active' => true,
            ];

            if ($plainWebhookSecret !== null || empty($validated['webhook_url'])) {
                $attributes['webhook_secret'] = $plainWebhookSecret;
            }

            if (! $integration) {
                $integration = new XOAuthApplication(['x_app_id' => $lockedApp->id]);
            }

            $integration->fill($attributes);
            $integration->save();

            return [
                'integration' => $integration->fresh(),
                'client' => $client,
                'client_secret' => $creating ? $client->plainSecret : null,
                'webhook_secret' => $plainWebhookSecret,
                'created' => $creating,
            ];
        });

        $data = $this->serialize($result['integration'], $result['client']);
        if ($result['client_secret'] !== null) {
            $data['client_secret'] = $result['client_secret'];
        }
        if ($result['webhook_secret'] !== null) {
            $data['webhook_secret'] = $result['webhook_secret'];
        }

        return response()->json(['data' => ['oauth' => $data]], $result['created'] ? 201 : 200);
    }

    public function rotateWebhookSecret(Request $request, int $appId): JsonResponse
    {
        $app = $this->developerApp($request, $appId);
        $integration = XOAuthApplication::query()
            ->where('x_app_id', $app->id)
            ->where('is_active', true)
            ->firstOrFail();

        abort_if($integration->webhook_url === null, 409, 'Configure a webhook URL before rotating its signing secret.');

        $secret = Str::random(64);
        $integration->webhook_secret = $secret;
        $integration->save();

        return response()->json([
            'data' => [
                'webhook_secret' => $secret,
            ],
        ]);
    }

    public function destroy(Request $request, int $appId): JsonResponse
    {
        $app = $this->developerApp($request, $appId);
        $integration = XOAuthApplication::query()
            ->where('x_app_id', $app->id)
            ->firstOrFail();

        DB::transaction(function () use ($integration): void {
            $client = PassportClient::query()->find($integration->passport_client_id);
            if ($client) {
                $this->revokeClient($client);
            }

            $integration->forceFill(['is_active' => false])->save();
        });

        return response()->json(['message' => 'OAuth sign-in has been disabled for this app.']);
    }

    private function developerApp(Request $request, int $appId): XApp
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Sign in to continue.');

        $developerQuery = XDeveloper::query()
            ->where('user_id', $user->id)
            ->where('is_internal', false);

        if ($user->client_id) {
            $developerQuery->where('client_id', $user->client_id);
        } else {
            $developerQuery->whereNull('client_id');
        }

        $developer = $developerQuery->firstOrFail();
        $developerStatus = $developer->status?->value ?? (string) $developer->status;
        abort_unless(
            in_array($developerStatus, ['active', 'pending_verification', 'under_review'], true),
            403,
            'This developer account cannot manage OAuth clients.',
        );

        $app = $developer->apps()->whereKey($appId)->firstOrFail();
        abort_if($app->is_system, 403, 'System apps cannot be managed as developer OAuth clients.');
        abort_unless($app->status === 'published', 409, 'Publish this app before enabling Core-X sign-in.');

        return $app;
    }

    /** @param list<string> $redirectUris */
    private function validateRedirectUris(array $redirectUris, string $clientType): void
    {
        foreach ($redirectUris as $redirectUri) {
            $parts = parse_url($redirectUri);
            if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                throw ValidationException::withMessages([
                    'redirect_uris' => ['Redirect URIs cannot contain credentials or fragments.'],
                ]);
            }

            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
            $isLocalHttp = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
            $isHttps = $scheme === 'https' && $host !== '';
            $isNativeScheme = $clientType === 'public'
                && $host === ''
                && $scheme !== ''
                && ! in_array($scheme, ['http', 'https', 'javascript', 'data', 'file'], true)
                && isset($parts['path']);

            if (! $isHttps && ! $isLocalHttp && ! $isNativeScheme) {
                throw ValidationException::withMessages([
                    'redirect_uris' => ['Use HTTPS, a localhost HTTP URL, or a registered native-app scheme for public clients.'],
                ]);
            }
        }
    }

    private function validateWebhookUrl(?string $webhookUrl): void
    {
        if ($webhookUrl === null) {
            return;
        }

        $parts = parse_url($webhookUrl);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw ValidationException::withMessages([
                'webhook_url' => ['Webhook URLs cannot contain credentials or fragments.'],
            ]);
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $isLocalHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        $isLocalHttp = ($parts['scheme'] ?? null) === 'http'
            && $isLocalHost
            && app()->environment('local');
        if (($parts['scheme'] ?? null) !== 'https' && ! $isLocalHttp) {
            throw ValidationException::withMessages([
                'webhook_url' => ['Webhook URLs must use HTTPS outside localhost development.'],
            ]);
        }

        if (
            (! $isLocalHost && filter_var($host, FILTER_VALIDATE_IP))
            || preg_match('/(^|\.)(localhost|local|internal|test)$/i', $host) === 1 && ! app()->environment('local')
        ) {
            throw ValidationException::withMessages([
                'webhook_url' => ['Webhook URLs must use a public DNS host outside local development.'],
            ]);
        }
    }

    private function revokeClient(PassportClient $client): void
    {
        $client->revoked = true;
        $client->save();

        $tokenIds = Passport::token()->newQuery()
            ->where('client_id', $client->getKey())
            ->pluck('id');

        Passport::token()->newQuery()->whereIn('id', $tokenIds)->update(['revoked' => true]);
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
    }

    /** @return array<string, mixed> */
    private function serialize(XOAuthApplication $integration, ?PassportClient $client = null): array
    {
        $client ??= $integration->passportClient;

        return [
            'client_id' => $integration->passport_client_id,
            'client_type' => $client?->confidential() ? 'confidential' : 'public',
            'redirect_uris' => $client?->redirect_uris ?? [],
            'allowed_scopes' => $integration->allowed_scopes ?? [],
            'webhook_url' => $integration->webhook_url,
            'webhook_events' => $integration->webhook_events ?? [],
            'is_active' => $integration->is_active,
        ];
    }
}
