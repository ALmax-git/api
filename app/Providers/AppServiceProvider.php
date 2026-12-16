<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
