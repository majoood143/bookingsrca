<?php

namespace App\Jobs;

use App\Models\BookingAttendee;
use App\Services\WhatsApp\WhatsAppNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

// Sends one attendee's PDF ticket to the customer's WhatsApp.
class SendWhatsAppTicket implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $attendeeId, public string $phone) {}

    public function handle(WhatsAppNotifier $whatsapp): void
    {
        $attendee = BookingAttendee::find($this->attendeeId);

        // No PDF (generation failed): the customer still has the link from SendTicketMessage.
        if (! $attendee?->pdf_path || ! Storage::disk('public')->exists($attendee->pdf_path)) {
            return;
        }

        $whatsapp->send($this->phone, trim($attendee->getFullName()), 'tickets', document: [
            'name' => 'ticket-'.$attendee->ticket_number.'.pdf',
            'content' => Storage::disk('public')->get($attendee->pdf_path),
        ]);
    }
}
