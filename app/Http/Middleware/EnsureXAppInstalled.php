<?php

namespace App\Http\Middleware;

use App\Models\Client;
use App\Models\License;
use App\Models\User;
use App\Models\UserClient;
use App\Models\XApp;
use App\Models\XClientInstallation;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureXAppInstalled
{
    private const string CoreXNamespace = 'com.almaxcloud.corex';

    public function handle(Request $request, Closure $next, string $namespace): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Sign in to continue.');
        abort_unless(
            hash_equals(self::CoreXNamespace, (string) $request->header('XSource')),
            403,
            'Use app services through the authenticated Core X session.',
        );

        if ($namespace !== self::CoreXNamespace) {
            $coreX = XApp::query()
                ->where('name', self::CoreXNamespace)
                ->where('is_system', true)
                ->where('status', 'published')
                ->first();
            abort_unless(
                $coreX && $coreX->isInstalledAndConsentedByUser($user),
                403,
                'Accept the current Core X agreement before using app services.',
            );

            abort_unless($user->client_id, 409, 'Choose a workspace before using app services.');

            $hasWorkspaceAccess = Client::query()
                ->whereKey($user->client_id)
                ->whereNull('deleted_at')
                ->where(function (Builder $query) use ($user): void {
                    $query->where('user_id', $user->id)
                        ->orWhereIn('clients.id', UserClient::query()
                            ->select('client_id')
                            ->where('user_id', $user->id)
                            ->whereNull('deleted_at'));
                })
                ->exists();
            abort_unless($hasWorkspaceAccess, 403, 'You do not have access to the active workspace.');

            $hasActiveLicense = License::query()
                ->where('client_id', $user->client_id)
                ->where('software_id', 1)
                ->where('status', 'active')
                ->whereNotNull('activated_at')
                ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists();
            abort_unless($hasActiveLicense, 403, 'An active Core X license is required to use app services.');
        }

        $app = XApp::query()
            ->where('name', $namespace)
            ->where('is_system', true)
            ->where('status', 'published')
            ->first();

        if ($app?->account_scope === 'client') {
            abort_unless(
                $user->is_staff(),
                403,
                'Workspace app access requires active staff membership.',
            );

            $enabledForClient = XClientInstallation::query()
                ->where('client_id', $user->client_id)
                ->where('x_app_id', $app->id)
                ->where('is_enabled', true)
                ->exists();
            abort_unless($enabledForClient, 403, 'This app is not enabled for the active workspace.');
            abort_unless(
                filled($app->feature_key) && can_use($app->feature_key),
                403,
                'The active workspace does not have access to this app feature.',
            );
            abort_unless(
                filled($app->access_permission) && can_access($app->access_permission),
                403,
                'Your staff role does not have permission to use this app.',
            );

            return $next($request);
        }

        abort_unless(
            $app && $app->isInstalledAndConsentedByUser($user),
            403,
            'Install the app and accept its current consent policy before using this service.',
        );

        return $next($request);
    }
}
