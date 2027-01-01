<?php

namespace App\Services;

use App\Models\FileSystemMount;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class GoogleDriveService
{
    private const string AuthorizationEndpoint = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const string TokenEndpoint = 'https://oauth2.googleapis.com/token';

    private const string DriveApiEndpoint = 'https://www.googleapis.com/drive/v3';

    private const string UserInfoEndpoint = 'https://openidconnect.googleapis.com/v1/userinfo';

    private const string DriveScope = 'https://www.googleapis.com/auth/drive';

    public function isConfigured(): bool
    {
        return is_string(config('services.google_drive.client_id'))
            && trim(config('services.google_drive.client_id')) !== ''
            && is_string(config('services.google_drive.client_secret'))
            && trim(config('services.google_drive.client_secret')) !== ''
            && is_string(config('services.google_drive.redirect_uri'))
            && trim(config('services.google_drive.redirect_uri')) !== '';
    }

    public function authorizationUrl(string $state, string $codeChallenge): string
    {
        $this->ensureConfigured();

        return self::AuthorizationEndpoint.'?'.http_build_query([
            'client_id' => config('services.google_drive.client_id'),
            'redirect_uri' => config('services.google_drive.redirect_uri'),
            'response_type' => 'code',
            'scope' => 'openid email profile '.self::DriveScope,
            'access_type' => 'offline',
            'include_granted_scopes' => 'true',
            'prompt' => 'consent select_account',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed> */
    public function exchangeAuthorizationCode(string $code, string $codeVerifier): array
    {
        $this->ensureConfigured();

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(8)
                ->timeout(20)
                ->post(self::TokenEndpoint, [
                    'client_id' => config('services.google_drive.client_id'),
                    'client_secret' => config('services.google_drive.client_secret'),
                    'code' => $code,
                    'code_verifier' => $codeVerifier,
                    'grant_type' => 'authorization_code',
                    'redirect_uri' => config('services.google_drive.redirect_uri'),
                ]);
        } catch (Throwable $exception) {
            throw new RuntimeException('Google authorization could not be completed.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Google rejected the authorization code. Restart the Drive connection and try again.');
        }

        $tokens = $response->json();
        if (! is_array($tokens) || empty($tokens['access_token'])) {
            throw new RuntimeException('Google did not return an access token. Restart the Drive connection and try again.');
        }

        return $tokens;
    }

    /** @return array{id:string,email:string} */
    public function accountProfile(string $accessToken): array
    {
        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->connectTimeout(8)
                ->timeout(15)
                ->get(self::UserInfoEndpoint);
        } catch (Throwable $exception) {
            throw new RuntimeException('Google account details could not be read.', previous: $exception);
        }

        $profile = $response->json();
        if (! $response->successful() || ! is_array($profile) || empty($profile['sub']) || empty($profile['email']) || ($profile['email_verified'] ?? false) !== true) {
            throw new RuntimeException('Google did not provide a verified account email.');
        }

        return ['id' => (string) $profile['sub'], 'email' => (string) $profile['email']];
    }

    /** @return array{items:array<int,array<string,mixed>>,next_page_token:?string} */
    public function list(FileSystemMount $mount, string $folderId = 'root', ?string $pageToken = null): array
    {
        $folderId = $folderId !== '' ? $folderId : 'root';
        if (! preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', $folderId)) {
            throw new RuntimeException('The Google Drive folder reference is invalid.');
        }

        $query = [
            'q' => "'{$folderId}' in parents and trashed = false",
            'pageSize' => 1000,
            'orderBy' => 'folder,name',
            'fields' => 'nextPageToken,files(id,name,mimeType,size,modifiedTime,parents,shortcutDetails)',
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ];
        if ($pageToken !== null && $pageToken !== '') {
            $query['pageToken'] = $pageToken;
        }
        $response = $this->apiRequest($mount, 'GET', '/files', $query);
        $files = $response->json('files', []);
        if (! is_array($files)) {
            throw new RuntimeException('Google Drive returned an invalid folder listing.');
        }

        $items = [];
        foreach ($files as $file) {
            if (! is_array($file) || empty($file['id'])) {
                continue;
            }
            $mimeType = (string) ($file['mimeType'] ?? 'application/octet-stream');
            $isFolder = $mimeType === 'application/vnd.google-apps.folder';
            $items[] = [
                'id' => (string) $file['id'],
                'path' => (string) $file['id'],
                'name' => (string) ($file['name'] ?? 'Untitled'),
                'type' => $isFolder ? 'folder' : 'file',
                'size' => $isFolder ? 0 : (int) ($file['size'] ?? 0),
                'mime_type' => $mimeType,
                'updated_at' => $file['modifiedTime'] ?? null,
                'google_native' => str_starts_with($mimeType, 'application/vnd.google-apps.'),
            ];
        }

        return [
            'items' => $items,
            'next_page_token' => $response->json('nextPageToken') !== null
                ? (string) $response->json('nextPageToken')
                : null,
        ];
    }

    /** @return array{contents:string,name:string,mime_type:string} */
    public function download(FileSystemMount $mount, string $fileId): array
    {
        $this->validateFileId($fileId);
        $metadata = $this->apiRequest($mount, 'GET', '/files/'.rawurlencode($fileId), [
            'fields' => 'id,name,mimeType',
            'supportsAllDrives' => 'true',
        ])->json();
        if (! is_array($metadata) || empty($metadata['name'])) {
            throw new RuntimeException('Google Drive file details could not be read.');
        }

        $name = (string) $metadata['name'];
        $mimeType = (string) ($metadata['mimeType'] ?? 'application/octet-stream');
        $nativeExports = [
            'application/vnd.google-apps.document' => ['application/pdf', '.pdf'],
            'application/vnd.google-apps.spreadsheet' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', '.xlsx'],
            'application/vnd.google-apps.presentation' => ['application/pdf', '.pdf'],
            'application/vnd.google-apps.drawing' => ['application/pdf', '.pdf'],
        ];

        if (isset($nativeExports[$mimeType])) {
            [$exportMimeType, $extension] = $nativeExports[$mimeType];
            $response = $this->apiRequest($mount, 'GET', '/files/'.rawurlencode($fileId).'/export', [
                'mimeType' => $exportMimeType,
            ]);
            if (! str_ends_with(strtolower($name), $extension)) {
                $name .= $extension;
            }
            $mimeType = $exportMimeType;
        } else {
            $response = $this->apiRequest($mount, 'GET', '/files/'.rawurlencode($fileId), [
                'alt' => 'media',
                'supportsAllDrives' => 'true',
            ]);
        }

        if (strlen($response->body()) > 52428800) {
            throw new RuntimeException('Google Drive files larger than 50 MB cannot be transferred in this operation.');
        }

        return ['contents' => $response->body(), 'name' => $name, 'mime_type' => $mimeType];
    }

    public function upload(FileSystemMount $mount, string $path, string $contents): void
    {
        if (strlen($contents) > 52428800) {
            throw new RuntimeException('Files larger than 50 MB cannot be transferred in this operation.');
        }
        $segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));
        $name = array_pop($segments);
        if (! is_string($name) || $name === '' || $name === '.' || $name === '..' || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new RuntimeException('The Google Drive file name is invalid.');
        }
        $parentId = $segments !== [] ? (string) end($segments) : 'root';
        if ($parentId !== 'root') {
            $this->validateFileId($parentId);
        }

        $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMimeType = $fileInfo !== false ? finfo_buffer($fileInfo, $contents) : false;
        if ($fileInfo !== false) {
            finfo_close($fileInfo);
        }
        $mimeType = is_string($detectedMimeType) && $detectedMimeType !== '' ? $detectedMimeType : 'application/octet-stream';
        $metadata = ['name' => $name];
        if ($parentId !== 'root') {
            $metadata['parents'] = [$parentId];
        }

        $start = $this->apiRequest($mount, 'POST', '/upload/drive/v3/files', [
            'uploadType' => 'resumable',
            'fields' => 'id,name,mimeType,size,modifiedTime',
        ], $metadata, [
            'X-Upload-Content-Type' => $mimeType,
            'X-Upload-Content-Length' => (string) strlen($contents),
        ], true);
        $uploadUrl = (string) $start->header('Location');
        $parts = parse_url($uploadUrl);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'www.googleapis.com'
            || ! str_starts_with((string) ($parts['path'] ?? ''), '/upload/drive/v3/files')) {
            throw new RuntimeException('Google Drive returned an invalid resumable upload address.');
        }

        $upload = Http::withToken($this->accessToken($mount))
            ->withBody($contents, $mimeType)
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(8)
            ->timeout(90)
            ->put($uploadUrl);
        if (! $upload->successful()) {
            throw new RuntimeException('Google Drive could not finish uploading this file.');
        }
    }

    public function createDirectory(FileSystemMount $mount, string $parentId, string $name): void
    {
        if ($parentId !== '') {
            $this->validateFileId($parentId);
        }
        $metadata = [
            'name' => $name,
            'mimeType' => 'application/vnd.google-apps.folder',
        ];
        if ($parentId !== '' && $parentId !== 'root') {
            $metadata['parents'] = [$parentId];
        }

        $this->apiRequest($mount, 'POST', '/files', ['fields' => 'id'], $metadata);
    }

    public function delete(FileSystemMount $mount, string $fileId): void
    {
        $this->validateFileId($fileId);
        $this->apiRequest($mount, 'DELETE', '/files/'.rawurlencode($fileId), ['supportsAllDrives' => 'true']);
    }

    public function rename(FileSystemMount $mount, string $fileId, string $newName): void
    {
        $this->validateFileId($fileId);
        $this->apiRequest($mount, 'PATCH', '/files/'.rawurlencode($fileId), ['supportsAllDrives' => 'true'], ['name' => $newName]);
    }

    public function probe(FileSystemMount $mount): void
    {
        $response = $this->apiRequest($mount, 'GET', '/about', ['fields' => 'user(emailAddress)']);
        if (empty($response->json('user.emailAddress'))) {
            throw new RuntimeException('The Google Drive account could not be verified.');
        }
    }

    private function apiRequest(
        FileSystemMount $mount,
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
        array $headers = [],
        bool $uploadEndpoint = false,
    ): Response {
        $baseUrl = $uploadEndpoint ? 'https://www.googleapis.com' : self::DriveApiEndpoint;
        $url = $baseUrl.$path;
        if ($query !== []) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $response = $this->sendDriveRequest($mount, $method, $url, $json, $headers);
        if ($response->status() === 401) {
            $this->accessToken($mount, true);
            $response = $this->sendDriveRequest($mount, $method, $url, $json, $headers);
        }
        if (! $response->successful()) {
            throw new RuntimeException('Google Drive rejected this request (HTTP '.$response->status().'). Reconnect the account if the error continues.');
        }

        return $response;
    }

    private function sendDriveRequest(FileSystemMount $mount, string $method, string $url, ?array $json, array $headers): Response
    {
        $request = Http::withToken($this->accessToken($mount))
            ->acceptJson()
            ->connectTimeout(8)
            ->timeout(30)
            ->withHeaders($headers);
        if ($json !== null) {
            $request = $request->asJson();
        }

        try {
            return $request->send($method, $url, $json !== null ? ['json' => $json] : []);
        } catch (Throwable $exception) {
            throw new RuntimeException('Google Drive could not be reached.', previous: $exception);
        }
    }

    private function accessToken(FileSystemMount $mount, bool $forceRefresh = false): string
    {
        if (! $forceRefresh && $mount->google_access_token
            && $mount->google_token_expires_at?->isAfter(now()->addMinute())) {
            return (string) $mount->google_access_token;
        }

        $refreshToken = (string) $mount->google_refresh_token;
        if ($refreshToken === '') {
            throw new RuntimeException('This Google Drive connection has expired. Reconnect the Google account.');
        }
        $this->ensureConfigured();

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(8)
                ->timeout(20)
                ->post(self::TokenEndpoint, [
                    'client_id' => config('services.google_drive.client_id'),
                    'client_secret' => config('services.google_drive.client_secret'),
                    'refresh_token' => $refreshToken,
                    'grant_type' => 'refresh_token',
                ]);
        } catch (Throwable $exception) {
            throw new RuntimeException('Google Drive authorization could not be refreshed.', previous: $exception);
        }

        $tokens = $response->json();
        if (! $response->successful() || ! is_array($tokens) || empty($tokens['access_token'])) {
            throw new RuntimeException('Google Drive authorization has expired. Reconnect the Google account.');
        }

        $mount->forceFill([
            'google_access_token' => $tokens['access_token'],
            'google_token_expires_at' => now()->addSeconds(max(60, (int) ($tokens['expires_in'] ?? 3600))),
        ])->save();

        return (string) $tokens['access_token'];
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Google Drive is not configured. Add its OAuth client ID, secret, and redirect URI to the Core X API .env file.');
        }
    }

    private function validateFileId(string $fileId): void
    {
        if (! preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', $fileId)) {
            throw new RuntimeException('The Google Drive file reference is invalid.');
        }
    }
}
