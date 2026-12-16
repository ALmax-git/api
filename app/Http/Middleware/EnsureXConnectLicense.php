<?php

namespace App\Http\Middleware;

use App\Models\Client;
use App\Models\License;
use App\Models\UserClient;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureXConnectLicense
{
    private const string CoreXNamespace = 'com.almaxcloud.corex';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless(
            hash_equals(self::CoreXNamespace, (string) $request->header('XSource')),
            403,
            'X-Connect is available through the Core X application.',
        );

        abort_unless($user?->client_id, 409, 'Choose a workspace before using X-Connect.');

        $ownsClient = Client::query()
            ->whereKey($user->client_id)
            ->where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->exists();
        $isClientMember = UserClient::query()
            ->where('user_id', $user->id)
            ->where('client_id', $user->client_id)
            ->whereNull('deleted_at')
            ->exists();

        abort_unless($ownsClient || $isClientMember, 403, 'You do not have access to the active workspace.');

        $hasActiveLicense = License::query()
            ->where('client_id', $user->client_id)
            ->where('software_id', 1)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();

        abort_unless($hasActiveLicense, 403, 'An active Core X license is required to use X-Connect.');

        return $next($request);
    }
}
