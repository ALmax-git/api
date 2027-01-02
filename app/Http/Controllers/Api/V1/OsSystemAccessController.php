<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionStatus;
use App\Enums\RoleStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Feature;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserClient;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OsSystemAccessController extends Controller
{
    public function accessCatalog(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);

        return response()->json([
            'data' => [
                'features' => Feature::query()->orderBy('title')->get()->map(fn (Feature $feature): array => [
                    'id' => $feature->id,
                    'label' => $feature->label,
                    'title' => $feature->title,
                    'description' => $feature->description,
                    'status' => $feature->status,
                ])->values(),
                'permissions' => Permission::query()->orderBy('title')->get()->map(fn (Permission $permission): array => [
                    'id' => $permission->id,
                    'label' => $permission->label,
                    'title' => $permission->title,
                    'description' => $permission->description,
                    'is_system' => $permission->is_system,
                    'status' => $permission->status?->value ?? $permission->status,
                ])->values(),
                'feature_status_options' => [
                    ['value' => 'active', 'label' => 'Active'],
                    ['value' => 'deactivated', 'label' => 'Deactivated'],
                    ['value' => 'archived', 'label' => 'Archived'],
                ],
                'permission_status_options' => PermissionStatus::options(),
                'role_status_options' => RoleStatus::options(),
            ],
        ]);
    }

    public function storeFeature(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('features', 'label')],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'status' => ['required', Rule::in(['active', 'deactivated', 'archived'])],
        ]);
        $feature = Feature::query()->create($validated);

        return response()->json(['data' => ['feature' => $feature]], 201);
    }

    public function updateFeature(Request $request, Feature $feature): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'deactivated', 'archived'])],
        ]);
        abort_if($validated === [], 422, 'Provide feature settings to update.');
        $feature->fill($validated)->save();

        return response()->json(['data' => ['feature' => $feature->fresh()]]);
    }

    public function storePermission(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('permissions', 'label')],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_system' => ['sometimes', 'boolean'],
            'status' => ['required', Rule::enum(PermissionStatus::class)],
        ]);
        $permission = Permission::query()->create($validated);

        return response()->json([
            'data' => ['permission' => [
                'id' => $permission->id,
                'label' => $permission->label,
                'title' => $permission->title,
                'description' => $permission->description,
                'is_system' => $permission->is_system,
                'status' => $permission->status->value,
            ]],
        ], 201);
    }

    public function updatePermission(Request $request, Permission $permission): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'required', Rule::enum(PermissionStatus::class)],
        ]);
        abort_if($validated === [], 422, 'Provide permission settings to update.');
        $permission->fill($validated)->save();

        return response()->json([
            'data' => ['permission' => [
                'id' => $permission->id,
                'label' => $permission->label,
                'title' => $permission->title,
                'description' => $permission->description,
                'is_system' => $permission->is_system,
                'status' => $permission->status->value,
            ]],
        ]);
    }

    public function clientRoles(Request $request, Client $client): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $roles = Role::query()
            ->where(function (Builder $query) use ($client): void {
                $query->where('client_id', $client->id)->orWhere('is_universal', true);
            })
            ->orderByDesc('is_universal')
            ->orderBy('title')
            ->get();
        $permissionIdsByRole = DB::table('role_permissions')
            ->whereIn('role_id', $roles->modelKeys())
            ->get(['role_id', 'permission_id'])
            ->groupBy('role_id')
            ->map(fn ($rows) => $rows->pluck('permission_id')->map(fn ($id): int => (int) $id)->values()->all());

        return response()->json([
            'data' => [
                'client' => ['id' => $client->id, 'name' => $client->name],
                'roles' => $roles->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'title' => $role->title,
                    'description' => $role->description,
                    'status' => $role->status?->value ?? $role->status,
                    'is_universal' => $role->is_universal,
                    'permission_ids' => $permissionIdsByRole->get($role->id, []),
                ])->values(),
            ],
        ]);
    }

    public function clientStaffAccess(Request $request, Client $client): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $staffQuery = UserClient::query()
            ->with('user:id,name,email')
            ->whereHas('user')
            ->where('client_id', $client->id)
            ->where('is_staff', true)
            ->whereNull('deleted_at');

        if (filled($validated['search'] ?? null)) {
            $search = trim($validated['search']);
            $staffQuery->whereHas('user', function (Builder $userQuery) use ($search): void {
                $userQuery->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $memberships = $staffQuery->orderBy('id')->paginate($validated['per_page'] ?? 50);
        $userIds = $memberships->getCollection()->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
        $roleIdsByUser = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.client_id', $client->id)
            ->where('roles.status', RoleStatus::ACTIVE->value)
            ->whereIn('user_roles.user_id', $userIds)
            ->get(['user_roles.user_id', 'user_roles.role_id'])
            ->groupBy('user_id')
            ->map(fn ($assignments) => $assignments->pluck('role_id')->map(fn ($id): int => (int) $id)->values()->all());

        $roles = Role::query()
            ->where('status', RoleStatus::ACTIVE->value)
            ->where(function (Builder $roleQuery) use ($client): void {
                $roleQuery->where('client_id', $client->id)->orWhere('is_universal', true);
            })
            ->orderByDesc('is_universal')
            ->orderBy('title')
            ->get(['id', 'title', 'description', 'client_id', 'is_universal']);

        return response()->json([
            'data' => [
                'client' => ['id' => $client->id, 'name' => $client->name],
                'staff' => $memberships->getCollection()->map(function (UserClient $membership) use ($roleIdsByUser): array {
                    $user = $membership->user;

                    return [
                        'id' => (int) $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'role_ids' => $roleIdsByUser->get($user->id, []),
                    ];
                })->values(),
                'roles' => $roles->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'title' => $role->title,
                    'is_universal' => $role->is_universal,
                ])->values(),
                'pagination' => [
                    'current_page' => $memberships->currentPage(),
                    'last_page' => $memberships->lastPage(),
                    'per_page' => $memberships->perPage(),
                    'total' => $memberships->total(),
                ],
            ],
        ]);
    }

    public function updateClientStaffRoles(Request $request, Client $client, User $user): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'role_ids' => ['present', 'array', 'max:100'],
            'role_ids.*' => ['integer', 'distinct'],
        ]);
        $roleIds = array_map('intval', $validated['role_ids']);

        DB::transaction(function () use ($client, $user, $roleIds): void {
            UserClient::query()
                ->where('client_id', $client->id)
                ->where('user_id', $user->id)
                ->where('is_staff', true)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->firstOrFail();

            $eligibleRoleCount = Role::query()
                ->where('status', RoleStatus::ACTIVE->value)
                ->whereIn('id', $roleIds)
                ->where(function (Builder $roleQuery) use ($client): void {
                    $roleQuery->where('client_id', $client->id)->orWhere('is_universal', true);
                })
                ->lockForUpdate()
                ->count();

            abort_unless($eligibleRoleCount === count($roleIds), 422, 'One or more selected roles are not active or do not belong to this workspace.');

            UserRole::query()
                ->where('client_id', $client->id)
                ->where('user_id', $user->id)
                ->delete();

            foreach ($roleIds as $roleId) {
                UserRole::query()->create([
                    'user_id' => $user->id,
                    'role_id' => $roleId,
                    'client_id' => $client->id,
                ]);
            }
        }, attempts: 3);

        return response()->json([
            'message' => 'Staff role assignments saved.',
            'data' => [
                'user_id' => (int) $user->id,
                'role_ids' => $roleIds,
            ],
        ]);
    }

    public function storeClientRole(Request $request, Client $client): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255', Rule::unique('roles', 'title')->where(fn ($query) => $query->where('client_id', $client->id))],
            'description' => ['nullable', 'string', 'max:1000'],
            'status' => ['required', Rule::enum(RoleStatus::class)],
            'permission_ids' => ['present', 'array', 'max:200'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
        ]);
        $this->syncRolePermissions($validated['permission_ids']);

        $role = DB::transaction(function () use ($request, $client, $validated): Role {
            $role = Role::query()->create([
                'title' => trim($validated['title']),
                'description' => $validated['description'] ?? null,
                'status' => $validated['status'],
                'user_id' => (int) $request->user()->getAuthIdentifier(),
                'client_id' => $client->id,
                'is_universal' => false,
            ]);
            $this->replaceRolePermissions($role, $validated['permission_ids']);

            return $role;
        }, attempts: 3);

        return response()->json(['data' => ['role' => $this->serializeAccessRole($role)]], 201);
    }

    public function updateClientRole(Request $request, Client $client, Role $role): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        abort_unless($role->is_universal || (int) $role->client_id === (int) $client->id, 404);
        $roleScope = fn ($query) => $role->is_universal
            ? $query->whereNull('client_id')->where('is_universal', true)
            : $query->where('client_id', $client->id)->where('is_universal', false);
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('roles', 'title')->where($roleScope)->ignore($role->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['sometimes', 'required', Rule::enum(RoleStatus::class)],
            'permission_ids' => ['sometimes', 'array', 'max:200'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
        ]);
        abort_if($validated === [], 422, 'Provide role settings to update.');

        DB::transaction(function () use ($role, $validated): void {
            $lockedRole = Role::query()->lockForUpdate()->findOrFail($role->id);
            $lockedRole->fill(collect($validated)->except('permission_ids')->all())->save();
            if (array_key_exists('permission_ids', $validated)) {
                $this->replaceRolePermissions($lockedRole, $validated['permission_ids']);
            }
        }, attempts: 3);

        return response()->json(['data' => ['role' => $this->serializeAccessRole($role->fresh())]]);
    }

    /** @param array<int, int|string> $permissionIds */
    private function syncRolePermissions(array $permissionIds): void
    {
        abort_unless(
            Permission::query()->whereIn('id', $permissionIds)->count() === count(array_unique(array_map('intval', $permissionIds))),
            422,
            'One or more selected permissions are unavailable.',
        );
    }

    /** @param array<int, int|string> $permissionIds */
    private function replaceRolePermissions(Role $role, array $permissionIds): void
    {
        DB::table('role_permissions')->where('role_id', $role->id)->delete();
        $rows = array_map(fn (int|string $permissionId): array => [
            'role_id' => $role->id,
            'permission_id' => (int) $permissionId,
        ], $permissionIds);
        if ($rows !== []) {
            DB::table('role_permissions')->insert($rows);
        }
    }

    /** @return array<string, mixed> */
    private function serializeAccessRole(Role $role): array
    {
        return [
            'id' => $role->id,
            'title' => $role->title,
            'description' => $role->description,
            'status' => $role->status?->value ?? $role->status,
            'is_universal' => $role->is_universal,
            'permission_ids' => DB::table('role_permissions')
                ->where('role_id', $role->id)
                ->pluck('permission_id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all(),
        ];
    }

    private function authorizeSystemAdmin(Request $request): void
    {
        abort_unless(in_array((int) $request->user()?->getAuthIdentifier(), [1, 2], true), 403, 'System settings are restricted to Core X administrators.');
    }
}
