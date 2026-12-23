# Time Rental Booking Type Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let an event be booked as a *Time rental* (football / padel field): fixed hourly grid, 1h/2h… durations in one booking, peak/off-peak pricing, 30% online deposit with the balance paid at the field.

**Architecture:** A `booking_type` column on `events` switches behaviour. Rentals reuse time slots (capacity 1), a hidden system ticket type, one booker attendee, the existing Booking state methods and the three gateways. New pieces: a `booking_time_slots` pivot (one booking → many slots), `rental_price_rules`, `SeatAllocationService::lockAndPriceRental()`, `Booking::amountDueOnline()`.

**Tech Stack:** Laravel 12, Filament 4, Livewire 3, MySQL, PHPUnit feature tests (`RefreshDatabase`).

**Spec:** `docs/superpowers/specs/2026-12-23-time-rental-booking-type-design.md`

## Global Constraints

- Follow `.claude/skills/booking-platform/SKILL.md`: one owner per concern, no price math outside `SeatAllocationService`, no status literal in new code (use `Booking::STATUS_*`), state changes in `DB::transaction` with `lockForUpdate`, no HTTP/mail inside a lock.
- Type values: `Event::BOOKING_TYPE_TICKETS = 'tickets'` (default for all existing rows), `Event::BOOKING_TYPE_TIME_RENTAL = 'time_rental'`.
- Payment modes: `Event::RENTAL_PAYMENT_FULL = 'full'`, `Event::RENTAL_PAYMENT_DEPOSIT = 'deposit'`; deposit types `'fixed'` | `'percent'`.
- Settings defaults (`BookingSetting`): `booking_type_tickets_enabled` = true, `booking_type_time_rental_enabled` = false, `rental_default_slot_minutes` = 60, `rental_default_durations` = [60,120], `rental_booking_horizon_days` = 30, `rental_default_payment_mode` = deposit, `rental_default_deposit_type` = percent, `rental_default_deposit_value` = 30.
- Money: decimals with 3 places (OMR); deposit rounded to 3 decimals, never above the total.
- Every user-facing string via `__()` in both `lang/en*` and `lang/ar*`. Rental customers never see the word "ticket".
- New migrations only; index `booking_time_slots.time_slot_id`; `restrictOnDelete()` on the pivot's `booking_id`.
- Out of scope (do not build): flexible start times, customer self-cancel, rental reschedule, per-player details, "any free court", folding `dates_only` into the type list, automatic deposit refunds.
- Test style: no model factories exist for events/bookings; build records with `Model::create()` like `tests/Feature/DatesOnlyEventTest.php`. Put shared rental fixtures in a trait `tests/Feature/Concerns/MakesRentalEvents.php` (Task 2).
- After every task: `php artisan test` stays at baseline (2 known failures: `ExampleTest`, "install route itself is reachable"); `vendor/bin/pint --dirty` clean.

## Review Focus

1. **Cancelled rental with a deposit paid late, sweep runs twice.** `decidePaidAction()` treats `payment_status === 'paid'` as "already handled"; a deposit leaves `partial`, so it would re-alert every 5 minutes. Expect: handled once. Test in Task 5.
2. **A slot counted twice.** The first slot is both `bookings.time_slot_id` and a pivot row. Expect: a 2h rental makes each of its 2 slots show remaining 0, never −1, and frees both on cancel/expiry. Test in Task 3.
3. **Price rule boundary.** A slot starting exactly at a rule's `end_time` (17:00 on a rule ending 17:00) belongs to the next rule/base price, not the ending one. Test in Task 4.
4. **Admin edits a field's deposit while a customer is on the payment page.** Expect: the gateway charges the amount stored on the booking (`online_amount_due`), callbacks accept that amount. Test in Task 6.
5. **Changing opening hours when slots are booked.** Expect: booked slots stay (deactivated if now outside hours), only unbooked surplus slots are deleted. Test in Task 2.

---

### Task 1: Booking type, rental columns and settings

**Files:**
- Create: `database/migrations/2026_12_23_000001_add_booking_type_and_rental_fields_to_events_table.php`
- Modify: `app/Models/Event.php` (constants, `$fillable`, `$casts`, `isTimeRental(): bool`)
- Modify: `app/Filament/Pages/Settings/GeneralSettings.php` (new "Booking types" section)
- Modify: `lang/en*`, `lang/ar*` (settings labels)
- Test: `tests/Feature/TimeRentalSettingsTest.php`

**Interfaces:**
- Produces: `events` columns `booking_type` string default `'tickets'` indexed; `rental_slot_minutes` unsigned smallint nullable; `rental_durations` json nullable (minutes); `rental_opening_hours` json nullable (`{"0":{"open":"16:00","close":"24:00"},…,"5":null}` keyed by `Carbon::dayOfWeek`, null = closed; `"24:00"` allowed as close); `rental_base_price_per_hour` decimal(10,3) nullable; `rental_payment_mode` string nullable; `rental_deposit_type` string nullable; `rental_deposit_value` decimal(10,3) nullable.
- Produces: `Event::isTimeRental(): bool`; `Event::enabledBookingTypes(): array` (static, from settings, returns list of type constants).

- [ ] **Step 1: Write the failing tests**

```php
public function test_existing_events_default_to_tickets(): void
{
    $event = $this->makeEvent();
    $this->assertSame(Event::BOOKING_TYPE_TICKETS, $event->fresh()->booking_type);
    $this->assertFalse($event->fresh()->isTimeRental());
}

public function test_enabled_booking_types_follow_settings(): void
{
    $this->assertSame([Event::BOOKING_TYPE_TICKETS], Event::enabledBookingTypes());
    BookingSetting::set('booking_type_time_rental_enabled', true);
    $this->assertSame([Event::BOOKING_TYPE_TICKETS, Event::BOOKING_TYPE_TIME_RENTAL], Event::enabledBookingTypes());
}

public function test_general_settings_saves_rental_defaults(): void
// Livewire::test(GeneralSettings::class) as super_admin, fill rental_default_deposit_value = 30, save,
// assert BookingSetting::get('rental_default_deposit_value') == 30
```

(Check `BookingSetting` for the existing setter name before writing; use whatever `GeneralSettings::save()` already calls.)

- [ ] **Step 2: Run** `php artisan test --filter=TimeRentalSettingsTest` — Expected: FAIL (unknown column / constant).
- [ ] **Step 3: Migration + model** as in Interfaces. Defaults for unset settings come from Global Constraints.
- [ ] **Step 4: GeneralSettings section** "Booking types": two toggles + the six rental defaults (durations as a CheckboxList of 30/60/90/120/180 minutes; payment mode radio; deposit type radio; deposit value numeric ≥ 0). Saved through the page's existing save path.
- [ ] **Step 5: Run** the test file — Expected: PASS. Run full suite — baseline.
- [ ] **Step 6: Commit** `feat: add booking type and rental settings`

---

### Task 2: Rental slot generation and the hidden rental ticket type

**Files:**
- Modify: `app/Models/Event.php` (`syncRentalSlots()`, `rentalTicketType()`, saved hook next to `syncAllDaySlots`)
- Modify: `app/Models/TicketType.php` (`is_system` boolean; scope `visible()`)
- Create: `database/migrations/2026_12_23_000002_add_is_system_to_ticket_types_table.php`
- Create: `app/Console/Commands/SyncRentalSlots.php` (`rentals:sync-slots`)
- Modify: `routes/console.php` (`->dailyAt('00:10')->withoutOverlapping()`)
- Modify: every place that lists ticket types to customers or admins for selection — `grep -rn "ticketTypes()" app resources/views` — add `->visible()` (system type never shown)
- Create: `tests/Feature/Concerns/MakesRentalEvents.php`
- Test: `tests/Feature/TimeRentalSlotsTest.php`

**Interfaces:**
- Consumes: Task 1 columns.
- Produces: `Event::syncRentalSlots(): void` — for each date from `max(today, start_date)` to `min(end_date, today + rental_booking_horizon_days)`, creates slots of `rental_slot_minutes` from open to close, `max_attendees = 1`, `is_active = true`, `booking_channel = 'both'`. Idempotent (matches on `event_id, date, start_time`). Slots without holding bookings that no longer fit the hours are deleted; ones with bookings are set `is_active = false`.
- Produces: `Event::rentalTicketType(): TicketType` — gets or creates the one `is_system = true` type for the event (name `__('Field rental')` both locales, price 0, `quantity_available` = null/unlimited — check how the column treats unlimited and match it).
- Produces trait `MakesRentalEvents` with `makeRentalEvent(array $attrs = []): Event` (opening 16:00–22:00 every day, 60-min slots, durations [60,120], base 15.000/h, deposit 30%) and `rentalSlot(Event $e, string $date, string $start): TimeSlot`.

- [ ] **Step 1: Failing tests**

```php
test_saving_a_rental_event_creates_hourly_slots_with_capacity_one()
// 16:00–22:00 → 6 slots today, each max_attendees 1, start_times 16:00..21:00

test_sync_is_idempotent()            // save twice → same slot count
test_slots_stop_at_booking_horizon() // horizon 3 → no slot on today+4
test_closed_weekday_gets_no_slots()  // opening_hours[dayOfWeek] = null
test_changing_hours_keeps_booked_slots_and_deactivates_them()
// book 21:00 (pending booking on slot), change close to 20:00, save:
// 21:00 slot still exists, is_active false; unbooked 20:00 slot deleted
test_rental_ticket_type_is_hidden_from_visible_scope()
test_ticket_events_are_untouched_by_rental_sync()
```

- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement** per Interfaces; hook into `static::saved` only when `isTimeRental()`.
- [ ] **Step 4: Command** calls `syncRentalSlots()` for every published rental event; schedule it.
- [ ] **Step 5: Run** test file — PASS; full suite — baseline.
- [ ] **Step 6: Commit** `feat: generate hourly slots for rental events`

---

### Task 3: One booking holds many slots (pivot + capacity)

**Files:**
- Create: `database/migrations/2026_12_23_000003_create_booking_time_slots_table.php`
- Modify: `app/Models/Booking.php` (`timeSlots()` belongsToMany with pivot `price`; counter changes in `applyConfirmationCounters()` and the two `decrement('current_bookings')` sites at ~400/429; `reschedule()` guard)
- Modify: `app/Models/TimeSlot.php` (`getActiveBookedQuantity()`)
- Modify: `app/Services/ThawaniService.php` (`hasCapacityFor()` checks every linked slot)
- Test: `tests/Feature/TimeRentalCapacityTest.php`

**Interfaces:**
- Produces: table `booking_time_slots` (`id`, `booking_id` FK restrictOnDelete, `time_slot_id` FK restrictOnDelete indexed, `price` decimal(10,3), timestamps, unique `[booking_id, time_slot_id]`).
- Produces: `Booking::timeSlots(): BelongsToMany`; `Booking::isRental(): bool` = `$this->event->isTimeRental()` (no query on the pivot).
- Produces: `TimeSlot::getActiveBookedQuantity()` — if `$this->event->isTimeRental()`: `Booking::holdingCapacity()->whereHas('timeSlots', fn ($q) => $q->whereKey($this->id))->sum('quantity')`; else unchanged. (Rental counts only through the pivot, so the first slot is not counted twice.)
- Produces: `Booking::reschedule()` throws `Exception(__('Rental bookings cannot be rescheduled. Cancel and rebook instead.'))` for rentals.

- [ ] **Step 1: Failing tests**

```php
test_a_two_hour_rental_fills_both_slots()
// pending rental booking, time_slot_id = 18:00, pivot rows 18:00 + 19:00, quantity 1
// assertSame(0, slot18->getRemainingCapacity()); assertSame(0, slot19->getRemainingCapacity());
// assertSame(1, slot20->getRemainingCapacity())

test_cancelling_frees_every_linked_slot()        // $booking->cancel() → both remaining 1
test_failed_payment_frees_every_linked_slot()    // payment_status failed → remaining 1
test_confirm_increments_current_bookings_on_every_linked_slot()
test_late_payment_on_cancelled_rental_with_a_taken_slot_is_not_recovered()
// cancel (system), another booking takes 19:00, applyPaidSession → ACTION_NO_CAPACITY
test_rental_reschedule_is_refused()
test_ticket_event_capacity_unchanged()           // existing slot with 3 attendees → remaining max-3
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** per Interfaces. Counter methods loop `$this->timeSlots` for rentals, else keep `$this->timeSlot`.
- [ ] **Step 4: Run** — PASS; full suite — baseline (pay attention to `ThawaniLatePaymentTest`, `StaffBookingTest`).
- [ ] **Step 5: Commit** `feat: let a rental booking hold several slots`

---

### Task 4: Peak / off-peak pricing and `lockAndPriceRental()`

**Files:**
- Create: `database/migrations/2026_12_23_000004_create_rental_price_rules_table.php`
- Create: `app/Models/RentalPriceRule.php`
- Modify: `app/Models/Event.php` (`rentalPriceRules()` hasMany; `rentalPricePerHourAt(Carbon $date, string $startTime): float`)
- Modify: `app/Services/SeatAllocationService.php` (`lockAndPriceRental()`)
- Test: `tests/Feature/TimeRentalPricingTest.php`

**Interfaces:**
- Produces: `rental_price_rules` (`id`, `event_id` FK cascade, `days_of_week` json nullable — list of `dayOfWeek` ints, null = every day, `start_time` time, `end_time` time, `price_per_hour` decimal(10,3), timestamps; index `event_id`).
- Produces: `Event::rentalPricePerHourAt()` — first rule whose days include the date's weekday (or null days) and `start_time <= slotStart < end_time`; rules with explicit days win over null-day rules; none → `rental_base_price_per_hour`.
- Produces:

```php
public function lockAndPriceRental(
    int $eventId,
    array $timeSlotIds,
    array $extraServiceCounts = [],   // [serviceId => count]
    bool $enforceCapacity = true,
    ?callable $afterSlotsLocked = null, // fn (Collection $slots)
): array
// returns ['timeSlots' => Collection (ordered by start_time), 'slotPrices' => [slotId => float],
//          'ticketType' => TicketType (system), 'extraServices' => Collection,
//          'ticketPrice' => float (sum of slot prices), 'servicesPrice' => float]
```

  Locks slots `where event_id` **ordered by id**, then the system ticket type, then extras (same order as `createForSlots`). Throws `Exception` (translated) when: any id missing/other event; slots not on one date; not back-to-back (`prev.end_time == next.start_time`); `count × rental_slot_minutes` not in `rental_durations`; `$enforceCapacity` and any slot not `isAvailable(1)`. Slot price = `round(rentalPricePerHourAt(date, start) × rental_slot_minutes / 60, 3)`. Extras priced once each × count, scoped to the event like `lockAndPrice()`.

- [ ] **Step 1: Failing tests**

```php
test_two_hours_across_the_peak_boundary_price_each_slot()
// rule every day 17:00–23:00 at 20.000; base 15.000; book 16:00+17:00
// assertSame(35.0, $r['ticketPrice']); assertSame([s16 => 15.0, s17 => 20.0], $r['slotPrices'])

test_slot_starting_at_rule_end_uses_next_price()   // rule 17:00–19:00 → 19:00 slot = base
test_weekend_rule_beats_everyday_rule()            // Fri rule 25.000 vs everyday 20.000 on a Friday
test_thirty_minute_slots_price_half_the_hourly_rate()
test_rejects_non_contiguous_slots()                // 16:00 + 18:00 → Exception, nothing locked/written
test_rejects_duration_not_allowed()                // 3 slots when durations [60,120]
test_rejects_slot_from_another_event()
test_rejects_taken_slot_when_enforcing_capacity()
test_extras_priced_once_per_booking()
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** model, relation, `rentalPricePerHourAt`, `lockAndPriceRental`.
- [ ] **Step 4: Run** — PASS; full suite — baseline.
- [ ] **Step 5: Commit** `feat: price rental slots with peak and off-peak rules`

---

### Task 5: Deposit amount and partial confirmation

**Files:**
- Create: `database/migrations/2026_12_23_000005_add_online_amount_due_to_bookings_table.php`
- Modify: `app/Models/Event.php` (`rentalDepositFor(float $total): float`)
- Modify: `app/Models/Booking.php` (`online_amount_due` fillable/cast; `amountDueOnline(): float`; `balanceDue(): float`)
- Modify: `app/Services/ThawaniService.php` (`applyPaidSession()` ACTION_CONFIRM / ACTION_RECOVER; `recordPayment()` amount; `decidePaidAction()` cancelled branch)
- Test: `tests/Feature/TimeRentalDepositTest.php`

**Interfaces:**
- Produces: `bookings.online_amount_due` decimal(10,3) nullable.
- Produces: `Event::rentalDepositFor(float $total): float` — `full` mode → `$total`; `deposit` + `percent` → `round($total × value / 100, 3)`; `deposit` + `fixed` → `value`; always `min(result, $total)`.
- Produces: `Booking::amountDueOnline(): float` — `online_amount_due ?? total_price` (as float). `Booking::balanceDue(): float` — `max(0, total_price − total_paid)`.
- Changes: `recordPayment()` records `amountDueOnline()` instead of `total_price`. In ACTION_CONFIRM/ACTION_RECOVER replace the hard-coded `'payment_status' => 'paid'` with `payment_reference` only, then `$locked->refreshPaymentStatus()` after `recordPayment()` (gives `paid` or `partial`). In `decidePaidAction()` cancelled branch treat `in_array($booking->payment_status, ['paid', 'partial'])` as already handled.

- [ ] **Step 1: Failing tests**

```php
test_percent_deposit_is_thirty_percent_of_discounted_total()   // total 35.000 → 10.500
test_percent_deposit_rounds_to_three_decimals()                 // total 10.001 → 3.000
test_fixed_deposit_never_exceeds_total()                        // fixed 50, total 30 → 30
test_full_mode_charges_total()
test_paid_deposit_confirms_with_partial_status_and_balance()
// booking total 35, online_amount_due 10.5, applyPaidSession → status confirmed,
// payment_status 'partial', payments sum 10.5, balanceDue() 24.5
test_ticket_booking_still_records_full_amount_and_paid()        // online_amount_due null
test_late_deposit_on_cancelled_rental_is_handled_once()
// first pass → flagged/recovered; second applyPaidSession → ACTION_NONE, no second payment row
test_staff_collecting_the_balance_marks_it_paid()               // payments()->create(24.5) + refreshPaymentStatus → 'paid'
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** per Interfaces.
- [ ] **Step 4: Run** — PASS; full suite — baseline (`ThawaniLatePaymentTest`, `PaymentSecurityTest`, `CCAvenuePaymentTest` must stay green).
- [ ] **Step 5: Commit** `feat: online deposit for rental bookings`

---

### Task 6: Gateways charge `amountDueOnline()`

**Files:**
- Modify: `app/Livewire/EventBooking.php:160-230` (Thawani products)
- Modify: `app/Services/NboService.php:97-113` (`initiatePayment` amount)
- Modify: `app/Services/CCAvenueService.php` (`buildRedirectPayload` amount, ~line 131)
- Modify: `app/Http/Controllers/NboCallbackController.php:~127,146`, `app/Http/Controllers/CCAvenueCallbackController.php:~79,100` (expected amount)
- Test: `tests/Feature/TimeRentalGatewayTest.php` (new NBO callback tests — none exist yet)

**Interfaces:**
- Consumes: `Booking::amountDueOnline()` (Task 5), `Booking::isRental()` (Task 3).
- Thawani: for rentals build **one** product line — name `__('Field rental deposit')` when `online_amount_due < total_price` else `__('Field rental')` (English locale string like existing lines), quantity 1, `unit_amount = toBasisa(amountDueOnline())`; skip `applyDiscountToProductLines` (discount is already in the amount). Ticket events unchanged.
- NBO / CCAvenue: replace `$booking->total_price` with `$booking->amountDueOnline()` in the request and in the callback comparison/log `expected`.

- [ ] **Step 1: Failing tests**

```php
test_thawani_session_for_deposit_rental_has_one_line_for_the_deposit()
// Http::fake Thawani, drive EventBooking to payment for a rental → assert request products == [[..., 'quantity'=>1,'unit_amount'=>10500]]
test_nbo_request_amount_is_the_deposit()
test_ccavenue_payload_amount_is_the_deposit()
test_ccavenue_callback_with_full_total_on_deposit_booking_is_rejected()
test_nbo_callback_with_deposit_amount_confirms_partial()
test_gateway_uses_stored_amount_after_admin_changes_deposit()
// booking created at 30% (10.500), event deposit changed to 50%, callback with 10.500 → confirmed
test_ticket_event_gateway_amounts_unchanged()
```

(Copy request/callback faking from `CCAvenuePaymentTest` and `PaymentSecurityTest`.)

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS; full suite — baseline.
- [ ] **Step 5: Commit** `feat: gateways charge the rental deposit`

---

### Task 7: Customer flow on web and kiosk

**Files:**
- Modify: `app/Livewire/Concerns/HandlesEventBookingFlow.php` (rental state + steps + persist)
- Modify: `app/Livewire/EventBooking.php`, `app/Livewire/Kiosk/KioskBooking.php` (only where they branch on steps / payment amount)
- Modify: `resources/views/livewire/event-booking.blade.php`, `resources/views/livewire/kiosk/*` (time grid + duration picker + rental summary)
- Modify: `lang/en*`, `lang/ar*`
- Test: `tests/Feature/TimeRentalBookingFlowTest.php`

**Interfaces:**
- Consumes: `lockAndPriceRental()` (Task 4), `rentalDepositFor()` (Task 5), pivot (Task 3), `rentalTicketType()` (Task 2).
- Produces public Livewire state: `public ?int $rentalDuration = null` (minutes) and reuse `$selectedSlot` as the **start** slot. Server derives the slot ids in `rentalSlotIds(): array` (start slot + following slots on the same date by `start_time`) — never accepts a slot-id list from the browser.
- Steps for rentals: 1 date → 2 start time + duration (disable durations that don't fit; taken slots greyed) → skip 3 (tickets) → 4 extras if any → 5 booker name + phone (single attendee on the system ticket type; reuse existing phone validation via `Support\PhoneNumber`) → 6 payment. `previousStep()` mirrors the skips.
- `persistBooking()` rental branch: `lockAndPriceRental(eventId, rentalSlotIds(), extras, enforcesCapacity(), afterSlotsLocked: cutoff + isSlotBookable checks per slot)`; booking `time_slot_id` = first slot, `quantity` = 1, `total_price` after promo, `online_amount_due` = web: `event->rentalDepositFor(total)`, kiosk: `total`; insert pivot rows with `slotPrices`; one attendee row on the system type.
- Summary shows: field, date, "16:00–18:00", per-slot prices, extras, discount, total, **pay now**, **pay at the field**.

- [ ] **Step 1: Failing tests**

```php
test_customer_books_two_hours_and_one_booking_holds_both_slots()
// Livewire::test(EventBooking::class, ['slug'=>...]) ->call('selectDate', d)->call('selectSlot', s16)->set('rentalDuration',120)->...->call('nextStep')
// assert 1 booking, pivot [s16,s17], total 35.000, online_amount_due 10.500
test_duration_that_runs_past_closing_is_refused()   // start 21:00, 120 min → validation error, no booking
test_tampered_duration_not_in_allowed_list_is_refused()
test_rental_flow_skips_ticket_step_and_back_returns_to_time_step()
test_booking_cutoff_applies_to_rental_start_slot()
test_kiosk_rental_charges_full_amount()
test_ticket_event_flow_unchanged()                  // existing EventBooking path still creates ticket booking
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** trait branch + both components + views.
- [ ] **Step 4: Run** — PASS; full suite — baseline (`KioskBookingTest`, `DatesOnlyEventTest`, `CopyAttendeeDetailsTest`).
- [ ] **Step 5: Manual check:** `php artisan serve`, book a 2h rental on web (Arabic + English), confirm grid, summary and redirect amount.
- [ ] **Step 6: Commit** `feat: rental booking flow on web and kiosk`

---

### Task 8: Admin wizard and admin API

**Files:**
- Modify: `app/Services/StaffBookingService.php` (`createRental()`)
- Modify: `app/Filament/Pages/BookingWizard.php` (+ its view) rental branch
- Modify: `app/Filament/Resources/Bookings/Api/Requests/CreateBookingRequest.php`, `app/Filament/Resources/Bookings/Api/Handlers/CreateHandler.php`
- Modify: `app/Filament/Resources/Bookings/Api/Handlers/UpdateHandler.php` (reschedule refusal surfaces as 422)
- Test: `tests/Feature/TimeRentalStaffBookingTest.php`

**Interfaces:**
- Produces: `StaffBookingService::createRental(array $data, array $booker, array $payment = [], bool $enforceCapacity = true): Booking` — `$data = ['event_id', 'time_slot_ids' => int[], 'extra_service_counts' => [id => n]]`, `$booker = ['first_name','last_name','phone','email'?]`. One transaction: `lockAndPriceRental()`, create booking + pivot + attendee, `online_amount_due` = total, then `recordPaymentAndConfirm()` with whatever was received (may be 0 → confirmed, balance due).
- API: for rental events `time_slot_ids` (required array of ints, min 1) replaces `time_slot_id`; `attendees` must have exactly 1 entry (the booker). 422 with the service's message when not contiguous / not allowed / taken / other event.

- [ ] **Step 1: Failing tests**

```php
test_staff_creates_rental_with_partial_cash_payment()   // pays 10 of 35 → confirmed, partial, balance 25
test_api_creates_rental_from_slot_ids()                 // 201, pivot rows, priced from DB
test_api_rejects_taken_or_non_contiguous_slots()        // 422, nothing written
test_api_rejects_slot_ids_from_another_event()          // 422
test_api_rental_reschedule_returns_422()
test_user_without_create_booking_permission_gets_403()  // copy AdminSecurityTest pattern
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS; full suite — baseline (`StaffBookingTest`, `AdminSecurityTest`).
- [ ] **Step 5: Commit** `feat: admin and API rental bookings`

---

### Task 9: Event form for rentals

**Files:**
- Modify: `app/Filament/Resources/EventResource.php` (form schema) and any form schema class under `app/Filament/Resources/EventResource/`
- Modify: `app/Filament/Resources/Events/Api/Requests/*` + transformer (accept/expose `booking_type` and rental fields, validated)
- Modify: `lang/en*`, `lang/ar*`
- Test: `tests/Feature/TimeRentalEventFormTest.php`

**Interfaces:**
- Consumes: Task 1 columns, `Event::enabledBookingTypes()`, `rentalPriceRules()` (Task 4).
- Form: "Booking type" radio at top, options = `enabledBookingTypes()` (plus the record's current type even if disabled). When `time_rental`: slot length (30/60/90/120), allowed durations (CheckboxList, each a multiple of slot length), opening hours per weekday (closed toggle + open/close time), base price per hour, payment mode, deposit type + value (defaults from settings on create), price rules Repeater (`relationship('rentalPriceRules')`: days CheckboxList, from, to, price/hour). Hide ticket types relation manager, attendee field settings, `dates_only`, `daily_capacity` for rentals.
- Validation: `end_time > start_time` per rule; two rules overlap when they share a weekday (null = all) and their time ranges intersect → form error on the repeater; durations must be multiples of slot length.

- [ ] **Step 1: Failing tests**

```php
test_admin_creates_rental_event_and_slots_are_generated()
test_new_rental_event_gets_deposit_defaults_from_settings()   // 30 percent
test_overlapping_price_rules_are_rejected()                    // everyday 17–21 + everyday 20–23
test_duration_not_multiple_of_slot_length_is_rejected()        // slot 60, duration 90
test_disabled_type_is_hidden_on_create_but_kept_on_existing_event()
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS; full suite — baseline.
- [ ] **Step 5: Manual check:** create a court in `/admin`, both languages, verify slots appear and the ticket types tab is gone.
- [ ] **Step 6: Commit** `feat: rental settings on the event form`

---

### Task 10: What customers and staff see

**Files:**
- Modify: `resources/views/emails/booking-confirmation.blade.php`, `resources/views/emails/all-tickets.blade.php`, `resources/views/emails/individual-ticket.blade.php` (and the PDF view they render — `grep -rn "individual-ticket\|all-tickets" app`)
- Modify: booking success page view (see `tests/Feature/BookingSuccessPageTest.php` for the route)
- Modify: `app/Filament/Resources/BookingResource.php` (table + infolist: time range column for rentals, "Balance due")
- Modify: `lang/en*`, `lang/ar*`
- Test: `tests/Feature/TimeRentalDisplayTest.php`

**Interfaces:**
- Produces: `Booking::timeRangeLabel(): string` — rentals: first slot start – last slot end (`"16:00–18:00"`); others: existing slot label.
- Rental copy: field name, date, time range, total, paid online, **balance to pay at the field** (`balanceDue()`), no ticket wording; QR still printed (gate check-in optional per event).

- [ ] **Step 1: Failing tests**

```php
test_confirmation_email_shows_range_and_balance()   // render mailable → sees "16:00–18:00", "24.500", no "ticket"
test_success_page_shows_balance_to_pay_at_field()
test_booking_resource_table_shows_range_for_rentals()
test_ticket_booking_email_unchanged()
```

- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement**, money via `partials/currency-amount`.
- [ ] **Step 4: Run** — PASS; full suite — baseline; `vendor/bin/pint --dirty` clean.
- [ ] **Step 5: Update** `.claude/skills/booking-platform/SKILL.md` owner table: rental pricing (`lockAndPriceRental`), online amount (`Booking::amountDueOnline`), rental slots (`Event::syncRentalSlots`), multi-slot capacity (pivot via `getActiveBookedQuantity`).
- [ ] **Step 6: Commit** `feat: rental booking display and docs`
