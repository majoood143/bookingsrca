<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Services\CCAvenueService;
use App\Services\NboService;
use App\Services\ThawaniService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

// NBO and CCAvenue charge (and verify) the amount stored on the booking: the rental deposit.
class TimeRentalGatewayTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    private Event $event;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        BookingSetting::clearCache();
        BookingSetting::set('ccavenue.merchant_id', 'TESTMERCHANT');
        BookingSetting::set('ccavenue.access_code', 'TESTACCESSCODE');
        BookingSetting::set('ccavenue.working_key', str_repeat('k', 32));
        BookingSetting::set('nbo.tranportal_id', 'TID');
        BookingSetting::set('nbo.tranportal_password', 'PASS');
        BookingSetting::set('nbo.resource_key', str_repeat('r', 32));
        $this->travelTo(today()->setTime(9, 0));

        $this->event = $this->makeRentalEvent();
        $date = today()->addDay()->format('Y-m-d');
        $this->booking = $this->rentalBooking($this->event, [
            $this->rentalSlot($this->event, $date, '18:00'),
            $this->rentalSlot($this->event, $date, '19:00'),
        ], ['total_price' => 35, 'online_amount_due' => 10.5]);
        $this->booking->attendees()->create(['ticket_type_id' => $this->event->rentalTicketType()->id, 'first_name' => 'Sara', 'last_name' => 'Ali', 'email' => 'sara@example.com', 'phone' => '+96899999999']);
    }

    private function ccavenueCallback(string $amount)
    {
        $orderId = preg_replace('/[^A-Za-z0-9]/', '', $this->booking->booking_reference);
        $this->booking->update(['payment_session_id' => $orderId]);

        return $this->post(route('payment.callback.ccavenue'), ['encResp' => app(CCAvenueService::class)->encrypt(http_build_query([
            'order_id' => $orderId, 'order_status' => 'Success', 'amount' => $amount, 'tracking_id' => 'TRACK1',
        ]))]);
    }

    private function nboCallback(string $amount)
    {
        $this->booking->update(['payment_session_id' => 'PAY123']);

        return $this->post(route('payment.callback.nbo'), ['paymentid' => 'PAY123', 'result' => 'CAPTURED', 'amt' => $amount, 'tranid' => 'T1']);
    }

    public function test_nbo_request_amount_is_the_deposit(): void
    {
        Http::fake(['*' => Http::response([['status' => '1', 'result' => 'PAY123:https://nbo.test/pay']])]);
        $nbo = app(NboService::class);

        $nbo->initiatePayment($this->booking);

        $sent = $nbo->decrypt(collect(Http::recorded())->first()[0]->data()[0]['trandata']);
        $this->assertSame('10.500', $sent['amt']);
    }

    public function test_ccavenue_payload_amount_is_the_deposit(): void
    {
        $service = app(CCAvenueService::class);

        $payload = $service->buildRedirectPayload($this->booking);

        parse_str($service->decrypt($payload['encRequest']), $plain);
        $this->assertSame('10.500', $plain['amount']);
    }

    public function test_ccavenue_callback_with_the_deposit_confirms_partial(): void
    {
        $this->ccavenueCallback('10.500');

        $this->assertSame(Booking::STATUS_CONFIRMED, $this->booking->fresh()->status);
        $this->assertSame('partial', $this->booking->fresh()->payment_status);
        $this->assertSame(24.5, $this->booking->fresh()->balance_due);
    }

    public function test_ccavenue_callback_with_full_total_on_deposit_booking_is_rejected(): void
    {
        $this->ccavenueCallback('35.000');

        $this->assertNotSame(Booking::STATUS_CONFIRMED, $this->booking->fresh()->status);
        $this->assertSame('failed', $this->booking->fresh()->payment_status);
    }

    public function test_nbo_callback_with_deposit_amount_confirms_partial(): void
    {
        $this->nboCallback('10.500');

        $this->assertSame(Booking::STATUS_CONFIRMED, $this->booking->fresh()->status);
        $this->assertSame('partial', $this->booking->fresh()->payment_status);
    }

    public function test_nbo_callback_with_wrong_amount_does_not_confirm(): void
    {
        $this->nboCallback('35.000');

        $this->assertNotSame(Booking::STATUS_CONFIRMED, $this->booking->fresh()->status);
    }

    public function test_gateway_uses_stored_amount_after_admin_changes_deposit(): void
    {
        $this->event->update(['rental_deposit_value' => 50]);

        $this->nboCallback('10.500');

        $this->assertSame(Booking::STATUS_CONFIRMED, $this->booking->fresh()->status);
    }

    public function test_late_deposit_on_unrevivable_rental_records_the_deposit(): void
    {
        $this->booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_source' => 'admin']);
        $thawani = app(ThawaniService::class);

        $this->assertSame(ThawaniService::ACTION_ADMIN_CANCELLED, $thawani->applyPaidSession($this->booking, ['invoice' => 'INV1']));

        $booking = $this->booking->fresh();
        $this->assertSame('cancelled', $booking->status);
        $this->assertSame('partial', $booking->payment_status);
        $this->assertSame(1, $booking->payments()->count());
        $this->assertEquals(10.5, (float) $booking->payments()->first()->amount);
        $this->assertSame('thawani', $booking->payments()->first()->payment_method);

        $this->assertSame(ThawaniService::ACTION_NONE, $thawani->applyPaidSession($booking, ['invoice' => 'INV1']));
        $this->assertSame(1, $booking->payments()->count());
    }
}
