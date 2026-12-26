<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CoreXBrowserSessionController extends Controller
{
    public function ticket(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Sign in to continue.');

        $validated = $request->validate([
            'url' => ['required', 'url', 'max:2048'],
        ]);
        $parts = parse_url($validated['url']);
        abort_unless(is_array($parts), 422, 'The browser address is invalid.');

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        abort_if(
            isset($parts['user'])
                || isset($parts['pass'])
                || $scheme !== 'https',
            422,
            'Remote browsing requires an HTTPS address.',
        );

        $secret = (string) config('services.corex_browser.ticket_secret');
        $serviceUrl = trim((string) config('services.corex_browser.url'));
        abort_if(
            strlen($secret) < 32 || $serviceUrl === '',
            503,
            'Core X Remote Browser is not configured for this API environment.',
        );

        $issuedAt = now()->timestamp;
        $payload = [
            'aud' => 'corex-browser',
            'sub' => (string) $user->uuid,
            'jti' => (string) Str::uuid(),
            'iat' => $issuedAt,
            'exp' => $issuedAt + 90,
            'url' => $validated['url'],
        ];
        $encodedPayload = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $encodedPayload, $secret, true);
        $ticket = $encodedPayload.'.'.$this->base64UrlEncode($signature);

        return response()->json([
            'data' => [
                'ticket' => $ticket,
                'service_url' => rtrim($serviceUrl, '/'),
                'expires_at' => now()->addSeconds(90)->toIso8601String(),
            ],
        ]);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
