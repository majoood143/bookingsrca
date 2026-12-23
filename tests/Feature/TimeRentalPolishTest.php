<?php

namespace Tests\Feature;

use App\Filament\Pages\Concerns\HasReportPeriodFilter;
use App\Filament\Pages\CourtSchedule;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\TimeSlot;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Messaging\MessageResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// The small items left after the round 2 review.
class TimeRentalPolishTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $thu;

    private string $fri;

    protected function setUp(): void
    {
        parent::setUp();
        BookingSetting::clearCache();
        $this->travelTo(Carbon::parse('next thursday')->setTime(9, 0));
        $this->thu = today()->format('Y-m-d');
        $this->fri = today()->addDay()->format('Y-m-d');
        $this->event = $this->makeRentalEvent([
            'rental_opening_hours' => ['4' => ['open' => '20:00', 'close' => '02:00']],
        ]);
    }

    public function test_report_filter_lists_after_midnight_hours_under_the_evening(): void
    {
        $filter = new class
        {
            use HasReportPeriodFilter;

            public function dates(int $id): array
            {
                return $this->getEventDateOptions($id);
            }

            public function slots(int $id, string $date): array
            {
                return $this->getTimeSlotOptions($id, $date);
            }
        };

        $dates = array_keys($filter->dates($this->event->id));
        $this->assertSame($this->thu, $dates[0]);
        $this->assertNotContains($this->fri, $dates);
        $this->assertCount(6, $filter->slots($this->event->id, $this->thu));
        $this->assertSame($this->rentalSlot($this->event, $this->fri, '01:00')->id, array_key_last($filter->slots($this->event->id, $this->thu)));
    }

    public function test_schedule_opens_on_last_night_while_its_hours_are_still_playing(): void
    {
        $this->travelTo(Carbon::parse($this->fri.' 01:15'));
        $this->assertSame($this->thu, (new CourtSchedule)->defaultDate());

        $this->travelTo(Carbon::parse($this->fri.' 03:00'));
        $this->assertSame($this->fri, (new CourtSchedule)->defaultDate());
    }

    public function test_off_grid_slot_is_not_shown_as_blocked_nor_unblocked(): void
    {
        // Left over from an older grid (sync turned it off while it held a booking, since cancelled).
        $stray = $this->event->timeSlots()->create(['date' => $this->thu, 'start_time' => '18:00', 'end_time' => '19:00', 'max_attendees' => 1, 'is_active' => false]);

        $rows = collect(CourtSchedule::grid($this->thu)['rows'])->keyBy('time');
        $this->assertFalse(isset($rows['18:00']['cells'][$this->event->id]));

        CourtSchedule::blockRange($this->event, $this->thu, '18:00', '19:00', false);
        $this->assertFalse($stray->fresh()->is_active);
    }

    public function test_a_failed_reminder_does_not_stop_the_others(): void
    {
        foreach (['20:00', '21:00'] as $i => $start) {
            $this->travelTo(today()->setTime(19, 0));
            $booking = $this->rentalBooking($this->event, [$this->rentalSlot($this->event, $this->thu, $start)], ['status' => Booking::STATUS_CONFIRMED]);
            $booking->attendees()->create(['ticket_type_id' => $this->event->rentalTicketType()->id, 'first_name' => 'A', 'last_name' => 'B', 'email' => '', 'phone' => '+9689123456'.$i]);
        }

        $this->mock(CustomerMessenger::class, function (MockInterface $mock) {
            $mock->shouldReceive('send')->once()->andThrow(new \RuntimeException('gateway down'));
            $mock->shouldReceive('send')->once()->andReturn(new MessageResult(true, MessageResult::WHATSAPP));
        });

        $this->artisan('rentals:send-reminders')->assertSuccessful();
    }

    public function test_court_hours_cannot_overlap(): void
    {
        $this->expectException(ValidationException::class);

        $this->event->timeSlots()->create(['date' => $this->thu, 'start_time' => '20:30', 'end_time' => '21:30', 'max_attendees' => 1]);
    }

    public function test_court_hours_across_midnight_cannot_overlap(): void
    {
        $this->expectException(ValidationException::class);

        $this->event->timeSlots()->create(['date' => $this->thu, 'start_time' => '23:30', 'end_time' => '00:30', 'max_attendees' => 1]);
    }

    public function test_time_slots_page_does_not_offer_courts(): void
    {
        $tickets = $this->makeRentalEvent(['booking_type' => Event::BOOKING_TYPE_TICKETS, 'slug' => 'tickets-'.uniqid()]);

        $offered = TimeSlot::offerableEvents(null)->pluck('id')->all();

        $this->assertContains($tickets->id, $offered);
        $this->assertNotContains($this->event->id, $offered);
        $slot = $this->event->timeSlots()->first();
        $this->assertContains($this->event->id, TimeSlot::offerableEvents($slot)->pluck('id')->all());
    }
}
