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
                    'install_price_minor' => $definition['install_price_minor'],
                    'account_scope' => $definition['account_scope'] ?? 'user',
                    'feature_key' => $definition['feature_key'] ?? null,
                    'access_permission' => $definition['access_permission'] ?? null,
                    'status' => 'published',
                ]);
                $app->save();

                $this->ensureInitialPolicy($app, $definition['title'], $definition['description']);
            }
        });
    }

    /**
     * @return array<string, array{title: string, description: string, install_price_minor: int, account_scope?: string, feature_key?: string, access_permission?: string}>
     */
    private function systemApps(): array
    {
        return [
            'com.almaxcloud.corex' => [
                'title' => 'Core X',
                'description' => 'Core X provides the browser desktop, session, account, app installation, and workspace setup services.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.files' => [
                'title' => 'Files',
                'description' => 'Store and organize files in your Core X account. Files can be uploaded, downloaded, moved, copied, renamed, and deleted.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.browser' => [
                'title' => 'Browser',
                'description' => 'Open websites in the Core X desktop browser. Websites may receive information you choose to submit to them.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.terminal' => [
                'title' => 'Terminal',
                'description' => 'Use Core X commands to manage browser session processes, services, network settings, and supported account services.',
                'install_price_minor' => 150_000,
            ],
            'com.almaxcloud.notes' => [
                'title' => 'Notes',
                'description' => 'Create and edit text documents stored in your Core X file space.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.calendar' => [
                'title' => 'Calendar',
                'description' => 'View account and workspace events, add personal or shared events, and see due tasks in a month calendar.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.tasks' => [
                'title' => 'Tasks',
                'description' => 'Create and manage personal or workspace tasks with due dates, priorities, and completion status.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.calculator' => [
                'title' => 'Calculator',
                'description' => 'Use standard calculations and vendor pricing tools for quantity, discounts, VAT, and margin.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.photos' => [
                'title' => 'Photos',
                'description' => 'Browse image files available in your Core X file space.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.realtor' => [
                'title' => 'Realtor',
                'description' => 'A starter workspace app for real estate workflows. This initial version is an empty template and does not process real estate or customer data.',
                'install_price_minor' => 0,
                'account_scope' => 'client',
                'feature_key' => 'realtor',
                'access_permission' => 'realtor_access',
            ],
            'com.almaxcloud.music' => [
                'title' => 'Music',
                'description' => 'Browse and play audio files available in your Core X file space.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.monitor' => [
                'title' => 'Monitor',
                'description' => 'Inspect the browser operating system session, running applications, and Core X service states.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.xconnect' => [
                'title' => 'X-Connect',
                'description' => 'Send direct and channel messages, make calls, and share availability with people using your selected Core X network mode.',
                'install_price_minor' => 75_000,
            ],
            'com.almaxcloud.settings' => [
                'title' => 'Settings',
                'description' => 'Manage Core X desktop preferences, account settings, and workspace configuration.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.xstore' => [
                'title' => 'XStore',
                'description' => 'Manage products, variants, media, stock, procurement, expenditure, and business inventory analytics for your workspace.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.collector' => [
                'title' => 'Collector',
                'description' => 'Manage a workspace fleet, driver assignments, daily remittance targets and collections, vehicle operating expenses, and monthly financial reports.',
                'install_price_minor' => 0,
                'account_scope' => 'client',
                'feature_key' => 'collector',
                'access_permission' => 'collector_access',
            ],
            'com.almaxcloud.pos' => [
                'title' => 'POS Terminal',
                'description' => 'Run an offline-capable point of sale terminal with cashier sessions, workspace inventory checkout, cash and Paystack tender records, and later sync of queued sales.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.xdev' => [
                'title' => 'XDev',
                'description' => 'Manage a developer profile, register app drafts, and publish app-specific user consent and privacy policies.',
                'install_price_minor' => 50_000,
            ],
            'com.almaxcloud.weather' => [
                'title' => 'Weather',
                'description' => 'View weather information from the browser session weather provider.',
                'install_price_minor' => 0,
            ],
            'com.almaxcloud.trash' => [
                'title' => 'Trash',
                'description' => 'Review and restore files removed from your Core X file space, or permanently delete them.',
                'install_price_minor' => 0,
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
