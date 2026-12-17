<?php

namespace Database\Seeders;

use App\Models\XApp;
use App\Models\XDeveloper;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CoreXSystemAppsSeeder extends Seeder
{
    private const string CoreSupportEmail = 'support@almaxcloud.com';

    /**
     * Register the bundled Core X applications and their initial consent policies.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            $developer = XDeveloper::withTrashed()->firstOrNew(['name' => 'Almax Cloud Core X']);
            if ($developer->trashed()) {
                $developer->restore();
            }

            $developer->fill([
                'user_id' => null,
                'client_id' => null,
                'name' => 'Almax Cloud Core X',
                'support_email' => self::CoreSupportEmail,
                'status' => 'active',
                'is_internal' => true,
            ]);
            $developer->save();

            foreach ($this->systemApps() as $namespace => $definition) {
                $app = XApp::withTrashed()->firstOrNew(['name' => $namespace]);
                if ($app->trashed()) {
                    $app->restore();
                }

                $app->fill([
                    'developer_id' => $developer->id,
                    'category_id' => null,
                    'name' => $namespace,
                    'tagline' => $definition['title'],
                    'description' => $definition['description'],
                    'is_system' => true,
                    'requires_consent' => true,
                    'status' => 'published',
                ]);
                $app->save();

                $this->ensureInitialPolicy($app, $definition['title'], $definition['description']);
            }
        });
    }

    /**
     * @return array<string, array{title: string, description: string}>
     */
    private function systemApps(): array
    {
        return [
            'com.almaxcloud.corex' => [
                'title' => 'Core X',
                'description' => 'Core X provides the browser desktop, session, account, app installation, and workspace setup services.',
            ],
            'com.almaxcloud.files' => [
                'title' => 'Files',
                'description' => 'Store and organize files in your Core X account. Files can be uploaded, downloaded, moved, copied, renamed, and deleted.',
            ],
            'com.almaxcloud.browser' => [
                'title' => 'Browser',
                'description' => 'Open websites in the Core X desktop browser. Websites may receive information you choose to submit to them.',
            ],
            'com.almaxcloud.terminal' => [
                'title' => 'Terminal',
                'description' => 'Use Core X commands to manage browser session processes, services, network settings, and supported account services.',
            ],
            'com.almaxcloud.notes' => [
                'title' => 'Notes',
                'description' => 'Create and edit text documents stored in your Core X file space.',
            ],
            'com.almaxcloud.calendar' => [
                'title' => 'Calendar',
                'description' => 'View and manage calendar events associated with your Core X account and workspace.',
            ],
            'com.almaxcloud.photos' => [
                'title' => 'Photos',
                'description' => 'Browse image files available in your Core X file space.',
            ],
            'com.almaxcloud.music' => [
                'title' => 'Music',
                'description' => 'Browse and play audio files available in your Core X file space.',
            ],
            'com.almaxcloud.monitor' => [
                'title' => 'Monitor',
                'description' => 'Inspect the browser operating system session, running applications, and Core X service states.',
            ],
            'com.almaxcloud.xconnect' => [
                'title' => 'X-Connect',
                'description' => 'Send direct and channel messages, make calls, and share availability with people using your selected Core X network mode.',
            ],
            'com.almaxcloud.settings' => [
                'title' => 'Settings',
                'description' => 'Manage Core X desktop preferences, account settings, and workspace configuration.',
            ],
            'com.almaxcloud.xstore' => [
                'title' => 'XStore',
                'description' => 'Manage products, variants, media, stock, procurement, expenditure, and business inventory analytics for your workspace.',
            ],
            'com.almaxcloud.xdev' => [
                'title' => 'XDev',
                'description' => 'Manage a developer profile, register app drafts, and publish app-specific user consent and privacy policies.',
            ],
            'com.almaxcloud.wallet' => [
                'title' => 'Wallet',
                'description' => 'Manage your Core X wallet, fund and transfer NGN, review transaction history, and claim eligible FADA airdrops. FADA valuation is unset and FADA transfers are unavailable pending review.',
            ],
            'com.almaxcloud.weather' => [
                'title' => 'Weather',
                'description' => 'View weather information from the browser session weather provider.',
            ],
            'com.almaxcloud.trash' => [
                'title' => 'Trash',
                'description' => 'Review and restore files removed from your Core X file space, or permanently delete them.',
            ],
        ];
    }

    private function ensureInitialPolicy(XApp $app, string $title, string $description): void
    {
        $policy = $app->policies()->firstOrCreate(
            ['version' => '1.0.0'],
            [
                'terms_of_service' => "Installing {$title} adds this system app to your Core X account. The app may use your signed-in account and active workspace to provide the features described here: {$description} Apps & Setup shows the installation and consent status recorded for this app. Records already stored by a service remain associated with your account or workspace.",
                'privacy_policy' => "{$title} uses the Core X API with your authenticated account and active workspace when its features are used. It processes data required for its described purpose: {$description} Core X stores information created or requested by the app under the service terms that govern your Core X account. Contact ".self::CoreSupportEmail.' for privacy questions.',
            ],
        );

        if (! $app->activePolicy()->exists()) {
            $app->policies()->update(['is_active' => false]);
            $policy->update([
                'is_active' => true,
                'published_at' => now(),
            ]);
        }
    }
}
