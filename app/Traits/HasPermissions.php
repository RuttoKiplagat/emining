<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\Role;
use App\Models\Permission;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

trait HasPermissions
{
    /**
     * Get the roles assigned to the user.
     *
     * @return BelongsToMany
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * Get the direct permissions assigned to the user.
     *
     * @return BelongsToMany
     */
    public function directPermissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'permission_user');
    }

    /**
     * Check if the user has a specific role.
     *
     * @param string $slug
     * @return bool
     */
    public function hasRole(string $slug): bool
    {
        return $this->roles->contains('slug', $slug);
    }

    /**
     * Check if the user has any of the given roles.
     *
     * @param array $slugs
     * @return bool
     */
    public function hasAnyRole(array $slugs): bool
    {
        return $this->roles->whereIn('slug', $slugs)->isNotEmpty();
    }

    /**
     * Get all permissions (from roles + direct permissions), cached.
     *
     * @return Collection
     */
    public function getAllPermissions(): Collection
    {
        $cacheKey = 'user_' . $this->id . '_permissions';

        return Cache::remember($cacheKey, now()->addHours(24), function () {
            $this->loadMissing(['roles.permissions', 'directPermissions']);
            $permissions = $this->directPermissions;

            foreach ($this->roles as $role) {
                $permissions = $permissions->merge($role->permissions);
            }

            return $permissions->unique('id');
        });
    }

    /**
     * Check if the user has a specific permission.
     *
     * @param string $slug
     * @return bool
     */
    public function hasPermission(string $slug): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->getAllPermissions()->contains('slug', $slug);
    }

    /**
     * Check if the user has any of the given permissions.
     *
     * @param array $slugs
     * @return bool
     */
    public function hasAnyPermission(array $slugs): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return $this->getAllPermissions()->whereIn('slug', $slugs)->isNotEmpty();
    }

    /**
     * Check if the user is a super admin.
     *
     * @return bool
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasRole('super_admin');
    }

    /**
     * Assign a role to the user.
     *
     * @param string|Role $role
     * @return void
     */
    public function assignRole(string|Role $role): void
    {
        if (is_string($role)) {
            $role = Role::where('slug', $role)->firstOrFail();
        }

        if (!$this->roles()->where('roles.id', $role->id)->exists()) {
            $this->roles()->attach($role);
            Cache::forget('user_' . $this->id . '_permissions');
        }
    }

    /**
     * Remove a role from the user.
     *
     * @param string|Role $role
     * @return void
     */
    public function removeRole(string|Role $role): void
    {
        if (is_string($role)) {
            $role = Role::where('slug', $role)->firstOrFail();
        }

        $this->roles()->detach($role);
        Cache::forget('user_' . $this->id . '_permissions');
    }

    /**
     * Give a direct permission to the user.
     *
     * @param string|Permission $permission
     * @return void
     */
    public function givePermission(string|Permission $permission): void
    {
        if (is_string($permission)) {
            $permission = Permission::where('slug', $permission)->firstOrFail();
        }

        if (!$this->directPermissions()->where('permissions.id', $permission->id)->exists()) {
            $this->directPermissions()->attach($permission);
            Cache::forget('user_' . $this->id . '_permissions');
        }
    }

    /**
     * Revoke a direct permission from the user.
     *
     * @param string|Permission $permission
     * @return void
     */
    public function revokePermission(string|Permission $permission): void
    {
        if (is_string($permission)) {
            $permission = Permission::where('slug', $permission)->firstOrFail();
        }

        $this->directPermissions()->detach($permission);
        Cache::forget('user_' . $this->id . '_permissions');
    }
}
