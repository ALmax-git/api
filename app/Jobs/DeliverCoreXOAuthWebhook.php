<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\XOAuthApplication;
use App\Support\OAuthSubject;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use RuntimeException;

class DeliverCoreXOAuthWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $timeout = 15;

    public bool $afterCommit = true;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(
        public int $integrationId,
        public int $userId,
        public string $accessTokenId,
        public string $deliveryId,
    ) {}

    public function handle(): void
    {
        $integration = XOAuthApplication::query()
            ->whereKey($this->integrationId)
            ->where('is_active', true)
            ->first();

        if (
            ! $integration
            || ! $integration->webhook_url
            || ! $integration->webhook_secret
            || ! in_array('user.authorized', $integration->webhook_events ?? [], true)
        ) {
            return;
        }

        $user = User::query()->find($this->userId);
        if (! $user) {
            return;
        }

        $token = Passport::token()->newQuery()
            ->whereKey($this->accessTokenId)
            ->where('client_id', $integration->passport_client_id)
            ->first();

        if (! $token) {
            return;
        }

        $url = (string) $integration->webhook_url;
        $body = json_encode([
            'id' => $this->deliveryId,
            'type' => 'user.authorized',
            'created_at' => now()->toIso8601String(),
            'data' => [
                'sub' => app(OAuthSubject::class)->forUser($user, $integration),
                'client_id' => $integration->passport_client_id,
                'scopes' => array_values($token->scopes ?? []),
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $headers = $this->signatureHeaders((string) $integration->webhook_secret, $body);

        try {
            $response = Http::withOptions($this->requestOptions($url))
                ->connectTimeout(3)
                ->timeout(8)
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Core-X OAuth webhook delivery failed.', previous: $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException('Core-X OAuth webhook returned HTTP '.$response->status().'.');
        }
    }

    /** @return array<string, string> */
    private function signatureHeaders(string $secret, string $body): array
    {
        $timestamp = (string) now()->timestamp;

        return [
            'X-Core-X-Event' => 'user.authorized',
            'X-Core-X-Delivery' => $this->deliveryId,
            'X-Core-X-Timestamp' => $timestamp,
            'X-Core-X-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret),
        ];
    }

    /**
     * Resolve the webhook host once and pin cURL to a public address for this
     * request. Redirects are disabled so a registered URL cannot bounce into
     * a private network after validation.
     *
     * @return array<string, mixed>
     */
    private function requestOptions(string $url): array
    {
        $parts = parse_url($url);
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $localHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if (
            ! is_array($parts)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || ($scheme !== 'https' && ! (app()->environment('local') && $scheme === 'http' && $localHost))
        ) {
            throw new RuntimeException('Core-X OAuth webhook destination is not allowed.');
        }

        if ($localHost) {
            if (! app()->environment('local')) {
                throw new RuntimeException('Loopback webhook destinations are allowed only in local development.');
            }

            return ['allow_redirects' => false];
        }

        if (
            filter_var($host, FILTER_VALIDATE_IP)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || preg_match('/(^|\.)(localhost|local|internal|test)$/i', $host) === 1
        ) {
            throw new RuntimeException('Core-X OAuth webhook host must be a public DNS name.');
        }

        $addresses = array_values(array_unique(array_filter(array_map(
            static fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null,
            dns_get_record($host, DNS_A | DNS_AAAA) ?: [],
        ))));

        if ($addresses === []) {
            throw new RuntimeException('Core-X OAuth webhook host did not resolve to a public IP address.');
        }

        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('Core-X OAuth webhook host resolves to a private or reserved address.');
            }
        }

        if (! function_exists('curl_init')) {
            throw new RuntimeException('Secure webhook delivery requires the PHP cURL extension.');
        }

        return [
            'allow_redirects' => false,
            'curl' => [
                CURLOPT_RESOLVE => [
                    $host.':'.$port.':'.(
                        filter_var($addresses[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                            ? '['.$addresses[0].']'
                            : $addresses[0]
                    ),
                ],
            ],
        ];
    }
}
