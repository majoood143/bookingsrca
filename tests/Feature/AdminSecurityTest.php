<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\ActivityResource\Pages\ListActivities;
use App\Models\BookingSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Two-factor sign-in for admins and the read-only Audit Log.
class AdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app()->setLocale('en');
        BookingSetting::clearCache();
        BookingSetting::set('admin_login_captcha_enabled', 'false');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_user_with_two_factor_is_not_signed_in_by_password_alone(): void
    {
        $user = User::factory()->create(['password' => 'Secret-pass-123', 'is_active' => true]);
        $user->toggleEmailAuthentication(true);

        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'Secret-pass-123'])
            ->call('authenticate');

        $this->assertGuest();
    }

    public function test_user_without_two_factor_signs_in_with_password(): void
    {
        $user = User::factory()->create(['password' => 'Secret-pass-123', 'is_active' => true]);

        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'Secret-pass-123'])
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
    }

    public function test_two_factor_setup_is_forced_only_when_the_setting_is_on(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]));

        $this->get('/admin')->assertOk();

        BookingSetting::set('admin_2fa_required', 'true');
        $this->get('/admin')->assertRedirect(Filament::getPanel('admin')->getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    public function test_authenticator_secret_and_recovery_codes_are_stored_encrypted(): void
    {
        $user = User::factory()->create();
        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['code-1']);

        $raw = DB::table('users')->where('id', $user->id)->first();
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $raw->app_authentication_secret);
        $this->assertStringNotContainsString('code-1', $raw->app_authentication_recovery_codes);
        $this->assertSame('JBSWY3DPEHPK3PXP', $user->fresh()->getAppAuthenticationSecret());
        $this->assertArrayNotHasKey('app_authentication_secret', $user->toArray());
    }

    public function test_audit_log_needs_its_permission(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]))
            ->get('/admin/audit-log')
            ->assertForbidden();
    }

    public function test_audit_log_shows_who_changed_a_setting(): void
    {
        $role = Role::findOrCreate('audit_test', 'web');
        $role->givePermissionTo(Permission::findOrCreate('ViewAny:Activity', 'web'));
        $admin = User::factory()->create(['name' => 'Auditor Amal', 'is_active' => true])->assignRole($role);
        $this->actingAs($admin);

        BookingSetting::set('bookings_open', 'false');

        $this->get('/admin/audit-log')->assertOk();
        Livewire::test(ListActivities::class)
            ->assertSee('Auditor Amal')
            ->assertSee('BookingSetting: bookings_open');
    }
}
