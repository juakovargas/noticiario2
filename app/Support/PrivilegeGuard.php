<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\Validator;
use Spatie\Permission\Models\Role;

/**
 * Keeps administrators from raising their own access or taking over accounts
 * that have more access than they do.
 */
class PrivilegeGuard
{
    public const SUPER_ROLES = ['super-admin', 'superadmin'];

    public static function isSuper(User $user): bool
    {
        return $user->hasAnyRole(self::SUPER_ROLES);
    }

    public static function canManageUser(User $actor, User $target): bool
    {
        if (self::isSuper($actor)) {
            return true;
        }

        return ! self::isSuper($target)
            && self::holdsAll($actor, $target->getAllPermissions()->pluck('name'));
    }

    public static function canManageRole(User $actor, Role $role): bool
    {
        if (self::isSuper($actor)) {
            return true;
        }

        return ! in_array($role->name, self::SUPER_ROLES, true)
            && self::holdsAll($actor, $role->permissions->pluck('name'));
    }

    /**
     * Add validation errors for roles or permissions the actor may not hand out.
     */
    public static function validateGrants(Validator $validator, User $actor, array $roles, array $permissions): void
    {
        $forbiddenRoles = Role::query()
            ->with('permissions:id,name')
            ->whereIn('name', $roles)
            ->get()
            ->reject(fn (Role $role): bool => self::canManageRole($actor, $role));

        if ($forbiddenRoles->isNotEmpty()) {
            $validator->errors()->add('roles', 'You cannot assign a role with more access than your own.');
        }

        if (! self::isSuper($actor) && ! self::holdsAll($actor, collect($permissions))) {
            $validator->errors()->add('permissions', 'You cannot grant permissions that you do not have.');
        }
    }

    /**
     * Editor and viewer permissions carry no administrative power, so they never count as "more access".
     */
    private static function holdsAll(User $actor, Collection $permissions): bool
    {
        return $permissions
            ->filter(fn ($name): bool => is_string($name))
            ->reject(fn (string $name): bool => str_starts_with($name, 'editor.') || str_starts_with($name, 'viewer.'))
            ->diff($actor->getAllPermissions()->pluck('name'))
            ->isEmpty();
    }
}
