<?php

namespace App\Services;

use App\Exceptions\SaleException;
use App\Models\AccessPoint;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingPayment;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\TicketType;
use App\Models\TimeSlot;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Bookings made by staff (admin wizard, access point) or by an integration (admin API). Priced and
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
     * @throws Exception when the slot, a ticket type or a service is unavailable or belongs to another event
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
     * @throws Exception see create()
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
     * @throws Exception when a slot is taken, not contiguous, not an allowed duration, or on another date/event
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
                        throw new Exception(__('Time slot is no longer available.'));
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

    /**
     * One walk-in sale at an access point: priced, paid in full and confirmed, or not saved at all.
     *
     * @param  array{event_id: int, time_slot_id: int, event_date: string}  $data
     * @param  list<array<string, mixed>>  $attendees  as in create(); a service id may repeat in extra_service_ids
     * @param  array{method: 'cash'|'visa'|'split', cash_part?: float, reference?: ?string}  $payment
     * @param  float  $expectedTotal  what staff told the customer; a different price refuses the sale
     * @param  string  $saleToken  one per customer: sending the same sale again returns its booking
     * @param  list<string>  $channels  see Booking::sendConfirmationNotifications()
     *
     * @throws SaleException
     */
    public function createSale(AccessPoint $point, array $data, array $attendees, array $payment, float $expectedTotal, string $saleToken, array $channels = [], bool $oversell = false): Booking
    {
        if ($booking = Booking::firstWhere('sale_token', $saleToken)) {
            return $booking;
        }

        try {
            return DB::transaction(function () use ($point, $data, $attendees, $payment, $expectedTotal, $saleToken, $channels, $oversell) {
                // Lock before any plain read. MySQL freezes what a transaction sees at its first one,
                // so the places left would be counted from before another gate's sale.
                TimeSlot::lockForUpdate()->find($data['time_slot_id']);

                // The first request may have saved this sale while its repeat waited for the lock.
                if ($booking = Booking::firstWhere('sale_token', $saleToken)) {
                    return $booking;
                }

                $this->assertOnSale($point, $data, $attendees);

                try {
                    $booking = $this->createPending($data, $attendees, ! $oversell, [
                        'source' => Booking::SOURCE_ACCESS_POINT,
                        'access_point_id' => $point->id,
                        'sale_token' => $saleToken,
                    ]);
                } catch (Exception $e) {
                    // SeatAllocationService reports capacity with a plain Exception.
                    throw $e::class === Exception::class ? new SaleException('sold_out', $e->getMessage()) : $e;
                }

                return $this->settleSale($booking, $payment, $expectedTotal, $channels);
            });
        } catch (UniqueConstraintViolationException $e) {
            // The same sale was sent twice at once: the other request won.
            return Booking::firstWhere('sale_token', $saleToken) ?? throw $e;
        }
    }

    /**
     * Services for someone who already has a ticket: a sale of its own, linked to the booking with
     * the ticket. It has no tickets and takes no place; the same QR gets in to the service.
     *
     * @param  array<int, int>  $counts  service id => how many
     * @param  array{method: 'cash'|'visa'|'split', cash_part?: float, reference?: ?string}  $payment
     *
     * @throws SaleException
     */
    public function addServices(AccessPoint $point, Booking $ticketBooking, array $counts, array $payment, float $expectedTotal, string $saleToken): Booking
    {
        try {
            return DB::transaction(function () use ($point, $ticketBooking, $counts, $payment, $expectedTotal, $saleToken) {
                // Locks before any plain read, see createSale(). The booking first, like reschedule();
                // it also keeps two counters from selling the same person more than their share.
                $owner = Booking::lockForUpdate()->findOrFail($ticketBooking->id);
                TimeSlot::lockForUpdate()->find($owner->time_slot_id);
                $counts = array_filter($counts, fn (int $count) => $count > 0);
                $offered = ExtraService::where('event_id', $owner->event_id)->whereIn('id', array_keys($counts))->orderBy('id')->lockForUpdate()->get();

                if ($booking = Booking::firstWhere('sale_token', $saleToken)) {
                    return $booking;
                }

                $this->assertMayAddServices($point, $owner);

                if ($counts === []) {
                    throw new SaleException('nothing_chosen');
                }
                $date = $owner->event_date->format('Y-m-d');
                if ($offered->count() !== count($counts) || $offered->contains(fn (ExtraService $service) => ! $service->isAvailable(0) || ! $owner->event->sellsOn($service, $date))) {
                    throw new SaleException('event_unavailable');
                }
                if ($offered->contains(fn (ExtraService $service) => $counts[$service->id] > $service->allowanceFor($owner))) {
                    throw new SaleException('service_limit');
                }

                try {
                    [$services, $price] = $this->allocation->lockExtraServices($owner->event_id, $counts, $date, enforceCapacity: true);
                } catch (Exception $e) {
                    // SeatAllocationService reports capacity with a plain Exception.
                    throw $e::class === Exception::class ? new SaleException('sold_out', $e->getMessage()) : $e;
                }

                $booking = Booking::create([
                    'parent_booking_id' => $owner->id,
                    'event_id' => $owner->event_id,
                    'time_slot_id' => $owner->time_slot_id,
                    'ticket_type_id' => $owner->ticket_type_id,
                    'event_date' => $owner->event_date,
                    'quantity' => 0,
                    'ticket_price' => 0,
                    'services_price' => $price,
                    'total_price' => $price,
                    'locale' => $owner->locale,
                    'source' => Booking::SOURCE_ACCESS_POINT,
                    'access_point_id' => $point->id,
                    'sale_token' => $saleToken,
                    'created_by' => auth()->id(),
                    'status' => Booking::STATUS_PENDING,
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);
                foreach ($counts as $id => $count) {
                    $booking->extraServices()->attach($id, ['quantity' => $count, 'price' => $services[$id]->price]);
                }

                return $this->settleSale($booking, $payment, $expectedTotal);
            });
        } catch (UniqueConstraintViolationException $e) {
            return Booking::firstWhere('sale_token', $saleToken) ?? throw $e;
        }
    }

    /**
     * The booking behind a scanned ticket or a typed booking reference, if services can be added to it here.
     *
     * @throws SaleException
     */
    public function findTicketBooking(AccessPoint $point, string $code): Booking
    {
        $code = strtoupper(trim($code));
        $booking = BookingAttendee::where('ticket_number', $code)->first()?->booking
            ?? Booking::where('booking_reference', $code)->first();
        $booking = $booking?->parentBooking ?? $booking ?? throw new SaleException('ticket_not_found');

        $this->assertMayAddServices($point, $booking);

        return $booking;
    }

    private function assertMayAddServices(AccessPoint $point, Booking $booking): void
    {
        $point = AccessPoint::active()->find($point->id) ?? throw new SaleException('inactive_point');
        $event = Event::published()->find($booking->event_id);

        throw_if($point->event_id && $point->event_id !== $booking->event_id, new SaleException('ticket_other_event'));
        throw_if(! $event || $event->isTimeRental() || $booking->parent_booking_id, new SaleException('event_unavailable'));
        throw_unless(in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN], true), new SaleException('ticket_not_confirmed'));
        throw_unless($booking->isValidNow(), new SaleException('ticket_wrong_date'));
    }

    // Takes the full price and confirms, unless the price is not what the customer was told.
    private function settleSale(Booking $booking, array $payment, float $expectedTotal, array $channels = []): Booking
    {
        $total = round((float) $booking->total_price, 3);

        if ($total !== round($expectedTotal, 3)) {
            throw new SaleException('price_changed', replace: ['total' => BookingSetting::currencySymbol().' '.number_format($total, 3)]);
        }

        $rows = $this->salePayments($payment, $total);
        foreach ($rows as $row) {
            $booking->payments()->create($row + ['recorded_by' => auth()->id()]);
        }
        if ($rows === []) {
            $booking->update(['payment_status' => 'paid']);
        }

        $booking->confirm(channels: $channels);

        return $booking;
    }

    // The latest card payment with this reference, to warn staff about a reused receipt.
    public static function bookingWithReference(string $reference): ?Booking
    {
        if (blank($reference)) {
            return null;
        }

        return BookingPayment::where('payment_method', 'credit_debit')->where('reference', trim($reference))->latest('id')->first()?->booking;
    }

    // Everything but capacity, which overselling may skip: these checks always hold.
    private function assertOnSale(AccessPoint $point, array $data, array $attendees): void
    {
        $point = AccessPoint::active()->find($point->id) ?? throw new SaleException('inactive_point');
        $event = Event::published()->find($data['event_id']);

        if (! $event || $event->isTimeRental() || ($point->event_id && $point->event_id !== $event->id)) {
            throw new SaleException('event_unavailable');
        }

        $slot = TimeSlot::sellable()->where('event_id', $event->id)->find($data['time_slot_id']);

        if (! $slot || ! $slot->isBookableAtKiosk() || ! $slot->getSalesEndDateTime()->isFuture()) {
            throw new SaleException('slot_closed');
        }

        $attendees = collect($attendees);
        $date = $slot->business_date->format('Y-m-d');
        foreach ([TicketType::class => $attendees->pluck('ticket_type_id'), ExtraService::class => $attendees->pluck('extra_service_ids')->flatten()->filter()] as $model => $ids) {
            $ids = $ids->unique();
            $found = $model::where('event_id', $event->id)->findMany($ids);

            if ($found->count() !== $ids->count() || $found->contains(fn ($item) => ! $item->isAvailable(0)
                || ! $event->sellsOn($item, $date))) {
                throw new SaleException('event_unavailable');
            }
        }
    }

    /** @return list<array{payment_method: string, amount: float, reference?: ?string}> rows that add up to $total */
    private function salePayments(array $payment, float $total): array
    {
        if ($total <= 0) {
            return [];
        }

        $cash = match ($payment['method']) {
            'cash' => $total,
            'visa' => 0.0,
            'split' => round((float) ($payment['cash_part'] ?? 0), 3),
        };

        if ($payment['method'] === 'split' && ($cash <= 0 || $cash >= $total)) {
            throw new SaleException('invalid_split');
        }

        $rows = $cash > 0 ? [['payment_method' => 'cash', 'amount' => $cash]] : [];

        if ($cash < $total) {
            $reference = trim((string) ($payment['reference'] ?? ''));
            if ($reference === '' && BookingSetting::visaReferenceRequired()) {
                throw new SaleException('reference_required');
            }
            $rows[] = ['payment_method' => 'credit_debit', 'amount' => round($total - $cash, 3), 'reference' => $reference === '' ? null : $reference];
        }

        return $rows;
    }

    private function createPending(array $data, array $attendees, bool $enforceCapacity, array $attributes = []): Booking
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

        // Staff see the person, so only details they entered can refuse a booking.
        foreach ($attendees as $attendee) {
            if ($problems = $allocation['timeSlot']->event->admissionProblems($data['event_date'], $attendee)) {
                throw new SaleException('not_admitted', ltrim(($attendee['first_name'] ?? '').': '.reset($problems), ': '));
            }
        }

        $booking = Booking::create($attributes + [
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
