<?php

namespace App\Providers;

use App\Enums\UserStatus;
use App\Jobs\DeliverCoreXOAuthWebhook;
use App\Models\User;
use App\Models\XOAuthApplication;
use Carbon\CarbonInterval;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Authenticated::class, function (Authenticated $event): void {
            $authorizationPath = trim((string) config('passport.path', 'oauth'), '/').'/authorize';

            if (
                $event->guard === config('passport.guard', 'web')
                && request()->is($authorizationPath)
                && $event->user instanceof User
                && $event->user->status !== UserStatus::ACTIVE
            ) {
                Auth::guard($event->guard)->logout();
            }
        });

        Event::listen(AccessTokenCreated::class, function (AccessTokenCreated $event): void {
            if (
                $event->userId === null
                || request()->input('grant_type') !== 'authorization_code'
            ) {
                return;
            }

            $integration = XOAuthApplication::query()
                ->where('passport_client_id', $event->clientId)
                ->where('is_active', true)
                ->whereNotNull('webhook_url')
                ->whereNotNull('webhook_secret')
                ->first();

            if (! $integration || ! in_array('user.authorized', $integration->webhook_events ?? [], true)) {
                return;
            }

            DeliverCoreXOAuthWebhook::dispatch(
                (int) $integration->getKey(),
                (int) $event->userId,
                $event->tokenId,
                (string) Str::uuid(),
            );
        });

        User::updated(function (User $user): void {
            if (! $user->wasChanged('status') || $user->status === UserStatus::ACTIVE) {
                return;
            }

            $tokenIds = Passport::token()->newQuery()
                ->where('user_id', $user->getKey())
                ->pluck('id');

            if ($tokenIds->isEmpty()) {
                return;
            }

            Passport::token()->newQuery()
                ->whereIn('id', $tokenIds)
                ->update(['revoked' => true]);
            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', $tokenIds)
                ->update(['revoked' => true]);
        });

        Passport::authorizationView('oauth.authorize');
        Passport::tokensCan([
            'profile' => 'Read your Core-X profile',
            'email' => 'Read your email address',
            'phone' => 'Read your phone number',
        ]);
        Passport::defaultScopes(['profile', 'email']);
        Passport::tokensExpireIn(CarbonInterval::minutes(15));
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));

        RateLimiter::for('oauth-login', function (Request $request): Limit {
            $identity = Str::lower($request->string('email')->trim()->toString());

            return Limit::perMinute(5)->by(hash('sha256', $identity.'|'.$request->ip()));
        });

        RateLimiter::for('xconnect-api', fn (Request $request): Limit => $this->xconnectLimit(
            $request,
            'xconnect-api',
            600,
            'Too many X-Connect requests. Wait before trying again.',
        ));

        RateLimiter::for('xconnect-call-start', fn (Request $request): Limit => $this->xconnectLimit(
            $request,
            'xconnect-call-start',
            20,
            'Call request limit reached. Wait before trying again.',
        ));

        RateLimiter::for('xconnect-call-signals', fn (Request $request): Limit => $this->xconnectLimit(
            $request,
            'xconnect-call-signals',
            600,
            'Too many call signals. Wait before trying again.',
        ));
    }

    private function xconnectLimit(Request $request, string $name, int $perMinute, string $message): Limit
    {
        $identity = $request->user()?->getAuthIdentifier() ?? $request->ip();

        return Limit::perMinute($perMinute)
            ->by($name.':'.$identity)
            ->response(function (Request $request, array $headers) use ($message) {
                return response()->json([
                    'message' => $message,
                    'code' => 'rate_limited',
                    'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                ], 429, $headers);
            });
    }
}
