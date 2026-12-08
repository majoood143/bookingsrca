<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Live prize draws among the visitors checked in on a day, shown on a TV and run from the admin.
 * Also gives super_admin the Shield permissions on installs that already ran shield:generate
 * (same reasoning as 2026_10_20_180102_create_games_and_messaging_permissions).
 */
return new class extends Migration
{
    private const ACTIONS = ['ViewAny', 'View', 'Create', 'Update', 'Delete', 'DeleteAny', 'Restore', 'ForceDelete', 'ForceDeleteAny', 'RestoreAny', 'Replicate', 'Reorder'];

    public function up(): void
    {
        Schema::create('lucky_draws', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->date('draw_date');
            $table->json('prizes');
            $table->string('public_token', 40)->unique();
            $table->json('screen')->nullable();
            $table->timestamps();
        });

        Schema::create('lucky_draw_winners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lucky_draw_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_attendee_id')->constrained()->restrictOnDelete();
            $table->string('prize');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->unique(['lucky_draw_id', 'booking_attendee_id']);
        });

        if (! Schema::hasTable('permissions') || Permission::query()->count() === 0) {
            return;
        }

        $names = array_map(fn ($action) => "{$action}:LuckyDraw", self::ACTIONS);
        foreach ($names as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        Role::query()->where('name', 'super_admin')->where('guard_name', 'web')->first()?->givePermissionTo($names);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('lucky_draw_winners');
        Schema::dropIfExists('lucky_draws');

        if (Schema::hasTable('permissions')) {
            Permission::query()->where('name', 'like', '%:LuckyDraw')->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
