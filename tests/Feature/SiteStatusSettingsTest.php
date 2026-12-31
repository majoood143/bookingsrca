<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Settings\GeneralSettings;
use App\Livewire\EventBooking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// General Settings → Site Status: maintenance mode, bookings open/closed, admin login limit.
class SiteStatusSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app()->setLocale('en');
        BookingSetting::clearCache();
    }

    public function test_maintenance_mode_shows_the_admin_message_to_visitors(): void
    {
        BookingSetting::set('site_maintenance_enabled', 'true');
        BookingSetting::set('site_maintenance_message_en', 'Back at 5pm');

        $this->get('/blog')->assertStatus(503)->assertSee('Back at 5pm');
    }

    public function test_maintenance_mode_keeps_admin_payments_and_signed_in_staff_working(): void
    {
        BookingSetting::set('site_maintenance_enabled', 'true');

        $this->get('/admin/login')->assertOk();
        $this->get('/booking/payment/cancel')->assertDontSee('Down for Maintenance');
        $this->actingAs(User::factory()->create())->get('/blog')->assertOk();
    }

    public function test_site_is_reachable_when_maintenance_is_off(): void
    {
        $this->get('/blog')->assertOk();
    }

    public function test_closed_bookings_stop_the_booking_flow_with_the_admin_message(): void
    {
        BookingSetting::set('bookings_open', 'false');
        BookingSetting::set('bookings_closed_message_en', 'Sold out for the season');

        $this->ticketStep()
            ->call('nextStep')
            ->assertSet('step', 3)
            ->assertHasErrors('ticketQuantities')
            ->assertSee('Sold out for the season');
    }

    public function test_closed_bookings_fall_back_to_the_default_message(): void
    {
        BookingSetting::set('bookings_open', 'false');

        $this->ticketStep()
            ->call('nextStep')
            ->assertSet('step', 3)
            ->assertSee(__('general_settings.bookings_closed_default'));
    }

    public function test_open_bookings_continue_to_attendee_details(): void
    {
        $this->ticketStep()->call('nextStep')->assertSet('step', 5);
    }

    public function test_admin_login_is_blocked_after_the_configured_attempts(): void
    {
        BookingSetting::set('admin_login_captcha_enabled', 'false');
        BookingSetting::set('admin_login_max_attempts', '2');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $login = Livewire::test(Login::class)
            ->fillForm(['email' => 'nobody@example.com', 'password' => 'wrong']);

        $login->call('authenticate')->assertNotNotified();
        $login->call('authenticate')->assertNotNotified();
        $login->call('authenticate')->assertNotified();
    }

    public function test_site_status_settings_are_saved_from_general_settings(): void
    {
        $role = Role::findOrCreate('settings_test', 'web');
        $role->givePermissionTo(Permission::findOrCreate('View:GeneralSettings', 'web'));
        $this->actingAs(User::factory()->create()->assignRole($role));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(GeneralSettings::class)
            ->set('data.site_maintenance_enabled', true)
            ->set('data.site_maintenance_message_ar', 'نعود قريباً')
            ->set('data.bookings_open', false)
            ->assertSet('data.visa_reference_required', true)
            ->set('data.visa_reference_required', false)
            ->set('data.admin_login_max_attempts', '3')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue(BookingSetting::isSiteInMaintenance());
        $this->assertFalse(BookingSetting::visaReferenceRequired());
        $this->assertSame('false', BookingSetting::where('key', 'bookings_open')->value('value'));
        $this->assertSame('3', BookingSetting::where('key', 'admin_login_max_attempts')->value('value'));
        app()->setLocale('ar');
        $this->assertSame('نعود قريباً', BookingSetting::localized('site_maintenance_message'));
    }

    private function ticketStep()
    {
        $event = Event::create([
            'title' => ['en' => 'Test Event', 'ar' => 'فعالية'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'test-event',
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'جهة'],
            'start_date' => now()->addDay()->format('Y-m-d'),
            'end_date' => now()->addMonth()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);
        $slot = TimeSlot::create([
            'event_id' => $event->id,
            'date' => now()->addDay()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'max_attendees' => 50,
            'is_active' => true,
        ]);
        $ticketType = TicketType::create([
            'event_id' => $event->id,
            'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 2,
            'quantity_available' => 100,
            'is_active' => true,
        ]);

        return Livewire::test(EventBooking::class, ['event' => $event->fresh()])
            ->call('selectDate', $slot->date->format('Y-m-d'))
            ->call('selectSlot', $slot->id)
            ->call('incrementQuantity', $ticketType->id);
    }
}
