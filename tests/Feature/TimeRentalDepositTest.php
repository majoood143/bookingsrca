<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Services\ThawaniService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// Deposit online, rest at the field.
class TimeRentalDepositTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        BookingSetting::clearCache();
        $this->travelTo(today()->setTime(9, 0));
        $this->event = $this->makeRentalEvent();
    }

    private function twoHourBooking(array $attributes = []): Booking
    {
        $date = today()->addDay()->format('Y-m-d');

        return $this->rentalBooking($this->event, [
            $this->rentalSlot($this->event, $date, '18:00'),
            $this->rentalSlot($this->event, $date, '19:00'),
        ], array_merge(['total_price' => 35, 'online_amount_due' => 10.5], $attributes));
    }

    public function test_percent_deposit_is_thirty_percent_of_the_total(): void
    {
        $this->assertSame(10.5, $this->event->rentalDepositFor(35));
    }

    public function test_percent_deposit_rounds_to_three_decimals(): void
    {
        $this->assertSame(3.0, $this->event->rentalDepositFor(10.001));
        $this->assertSame(3.334, $this->event->rentalDepositFor(11.112));
    }

    public function test_fixed_deposit_never_exceeds_the_total(): void
    {
        $this->event->update(['rental_deposit_type' => 'fixed', 'rental_deposit_value' => 50]);
        $this->assertSame(30.0, $this->event->rentalDepositFor(30));

        $this->event->update(['rental_deposit_value' => 5]);
        $this->assertSame(5.0, $this->event->rentalDepositFor(30));
    }

    public function test_full_mode_charges_the_total(): void
    {
        $this->event->update(['rental_payment_mode' => Event::RENTAL_PAYMENT_FULL]);

        $this->assertSame(35.0, $this->event->rentalDepositFor(35));
    }

    public function test_amount_due_online_falls_back_to_total(): void
    {
        $this->assertSame(10.5, $this->twoHourBooking()->amountDueOnline());
        $this->assertSame(35.0, $this->twoHourBooking(['online_amount_due' => null])->amountDueOnline());
    }

    public function test_paid_deposit_confirms_with_partial_status_and_balance(): void
    {
        $booking = $this->twoHourBooking();

        $action = app(ThawaniService::class)->applyPaidSession($booking, ['invoice' => 'INV-1'], notify: false);

        $booking->refresh();
        $this->assertSame(ThawaniService::ACTION_CONFIRM, $action);
        $this->assertSame(Booking::STATUS_CONFIRMED, $booking->status);
        $this->assertSame('partial', $booking->payment_status);
        $this->assertSame(10.5, $booking->total_paid);
        $this->assertSame(24.5, $booking->balance_due);
    }

    public function test_full_online_payment_is_paid(): void
    {
        $booking = $this->twoHourBooking(['online_amount_due' => 35]);

        app(ThawaniService::class)->applyPaidSession($booking, ['invoice' => 'INV-1'], notify: false);

        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame(35.0, $booking->fresh()->total_paid);
    }

    public function test_late_deposit_on_cancelled_rental_is_handled_once(): void
    {
        $booking = $this->twoHourBooking();
        $booking->cancel('expired');
        $thawani = app(ThawaniService::class);

        $this->assertSame(ThawaniService::ACTION_RECOVER, $thawani->applyPaidSession($booking, ['invoice' => 'INV-1'], notify: false));

        // An admin later cancels it; the same paid session is reported again by a sweep.
        $booking->fresh()->cancel('admin');
        $this->assertSame(ThawaniService::ACTION_NONE, $thawani->applyPaidSession($booking, ['invoice' => 'INV-1'], notify: false));
        $this->assertSame(1, $booking->payments()->count());
    }

    public function test_cancelled_booking_with_partial_cash_still_alerts_on_online_money(): void
    {
        $booking = $this->twoHourBooking(['status' => Booking::STATUS_CONFIRMED, 'payment_status' => 'partial', 'confirmed_at' => now()]);
        $booking->payments()->create(['payment_method' => 'cash', 'amount' => 5]);
        $booking->update(['status' => 'cancelled', 'cancellation_source' => 'admin']);

        $this->assertSame(ThawaniService::ACTION_ADMIN_CANCELLED, app(ThawaniService::class)->decidePaidAction($booking->fresh()));
    }

    public function test_staff_collecting_the_balance_marks_it_paid(): void
    {
        $booking = $this->twoHourBooking();
        app(ThawaniService::class)->applyPaidSession($booking, ['invoice' => 'INV-1'], notify: false);

        $booking->payments()->create(['payment_method' => 'cash', 'amount' => 24.5]);
        $booking->refreshPaymentStatus();

        $this->assertSame('paid', $booking->fresh()->payment_status);
        $this->assertSame(0.0, $booking->fresh()->balance_due);
    }
}
