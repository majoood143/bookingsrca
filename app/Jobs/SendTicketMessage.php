<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Messaging\MessageResult;
use App\Support\MessagingSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

// Texts the customer the link to their tickets (WhatsApp, else SMS, as the Messaging settings
// say). When it went by WhatsApp, each PDF ticket follows in a job of its own.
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

        $locale = app()->getLocale();
        app()->setLocale($booking->locale ?: config('app.locale'));

        try {
            $result = $messenger->send($phone, __('booking.ticket_message', [
                'reference' => $booking->booking_reference,
                'event' => $booking->event->title,
                'date' => $booking->event_date->format('d/m/Y'),
                'time' => $booking->timeRangeLabel(),
                'link' => route('booking.success', $booking->booking_reference),
            ]), 'tickets');
        } finally {
            app()->setLocale($locale);
        }

        $booking->recordTicketSend('message', $result->ok);

        if ($result->ok && $result->channel === MessageResult::WHATSAPP) {
            $booking->attendees->each(fn ($attendee) => SendWhatsAppTicket::dispatch($attendee->id, $phone));
        }
    }
}
