<?php

namespace App\Services;

use App\Models\FileSystemMount;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class FileSystemMountService
{
    private const string DavNamespace = 'DAV:';

    public function __construct(private readonly GoogleDriveService $googleDrive) {}

    public function supportsSftp(): bool
    {
        return extension_loaded('ssh2');
    }

    public function normalizeWebDavEndpoint(string $endpoint): string
    {
        $endpoint = rtrim(trim($endpoint), '/');
        $parts = parse_url($endpoint);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new RuntimeException('Use a secure HTTPS WebDAV URL without embedded credentials or query parameters.');
        }

        $endpointPath = trim(rawurldecode((string) ($parts['path'] ?? '')), '/');
        if (in_array('.', explode('/', $endpointPath), true) || in_array('..', explode('/', $endpointPath), true)) {
            throw new RuntimeException('The WebDAV URL contains an invalid path.');
        }

        $this->resolvePublicHost((string) $parts['host']);

        return $endpoint;
    }

    public function normalizeRootPath(string $path): string
    {
        return '/'.trim($this->normalizeRelativePath($path), '/');
    }

    public function probe(FileSystemMount $mount): void
    {
        if ($mount->provider === 'webdav') {
            $this->webDavRequest($mount, 'PROPFIND', $this->webDavUrl($mount, ''), [
                'Depth' => '0',
                'Content-Type' => 'application/xml; charset=utf-8',
            ], $this->propFindBody());

            return;
        }

        if ($mount->provider === 'google_drive') {
            $this->googleDrive->probe($mount);

            return;
        }

        $this->sftpConnection($mount);
    }

    /** @return array<int, array{id:string,path:string,name:string,type:string,size:int,mime_type:?string,updated_at:?string}> */
    public function list(FileSystemMount $mount, string $path = ''): array
    {
        return $this->listPage($mount, $path)['items'];
    }

    /** @return array{items:array<int,array<string,mixed>>,next_page_token:?string} */
    public function listPage(FileSystemMount $mount, string $path = '', ?string $pageToken = null): array
    {
        $path = $this->normalizeRelativePath($path);

        if ($mount->provider === 'google_drive') {
            return $this->googleDrive->list($mount, $path !== '' ? $path : 'root', $pageToken);
        }

        if ($mount->provider === 'sftp') {
            return ['items' => $this->listSftp($mount, $path), 'next_page_token' => null];
        }

        $response = $this->webDavRequest($mount, 'PROPFIND', $this->webDavUrl($mount, $path), [
            'Depth' => '1',
            'Content-Type' => 'application/xml; charset=utf-8',
        ], $this->propFindBody());

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            if (! $document->loadXML($response->body(), LIBXML_NONET | LIBXML_NOBLANKS)) {
                throw new RuntimeException('The WebDAV server returned an invalid directory listing.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', self::DavNamespace);
        $requestPath = $this->webDavPath($mount, $path);
        $mountRootPath = $this->webDavPath($mount, '');
        $items = [];

        foreach ($xpath->query('//d:response') ?: [] as $responseNode) {
            if (! $responseNode instanceof DOMElement) {
                continue;
            }

            $href = trim((string) $xpath->evaluate('string(d:href)', $responseNode));
            $hrefPath = $this->sameOriginHrefPath($mount, $href);
            if ($hrefPath === null) {
                continue;
            }

            $relativePath = $this->relativeWebDavPath($mountRootPath, $hrefPath);
            if ($relativePath === null || $relativePath === $path) {
                continue;
            }

            $parentPath = trim(dirname($relativePath), '. /');
            if ($parentPath !== $path) {
                continue;
            }

            $name = basename($relativePath);
            if ($name === '' || $name === '.' || $name === '..') {
                continue;
            }

            $prop = $xpath->query('d:propstat/d:prop', $responseNode)?->item(0);
            $isDirectory = $prop instanceof DOMElement
                && $xpath->query('d:resourcetype/d:collection', $prop)?->length > 0;
            $length = $prop instanceof DOMElement
                ? (int) $xpath->evaluate('string(d:getcontentlength)', $prop)
                : 0;
            $mimeType = $prop instanceof DOMElement
                ? trim((string) $xpath->evaluate('string(d:getcontenttype)', $prop))
                : '';
            $modified = $prop instanceof DOMElement
                ? trim((string) $xpath->evaluate('string(d:getlastmodified)', $prop))
                : '';

            $items[] = [
                'id' => $relativePath,
                'path' => $relativePath,
                'name' => $name,
                'type' => $isDirectory ? 'folder' : 'file',
                'size' => $isDirectory ? 0 : max(0, $length),
                'mime_type' => $mimeType !== '' ? $mimeType : null,
                'updated_at' => $modified !== '' ? date(DATE_ATOM, strtotime($modified) ?: time()) : null,
            ];
        }

        usort($items, static fn (array $left, array $right): int => ($left['type'] === 'folder' ? 0 : 1) <=> ($right['type'] === 'folder' ? 0 : 1)
            ?: strcasecmp($left['name'], $right['name']));

        return ['items' => $items, 'next_page_token' => null];
    }

    public function download(FileSystemMount $mount, string $path): string
    {
        $path = $this->normalizeRelativePath($path, false);
        if ($mount->provider === 'google_drive') {
            return $this->googleDrive->download($mount, $path)['contents'];
        }
        if ($mount->provider === 'sftp') {
            [$connection, $sftp] = $this->sftpConnection($mount);
            $stream = @fopen($this->sftpUri($sftp, $this->sftpPath($mount, $path)), 'rb');
            if (! is_resource($stream)) {
                throw new RuntimeException('The remote file could not be opened.');
            }
            $contents = stream_get_contents($stream, 52428801);
            fclose($stream);
            if (! is_string($contents) || strlen($contents) > 52428800) {
                throw new RuntimeException('Remote files larger than 50 MB cannot be transferred in this operation.');
            }

            return $contents;
        }

        $response = $this->webDavRequest($mount, 'GET', $this->webDavUrl($mount, $path));
        if (strlen($response->body()) > 52428800) {
            throw new RuntimeException('Remote files larger than 50 MB cannot be transferred in this operation.');
        }

        return $response->body();
    }

    /** @return array{contents:string,name:string,mime_type:string} */
    public function downloadPackage(FileSystemMount $mount, string $path): array
    {
        if ($mount->provider === 'google_drive') {
            return $this->googleDrive->download($mount, $path);
        }

        return [
            'contents' => $this->download($mount, $path),
            'name' => basename(str_replace('\\', '/', $path)) ?: 'download',
            'mime_type' => 'application/octet-stream',
        ];
    }

    public function upload(FileSystemMount $mount, string $path, string $contents): void
    {
        $path = $this->normalizeRelativePath($path, false);
        if (strlen($contents) > 52428800) {
            throw new RuntimeException('Files larger than 50 MB cannot be transferred in this operation.');
        }

        if ($mount->provider === 'google_drive') {
            $this->googleDrive->upload($mount, $path, $contents);

            return;
        }

        if ($mount->provider === 'sftp') {
            [$connection, $sftp] = $this->sftpConnection($mount);
            $stream = @fopen($this->sftpUri($sftp, $this->sftpPath($mount, $path)), 'wb');
            if (! is_resource($stream)) {
                throw new RuntimeException('The remote file could not be written.');
            }

            $offset = 0;
            $length = strlen($contents);
            while ($offset < $length) {
                $written = fwrite($stream, substr($contents, $offset, 1048576));
                if (! is_int($written) || $written < 1) {
                    fclose($stream);
                    throw new RuntimeException('The remote file could not be written completely.');
                }
                $offset += $written;
            }
            fclose($stream);

            return;
        }

        $this->webDavRequest($mount, 'PUT', $this->webDavUrl($mount, $path), [
            'Content-Type' => 'application/octet-stream',
        ], $contents);
    }

    public function createDirectory(FileSystemMount $mount, string $path): void
    {
        $path = $this->normalizeRelativePath($path, false);
        if ($mount->provider === 'google_drive') {
            $this->googleDrive->createDirectory($mount, trim(dirname($path), '. /'), basename($path));

            return;
        }
        if ($mount->provider === 'sftp') {
            [$connection, $sftp] = $this->sftpConnection($mount);
            if (! @ssh2_sftp_mkdir($sftp, $this->sftpPath($mount, $path), 0750, false)) {
                throw new RuntimeException('The remote folder could not be created.');
            }

            return;
        }

        $this->webDavRequest($mount, 'MKCOL', $this->webDavUrl($mount, $path));
    }

    public function delete(FileSystemMount $mount, string $path): void
    {
        $path = $this->normalizeRelativePath($path, false);
        if ($mount->provider === 'google_drive') {
            $this->googleDrive->delete($mount, $path);

            return;
        }
        if ($mount->provider === 'sftp') {
            [$connection, $sftp] = $this->sftpConnection($mount);
            $stat = @ssh2_sftp_stat($sftp, $this->sftpPath($mount, $path));
            $isDirectory = is_array($stat) && (($stat['mode'] & 0170000) === 0040000);
            $deleted = $isDirectory
                ? @ssh2_sftp_rmdir($sftp, $this->sftpPath($mount, $path))
                : @ssh2_sftp_unlink($sftp, $this->sftpPath($mount, $path));
            if (! $deleted) {
                throw new RuntimeException('The remote item could not be deleted. Remote folders must be empty.');
            }

            return;
        }

        $this->webDavRequest($mount, 'DELETE', $this->webDavUrl($mount, $path));
    }

    public function rename(FileSystemMount $mount, string $path, string $newName): string
    {
        $path = $this->normalizeRelativePath($path, false);
        $newName = $this->validateName($newName);
        if ($mount->provider === 'google_drive') {
            $this->googleDrive->rename($mount, $path, $newName);

            return $path;
        }
        $directory = trim(dirname($path), '. /');
        $target = trim($directory.'/'.$newName, '/');

        if ($mount->provider === 'sftp') {
            [$connection, $sftp] = $this->sftpConnection($mount);
            if (! @ssh2_sftp_rename($sftp, $this->sftpPath($mount, $path), $this->sftpPath($mount, $target))) {
                throw new RuntimeException('The remote item could not be renamed.');
            }

            return $target;
        }

        $this->webDavRequest($mount, 'MOVE', $this->webDavUrl($mount, $path), [
            'Destination' => $this->webDavUrl($mount, $target),
            'Overwrite' => 'F',
        ]);

        return $target;
    }

    /** @return array<int, array{id:string,path:string,name:string,type:string,size:int,mime_type:?string,updated_at:?string}> */
    private function listSftp(FileSystemMount $mount, string $path): array
    {
        [$connection, $sftp] = $this->sftpConnection($mount);
        $directory = $this->sftpUri($sftp, $this->sftpPath($mount, $path));
        $handle = @opendir($directory);
        if (! is_resource($handle)) {
            throw new RuntimeException('The remote directory could not be opened.');
        }

        $items = [];
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $relative = trim($path.'/'.$name, '/');
            $stat = @ssh2_sftp_stat($sftp, $this->sftpPath($mount, $relative));
            if (! is_array($stat)) {
                continue;
            }
            $isDirectory = (($stat['mode'] & 0170000) === 0040000);
            $items[] = [
                'id' => $relative,
                'path' => $relative,
                'name' => $name,
                'type' => $isDirectory ? 'folder' : 'file',
                'size' => $isDirectory ? 0 : max(0, (int) ($stat['size'] ?? 0)),
                'mime_type' => null,
                'updated_at' => isset($stat['mtime']) ? date(DATE_ATOM, (int) $stat['mtime']) : null,
            ];
        }
        closedir($handle);

        usort($items, static fn (array $left, array $right): int => ($left['type'] === 'folder' ? 0 : 1) <=> ($right['type'] === 'folder' ? 0 : 1)
            ?: strcasecmp($left['name'], $right['name']));

        return $items;
    }

    /** @return array{0:mixed,1:mixed} */
    private function sftpConnection(FileSystemMount $mount): array
    {
        if (! $this->supportsSftp()) {
            throw new RuntimeException('SFTP is unavailable because the PHP ssh2 extension is not installed.');
        }

        $connection = @ssh2_connect($this->resolvePublicHost((string) $mount->host), (int) $mount->port);
        if (! is_resource($connection)) {
            throw new RuntimeException('The SFTP server could not be reached.');
        }

        $actualFingerprint = @ssh2_fingerprint($connection, SSH2_FINGERPRINT_SHA1 | SSH2_FINGERPRINT_HEX);
        if (! is_string($actualFingerprint) || ! $this->fingerprintsMatch($mount->host_key_fingerprint, $actualFingerprint)) {
            throw new RuntimeException('The SFTP host fingerprint does not match the saved fingerprint.');
        }

        if ($mount->private_key && $mount->public_key) {
            $this->authenticateSftpWithKey($connection, $mount);
        } elseif ($mount->password && @ssh2_auth_password($connection, $mount->username, $mount->password)) {
            // The host fingerprint is verified before credentials are sent.
        } else {
            throw new RuntimeException('SFTP authentication failed. Check the saved username and credentials.');
        }

        $sftp = @ssh2_sftp($connection);
        if (! is_resource($sftp)) {
            throw new RuntimeException('The SFTP subsystem could not be opened.');
        }

        return [$connection, $sftp];
    }

    private function authenticateSftpWithKey(mixed $connection, FileSystemMount $mount): void
    {
        $privateKeyPath = tempnam(sys_get_temp_dir(), 'corex-sftp-key-');
        $publicKeyPath = tempnam(sys_get_temp_dir(), 'corex-sftp-public-');
        if ($privateKeyPath === false || $publicKeyPath === false) {
            throw new RuntimeException('Temporary SFTP key files could not be created.');
        }

        try {
            chmod($privateKeyPath, 0600);
            chmod($publicKeyPath, 0600);
            file_put_contents($privateKeyPath, $mount->private_key);
            file_put_contents($publicKeyPath, $mount->public_key);
            $authenticated = @ssh2_auth_pubkey_file(
                $connection,
                $mount->username,
                $publicKeyPath,
                $privateKeyPath,
                $mount->passphrase ?: null,
            );
            if (! $authenticated) {
                throw new RuntimeException('SFTP key authentication failed. Check the saved keys and passphrase.');
            }
        } finally {
            @unlink($privateKeyPath);
            @unlink($publicKeyPath);
        }
    }

    private function fingerprintsMatch(?string $expected, string $actualHex): bool
    {
        $expected = trim((string) $expected);
        $expectedHex = '';
        if (preg_match('/^sha1:([a-z0-9+\/=]+)$/i', $expected, $matches) === 1) {
            $decoded = base64_decode($matches[1], true);
            if (is_string($decoded) && strlen($decoded) === 20) {
                $expectedHex = bin2hex($decoded);
            }
        }
        if ($expectedHex === '') {
            $expected = preg_replace('/^sha1:/i', '', $expected) ?? $expected;
            $expectedHex = strtolower((string) preg_replace('/[^a-f0-9]/i', '', $expected));
        }

        return $expectedHex !== '' && hash_equals(strtolower($actualHex), $expectedHex);
    }

    private function webDavRequest(FileSystemMount $mount, string $method, string $url, array $headers = [], string $body = ''): Response
    {
        try {
            if (! extension_loaded('curl')) {
                throw new RuntimeException('Secure WebDAV mounts require the PHP cURL extension.');
            }

            $parts = parse_url($url);
            $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
            $port = (int) ($parts['port'] ?? 443);
            $curlOptions = [];
            if (! filter_var($host, FILTER_VALIDATE_IP)) {
                $resolvedAddress = $this->resolvePublicHost($host);
                $curlAddress = str_contains($resolvedAddress, ':') ? '['.$resolvedAddress.']' : $resolvedAddress;
                $curlOptions[CURLOPT_RESOLVE] = [$host.':'.$port.':'.$curlAddress];
            }
            $request = Http::withOptions([
                'allow_redirects' => false,
                'connect_timeout' => 8,
                'timeout' => 30,
                'verify' => true,
                'curl' => $curlOptions,
            ])->withHeaders($headers);
            if ($mount->username !== null && $mount->username !== '') {
                $request = $request->withBasicAuth($mount->username, (string) $mount->password);
            }

            $response = $request->send($method, $url, ['body' => $body]);
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException('The WebDAV server could not be reached.', previous: $exception);
        }

        if (! $response->successful() && $response->status() !== 207) {
            throw new RuntimeException('The WebDAV server rejected the request (HTTP '.$response->status().').');
        }

        return $response;
    }

    private function webDavUrl(FileSystemMount $mount, string $relativePath): string
    {
        $parts = parse_url($this->normalizeWebDavEndpoint((string) $mount->endpoint));
        $basePath = trim((string) ($parts['path'] ?? ''), '/');
        $rootPath = trim(rawurldecode($basePath).'/'.trim((string) $mount->remote_path, '/'), '/');
        $fullPath = trim($rootPath.'/'.trim($relativePath, '/'), '/');
        $encodedPath = implode('/', array_map('rawurlencode', array_filter(explode('/', $fullPath), 'strlen')));
        $origin = strtolower((string) $parts['scheme']).'://'.$parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return $origin.'/'.($encodedPath !== '' ? $encodedPath : '').(str_ends_with($relativePath, '/') || $relativePath === '' ? '/' : '');
    }

    private function webDavPath(FileSystemMount $mount, string $relativePath): string
    {
        $parts = parse_url((string) $mount->endpoint);
        $rootPath = trim(trim(rawurldecode((string) ($parts['path'] ?? '')), '/').'/'.trim((string) $mount->remote_path, '/'), '/');
        $fullPath = trim($rootPath.'/'.trim($relativePath, '/'), '/');

        return '/'.($fullPath !== '' ? $fullPath.'/' : '');
    }

    private function sameOriginHrefPath(FileSystemMount $mount, string $href): ?string
    {
        $mountParts = parse_url((string) $mount->endpoint);
        $hrefParts = parse_url($href);
        if (! is_array($hrefParts)) {
            return null;
        }
        if (isset($hrefParts['host']) && (strtolower($hrefParts['host']) !== strtolower((string) $mountParts['host'])
            || strtolower((string) ($hrefParts['scheme'] ?? 'https')) !== strtolower((string) $mountParts['scheme'])
            || (int) ($hrefParts['port'] ?? 443) !== (int) ($mountParts['port'] ?? 443))) {
            return null;
        }

        return rawurldecode((string) ($hrefParts['path'] ?? ''));
    }

    private function relativeWebDavPath(string $rootPath, string $hrefPath): ?string
    {
        $rootPath = rtrim(rawurldecode($rootPath), '/');
        $hrefPath = rtrim($hrefPath, '/');
        if ($rootPath === '') {
            $rootPath = '/';
        }
        if (! str_starts_with($hrefPath.'/', rtrim($rootPath, '/').'/') && $hrefPath !== $rootPath) {
            return null;
        }
        $relative = trim(substr($hrefPath, strlen($rootPath)), '/');

        return $relative;
    }

    private function normalizeRelativePath(string $path, bool $allowEmpty = true): string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '') {
            if ($allowEmpty) {
                return '';
            }
            throw new RuntimeException('A remote file path is required.');
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || preg_match('/[\x00-\x1f\x7f]/', $segment)) {
                throw new RuntimeException('The remote path is invalid.');
            }
        }

        return implode('/', $segments);
    }

    private function validateName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            throw new RuntimeException('Use a file or folder name without path separators.');
        }

        return $name;
    }

    private function sftpPath(FileSystemMount $mount, string $path): string
    {
        return '/'.trim(trim((string) $mount->remote_path, '/').'/'.trim($path, '/'), '/');
    }

    private function sftpUri(mixed $sftp, string $path): string
    {
        return 'ssh2.sftp://'.intval($sftp).$path;
    }

    private function resolvePublicHost(string $host): string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $this->assertPublicIp($host);

            return $host;
        }

        if ($host === '' || strtolower($host) === 'localhost' || str_ends_with(strtolower($host), '.localhost') || str_ends_with(strtolower($host), '.local')) {
            throw new RuntimeException('Network mounts must use a public host name or public IP address.');
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            foreach (['ip', 'ipv6'] as $key) {
                if (! empty($record[$key]) && filter_var($record[$key], FILTER_VALIDATE_IP)) {
                    $addresses[] = (string) $record[$key];
                }
            }
        }
        $addresses = array_values(array_unique($addresses));
        if ($addresses === []) {
            throw new RuntimeException('The network mount host did not resolve to a public address.');
        }
        foreach ($addresses as $address) {
            $this->assertPublicIp($address);
        }

        usort($addresses, static fn (string $left, string $right): int => (str_contains($left, ':') ? 1 : 0) <=> (str_contains($right, ':') ? 1 : 0));

        return $addresses[0];
    }

    private function assertPublicIp(string $address): void
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (! filter_var($address, FILTER_VALIDATE_IP, $flags)) {
            throw new RuntimeException('Network mounts cannot target private or reserved IP addresses.');
        }
    }

    private function propFindBody(): string
    {
        return '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/><d:getcontentlength/><d:getlastmodified/><d:getcontenttype/></d:prop></d:propfind>';
    }
}
