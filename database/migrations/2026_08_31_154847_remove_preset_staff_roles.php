<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Drops the staff roles that used to ship in code.
 *
 * The store owner now builds roles in the back office, so shipping "admin",
 * "catalog-manager", "order-manager" and "support" would put rows in the role
 * list that he never created and cannot meaningfully be told the origin of.
 *
 * A preset that already has staff assigned to it is left alone: taking access
 * away from a working account is not something a deploy should do quietly. It
 * simply becomes an ordinary editable role, which is harmless.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    protected array $presets = [
        'admin',
        'catalog-manager',
        'order-manager',
        'support',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::query()
            ->whereIn('name', $this->presets)
            ->whereDoesntHave('users')
            ->each(static function (Role $role): void {
                $role->syncPermissions([]);
                $role->delete();
            });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Irreversible on purpose: the permission sets these roles carried lived in
     * an enum that no longer exists, so recreating them would invent data.
     */
    public function down(): void
    {
        //
    }
};
