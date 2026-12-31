<?php

namespace Tests\Feature;

use App\Exceptions\SaleException;
use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\BookingSetting;
use App\Models\User;
use App\Services\StaffBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\MakesAccessPointSales;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// StaffBookingService::createSale(): what is sold, what is paid, and what is refused.
class AccessPointSaleServiceTest extends TestCase
{
    use MakesAccessPointSales, MakesRentalEvents, RefreshDatabase;

    private User $ahmed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSale();
        $this->actingAs($this->ahmed = $this->staff('Ahmed'));
    }

    // Two adults and one guide: 34.000.
    private function sell(array $payment = ['method' => 'cash'], float $expected = 34, ?string $token = null, bool $oversell = false, ?AccessPoint $point = null, array $data = []): Booking
    {
        $adult = ['ticket_type_id' => $this->adult->id, 'first_name' => 'Walk-in', 'last_name' => ''];

        return app(StaffBookingService::class)->createSale(
            point: $point ?? $this->gate,
            data: $data + ['event_id' => $this->event->id, 'time_slot_id' => $this->slot->id, 'event_date' => today()->format('Y-m-d')],
            attendees: [$adult + ['extra_service_ids' => [$this->guide->id]], $adult],
            payment: $payment,
            expectedTotal: $expected,
            saleToken: $token ?? (string) Str::uuid(),
            oversell: $oversell,
        );
    }

    private function assertRefused(string $reason, callable $sale): void
    {
        try {
            $sale();
        } catch (SaleException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertNotSame('', $e->getMessage());
            $this->assertStringNotContainsString('access_point.', $e->getMessage());

            return;
        }
        $this->fail("Expected the sale to be refused: {$reason}");
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame(0, Booking::count());
        $this->assertSame(0, BookingPayment::count());
    }

    public function test_cash_sale(): void
    {
        $booking = $this->sell()->fresh();

        $this->assertSame(
            [Booking::STATUS_CONFIRMED, Booking::SOURCE_ACCESS_POINT, $this->gate->id, $this->ahmed->id, 'paid', '34.000'],
            [$booking->status, $booking->source, $booking->access_point_id, $booking->created_by, $booking->payment_status, $booking->total_price],
        );
        $payment = $booking->payments->sole();
        $this->assertSame(['cash', '34.000', $this->ahmed->id], [$payment->payment_method, $payment->amount, $payment->recorded_by]);
        $this->assertSame(2, $this->slot->fresh()->current_bookings);
    }

    #[DataProvider('blankReferences')]
    public function test_visa_needs_a_reference(array $payment): void
    {
        $this->assertRefused('reference_required', fn () => $this->sell($payment));
        $this->assertNothingSaved();
    }

    #[DataProvider('blankReferences')]
    public function test_the_reference_can_be_made_optional(array $payment): void
    {
        BookingSetting::set('visa_reference_required', 'false');

        $visa = $this->sell($payment)->payments()->where('payment_method', 'credit_debit')->sole();
        $this->assertNull($visa->reference);
    }

    public static function blankReferences(): array
    {
        return [
            'missing' => [['method' => 'visa']],
            'spaces' => [['method' => 'visa', 'reference' => '  ']],
            'split' => [['method' => 'split', 'cash_part' => 10, 'reference' => '']],
        ];
    }

    public function test_split_sale(): void
    {
        $payments = $this->sell(['method' => 'split', 'cash_part' => 10, 'reference' => ' 482913 '])->payments()->get()->keyBy('payment_method');

        $this->assertCount(2, $payments);
        $this->assertSame(['10.000', null], [$payments['cash']->amount, $payments['cash']->reference]);
        $this->assertSame(['24.000', '482913'], [$payments['credit_debit']->amount, $payments['credit_debit']->reference]);
    }

    #[DataProvider('badCashParts')]
    public function test_split_needs_both_parts(float $cashPart): void
    {
        $this->assertRefused('invalid_split', fn () => $this->sell(['method' => 'split', 'cash_part' => $cashPart, 'reference' => '1']));
        $this->assertNothingSaved();
    }

    public static function badCashParts(): array
    {
        return ['none' => [0], 'negative' => [-5], 'everything' => [34], 'too much' => [40]];
    }

    public function test_free_order_takes_no_payment(): void
    {
        $this->adult->update(['price' => 0]);
        $this->guide->update(['price' => 0]);

        $booking = $this->sell(['method' => 'visa'], expected: 0)->fresh();

        $this->assertSame([Booking::STATUS_CONFIRMED, 'paid'], [$booking->status, $booking->payment_status]);
        $this->assertSame(0, BookingPayment::count());
    }

    public function test_same_token_returns_the_first_booking(): void
    {
        $token = (string) Str::uuid();

        $this->assertSame($this->sell(token: $token)->id, $this->sell(token: $token)->id);
        $this->assertSame([1, 1, 2], [Booking::count(), BookingPayment::count(), $this->slot->fresh()->current_bookings]);
    }

    public function test_changed_price_is_refused(): void
    {
        $this->adult->update(['price' => 16]);

        $this->assertRefused('price_changed', fn () => $this->sell());
        $this->assertNothingSaved();
    }

    public function test_full_slot(): void
    {
        $this->slot->update(['max_attendees' => 1]);

        $this->assertRefused('sold_out', fn () => $this->sell());
        $this->assertNothingSaved();
        $this->assertSame(2, $this->sell(oversell: true)->quantity);
    }

    public function test_refuses_an_access_point_that_cannot_sell_this(): void
    {
        $this->gate->update(['is_active' => false]);
        // The instance the page holds is stale: the database decides.
        $stale = $this->gate->replicate()->forceFill(['id' => $this->gate->id, 'is_active' => true]);
        $this->assertRefused('inactive_point', fn () => $this->sell(point: $stale));

        $other = AccessPoint::create(['name' => ['en' => 'Gate 2', 'ar' => '2'], 'event_id' => $this->makeSaleEvent('Other')->id]);
        $this->assertRefused('event_unavailable', fn () => $this->sell(point: $other));
        $this->assertNothingSaved();
    }

    public function test_refuses_events_and_times_not_on_sale(): void
    {
        $this->slot->update(['booking_channel' => 'online']);
        $this->assertRefused('slot_closed', fn () => $this->sell());

        $this->slot->update(['booking_channel' => 'both']);
        $this->travelTo(today()->setTime(10, 1));
        $this->assertRefused('slot_closed', fn () => $this->sell());

        $this->travelTo(today()->setTime(9, 0));
        $this->event->update(['status' => 'draft']);
        $this->assertRefused('event_unavailable', fn () => $this->sell());

        $court = $this->makeRentalEvent();
        $hour = $this->rentalSlot($court, today()->format('Y-m-d'), '18:00');
        $this->assertRefused('event_unavailable', fn () => $this->sell(data: ['event_id' => $court->id, 'time_slot_id' => $hour->id]));
        $this->assertNothingSaved();
    }

    public function test_overselling_does_not_sell_what_is_switched_off_or_foreign(): void
    {
        $this->adult->update(['is_active' => false]);
        $this->assertRefused('event_unavailable', fn () => $this->sell(oversell: true));

        $this->adult = $this->makeTicketType($this->makeSaleEvent('Other'), 'Cheap', 15);
        $this->assertRefused('event_unavailable', fn () => $this->sell(oversell: true));
        $this->assertNothingSaved();
    }

    public function test_reference_lookup(): void
    {
        $visa = $this->sell(['method' => 'visa', 'reference' => '482913']);
        $visa->payments()->create(['payment_method' => 'cash', 'amount' => 1, 'reference' => 'NOTE']);

        $this->assertSame($visa->id, StaffBookingService::bookingWithReference(' 482913 ')?->id);
        $this->assertNull(StaffBookingService::bookingWithReference('NOTE'));
        $this->assertNull(StaffBookingService::bookingWithReference(''));
    }

    // MySQL freezes what a transaction sees at its first plain read. Reading anything before the
    // lock would count the places left from before another gate's sale. SQLite cannot show that.
    public function test_the_time_is_locked_before_anything_is_read(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (DB::transactionLevel() > 1) {
                $queries[] = $query->sql;
            }
        });

        $this->sell();

        $this->assertStringContainsString('from "time_slots"', $queries[0]);
        $this->assertStringContainsString('"sale_token"', $queries[1]);
    }

    // The first request took the last places while its repeat waited for the lock.
    public function test_a_repeat_that_waited_gets_the_saved_sale(): void
    {
        $token = (string) Str::uuid();
        $this->slot->update(['max_attendees' => 2]);
        $first = null;
        DB::listen(function ($query) use (&$first, $token) {
            if ($first === null && DB::transactionLevel() === 1 && str_contains($query->sql, '"sale_token"')) {
                $first = false;
                $first = $this->sell(token: $token);
            }
        });

        $repeat = $this->sell(token: $token);

        $this->assertTrue($repeat->is($first));
        $this->assertSame(1, Booking::count());
    }
}
