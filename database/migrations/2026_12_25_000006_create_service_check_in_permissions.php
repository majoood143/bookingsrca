<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Shield permissions for the service check-in screen and the service entries report, given to
 * super_admin, on installs that already ran shield:generate. Shield's super admin is a role with
 * explicit permissions here (not a gate bypass), so those installs would otherwise not see them.
 */
return new class extends Migration
{
    private const NAMES = ['View:ServiceCheckIn', 'View:ServiceEntriesReport'];

    public function up(): void
    {
        // A fresh install has no permissions yet: the installer runs shield:generate after migrating
        // (which creates these too) and reads an empty table as "not set up". Leave it empty.
        if (! Schema::hasTable('permissions') || Permission::query()->count() === 0) {
            return;
        }

        foreach (self::NAMES as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        Role::query()->where('name', 'super_admin')->where('guard_name', 'web')->first()?->givePermissionTo(self::NAMES);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        Permission::query()->whereIn('name', self::NAMES)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
