<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\GeneralSettings;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Booking types: General Settings turns them on, each event picks one.
class TimeRentalSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BookingSetting::clearCache();
    }

    public function test_existing_events_default_to_tickets(): void
    {
        $event = Event::create([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'],
            'description' => ['en' => 'd', 'ar' => 'و'],
            'slug' => 'expo',
            'location' => ['en' => 'V', 'ar' => 'م'],
            'organizer' => ['en' => 'O', 'ar' => 'م'],
            'start_date' => today()->format('Y-m-d'),
            'end_date' => today()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 10,
        ]);

        $this->assertSame(Event::BOOKING_TYPE_TICKETS, $event->fresh()->booking_type);
        $this->assertFalse($event->fresh()->isTimeRental());
    }

    public function test_enabled_booking_types_follow_settings(): void
    {
        $this->assertSame([Event::BOOKING_TYPE_TICKETS], Event::enabledBookingTypes());

        BookingSetting::set('booking_type_time_rental_enabled', 'true');

        $this->assertSame([Event::BOOKING_TYPE_TICKETS, Event::BOOKING_TYPE_TIME_RENTAL], Event::enabledBookingTypes());
    }

    public function test_rental_defaults_have_the_agreed_values(): void
    {
        $this->assertSame([
            'rental_slot_minutes' => 60,
            'rental_durations' => [60, 120],
            'rental_payment_mode' => Event::RENTAL_PAYMENT_DEPOSIT,
            'rental_deposit_type' => 'percent',
            'rental_deposit_value' => 30.0,
        ], Event::rentalDefaults());
        $this->assertSame(30, Event::rentalBookingHorizonDays());
    }

    public function test_general_settings_saves_booking_types_and_rental_defaults(): void
    {
        $role = Role::findOrCreate('settings_test', 'web');
        $role->givePermissionTo(Permission::findOrCreate('View:GeneralSettings', 'web'));
        $this->actingAs(User::factory()->create()->assignRole($role));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(GeneralSettings::class)
            ->assertSet('data.rental_default_deposit_value', '30')
            ->assertSet('data.rental_reminder_hours', '3')
            ->set('data.booking_type_time_rental_enabled', true)
            ->set('data.rental_reminder_hours', '0')
            ->set('data.rental_default_deposit_value', '40')
            ->set('data.rental_default_durations', ['60', '90'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertContains(Event::BOOKING_TYPE_TIME_RENTAL, Event::enabledBookingTypes());
        $this->assertSame(40.0, Event::rentalDefaults()['rental_deposit_value']);
        $this->assertSame([60, 90], Event::rentalDefaults()['rental_durations']);
        $this->assertSame(0, Event::rentalReminderHours());
    }
}
