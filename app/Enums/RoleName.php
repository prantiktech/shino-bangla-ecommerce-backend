<?php

namespace App\Enums;

/**
 * The only two roles the application owns.
 *
 * Every other role is data: the super administrator creates them in the back
 * office, names them, and picks the permissions each one grants. Nothing in
 * this codebase may check for a role by name beyond these two — authorisation
 * is decided on permissions, which is what keeps custom roles workable.
 *
 * These two are reserved because the application depends on them directly, so
 * they cannot be renamed, re-cut or deleted through the API.
 */
enum RoleName: string
{
    /** Unrestricted. Bypasses every gate; granted only by the installer. */
    case SuperAdmin = 'super-admin';

    /** A shopper. Assigned at registration, holds no staff permissions. */
    case Customer = 'customer';

    /**
     * Every reserved role name, in declaration order.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::cases());
    }

    /**
     * Whether a role name is one the application reserves for itself.
     */
    public static function isReserved(string $name): bool
    {
        return self::tryFrom($name) !== null;
    }

    /**
     * The permissions this role grants.
     *
     * Both reserved roles hold none. SuperAdmin is granted implicitly by a
     * `Gate::before` hook rather than by an enumerated set, so it can never
     * drift out of date as permissions are added; Customer is a shopper and
     * has no business in the back office at all.
     *
     * @return list<PermissionName>
     */
    public function permissions(): array
    {
        return [];
    }
}
