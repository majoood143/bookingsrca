<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Livewire\EventBooking;
use App\Models\Event;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

// Event → Field Visibility → "Details copied from the first attendee".
class CopyAttendeeDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TicketType $ticketType;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app()->setLocale('en');

        $this->event = Event::create([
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
        TimeSlot::create([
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
            'price' => 2,
            'quantity_available' => 100,
            'is_active' => true,
        ]);
    }

    private function attendeeStep()
    {
        $slot = $this->event->timeSlots()->first();

        $test = Livewire::test(EventBooking::class, ['event' => $this->event->fresh()])
            ->call('selectDate', $slot->date->format('Y-m-d'))
            ->call('selectSlot', $slot->id)
            ->call('incrementQuantity', $this->ticketType->id)
            ->call('incrementQuantity', $this->ticketType->id)
            ->call('nextStep');

        return $test->assertSet('step', 5);
    }

    public function test_unconfigured_event_copies_only_email_and_phone(): void
    {
        $this->attendeeStep()
            ->assertSee('Email Address & Phone Number')
            ->set('attendees.0.first_name', 'Sara')
            ->set('attendees.0.email', 'sara@example.com')
            ->set('copyContactToAll', true)
            ->set('attendees.0.phone', '+96812345678')
            ->set('attendees.0.nationality', 'OM')
            ->call('goToPaymentStep')
            ->assertSet('attendees.1.email', 'sara@example.com')
            ->assertSet('attendees.1.phone', '+96812345678')
            ->assertSet('attendees.1.first_name', '')
            ->assertSet('attendees.1.nationality', '');
    }

    public function test_a_phone_needs_a_country_we_can_tell(): void
    {
        $this->attendeeStep()
            ->set('attendees.0.phone', '0441234567')->call('goToPaymentStep')
            ->assertHasErrors('attendees.0.phone')->assertSee(__('event_booking.step5.phone_invalid'))
            ->set('attendees.0.phone', '050 123 4567')->call('goToPaymentStep')->assertHasNoErrors('attendees.0.phone')
            ->set('attendees.0.phone', '9123 4567')->call('goToPaymentStep')->assertHasNoErrors('attendees.0.phone');
    }

    public function test_only_the_events_chosen_visible_fields_are_copied(): void
    {
        // Passport number is hidden by default, so it must be ignored.
        $this->event->fieldVisibilitySetting()->create([
            'event_booking_copy_fields' => ['last_name', 'nationality', 'passport_number'],
        ]);

        $this->attendeeStep()
            ->assertSet('copyFields', ['last_name', 'nationality'])
            ->set('attendees.0.last_name', 'Ali')
            ->set('attendees.0.email', 'sara@example.com')
            ->set('attendees.1.email', 'other@example.com')
            ->set('copyContactToAll', true)
            ->set('attendees.0.nationality', 'OM')
            ->call('goToPaymentStep')
            ->assertSet('attendees.1.last_name', 'Ali')
            ->assertSet('attendees.1.nationality', 'OM')
            ->assertSet('attendees.1.email', 'other@example.com');
    }

    // Regression: when the server rewrote attendees on every keystroke, Livewire replaced the
    // whole list in the browser and dropped characters typed while a request was in flight.
    public function test_typing_in_the_first_attendee_does_not_make_the_server_rewrite_attendees(): void
    {
        $this->attendeeStep()
            ->set('copyContactToAll', true)
            ->set('attendees.0.email', 'sara@example.com')
            ->assertSet('attendees.1.email', '');
    }

    public function test_attendee_added_after_going_back_gets_the_copied_details(): void
    {
        $this->attendeeStep()
            ->set('attendees.0.email', 'sara@example.com')
            ->set('copyContactToAll', true)
            ->call('previousStep')
            ->call('incrementQuantity', $this->ticketType->id)
            ->call('nextStep')
            ->assertSet('attendees.2.email', 'sara@example.com');
    }

    public function test_no_chosen_fields_hides_the_option(): void
    {
        $this->event->fieldVisibilitySetting()->create(['event_booking_copy_fields' => []]);

        $this->attendeeStep()->assertDontSeeHtml('id="copyContactToAll"');
    }

    public function test_admin_saves_the_choice_and_an_untouched_event_keeps_the_default(): void
    {
        $role = Role::findOrCreate('super_admin', 'web');
        foreach (['ViewAny', 'View', 'Update'] as $ability) {
            $role->givePermissionTo(Permission::findOrCreate("{$ability}:Event", 'web'));
        }
        $this->actingAs(User::factory()->create(['is_active' => true])->assignRole($role));

        // A settings row saved before this option existed.
        $setting = $this->event->fieldVisibilitySetting()->create([]);

        $page = Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['email', 'phone'], $setting->fresh()->event_booking_copy_fields);

        $page->set('data.fieldVisibilitySetting.event_booking_copy_fields', ['email', 'gender'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['email', 'gender'], $setting->fresh()->event_booking_copy_fields);

        // Turning everything off must survive a reload and another save.
        $setting->update(['event_booking_copy_fields' => []]);
        Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])->call('save');
        $this->assertSame([], $setting->fresh()->event_booking_copy_fields);

        // An event with no settings row at all.
        $setting->delete();
        Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])->call('save');
        $this->assertSame(['email', 'phone'], $this->event->fieldVisibilitySetting()->first()->event_booking_copy_fields);
    }
}
