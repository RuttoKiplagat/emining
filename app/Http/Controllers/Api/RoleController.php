<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\Permission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->hasPermission('users.manage_roles')) abort(403);

        $roles = Role::with('permissions')
            ->withCount('users')
            ->when(!$request->user()->isSuperAdmin(), function ($q) {
                $q->where('slug', '!=', 'super_admin');
            })
            ->get();

        return response()->json(['data' => $roles]);
    }

    public function permissions(Request $request)
    {
        if (!$request->user()->hasPermission('users.manage_roles')) abort(403);

        $permissions = Permission::orderBy('group')->orderBy('name')->get();

        return response()->json(['data' => $permissions]);
    }

    public function show(Request $request, Role $role)
    {
        if (!$request->user()->hasPermission('users.manage_roles')) abort(403);

        if (!$request->user()->isSuperAdmin() && $role->slug === 'super_admin') {
            abort(403, 'Unauthorized access to Super Administrator role.');
        }

        return response()->json(['data' => $role->load('permissions')->loadCount('users')]);
    }

    public function store(Request $request)
    {
        if (!$request->user()->hasPermission('users.manage_roles')) abort(403);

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
                $slug = $baseSlug . '_' . $count++;
            }
            $validated['slug'] = $slug;
        }

        // Non-super admins cannot grant permissions they do not possess
        if (!$request->user()->isSuperAdmin() && !empty($validated['permissions'])) {
            $userPermIds = $request->user()->getAllPermissions()->pluck('id')->toArray();
            $invalidPerms = array_diff($validated['permissions'], $userPermIds);
            if (!empty($invalidPerms)) {
                abort(403, 'You cannot grant permissions you do not possess.');
            }
        }

        $permissions = $validated['permissions'] ?? [];
        unset($validated['permissions']);

        $validated['is_system'] = false;
        $role = Role::create($validated);

        if (!empty($permissions)) {
            $role->permissions()->sync($permissions);
        }

        return response()->json([
            'message' => 'Role created successfully',
            'data' => $role->load('permissions')->loadCount('users'),
        ], 201);
    }

    public function update(Request $request, Role $role)
    {
        if (!$request->user()->hasPermission('users.manage_roles')) abort(403);

        if (!$request->user()->isSuperAdmin() && $role->slug === 'super_admin') {
            abort(403, 'You cannot modify the Super Administrator role.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('roles')->ignore($role->id)],
            'description' => 'nullable|string',
            'permissions' => 'array',
            'permissions.*' => 'exists:permissions,id',
        ]);

        // Non-super admins cannot grant permissions they do not possess
        if (!$request->user()->isSuperAdmin() && isset($validated['permissions'])) {
            $userPermIds = $request->user()->getAllPermissions()->pluck('id')->toArray();
            $invalidPerms = array_diff($validated['permissions'], $userPermIds);
            if (!empty($invalidPerms)) {
                abort(403, 'You cannot grant permissions you do not possess.');
            }
        }

        $permissions = $validated['permissions'] ?? null;
        unset($validated['permissions']);

        // Do not allow changing is_system or slug
        $role->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? $role->description,
        ]);

        if ($permissions !== null) {
            if ($role->slug === 'super_admin' && empty($permissions)) {
                abort(400, 'Super Administrator role must have permissions.');
            }
            $role->permissions()->sync($permissions);

            // Invalidate cached permissions for users assigned to this role
            foreach ($role->users as $u) {
                Cache::forget('user_' . $u->id . '_permissions');
            }
        }

        return response()->json([
            'message' => 'Role updated successfully',
            'data' => $role->load('permissions')->loadCount('users'),
        ]);
    }

    public function destroy(Request $request, Role $role)
    {
        if (!$request->user()->hasPermission('users.manage_roles')) abort(403);

        if ($role->is_system) {
            abort(403, 'System roles cannot be deleted.');
        }

        if ($role->users()->count() > 0) {
            abort(400, 'Cannot delete role because it is currently assigned to ' . $role->users()->count() . ' user(s).');
        }

        $role->permissions()->detach();
        $role->delete();

        return response()->json(['message' => 'Role deleted successfully']);
    }
}
