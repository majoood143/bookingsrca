<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Called by hall gates. 200 means open; every refusal is a 4xx, so a reader that
// only looks at the HTTP status stays shut. The event's gate token is the login.
class GateController extends Controller
{
    public function scan(Request $request): JsonResponse
    {
        // Some readers can't send headers, so the token may also be a request field.
        $token = $request->bearerToken() ?: $request->input('token');
        $event = is_string($token) && $token !== '' ? Event::where('gate_token', $token)->first() : null;

        if (! $event) {
            return response()->json(['allowed' => false, 'reason' => 'bad_token'], 401);
        }

        $code = $request->input('code');
        $code = is_string($code) ? strtoupper(trim($code)) : '';

        $attendee = BookingAttendee::where('ticket_number', $code)
            ->whereHas('booking', fn ($query) => $query->where('event_id', $event->id))
            ->first();

        // Tickets issued before each had its own QR carry the booking reference.
        if (! $attendee && $booking = Booking::where('event_id', $event->id)->where('booking_reference', $code)->first()) {
            if ($booking->attendees()->count() !== 1) {
                return $this->refuse('shared_code');
            }
            $attendee = $booking->attendees()->first();
        }

        if (! $attendee) {
            return $this->refuse('not_found');
        }

        if (! in_array($attendee->booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN], true)) {
            return $this->refuse('not_confirmed');
        }

        if (! $this->isValidNow($attendee->booking)) {
            return $this->refuse('wrong_date');
        }

        if ($reason = $attendee->enter($event->reentry_wait_minutes)) {
            return $this->refuse($reason);
        }

        return response()->json(['allowed' => true, 'entries' => $attendee->entries()->count()]);
    }

    // All of the ticket's own day, and past midnight until an overnight slot ends.
    private function isValidNow(Booking $booking): bool
    {
        return $booking->event_date->isToday()
            || ($booking->event_date->isPast() && now()->lt($booking->timeSlot->getEndDateTime()));
    }

    private function refuse(string $reason): JsonResponse
    {
        return response()->json(['allowed' => false, 'reason' => $reason], 403);
    }
}
