<?php

namespace Tests\Feature;

use App\Filament\Pages\BookingWizard;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Livewire\EventBooking;
use App\Livewire\Kiosk\KioskBooking;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Kiosk;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

// Days an event keeps for a group (females only, kids day...): shown, confirmed and printed, never enforced.
class SpecialDaysTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private string $today;

    private string $tomorrow;

    protected function setUp(): void
    {
        parent::setUp();

        // Pages open in Arabic unless the visitor chose a language.
        app()->setLocale('en');
        session(['locale' => 'en']);

        $this->travelTo(now()->setTime(15, 0));
        $this->today = today()->format('Y-m-d');
        $this->tomorrow = today()->addDay()->format('Y-m-d');

        $this->event = Event::create([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'expo',
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'منظم'],
            'start_date' => $this->today,
            'end_date' => today()->addDays(3)->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 1000,
            'dates_only' => true,
            'daily_capacity' => 5,
            'special_days' => [['type' => 'females', 'dates' => [$this->tomorrow]]],
        ]);

        TicketType::create([
            'event_id' => $this->event->id,
            'name' => ['en' => 'Adult', 'ar' => 'بالغ'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 2,
            'quantity_available' => 100,
            'is_active' => true,
        ]);
    }

    public function test_customer_confirms_a_special_day_before_going_on(): void
    {
        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->assertSee('Females only')
            ->assertDontSee('special-day-title')
            ->call('selectDate', $this->tomorrow)
            ->assertSet('step', 1)
            ->assertSet('selectedDate', null)
            ->assertSee('special-day-title')
            ->call('selectDate', $this->tomorrow, true)
            ->assertSet('step', 3)
            ->assertSet('pendingDate', null)
            ->assertSee('This day is reserved for females');
    }

    public function test_the_day_filter_can_be_switched_off_for_an_event(): void
    {
        $open = __('event_booking.special_day.open');
        Livewire::test(EventBooking::class, ['event' => $this->event->fresh()])->assertSee($open);

        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->assertSet('data.show_day_filter', true)
            ->set('data.show_day_filter', false)->call('save')->assertHasNoFormErrors();

        // The label on the day itself stays.
        Livewire::test(EventBooking::class, ['event' => $this->event->fresh()])->assertDontSee($open)->assertSee('Females only');
    }

    public function test_a_normal_day_goes_straight_on(): void
    {
        Livewire::test(EventBooking::class, ['event' => $this->event])
            ->call('selectDate', $this->today)
            ->assertSet('step', 3)
            ->assertDontSee('Females only');
    }

    public function test_kiosk_tells_who_today_is_for_without_stopping(): void
    {
        $this->event->update(['special_days' => [['type' => 'kids', 'dates' => [$this->today]]]]);
        $kiosk = Kiosk::create([
            'name' => 'K', 'code' => 'k', 'event_id' => $this->event->id, 'is_active' => true,
            'idle_timeout_seconds' => 90, 'enabled_payment_methods' => ['pay_at_counter'], 'reader_connected' => true,
        ]);

        Livewire::test(KioskBooking::class, ['kiosk' => $kiosk])
            ->call('startBooking', 'en')
            ->assertSet('step', 3)
            ->assertSee('Kids day');
    }

    public function test_custom_day_uses_its_own_name_in_each_language(): void
    {
        $this->event->update(['special_days' => [[
            'type' => 'custom', 'dates' => [$this->tomorrow], 'color' => '#112233', 'icon' => '🎓',
            'name' => ['en' => 'Students day', 'ar' => 'يوم الطلاب'], 'note' => ['en' => null, 'ar' => 'أحضر بطاقتك'],
        ]]]);

        $id = $this->event->special_days[0]['id'];
        $this->assertSame(
            ['key' => "custom-{$id}", 'label' => 'Students day', 'note' => null, 'icon' => '🎓', 'color' => '#112233'],
            $this->event->specialDay($this->tomorrow, 'en'),
        );
        $this->assertSame('يوم الطلاب', $this->event->specialDay($this->tomorrow, 'ar')['label']);
        $this->assertSame('أحضر بطاقتك', $this->event->specialDay($this->tomorrow, 'ar')['note']);
        $this->assertNull($this->event->specialDay($this->today));
    }

    public function test_booking_carries_the_special_day_to_its_page_and_message(): void
    {
        $booking = Booking::create([
            'event_id' => $this->event->id,
            'time_slot_id' => $this->event->timeSlots()->where('date', $this->tomorrow)->value('id'),
            'ticket_type_id' => $this->event->ticketTypes()->value('id'),
            'event_date' => $this->tomorrow,
            'quantity' => 1, 'ticket_price' => 2, 'services_price' => 0, 'total_price' => 2,
            'status' => 'confirmed', 'payment_status' => 'paid', 'locale' => 'ar',
        ]);

        $this->assertStringContainsString('للنساء فقط', $booking->ticketMessage());
        $this->assertSame(' · Females only', $booking->specialDaySuffix('en'));
        $this->get(route('booking.success', $booking->booking_reference))->assertOk()->assertSee('Females only');

        $booking->event_date = $this->today;
        $this->assertSame('', $booking->specialDaySuffix());
    }

    public function test_admin_sets_special_days_only_inside_the_event_and_once_each(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $save = fn (array $days) => Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()])
            ->set('data.special_days', $days)
            ->call('save');

        $save(['a' => ['type' => 'males', 'dates' => [$this->today, $this->tomorrow]]])->assertHasNoFormErrors();
        $this->assertSame('Males only', $this->event->fresh()->specialDay($this->tomorrow, 'en')['label']);

        $save(['a' => ['type' => 'males', 'dates' => [today()->addDays(9)->format('Y-m-d')]]])->assertHasErrors();
        $save([
            'a' => ['type' => 'males', 'dates' => [$this->today]],
            'b' => ['type' => 'kids', 'dates' => [$this->today]],
        ])->assertHasErrors();
        $save(['a' => ['type' => 'custom', 'dates' => [$this->today], 'name' => ['en' => '', 'ar' => '']]])->assertHasErrors();
        $this->assertSame('Males only', $this->event->fresh()->specialDay($this->today, 'en')['label']);
    }

    public function test_staff_wizard_says_who_the_day_is_for(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));

        Livewire::test(BookingWizard::class)
            ->set('data.event_id', $this->event->id)
            ->assertDontSee('Females only')
            ->set('data.event_date', $this->tomorrow)
            ->assertSee('Females only');
    }
}
