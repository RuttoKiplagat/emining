<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->hasPermission('users.view')) abort(403);
        
        $query = User::with('roles')->latest();
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('username', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }
        return response()->json($query->paginate(15));
    }

    public function store(Request $request)
    {
        if (!$request->user()->hasPermission('users.create')) abort(403);

        $rules = [
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:100|unique:users',
            'email' => 'nullable|email|max:255|unique:users',
            'password' => 'required|string|min:8',
            'is_active' => 'sometimes|boolean',
        ];

        if ($request->has('roles')) {
            $rules['roles'] = 'array';
            $rules['roles.*'] = 'exists:roles,id';
        }

        $validated = $request->validate($rules);

        if (isset($validated['roles'])) {
            if (!$request->user()->hasPermission('users.manage_roles')) {
                abort(403, 'You do not have permission to assign roles.');
            }

            if (!$request->user()->isSuperAdmin()) {
                $superAdminRole = \App\Models\Role::where('slug', 'super_admin')->first();
                if ($superAdminRole && in_array($superAdminRole->id, $validated['roles'])) {
                    abort(403, 'You cannot assign the Super Administrator role.');
                }
            }
        }

        $roles = $validated['roles'] ?? null;
        unset($validated['roles']);

        $validated['password'] = Hash::make($validated['password']);
        if (!isset($validated['is_active'])) {
            $validated['is_active'] = true;
        }

        $user = User::create($validated);

        if ($roles !== null && $request->user()->hasPermission('users.manage_roles')) {
            $user->roles()->sync($roles);
        }

        return response()->json(['message' => 'User created successfully', 'data' => $user->load('roles')]);
    }

    public function show(Request $request, User $user)
    {
        if (!$request->user()->hasPermission('users.view')) abort(403);
        return response()->json(['data' => $user->load('roles', 'permissions')]);
    }

    public function update(Request $request, User $user)
    {
        if (!$request->user()->hasPermission('users.update')) abort(403);

        $rules = [
            'name' => 'required|string|max:255',
            'username' => ['required', 'string', 'max:100', Rule::unique('users')->ignore($user->id)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'password' => 'nullable|string|min:8',
            'is_active' => 'sometimes|boolean',
        ];

        if ($request->has('roles')) {
            $rules['roles'] = 'array';
            $rules['roles.*'] = 'exists:roles,id';
        }

        $validated = $request->validate($rules);

        if (isset($validated['roles'])) {
            if (!$request->user()->hasPermission('users.manage_roles')) {
                abort(403, 'You do not have permission to manage roles.');
            }

            if (!$request->user()->isSuperAdmin()) {
                $superAdminRole = \App\Models\Role::where('slug', 'super_admin')->first();
                if ($superAdminRole) {
                    if ($user->hasRole('super_admin')) {
                        abort(403, 'You cannot modify a Super Administrator.');
                    }
                    if (in_array($superAdminRole->id, $validated['roles'])) {
                        abort(403, 'You cannot assign the Super Administrator role.');
                    }
                }
            }
        }

        $roles = $validated['roles'] ?? null;
        unset($validated['roles']);

        if (!empty($validated['password'])) {
            $validated['password'] = Hash::make($validated['password']);
        } else {
            unset($validated['password']);
        }

        $user->update($validated);

        if ($roles !== null && $request->user()->hasPermission('users.manage_roles')) {
            $user->roles()->sync($roles);
        }

        return response()->json(['message' => 'User updated successfully', 'data' => $user->load('roles')]);
    }

    public function destroy(Request $request, User $user)
    {
        if (!$request->user()->hasPermission('users.delete')) abort(403);
        if ($user->id === $request->user()->id) abort(400, 'Cannot delete yourself');

        if (!$request->user()->isSuperAdmin() && $user->hasRole('super_admin')) {
            abort(403, 'Cannot delete a Super Administrator');
        }

        $user->delete();
        return response()->json(['message' => 'User deleted successfully']);
    }
}
