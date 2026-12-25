<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The permissions for access points, the selling screen, the staff collections report and
 * overselling, given to super_admin, on installs that already ran shield:generate.
 */
return new class extends Migration
{
    private const MODELS = ['AccessPoint'];

    private const OTHERS = ['View:AccessPointSale', 'View:StaffCollectionsReport', 'Oversell:Booking'];

    private const ACTIONS = ['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny', 'Restore', 'ForceDelete', 'ForceDeleteAny', 'RestoreAny', 'Replicate', 'Reorder'];

    public function up(): void
    {
        // A fresh install has no permissions yet: the installer runs shield:generate after migrating
        // (which creates these too) and reads an empty table as "not set up". Leave it empty.
        if (! Schema::hasTable('permissions') || Permission::query()->count() === 0) {
            return;
        }

        $names = $this->names();

        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        Role::query()->where('name', 'super_admin')->where('guard_name', 'web')->first()?->givePermissionTo($names);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        Permission::query()->whereIn('name', $this->names())->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return list<string> */
    private function names(): array
    {
        $names = self::OTHERS;

        foreach (self::MODELS as $model) {
            foreach (self::ACTIONS as $action) {
                $names[] = "{$action}:{$model}";
            }
        }

        return $names;
    }
};
