<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\RentalPriceRule;
use App\Models\TimeSlot;
use App\Services\SeatAllocationService;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Each rental slot is priced on its own: peak/off-peak rule for its weekday and start, else base.
class TimeRentalPricingTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));
        $this->event = $this->makeRentalEvent();
        $this->date = today()->addDay()->format('Y-m-d');
    }

    private function slot(string $start, ?Event $event = null): TimeSlot
    {
        return $this->rentalSlot($event ?? $this->event, $this->date, $start);
    }

    private function price(array $starts, array $extras = [], bool $enforce = true): array
    {
        return DB::transaction(fn () => app(SeatAllocationService::class)->lockAndPriceRental(
            $this->event->id,
            array_map(fn ($s) => $this->slot($s)->id, $starts),
            $extras,
            $enforce,
        ));
    }

    private function rule(array $attributes): RentalPriceRule
    {
        return $this->event->rentalPriceRules()->create($attributes);
    }

    public function test_two_hours_across_the_peak_boundary_price_each_slot(): void
    {
        $this->rule(['days_of_week' => null, 'start_time' => '17:00', 'end_time' => '23:00', 'price_per_hour' => 20]);

        $r = $this->price(['16:00', '17:00']);

        $this->assertSame(35.0, $r['ticketPrice']);
        $this->assertSame([$this->slot('16:00')->id => 15.0, $this->slot('17:00')->id => 20.0], $r['slotPrices']);
        $this->assertSame(['16:00', '17:00'], $r['timeSlots']->map(fn ($s) => $s->start_time->format('H:i'))->all());
        $this->assertTrue($r['ticketType']->is_system);
    }

    public function test_slot_starting_at_rule_end_uses_base_price(): void
    {
        $this->rule(['days_of_week' => null, 'start_time' => '17:00', 'end_time' => '19:00', 'price_per_hour' => 20]);

        $this->assertSame(15.0, $this->price(['19:00'])['ticketPrice']);
        $this->assertSame(20.0, $this->price(['18:00'])['ticketPrice']);
    }

    public function test_weekday_rule_beats_everyday_rule(): void
    {
        $this->rule(['days_of_week' => null, 'start_time' => '16:00', 'end_time' => '22:00', 'price_per_hour' => 20]);
        $this->rule(['days_of_week' => [today()->addDay()->dayOfWeek], 'start_time' => '16:00', 'end_time' => '22:00', 'price_per_hour' => 25]);

        $this->assertSame(25.0, $this->price(['16:00'])['ticketPrice']);
    }

    public function test_rule_for_another_weekday_is_ignored(): void
    {
        $this->rule(['days_of_week' => [today()->addDays(2)->dayOfWeek], 'start_time' => '16:00', 'end_time' => '22:00', 'price_per_hour' => 25]);

        $this->assertSame(15.0, $this->price(['16:00'])['ticketPrice']);
    }

    public function test_thirty_minute_slots_price_half_the_hourly_rate(): void
    {
        $this->event = $this->makeRentalEvent(['rental_slot_minutes' => 30, 'rental_durations' => [60]]);

        $r = $this->price(['16:00', '16:30']);

        $this->assertSame(15.0, $r['ticketPrice']);
        $this->assertSame(7.5, $r['slotPrices'][$this->slot('16:00')->id]);
    }

    public function test_rejects_non_contiguous_slots(): void
    {
        $this->expectException(Exception::class);

        $this->price(['16:00', '18:00']);
    }

    public function test_rejects_duration_not_allowed(): void
    {
        $this->expectExceptionMessage(__('booking.rental.duration_not_allowed'));

        $this->price(['16:00', '17:00', '18:00']);
    }

    public function test_rejects_slots_on_different_dates(): void
    {
        $this->expectException(Exception::class);

        DB::transaction(fn () => app(SeatAllocationService::class)->lockAndPriceRental($this->event->id, [
            $this->rentalSlot($this->event, $this->date, '21:00')->id,
            $this->rentalSlot($this->event, today()->addDays(2)->format('Y-m-d'), '16:00')->id,
        ]));
    }

    public function test_rejects_slot_from_another_event(): void
    {
        $other = $this->makeRentalEvent();
        $this->expectException(Exception::class);

        DB::transaction(fn () => app(SeatAllocationService::class)->lockAndPriceRental($this->event->id, [
            $this->slot('16:00')->id, $this->slot('17:00', $other)->id,
        ]));
    }

    public function test_rejects_taken_slot_when_enforcing_capacity_and_allows_admin_override(): void
    {
        $this->rentalBooking($this->event, [$this->slot('17:00')]);

        $this->assertSame(30.0, $this->price(['16:00', '17:00'], enforce: false)['ticketPrice']);

        $this->expectException(Exception::class);
        $this->price(['16:00', '17:00']);
    }

    public function test_extras_priced_once_per_booking(): void
    {
        $ball = ExtraService::create(['event_id' => $this->event->id, 'name' => ['en' => 'Ball', 'ar' => 'كرة'], 'price' => 2, 'is_active' => true, 'quantity_available' => 50]);

        $r = $this->price(['16:00', '17:00'], [$ball->id => 1]);

        $this->assertSame(2.0, (float) $r['servicesPrice']);
        $this->assertTrue($r['extraServices']->has($ball->id));
    }

    private function formRule(array $days, string $from, string $to): array
    {
        return ['days_of_week' => $days, 'start_time' => $from, 'end_time' => $to, 'price_per_hour' => 20];
    }

    public function test_weekday_rule_may_overlap_every_day_rule(): void
    {
        $day = (string) Carbon::parse($this->date)->dayOfWeek;
        $this->assertNull(EventResource::priceRuleError([$this->formRule([], '16:00', '23:00'), $this->formRule([$day], '18:00', '22:00')]));

        $this->event->rentalPriceRules()->create(['days_of_week' => [], 'start_time' => '16:00', 'end_time' => '23:00', 'price_per_hour' => 20]);
        $this->event->rentalPriceRules()->create(['days_of_week' => [(int) $day], 'start_time' => '18:00', 'end_time' => '22:00', 'price_per_hour' => 25]);

        $this->assertEquals(25.0, $this->event->fresh()->rentalSlotPrice($this->slot('19:00')));
        $this->assertEquals(20.0, $this->event->fresh()->rentalSlotPrice($this->slot('16:00')));
    }

    public function test_same_specificity_rules_may_not_overlap(): void
    {
        $this->assertNotNull(EventResource::priceRuleError([$this->formRule([], '18:00', '22:00'), $this->formRule([], '20:00', '23:00')]));
        $this->assertNotNull(EventResource::priceRuleError([$this->formRule(['5'], '18:00', '22:00'), $this->formRule(['4', '5'], '20:00', '23:00')]));
        $this->assertNull(EventResource::priceRuleError([$this->formRule(['4'], '18:00', '22:00'), $this->formRule(['5'], '20:00', '23:00')]));
    }

    public function test_rule_crossing_midnight_is_valid_and_overlap_aware(): void
    {
        $this->assertNull(EventResource::priceRuleError([$this->formRule([], '22:00', '02:00')]));
        $this->assertNotNull(EventResource::priceRuleError([$this->formRule([], '22:00', '02:00'), $this->formRule([], '01:00', '03:00')]));
        $this->assertNotNull(EventResource::priceRuleError([$this->formRule([], '18:00', '18:00')]));
    }
}
