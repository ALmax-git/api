<?php

namespace Database\Seeders;

use App\Enums\PermissionStatus;
use App\Enums\RoleStatus;
use App\Models\Feature;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CoreXAccessSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $features = [
                'collector' => [
                    'title' => 'Collector',
                    'description' => 'Fleet management, driver remittances, vehicle expenses, and collection reporting.',
                ],
                'realtor' => [
                    'title' => 'Realtor',
                    'description' => 'Real estate workspace workflows and client records.',
                ],
            ];

            foreach ($features as $label => $definition) {
                $feature = Feature::query()->firstOrNew(['label' => $label]);
                $isNew = ! $feature->exists;
                $feature->fill($definition);
                if ($isNew) {
                    $feature->status = 'active';
                }
                $feature->save();
            }

            $permissions = [
                'collector_access' => [
                    'title' => 'Use Collector',
                    'description' => 'Allow workspace staff to open the Collector app.',
                ],
                'realtor_access' => [
                    'title' => 'Use Realtor',
                    'description' => 'Allow workspace staff to open the Realtor app.',
                ],
                'staff_management' => [
                    'title' => 'Manage workspace staff',
                    'description' => 'Allow a staff member to perform workspace staff management tasks.',
                ],
                'access_pfa' => [
                    'title' => 'Access PFA records',
                    'description' => 'Allow access to PFA records and related Realtor workflows.',
                ],
                'create_pfa' => [
                    'title' => 'Create PFA records',
                    'description' => 'Allow creating PFA records in Realtor.',
                ],
                'equity_application' => [
                    'title' => 'Manage equity applications',
                    'description' => 'Allow access to equity application workflows in Realtor.',
                ],
            ];

            $permissionIds = [];
            foreach ($permissions as $label => $definition) {
                $permission = Permission::query()->firstOrNew(['label' => $label]);
                $isNew = ! $permission->exists;
                $permission->fill([
                    ...$definition,
                    'is_system' => true,
                ]);
                if ($isNew) {
                    $permission->status = PermissionStatus::ACTIVE->value;
                }
                $permission->save();
                $permissionIds[$label] = $permission->id;
            }

            $seededRoles = [
                'Core X Collector Manager' => [
                    'description' => 'Workspace role for staff who manage Collector operations.',
                    'permissions' => ['collector_access', 'staff_management'],
                ],
                'Core X Realtor Agent' => [
                    'description' => 'Workspace role for staff who manage Realtor records and PFA workflows.',
                    'permissions' => ['realtor_access', 'access_pfa', 'create_pfa', 'equity_application'],
                ],
            ];

            $systemUserId = User::query()->orderBy('id')->value('id');
            foreach ($seededRoles as $title => $definition) {
                $role = Role::query()
                    ->whereNull('client_id')
                    ->where('is_universal', true)
                    ->firstOrNew(['title' => $title]);
                $isNew = ! $role->exists;
                $role->fill([
                    'title' => $title,
                    'description' => $definition['description'],
                    'is_universal' => true,
                ]);
                if ($isNew) {
                    $role->user_id = $systemUserId;
                    $role->status = RoleStatus::ACTIVE->value;
                }
                $role->save();
                // Keep any permissions added by a workspace administrator while
                // ensuring the seeded role still contains its baseline grants.
                $role->permissions()->syncWithoutDetaching(array_map(
                    fn (string $label): int => (int) $permissionIds[$label],
                    $definition['permissions'],
                ));
            }
        });
    }
}
