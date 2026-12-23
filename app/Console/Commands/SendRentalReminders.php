<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Services\Messaging\CustomerMessenger;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

// One WhatsApp (SMS fallback) reminder per confirmed court booking, N hours before it starts.
class SendRentalReminders extends Command
{
    protected $signature = 'rentals:send-reminders';

    protected $description = 'Remind customers of court bookings that start soon';

    public function handle(CustomerMessenger $messenger): int
    {
        $hours = Event::rentalReminderHours();
        if ($hours <= 0) {
            return self::SUCCESS;
        }

        $now = now();
        $until = now()->addHours($hours);
        $locale = app()->getLocale();

        // event_date is the business day: last night's after-midnight bookings carry yesterday's.
        $bookings = Booking::where('status', Booking::STATUS_CONFIRMED)
            ->whereNull('reminder_sent_at')
            ->whereDate('event_date', '>=', today()->subDay())
            ->whereDate('event_date', '<=', $until)
            ->whereHas('event', fn ($q) => $q->where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL))
            ->with(['event', 'timeSlots', 'firstAttendee', 'payments'])
            ->get();

        foreach ($bookings as $booking) {
            $start = $booking->timeSlots->first()?->getStartDateTime();
            $phone = $booking->firstAttendee?->phone;
            if (! $start || $start->lte($now) || $start->gt($until) || blank($phone)) {
                continue;
            }

            // Claimed before sending, so overlapping or crashed runs never send it twice.
            if (! Booking::whereKey($booking->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()])) {
                continue;
            }

            app()->setLocale($booking->locale ?: config('app.locale'));
            try {
                $messenger->send($phone, $this->message($booking), 'booking_reminder');
            } catch (\Throwable $e) {
                // One bad number or a gateway hiccup must not hold back the other reminders.
                report($e);
            } finally {
                app()->setLocale($locale);
            }
        }

        return self::SUCCESS;
    }

    private function message(Booking $booking): string
    {
        $balance = $booking->balance_due;
        $text = __('booking.rental.reminder', [
            'court' => $booking->event->title,
            'date' => Carbon::parse($booking->event_date)->locale(app()->getLocale())->translatedFormat('l j F'),
            'time' => $booking->timeRangeLabel(),
        ]);

        return $text.' '.($balance > 0
            ? __('booking.rental.reminder_balance', ['amount' => BookingSetting::currencySymbol().number_format($balance, 3)])
            : __('booking.rental.reminder_paid'));
    }
}
