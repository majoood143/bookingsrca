<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Support\MessagingSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendBookingTickets implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $bookingId) {}

    public function handle(): void
    {
        $booking = Booking::find($this->bookingId);

        // Once queued, AllTickets itself reports how the send went.
        if ($booking && ! (MessagingSettings::ticketEmailsEnabled() && $booking->sendAllTickets())) {
            $booking->recordTicketSend('email', false);
        }
    }
}
