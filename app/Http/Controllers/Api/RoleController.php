<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function index(Request $request)
    {
        if (! $request->user()->hasPermission('users.manage_roles')) {
            abort(403);
        }

        $roles = Role::with('permissions')
            ->withCount('users')
            ->when(! $request->user()->isSuperAdmin(), function ($q) {
                $q->where('slug', '!=', 'super_admin');
            })
            ->get();

        return response()->json(['data' => $roles]);
    }

    public function permissions(Request $request)
    {
        if (! $request->user()->hasPermission('users.manage_roles')) {
            abort(403);
        }

        $permissions = Permission::orderBy('group')->orderBy('name')->get();

        return response()->json(['data' => $permissions]);
    }

    public function show(Request $request, Role $role)
    {
        if (! $request->user()->hasPermission('users.manage_roles')) {
            abort(403);
        }

        if (! $request->user()->isSuperAdmin() && $role->slug === 'super_admin') {
            abort(403, 'Unauthorized access to Super Administrator role.');
        }

        return response()->json(['data' => $role->load('permissions')->loadCount('users')]);
    }

    public function store(Request $request)
    {
        if (! $request->user()->hasPermission('users.manage_roles')) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:roles,name',
            'slug' => 'nullable|string|max:100|unique:roles,slug',
            'description' => 'nullable|string',
            'permissions' => 'array',
            'permissions.*' => 'exists:permissions,id',
        ]);

        if (empty($validated['slug'])) {
            $baseSlug = Str::slug($validated['name'], '_');
            $slug = $baseSlug;
            $count = 1;
            while (Role::where('slug', $slug)->exists()) {
                $slug = $baseSlug.'_'.$count++;
            }
            $validated['slug'] = $slug;
        }

        // Non-super admins cannot grant permissions they do not possess
        if (! $request->user()->isSuperAdmin() && ! empty($validated['permissions'])) {
            $userPermIds = $request->user()->getAllPermissions()->pluck('id')->toArray();
            $invalidPerms = array_diff($validated['permissions'], $userPermIds);
            if (! empty($invalidPerms)) {
                abort(403, 'You cannot grant permissions you do not possess.');
            }
        }

        $permissions = $validated['permissions'] ?? [];
        unset($validated['permissions']);

        $validated['is_system'] = false;
        $role = DB::transaction(function () use ($validated, $permissions) {
            $created = Role::create($validated);

            if (! empty($permissions)) {
                $created->permissions()->sync($permissions);
            }

            return $created;
        });

        return response()->json([
            'message' => 'Role created successfully',
            'data' => $role->load('permissions')->loadCount('users'),
        ], 201);
    }

    public function update(Request $request, Role $role)
    {
        if (! $request->user()->hasPermission('users.manage_roles')) {
            abort(403);
        }

        if (! $request->user()->isSuperAdmin() && ($role->slug === 'super_admin' || $role->is_system)) {
            abort(403, 'Only Super Administrators can modify system roles.');
        }

        if (! $request->user()->isSuperAdmin()) {
            $userPermIds = $request->user()->getAllPermissions()->pluck('id')->all();
            $existingRolePermIds = $role->permissions()->pluck('permissions.id')->all();
            if (! empty(array_diff($existingRolePermIds, $userPermIds))) {
                abort(403, 'You cannot modify a role that holds permissions you do not possess.');
            }
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('roles')->ignore($role->id)],
            'description' => 'nullable|string',
            'permissions' => 'array',
            'permissions.*' => 'exists:permissions,id',
        ]);

        // Non-super admins cannot grant permissions they do not possess
        if (! $request->user()->isSuperAdmin() && isset($validated['permissions'])) {
            $userPermIds = $request->user()->getAllPermissions()->pluck('id')->toArray();
            $invalidPerms = array_diff($validated['permissions'], $userPermIds);
            if (! empty($invalidPerms)) {
                abort(403, 'You cannot grant permissions you do not possess.');
            }
        }

        $permissions = $validated['permissions'] ?? null;
        unset($validated['permissions']);

        if ($permissions !== null && $role->slug === 'super_admin' && empty($permissions)) {
            abort(400, 'Super Administrator role must have permissions.');
        }

        DB::transaction(function () use ($role, $validated, $permissions) {
            // Do not allow changing is_system or slug
            $role->update([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? $role->description,
            ]);

            if ($permissions !== null) {
                $role->permissions()->sync($permissions);

                // Invalidate cached permissions for users assigned to this role
                $userIds = $role->users()->pluck('users.id');
                foreach ($userIds as $uid) {
                    Cache::forget('user_'.$uid.'_permissions');
                }
            }
        });

        return response()->json([
            'message' => 'Role updated successfully',
            'data' => $role->fresh()->load('permissions')->loadCount('users'),
        ]);
    }

    public function destroy(Request $request, Role $role)
    {
        if (! $request->user()->hasPermission('users.manage_roles')) {
            abort(403);
        }

        if ($role->is_system) {
            abort(403, 'System roles cannot be deleted.');
        }

        if (! $request->user()->isSuperAdmin()) {
            $userPermIds = $request->user()->getAllPermissions()->pluck('id')->all();
            $existingRolePermIds = $role->permissions()->pluck('permissions.id')->all();
            if (! empty(array_diff($existingRolePermIds, $userPermIds))) {
                abort(403, 'You cannot delete a role that holds permissions you do not possess.');
            }
        }

        if ($role->users()->count() > 0) {
            abort(400, 'Cannot delete role because it is currently assigned to '.$role->users()->count().' user(s).');
        }

        DB::transaction(function () use ($role) {
            $role->permissions()->detach();
            $role->delete();
        });

        return response()->json(['message' => 'Role deleted successfully']);
    }
}
