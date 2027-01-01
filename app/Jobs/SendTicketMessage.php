<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Models\MessageLog;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Messaging\MessageResult;
use App\Support\MessagingSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

// Texts the customer the link to their tickets (WhatsApp, else SMS, as the Messaging settings
// say). When it went by WhatsApp and PDFs are switched on, each ticket follows in a job of its own.
class SendTicketMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $bookingId) {}

    public function handle(CustomerMessenger $messenger): void
    {
        $booking = Booking::with(['event', 'timeSlot', 'timeSlots', 'attendees'])->find($this->bookingId);
        $phone = $booking?->attendees->first()?->phone;

        if (! MessagingSettings::ticketMessagesEnabled() || blank($phone) || $booking->status !== Booking::STATUS_CONFIRMED) {
            $booking?->recordTicketSend('message', false);

            return;
        }

        $notice = $booking->reschedule_notice;
        $result = $messenger->send($phone, $notice ?? $booking->ticketMessage(), $notice === null ? 'tickets' : 'reschedule', smsMessage: $notice ?? $booking->ticketSms());

        if ($result->queuedLogId) {
            // Not sent yet: the message log tells the booking once the laptop reports back.
            MessageLog::whereKey($result->queuedLogId)->update(['booking_id' => $booking->id]);

            return;
        }

        $booking->recordTicketSend('message', $result->ok);

        if ($result->ok && $result->channel === MessageResult::WHATSAPP && MessagingSettings::whatsappTicketPdfsEnabled()) {
            $booking->attendees->each(fn ($attendee) => SendWhatsAppTicket::dispatch($attendee->id, $phone));
        }
    }
}
