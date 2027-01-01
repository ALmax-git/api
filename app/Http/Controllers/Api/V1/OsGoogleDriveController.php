<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FileSystemMount;
use App\Services\GoogleDriveService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class OsGoogleDriveController extends Controller
{
    public function __construct(private readonly GoogleDriveService $googleDrive) {}

    public function authorize(Request $request): JsonResponse
    {
        if (! $this->googleDrive->isConfigured()) {
            return response()->json([
                'message' => 'Google Drive OAuth is not configured on the Core X API server.',
            ], 503);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'return_to' => ['required', 'in:desktop,mobile'],
        ]);
        $name = trim($validated['name']);
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')) {
            throw ValidationException::withMessages(['name' => 'Use a short drive name without path separators.']);
        }
        if (FileSystemMount::query()->where('user_id', $request->user()->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'A network mount with this name already exists.']);
        }

        $state = Str::random(64);
        $codeVerifier = Str::random(96);
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        Cache::put($this->stateCacheKey($state), [
            'user_id' => (int) $request->user()->id,
            'name' => $name,
            'return_to' => $validated['return_to'],
            'code_verifier' => $codeVerifier,
        ], now()->addMinutes(10));

        return response()->json([
            'authorization_url' => $this->googleDrive->authorizationUrl($state, $codeChallenge),
        ]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = $request->query('state');
        if (! is_string($state) || strlen($state) < 32 || strlen($state) > 128) {
            return $this->returnToCoreX('desktop', 'invalid_state');
        }

        $stateData = Cache::pull($this->stateCacheKey($state));
        if (! is_array($stateData)
            || ! in_array($stateData['return_to'] ?? null, ['desktop', 'mobile'], true)
            || ! is_int($stateData['user_id'] ?? null)
            || ! is_string($stateData['name'] ?? null)
            || ! is_string($stateData['code_verifier'] ?? null)) {
            return $this->returnToCoreX('desktop', 'expired_state');
        }

        if ($request->query('error') !== null) {
            return $this->returnToCoreX($stateData['return_to'], 'cancelled');
        }
        $code = $request->query('code');
        if (! is_string($code) || $code === '') {
            return $this->returnToCoreX($stateData['return_to'], 'missing_code');
        }

        try {
            $tokens = $this->googleDrive->exchangeAuthorizationCode($code, $stateData['code_verifier']);
            if (empty($tokens['refresh_token'])) {
                return $this->returnToCoreX($stateData['return_to'], 'missing_refresh_token');
            }
            $profile = $this->googleDrive->accountProfile((string) $tokens['access_token']);
            $mount = FileSystemMount::query()->create([
                'user_id' => $stateData['user_id'],
                'name' => $stateData['name'],
                'provider' => 'google_drive',
                'remote_path' => '/',
                'google_account_id' => $profile['id'],
                'google_account_email' => $profile['email'],
                'google_access_token' => $tokens['access_token'],
                'google_refresh_token' => $tokens['refresh_token'],
                'google_token_expires_at' => now()->addSeconds(max(60, (int) ($tokens['expires_in'] ?? 3600))),
                'enabled' => true,
            ]);
            $this->googleDrive->probe($mount);
            $mount->forceFill(['last_checked_at' => now()])->save();
        } catch (Throwable) {
            if (isset($mount)) {
                $mount->delete();
            }

            return $this->returnToCoreX($stateData['return_to'], 'connection_failed');
        }

        return $this->returnToCoreX($stateData['return_to'], 'connected');
    }

    private function stateCacheKey(string $state): string
    {
        return 'corex-google-drive-oauth:'.hash('sha256', $state);
    }

    private function returnToCoreX(string $target, string $status): RedirectResponse
    {
        $frontendUrl = trim((string) config('services.google_drive.frontend_url'));
        if ($frontendUrl === '') {
            $frontendUrl = 'https://app.almaxcloud.com';
        }
        $path = $target === 'mobile' ? '/mobile' : '/';
        $separator = str_contains($frontendUrl, '?') ? '&' : '?';

        return redirect()->away(rtrim($frontendUrl, '/').$path.$separator.http_build_query([
            'google_drive' => $status,
        ], '', '&', PHP_QUERY_RFC3986));
    }
}
