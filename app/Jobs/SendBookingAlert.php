<?php

namespace App\Jobs;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Sms\SmsManager;
use App\Support\MessagingSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

// Tells one admin about one confirmed booking. One job per recipient, so a slow or
// failing number never holds back (or repeats) the others.
class SendBookingAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $bookingId, public string $channel, public string $recipient) {}

    // Queues an alert for every recipient set in General Settings → Messaging.
    public static function dispatchFor(Booking $booking): void
    {
        if (! MessagingSettings::bookingAlertsEnabled()
            || ! in_array($booking->source ?? 'online', MessagingSettings::bookingAlertSources(), true)) {
            return;
        }

        foreach (MessagingSettings::ALERT_CHANNELS as $channel) {
            foreach (MessagingSettings::bookingAlertRecipients($channel) as $recipient) {
                self::dispatch($booking->id, $channel, $recipient);
            }
        }
    }

    public function handle(CustomerMessenger $messenger, SmsManager $sms): void
    {
        $booking = Booking::with(['event', 'timeSlot', 'timeSlots', 'attendees.ticketType', 'payments'])->find($this->bookingId);

        if (! $booking) {
            return;
        }

        if ($this->channel === 'email') {
            Mail::raw($this->text($booking), fn ($mail) => $mail
                ->to($this->recipient)
                ->subject(__('booking.alert.title', ['reference' => $booking->booking_reference])));

            return;
        }

        $result = $this->channel === 'sms'
            ? $sms->send($this->recipient, $this->text($booking, short: true), 'booking_alert')
            : $messenger->send($this->recipient, $this->text($booking), 'booking_alert');

        if (! $result->ok) {
            Log::warning('Booking alert not sent', ['booking_id' => $booking->id, 'channel' => $this->channel, 'error' => $result->error]);
        }
    }

    // $short drops the lines an SMS (paid per part) can do without.
    private function text(Booking $booking, bool $short = false): string
    {
        $primary = ($booking->parentBooking ?? $booking)->attendees->first();
        $money = fn ($amount) => BookingSetting::currencySymbol().' '.number_format((float) $amount, 3);

        $lines = [
            'event' => $booking->event?->title,
            'date' => $booking->event_date->format('d/m/Y'),
            'time' => $booking->timeRangeLabel(),
            'tickets' => $booking->attendees->countBy(fn ($attendee) => (string) $attendee->ticketType?->name)
                ->map(fn ($count, $type) => trim("{$count} × {$type}", ' ×'))->implode(', ')
                ?: $booking->extraServices->map(fn ($service) => "{$service->pivot->quantity} × {$service->name}")->implode(', '),
            'customer' => trim((string) $primary?->getFullName()),
            'phone' => $primary?->phone,
            'total' => $money($booking->total_price),
        ];

        if (! $short) {
            $lines += [
                'email' => $primary?->email,
                'balance' => $booking->payment_status === 'partial' ? $money($booking->balance_due) : null,
                'source' => __('booking.options.source.'.($booking->source ?? 'online')),
                'link' => BookingResource::getUrl('view', ['record' => $booking], panel: 'admin'),
            ];
        }

        return collect($lines)->filter(fn ($value) => filled($value))
            ->map(fn ($value, $key) => __("booking.alert.{$key}").': '.$value)
            ->prepend(__('booking.alert.title', ['reference' => $booking->booking_reference]))
            ->implode("\n");
    }
}
