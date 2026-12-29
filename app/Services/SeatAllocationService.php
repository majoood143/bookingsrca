<?php

namespace App\Services;

use App\Models\Event;
use App\Models\ExtraService;
use App\Models\TicketType;
use App\Models\TimeSlot;
use Exception;
use Illuminate\Support\Collection;

/**
 * The single place that locks and validates seat/ticket capacity at the
 * moment of sale. Every sales channel — the online booking wizard, the
 * kiosk, and the POS counter — MUST go through this instead of
 * re-implementing lockForUpdate()/isAvailable() checks, or the double-sell
 * race condition this exists to prevent reopens on whichever channel skips it.
 *
 * Callers MUST invoke lockAndPrice() from inside their own DB::transaction():
 * the row locks taken here are only held for the life of that transaction.
 */
class SeatAllocationService
{
    /**
     * @param  array<int,int>  $ticketQuantities  [ticketTypeId => quantity]
     * @param  array<int,array<int,int>>  $extraServiceCounts  [ticketTypeId => [serviceId => count]]
     * @param  bool  $enforceCapacity  when false, locks and prices without rejecting on availability (admin override)
     * @param  array<string,mixed>  $extraTimeSlotConstraints  extra equality where() clauses applied to the
     *                                                         TimeSlot lookup (e.g. ['date' => $selectedDate]) — a mismatch makes the slot resolve to "not
     *                                                         found" the same way it would if the id didn't exist, for callers that need that guard.
     * @param  callable|null  $afterSlotLocked  receives the locked TimeSlot immediately after it's fetched,
     *                                          before the capacity check — for channel-specific policy (cutoff windows, booking_channel
     *                                          visibility) that has nothing to do with the lock itself. Throw from here to abort.
     * @return array{
     *     timeSlot: TimeSlot,
     *     ticketTypes: Collection<int,TicketType>,
     *     extraServices: Collection<int,ExtraService>,
     *     ticketPrice: float,
     *     servicesPrice: float,
     * }
     *
     * @throws Exception when the slot/ticket types/services can't be found or don't have enough capacity
     */
    public function lockAndPrice(
        int $timeSlotId,
        int $eventId,
        array $ticketQuantities,
        array $extraServiceCounts = [],
        bool $enforceCapacity = true,
        array $extraTimeSlotConstraints = [],
        ?callable $afterSlotLocked = null,
    ): array {
        $timeSlot = TimeSlot::where('event_id', $eventId)
            ->where($extraTimeSlotConstraints)
            ->lockForUpdate()
            ->find($timeSlotId);

        if (! $timeSlot) {
            throw new Exception(__('Time slot is no longer available.'));
        }

        if ($afterSlotLocked) {
            $afterSlotLocked($timeSlot);
        }

        $totalQty = array_sum($ticketQuantities);

        if ($enforceCapacity && ! $timeSlot->isAvailable($totalQty)) {
            throw new Exception(__('Time slot is not available for the requested quantity.'));
        }

        $ticketPrice = 0;
        $servicesPrice = 0;
        $lockedTicketTypes = collect();
        $date = $timeSlot->business_date->format('Y-m-d');
        $lockedExtraServices = collect();

        foreach ($ticketQuantities as $typeId => $qty) {
            if ($qty <= 0) {
                continue;
            }

            // Scoped to the event: the ids come from the client, and a cheaper type
            // from another event must not price this booking.
            $ticketType = TicketType::where('id', $typeId)->where('event_id', $eventId)->lockForUpdate()->first();

            if (! $ticketType) {
                throw new Exception(__('Ticket type not found.'));
            }

            // Not a capacity rule, so it holds for staff and the kiosk too: the ticket carries that day's price.
            $this->assertSoldOn($ticketType, $date);

            if ($enforceCapacity && ! $ticketType->isAvailable($qty)) {
                throw new Exception(__('Ticket type :name is not available.', [
                    'name' => $ticketType->getTranslation('name', app()->getLocale()),
                ]));
            }

            $ticketPrice += $ticketType->price * $qty;
            $lockedTicketTypes->put($typeId, $ticketType);

            if (! empty($extraServiceCounts[$typeId])) {
                [$services, $price] = $this->lockExtraServices($eventId, $extraServiceCounts[$typeId], $date, $enforceCapacity);
                $servicesPrice += $price;
                $lockedExtraServices = $lockedExtraServices->union($services);
            }
        }

        return [
            'timeSlot' => $timeSlot,
            'ticketTypes' => $lockedTicketTypes,
            'extraServices' => $lockedExtraServices,
            'ticketPrice' => $ticketPrice,
            'servicesPrice' => $servicesPrice,
        ];
    }

    /**
     * Locks and prices back-to-back slots of a time-rental event as one booking.
     * Same contract as lockAndPrice(): call inside the caller's DB::transaction().
     *
     * @param  array<int,int>  $timeSlotIds
     * @param  array<int,int>  $extraServiceCounts  [serviceId => count], priced once per booking
     * @param  callable|null  $afterSlotsLocked  receives the locked slots (time order) before the capacity check
     * @return array{timeSlots: Collection<int,TimeSlot>, slotPrices: array<int,float>, ticketType: TicketType,
     *               extraServices: Collection<int,ExtraService>, ticketPrice: float, servicesPrice: float}
     *
     * @throws Exception when a slot is missing, not contiguous, not an allowed duration or taken
     */
    public function lockAndPriceRental(
        int $eventId,
        array $timeSlotIds,
        array $extraServiceCounts = [],
        bool $enforceCapacity = true,
        ?callable $afterSlotsLocked = null,
    ): array {
        $ids = array_values(array_unique(array_map('intval', $timeSlotIds)));

        // The locking read comes first: under MySQL REPEATABLE READ an earlier plain read would
        // freeze a snapshot that misses a booking committed while we waited for this lock.
        // Id order is the order createForSlots() uses, so concurrent sales can't deadlock.
        $slots = TimeSlot::where('event_id', $eventId)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $event = Event::with('rentalPriceRules')->findOrFail($eventId);

        if (! $event->isTimeRental() || $ids === [] || $slots->count() !== count($ids)) {
            throw new Exception(__('Time slot is no longer available.'));
        }

        $slots = $slots->sortBy(fn (TimeSlot $s) => $s->getStartDateTime())->values();
        $oneDay = $slots->every(fn (TimeSlot $s) => $s->business_date->isSameDay($slots->first()->business_date));

        if (! $oneDay || ! Event::rentalSlotsAreBackToBack($slots)) {
            throw new Exception(__('booking.rental.not_contiguous'));
        }

        if (! in_array($slots->count() * (int) $event->rental_slot_minutes, array_map('intval', $event->rental_durations ?? []), true)) {
            throw new Exception(__('booking.rental.duration_not_allowed'));
        }

        if ($afterSlotsLocked) {
            $afterSlotsLocked($slots);
        }

        if ($enforceCapacity && $slots->contains(fn (TimeSlot $s) => ! $s->isAvailable(1))) {
            throw new Exception(__('Time slot is not available for the requested quantity.'));
        }

        $ticketType = TicketType::whereKey($event->rentalTicketType()->id)->lockForUpdate()->first();

        $slotPrices = $slots->mapWithKeys(fn (TimeSlot $s) => [
            $s->id => $event->rentalSlotPrice($s),
        ])->all();

        [$extraServices, $servicesPrice] = $this->lockExtraServices($eventId, $extraServiceCounts, $slots->first()->business_date->format('Y-m-d'), $enforceCapacity);

        return [
            'timeSlots' => $slots,
            'slotPrices' => $slotPrices,
            'ticketType' => $ticketType,
            'extraServices' => $extraServices,
            'ticketPrice' => round(array_sum($slotPrices), 3),
            'servicesPrice' => $servicesPrice,
        ];
    }

    /**
     * Services alone, for someone who already has a ticket; tickets and rentals price theirs here too.
     * Same contract as lockAndPrice(): call inside the caller's DB::transaction().
     *
     * @param  array<int,int>  $counts  [serviceId => count]
     * @param  string  $date  the day they are for, Y-m-d
     * @return array{0: Collection<int,ExtraService>, 1: float}
     */
    public function lockExtraServices(int $eventId, array $counts, string $date, bool $enforceCapacity): array
    {
        $locked = collect();
        $price = 0;

        if (empty($counts)) {
            return [$locked, $price];
        }

        // Scoped to the event: the ids come from the client.
        $services = ExtraService::whereIn('id', array_keys($counts))
            ->where('event_id', $eventId)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($counts as $serviceId => $count) {
            if ($count <= 0) {
                continue;
            }

            $service = $services[$serviceId] ?? null;

            if (! $service || ($enforceCapacity && ! $service->isAvailable($count))) {
                throw new Exception(__('Service :name is not available.', [
                    'name' => $service?->getTranslation('name', app()->getLocale()) ?? '',
                ]));
            }

            $this->assertSoldOn($service, $date);

            $price += ($service->price ?? 0) * $count;
            $locked->put($serviceId, $service);
        }

        return [$locked, $price];
    }

    private function assertSoldOn(TicketType|ExtraService $item, string $date): void
    {
        if ($item->day_types && ! $item->event->sellsOn($item, $date)) {
            throw new Exception(__('event.not_sold_on', ['name' => $item->name, 'date' => $date]));
        }
    }
}
