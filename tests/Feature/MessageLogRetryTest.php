<?php

namespace Tests\Feature;

use App\Filament\Resources\MessageLogResource\Pages\ListMessageLogs;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\MessageLog;
use App\Models\User;
use App\Services\Messaging\CustomerMessenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Concerns\MakesRentalEvents;
use Tests\TestCase;

class MessageLogRetryTest extends TestCase
{
    use MakesRentalEvents, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        BookingSetting::set('otp_sms_fallback_enabled', 'true');
        BookingSetting::set('sms_driver', 'phone_agent');
        BookingSetting::set('sms_phone_url', 'http://192.168.1.50:8080');
        BookingSetting::clearCache();
        $this->signIn('ViewAny:MessageLog', 'Update:MessageLog');
    }

    private function signIn(string ...$permissions): void
    {
        $user = User::factory()->create(['is_active' => true]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
    }

    private function log(array $attributes = []): MessageLog
    {
        return MessageLog::create($attributes + ['channel' => 'sms', 'type' => 'test', 'recipient' => '96891234567', 'status' => 'failed', 'message' => 'Hello']);
    }

    public function test_a_failed_sms_is_sent_again_once(): void
    {
        $log = $this->log();
        $stale = $log->fresh();

        Livewire::test(ListMessageLogs::class)->callTableAction('retry', $log)->assertNotified();

        $this->assertSame('retried', $log->fresh()->status);
        $new = MessageLog::latest('id')->first();
        $this->assertSame(['queued', 'Hello', '96891234567', 'test'], [$new->status, $new->queued_text, $new->recipient, $new->type]);

        // A second click that still saw "failed".
        $this->assertFalse(app(CustomerMessenger::class)->retrySms($stale)->ok);
        $this->assertSame(2, MessageLog::count());
    }

    public function test_only_sms_that_did_not_go_out_and_still_have_their_text_can_be_retried(): void
    {
        $page = Livewire::test(ListMessageLogs::class);

        foreach (['failed', 'expired', 'unknown'] as $status) {
            $page->assertTableActionVisible('retry', $this->log(['status' => $status]));
        }
        foreach ([['status' => 'sent'], ['status' => 'queued'], ['status' => 'sending'], ['status' => 'retried'], ['message' => null], ['channel' => 'whatsapp']] as $attributes) {
            $page->assertTableActionHidden('retry', $this->log($attributes));
        }
    }

    public function test_bulk_retry_skips_what_cannot_be_sent_again(): void
    {
        $logs = [$this->log(), $this->log(['status' => 'expired']), $this->log(['status' => 'sent'])];

        Livewire::test(ListMessageLogs::class)->callTableBulkAction('retry', $logs);

        $this->assertSame(2, MessageLog::where('status', 'queued')->count());
        $this->assertSame('sent', $logs[2]->fresh()->status);
    }

    public function test_without_a_gateway_the_message_stays_retryable(): void
    {
        BookingSetting::set('otp_sms_fallback_enabled', 'false');
        $log = $this->log();

        Livewire::test(ListMessageLogs::class)->callTableAction('retry', $log);

        $this->assertSame('failed', $log->fresh()->status);
        $this->assertSame(1, MessageLog::count());
    }

    public function test_viewers_without_the_update_permission_cannot_retry(): void
    {
        $this->signIn('ViewAny:MessageLog');

        Livewire::test(ListMessageLogs::class)->assertOk()
            ->assertTableActionHidden('retry', $this->log())
            ->assertTableBulkActionHidden('retry');
    }

    public function test_retried_tickets_tell_the_booking_and_a_cancelled_booking_gets_none(): void
    {
        $event = $this->makeRentalEvent();
        $booking = $this->rentalBooking($event, [$this->rentalSlot($event, today()->addDay()->format('Y-m-d'), '18:00')]);
        $booking->forceFill(['status' => Booking::STATUS_CONFIRMED, 'ticket_message_status' => Booking::SEND_FAILED])->save();
        $messenger = app(CustomerMessenger::class);

        $this->assertTrue($messenger->retrySms($this->log(['booking_id' => $booking->id]))->ok);
        $this->assertSame(Booking::SEND_SENDING, $booking->fresh()->ticket_message_status);
        MessageLog::latest('id')->first()->settle(MessageLog::STATUS_SENT);
        $this->assertSame(Booking::SEND_SENT, $booking->fresh()->ticket_message_status);

        $booking->forceFill(['status' => Booking::STATUS_CANCELLED])->save();
        $this->assertFalse($messenger->retrySms($this->log(['booking_id' => $booking->id]))->ok);
    }
}
