<?php

namespace App\Mail;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class BookingConfirmation extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public Booking $booking;

    public function __construct(Booking $booking)
    {
        $this->booking = $booking;
        // Set here, not in build(): Laravel applies the locale before build() runs.
        $this->locale($booking->locale ?? 'en');
    }

    public function build()
    {
        $locale = $this->booking->locale ?? 'en';

        return $this->locale($locale)
            ->subject(__('event_booking.email.subject', ['reference' => $this->booking->booking_reference], $locale))
            ->view('emails.booking-confirmation')
            ->with(['booking' => $this->booking, 'locale' => $locale]);
    }
}
