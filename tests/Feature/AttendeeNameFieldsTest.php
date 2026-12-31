<?php

namespace Tests\Feature;

use App\Exports\TimeSlotAttendeesExport;
use App\Filament\Pages\Settings\GeneralSettings;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Livewire\EventBooking;
use App\Livewire\Kiosk\KioskBooking;
use App\Mail\IndividualTicket;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\Kiosk;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// First and last name follow General Settings → Attendee Fields and the per-event overrides.
class AttendeeNameFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TicketType $ticketType;

    private TimeSlot $slot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app()->setLocale('en');
        BookingSetting::clearCache();

        $this->event = Event::create([
            'title' => ['en' => 'Test Event', 'ar' => 'فعالية'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'test-event',
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'جهة'],
            'start_date' => now()->format('Y-m-d'),
            'end_date' => now()->addMonth()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);
        $this->slot = TimeSlot::create([
            'event_id' => $this->event->id,
            'date' => now()->addDay()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'max_attendees' => 50,
            'is_active' => true,
        ]);
        $this->ticketType = TicketType::create([
            'event_id' => $this->event->id,
            'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 0,
            'quantity_available' => 100,
            'is_active' => true,
        ]);
    }

    private function toAttendeeStep($page)
    {
        return $page->call('selectDate', $this->slot->date->format('Y-m-d'))
            ->call('selectSlot', $this->slot->id)
            ->call('incrementQuantity', $this->ticketType->id)
            ->call('nextStep')
            ->assertSet('step', 5);
    }

    private function web()
    {
        return $this->toAttendeeStep(Livewire::test(EventBooking::class, ['event' => $this->event->fresh()]));
    }

    private function admin(): void
    {
        $role = Role::findOrCreate('super_admin', 'web');
        foreach (['ViewAny:Event', 'View:Event', 'Update:Event', 'View:GeneralSettings'] as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs(User::factory()->create(['is_active' => true])->assignRole($role));
    }

    public function test_names_are_shown_and_required_by_default(): void
    {
        $this->web()
            ->assertSeeHtml('wire:model="attendees.0.first_name"')
            ->assertSeeHtml('wire:model="attendees.0.last_name"')
            ->call('goToPaymentStep')
            ->assertHasErrors(['attendees.0.first_name', 'attendees.0.last_name']);
    }

    public function test_admin_hides_the_names_and_a_customer_books_without_them(): void
    {
        $this->admin();
        Livewire::test(GeneralSettings::class)
            ->assertSet('data.show_first_name', true)
            ->set('data.show_first_name', false)
            ->set('data.show_last_name', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->web()
            ->assertDontSeeHtml('wire:model="attendees.0.first_name"')
            ->assertDontSeeHtml('wire:model="attendees.0.last_name"')
            // A hidden field is never saved, even if the browser sends it.
            ->set('attendees.0.first_name', 'Sent anyway')
            ->set('attendees.0.email', 'sara@example.com')
            ->set('attendees.0.phone', '+96812345678')
            ->set('attendees.0.gender', 'female')
            ->set('attendees.0.identity_number', '123')
            ->set('agreedToTerms', true)
            ->call('goToPaymentStep')
            ->assertHasNoErrors(); // Free: booked straight away, no payment step.

        $attendee = BookingAttendee::sole();
        $this->assertSame(['', ''], [$attendee->first_name, $attendee->last_name]);
        $this->assertSame('Guest', $attendee->getFullName());
        $this->assertStringContainsString('Hello Guest!', (new IndividualTicket($attendee))->render());

        $export = new TimeSlotAttendeesExport($this->slot);
        $this->assertNotContains('First Name', $export->headings());
        $this->assertSameSize($export->headings(), $export->map($attendee));
    }

    public function test_one_name_can_be_hidden_alone(): void
    {
        BookingSetting::set('show_last_name', '0');

        $this->web()
            ->assertSeeHtml('wire:model="attendees.0.first_name"')
            ->assertDontSeeHtml('wire:model="attendees.0.last_name"')
            ->call('goToPaymentStep')
            ->assertHasErrors('attendees.0.first_name')
            ->assertHasNoErrors('attendees.0.last_name');
    }

    public function test_event_overrides_apply_to_the_web_and_the_kiosk_separately(): void
    {
        $this->event->fieldVisibilitySetting()->create([
            'event_booking_override_enabled' => true,
            'event_booking_require_last_name' => false,
            'event_booking_copy_fields' => ['first_name', 'email'],
            'kiosk_override_enabled' => true,
            'kiosk_show_first_name' => false,
        ]);
        $kiosk = Kiosk::create(['name' => 'K', 'code' => 'k1', 'event_id' => $this->event->id, 'is_active' => true, 'idle_timeout_seconds' => 90, 'enabled_payment_methods' => ['pay_at_counter']]);

        $this->web()
            ->assertSet('copyFields', ['first_name', 'email'])
            ->assertSeeHtml('wire:model="attendees.0.last_name"')
            ->call('goToPaymentStep')
            ->assertHasErrors('attendees.0.first_name')
            ->assertHasNoErrors('attendees.0.last_name');

        $this->toAttendeeStep(Livewire::test(KioskBooking::class, ['kiosk' => $kiosk]))
            ->assertDontSeeHtml('wire:model="attendees.0.first_name"')
            ->call('confirmAttendee', 0)
            ->assertHasErrors('attendees.0.last_name')
            ->assertHasNoErrors('attendees.0.first_name');
    }

    public function test_admin_saves_the_event_override(): void
    {
        $this->admin();
        $setting = $this->event->fieldVisibilitySetting()->create(['event_booking_override_enabled' => true]);

        Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->assertSet('data.fieldVisibilitySetting.event_booking_show_first_name', true)
            ->set('data.fieldVisibilitySetting.event_booking_show_first_name', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($setting->fresh()->event_booking_show_first_name);
        $this->assertTrue($setting->fresh()->event_booking_show_last_name);
    }
}
