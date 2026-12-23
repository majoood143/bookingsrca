<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\TimeSlot;
use Illuminate\Support\Facades\DB;

/**
 * Bookings made by staff (admin wizard) or by an integration (admin API). Priced and
 * stock-locked by SeatAllocationService exactly like web and kiosk bookings, then
 * confirmed through Booking::recordPaymentAndConfirm().
 */
class StaffBookingService
{
    // Attendee columns a caller may set; price and booking link are decided here.
    private const ATTENDEE_FIELDS = [
        'ticket_type_id', 'first_name', 'last_name', 'email', 'phone', 'date_of_birth',
        'gender', 'nationality', 'identity_number', 'passport_number',
    ];

    public function __construct(private SeatAllocationService $allocation) {}

    /**
     * @param  array{event_id: int, time_slot_id: int, event_date: string}  $data
     * @param  list<array<string, mixed>>  $attendees  each with ticket_type_id and optional extra_service_ids
     * @param  array{payment_method?: string, amount?: float|string, reference?: ?string, notes?: ?string}  $payment
     * @param  bool  $enforceCapacity  false lets staff overbook; integrations keep it true
     *
     * @throws \Exception when the slot, a ticket type or a service is unavailable or belongs to another event
     */
    public function create(array $data, array $attendees, array $payment = [], bool $enforceCapacity = true): Booking
    {
        return $this->createForSlots([$data], $attendees, $payment, $enforceCapacity)[0];
    }

    /**
     * The same attendees, tickets and services in several slots: one full-price booking per slot,
     * all created or none. The payment settles the bookings in the given order; whatever is left
     * over goes on the last one.
     *
     * @param  non-empty-list<array{event_id: int, time_slot_id: int, event_date: string}>  $slots
     * @return non-empty-list<Booking>
     *
     * @throws \Exception see create()
     */
    public function createForSlots(array $slots, array $attendees, array $payment = [], bool $enforceCapacity = true): array
    {
        return DB::transaction(function () use ($slots, $attendees, $payment, $enforceCapacity) {
            // Every slot before any ticket type, the order web sales lock in; otherwise the two can deadlock.
            TimeSlot::whereIn('id', array_column($slots, 'time_slot_id'))->orderBy('id')->lockForUpdate()->get();

            $bookings = array_map(fn (array $data) => $this->createPending($data, $attendees, $enforceCapacity), $slots);

            $remaining = (float) ($payment['amount'] ?? 0);
            foreach ($bookings as $i => $booking) {
                $amount = $i === array_key_last($bookings) ? $remaining : min($remaining, (float) $booking->total_price);
                $remaining = round($remaining - $amount, 3);
                $booking->recordPaymentAndConfirm(['amount' => $amount] + $payment + ['payment_method' => 'cash']);
            }

            return $bookings;
        });
    }

    /**
     * One time-rental booking over back-to-back slots, booked by one person. Confirmed with
     * whatever was received; the rest stays as balance due. A field can't be shared, so
     * capacity is enforced unless the caller explicitly overrides it.
     *
     * @param  array{event_id: int, event_date: string, time_slot_ids: list<int>, extra_service_counts?: array<int,int>}  $data
     * @param  array{first_name: string, last_name: string, phone?: ?string, email?: ?string}  $booker
     *
     * @throws \Exception when a slot is taken, not contiguous, not an allowed duration, or on another date/event
     */
    public function createRental(array $data, array $booker, array $payment = [], bool $enforceCapacity = true): Booking
    {
        return DB::transaction(function () use ($data, $booker, $payment, $enforceCapacity) {
            $allocation = $this->allocation->lockAndPriceRental(
                eventId: (int) $data['event_id'],
                timeSlotIds: $data['time_slot_ids'],
                extraServiceCounts: $data['extra_service_counts'] ?? [],
                enforceCapacity: $enforceCapacity,
                afterSlotsLocked: function ($slots) use ($data) {
                    if ($slots->first()->business_date->format('Y-m-d') !== $data['event_date']) {
                        throw new \Exception(__('Time slot is no longer available.'));
                    }
                },
            );

            $first = $allocation['timeSlots']->first();
            $total = $allocation['ticketPrice'] + $allocation['servicesPrice'];

            $booking = Booking::create([
                'event_id' => $data['event_id'],
                'time_slot_id' => $first->id,
                'ticket_type_id' => $allocation['ticketType']->id,
                'event_date' => $data['event_date'],
                'quantity' => 1,
                'ticket_price' => $allocation['ticketPrice'],
                'services_price' => $allocation['servicesPrice'],
                'total_price' => $total,
                'locale' => app()->getLocale(),
                'source' => 'admin',
                'created_by' => auth()->id(),
                'status' => Booking::STATUS_PENDING,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            foreach ($allocation['slotPrices'] as $slotId => $price) {
                $booking->timeSlots()->attach($slotId, ['price' => $price]);
            }

            BookingAttendee::create(array_merge(
                array_intersect_key($booker, array_flip(self::ATTENDEE_FIELDS)),
                [
                    'booking_id' => $booking->id,
                    'ticket_type_id' => $allocation['ticketType']->id,
                    'ticket_price' => $allocation['ticketPrice'],
                    'email' => $booker['email'] ?? '',
                ],
            ));

            foreach ($data['extra_service_counts'] ?? [] as $serviceId => $count) {
                if ($count > 0) {
                    $booking->extraServices()->attach($serviceId, ['quantity' => $count, 'price' => $allocation['extraServices'][$serviceId]->price]);
                }
            }

            $booking->recordPaymentAndConfirm($payment + ['payment_method' => 'cash']);
            $booking->refreshPaymentStatus();

            return $booking;
        });
    }

    private function createPending(array $data, array $attendees, bool $enforceCapacity): Booking
    {
        $ticketQuantities = collect($attendees)->countBy('ticket_type_id')->all();

        $serviceCounts = [];
        foreach ($attendees as $attendee) {
            foreach ($attendee['extra_service_ids'] ?? [] as $serviceId) {
                $serviceCounts[$attendee['ticket_type_id']][$serviceId] = ($serviceCounts[$attendee['ticket_type_id']][$serviceId] ?? 0) + 1;
            }
        }

        $allocation = $this->allocation->lockAndPrice(
            timeSlotId: (int) $data['time_slot_id'],
            eventId: (int) $data['event_id'],
            ticketQuantities: $ticketQuantities,
            extraServiceCounts: $serviceCounts,
            enforceCapacity: $enforceCapacity,
            extraTimeSlotConstraints: ['date' => $data['event_date']],
        );

        $booking = Booking::create([
            'event_id' => $data['event_id'],
            'time_slot_id' => $data['time_slot_id'],
            'ticket_type_id' => array_key_first($ticketQuantities),
            'event_date' => $data['event_date'],
            'quantity' => count($attendees),
            'ticket_price' => $allocation['ticketPrice'],
            'services_price' => $allocation['servicesPrice'],
            'total_price' => $allocation['ticketPrice'] + $allocation['servicesPrice'],
            'locale' => app()->getLocale(),
            'source' => 'admin',
            'created_by' => auth()->id(),
            'status' => Booking::STATUS_PENDING,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        foreach ($attendees as $attendee) {
            BookingAttendee::create(array_merge(
                array_intersect_key($attendee, array_flip(self::ATTENDEE_FIELDS)),
                [
                    'booking_id' => $booking->id,
                    'ticket_price' => $allocation['ticketTypes'][$attendee['ticket_type_id']]->price,
                    'email' => $attendee['email'] ?? '',
                ],
            ));
        }

        $perService = [];
        foreach ($serviceCounts as $counts) {
            foreach ($counts as $serviceId => $count) {
                $perService[$serviceId] = ($perService[$serviceId] ?? 0) + $count;
            }
        }
        foreach ($perService as $serviceId => $count) {
            $booking->extraServices()->attach($serviceId, [
                'quantity' => $count,
                'price' => $allocation['extraServices'][$serviceId]->price,
            ]);
        }

        return $booking;
    }
}
