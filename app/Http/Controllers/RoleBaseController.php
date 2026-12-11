<?php

namespace App\Http\Controllers;

use App\Enums\PermissionStatus;
use App\Enums\RoleStatus;
use App\Models\Client;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoleBaseController extends Controller
{
    /**
     * Resolve the client/store by UUID or fail with 404.
     */
    protected function resolveClient(string $uuid): Client
    {
        return Client::find(get_id($uuid, 'client'));
    }

    /**
     * Scope roles to the given store (including universal roles if applicable).
     */
    protected function scopedRolesQuery(Client $client, bool $includeUniversal = true)
    {
        return Role::query()->where(function ($query) use ($client, $includeUniversal) {
            $query->where('client_id', $client->id);

            if ($includeUniversal) {
                $query->orWhere('is_universal', true);
            }
        });
    }

    /**
     * POST client/store/{uuid}/roles/get
     * List roles available for the store (and optionally filter or include permissions).
     */
    public function get_client_role(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'include_universal' => ['sometimes', 'boolean'],
            'status'            => ['sometimes', Rule::enum(RoleStatus::class)],
            'search'            => ['sometimes', 'string', 'max:255'],
        ]);

        $includeUniversal = $validated['include_universal'] ?? true;

        $query = $this->scopedRolesQuery($client, $includeUniversal)
            ->with('permissions');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $roles = $query->latest()->get();

        return response()->json([
            'status' => true,
            'data'   => $roles,
        ]);
    }

    /**
     * POST client/store/{uuid}/roles/permission/all
     * Retrieve all active permissions (optionally grouped or flagged for a specific role).
     */
    public function get_all_permission_role(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'role_id' => ['sometimes', 'integer', 'exists:roles,id'],
            'search'  => ['sometimes', 'string', 'max:255'],
        ]);

        $permissionsQuery = Permission::query()
            ->where('is_system', false)
            ->where('status', PermissionStatus::ACTIVE->value);

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $permissionsQuery->where(function ($q) use ($search) {
                $q->where('label', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $permissions = $permissionsQuery->orderBy('title')->get();

        $assignedIds = [];
        if (! empty($validated['role_id'])) {
            $role = $this->scopedRolesQuery($client, true)
                ->where('id', $validated['role_id'])
                ->firstOrFail();

            $assignedIds = $role->permissions()->pluck('permissions.id')->all();
        }

        $permissions->each(function (Permission $permission) use ($assignedIds) {
            $permission->setAttribute('assigned', in_array($permission->id, $assignedIds, true));
        });

        return response()->json([
            'status' => true,
            'data'   => $permissions,
        ]);
    }

    /**
     * POST client/store/{uuid}/roles/add
     * Create a new role for the store.
     */
    public function create_client_role(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'title'          => [
                'required',
                'string',
                'max:255',
                Rule::unique('roles', 'title')->where(fn($q) => $q->where('client_id', $client->id)),
            ],
            'description'    => ['nullable', 'string', 'max:1000'],
            'status'         => ['sometimes', Rule::enum(RoleStatus::class)],
            'is_universal'   => ['sometimes', 'boolean'],
            'permission_ids' => ['sometimes', 'array'],
            'permission_ids.*' => ['integer', 'exists:permissions,id'],
        ]);

        $role = DB::transaction(function () use ($request, $client, $validated) {
            $role = Role::create([
                'title'        => $validated['title'],
                'description'  => $validated['description'] ?? null,
                'status'       => $validated['status'] ?? RoleStatus::ACTIVE->value,
                'user_id'      => $request->user()->id,
                'client_id'    => $client->id,
                'is_universal' => false,
            ]);

            if (! empty($validated['permission_ids'])) {
                $role->permissions()->syncWithoutDetaching($validated['permission_ids']);
            }

            return $role->load('permissions');
        });

        return response()->json([
            'status'  => true,
            'message' => 'Role created successfully.',
            'data'    => $role,
        ], 201);
    }

    /**
     * POST client/store/{uuid}/roles/remove
     * Remove a role belonging to the store.
     */
    public function remove_client_role(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'role_id' => ['required', 'integer', 'exists:roles,id'],
        ]);

        $role = Role::where('id', $validated['role_id'])
            ->where('client_id', $client->id)
            ->firstOrFail();

        DB::transaction(function () use ($role, $client) {
            $role->permissions()->detach();
            UserRole::where('role_id', $role->id)
                ->where('client_id', $client->id)
                ->delete();
            $role->delete();
        });

        return response()->json([
            'status'  => true,
            'message' => 'Role removed successfully.',
        ]);
    }

    /**
     * POST client/store/{uuid}/roles/permission/add
     * Attach one or more permissions to a role.
     */
    public function create_client_permission(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'role_id'          => ['required', 'integer', 'exists:roles,id'],
            'permission_ids'   => ['required_without:permission_id', 'array', 'min:1'],
            'permission_ids.*' => ['integer', 'exists:permissions,id'],
            'permission_id'    => ['required_without:permission_ids', 'integer', 'exists:permissions,id'],
        ]);

        $role = Role::where('id', $validated['role_id'])
            ->where('client_id', $client->id)
            ->firstOrFail();

        $permissionIds = $validated['permission_ids'] ?? [$validated['permission_id']];

        DB::transaction(function () use ($role, $permissionIds) {
            $role->permissions()->syncWithoutDetaching($permissionIds);
        });

        return response()->json([
            'status'  => true,
            'message' => 'Permissions assigned to role successfully.',
            'data'    => $role->load('permissions'),
        ]);
    }

    /**
     * POST client/store/{uuid}/roles/permission/remove
     * Detach one or more permissions from a role.
     */
    public function remove_client_permission(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'role_id'          => ['required', 'integer', 'exists:roles,id'],
            'permission_ids'   => ['required_without:permission_id', 'array', 'min:1'],
            'permission_ids.*' => ['integer', 'exists:permissions,id'],
            'permission_id'    => ['required_without:permission_ids', 'integer', 'exists:permissions,id'],
        ]);

        $role = Role::where('id', $validated['role_id'])
            ->where('client_id', $client->id)
            ->firstOrFail();

        $permissionIds = $validated['permission_ids'] ?? [$validated['permission_id']];

        DB::transaction(function () use ($role, $permissionIds) {
            $role->permissions()->detach($permissionIds);
        });

        return response()->json([
            'status'  => true,
            'message' => 'Permissions removed from role successfully.',
            'data'    => $role->load('permissions'),
        ]);
    }

    /**
     * POST client/store/{uuid}/roles/add/user_role
     * Assign a role to a user within the store.
     */
    public function add_user_role(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
        ]);

        $role = $this->scopedRolesQuery($client, true)
            ->where('id', $validated['role_id'])
            ->firstOrFail();

        $user = User::findOrFail($validated['user_id']);

        $userRole = DB::transaction(function () use ($user, $role, $client) {
            return UserRole::firstOrCreate([
                'user_id'   => $user->id,
                'role_id'   => $role->id,
                'client_id' => $client->id,
            ]);
        });

        return response()->json([
            'status'  => true,
            'message' => 'User role assigned successfully.',
            'data'    => $userRole->load('role'),
        ], 201);
    }

    /**
     * POST client/store/{uuid}/roles/remove/user_role
     * Remove a user's role assignment within the store.
     */
    public function remove_user_role(Request $request, string $uuid): JsonResponse
    {
        $client = $this->resolveClient($uuid);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
        ]);

        $deleted = DB::transaction(function () use ($validated, $client) {
            return UserRole::where('user_id', $validated['user_id'])
                ->where('role_id', $validated['role_id'])
                ->where('client_id', $client->id)
                ->delete();
        });

        if ($deleted === 0) {
            return response()->json([
                'status'  => false,
                'message' => 'User role assignment not found for this store.',
            ], 404);
        }

        return response()->json([
            'status'  => true,
            'message' => 'User role removed successfully.',
        ]);
    }
}
