# Time rental booking type (football / padel fields)

Date: 2026-12-23 · Status: approved 2026-12-23

## Intent

Run the app for football and padel fields, which sell **time** (1h, 2h…), not tickets. Do it as a **booking type chosen per event**, so one install can sell event tickets and field time side by side, and new booking styles can be added later as new types instead of new systems.

## Goals

- General Settings: turn booking types on/off and set defaults for time rental.
- Each event picks a booking type. A field/court = one event of type **Time rental**.
- Fixed hourly grid: admin sets opening hours and slot length; the app generates the slots, capacity 1 each (one booking takes the whole field).
- Customer picks date → start time → duration (from the field's allowed durations) → extras → booker details → pay. **One booking, one payment** covers all slots.
- Peak / off-peak pricing by time of day and weekday; each slot priced on its own.
- Same flow on web, kiosk and the admin booking wizard + admin API.

## Non-goals (v1)

- Flexible start times (e.g. 19:30 on a 60-min grid). Admin can choose 30-min slots instead.
- Self-service cancellation by customers (existing expiry + admin cancel/refund apply).
- Rescheduling a rental (`Booking::reschedule()` refuses rental bookings; cancel and rebook).
- Per-player details, team management, recurring weekly bookings, memberships.
- "Any free court" grouping across several fields — per-court listings are enough (user decision).
- Automatic no-show penalties or automatic deposit refunds (admin uses the existing refund action).
- Folding `dates_only` into the new type list (stays a sub-option of Tickets).

## Anti-goals

- A second pricing, capacity or payment-confirmation path. Rentals go through `SeatAllocationService`, `Booking` state methods and `ThawaniService::applyPaidSession()` like everything else.
- The word "ticket" shown to a rental customer.

## Approaches considered

| | Approach | Trade-off | Verdict |
|---|---|---|---|
| A | One global switch ("this app is for fields") | Cheapest, but the whole install becomes one style; every future style needs another clashing switch | Rejected |
| **B** | **Booking type per event + switches in General Settings, reusing slots/pricing/payments** | Small, extends what exists; new styles = new type | **Picked by the user** |
| C | Separate Courts/Resources module with its own availability + pricing engine | Most flexible on paper; duplicates capacity, pricing, payments, check-in | Rejected |

Time selection: **fixed hourly grid** chosen over flexible start times (simpler display, no overlap engine, fits how fields sell).
Pricing: **peak / off-peak** chosen over flat hourly or per-slot manual prices.

## Design

### Data

- `events.booking_type` — string, constants `Event::BOOKING_TYPE_TICKETS` (default, all existing rows) / `Event::BOOKING_TYPE_TIME_RENTAL`.
- Rental config on the event: `rental_slot_minutes` (int), `rental_durations` (json, minutes, e.g. `[60,120]`; each must be a multiple of the slot length), `rental_opening_hours` (json: per weekday `{open, close}` or closed), `rental_base_price_per_hour` (decimal).
- `rental_price_rules` (new): `event_id`, `days_of_week` (json, null = every day), `start_time`, `end_time`, `price_per_hour`. Rules for the same day must not overlap (validated in the form).
- `booking_time_slots` (new pivot): `booking_id`, `time_slot_id`, `price`, unique pair, indexed on `time_slot_id`. Every slot of a rental booking is listed here; `bookings.time_slot_id` = first slot (keeps all existing joins, reports and emails working).
- Hidden ticket type: each rental event has one system `TicketType` ("Rental", unlimited, not shown). The booking has one attendee row (the booker) on it, so attendee-based reports, extras and QR check-in keep working.
- Factories extended for all of the above.

### Slot generation

- `Event::syncRentalSlots()` (on save, next to `syncAllDaySlots()`), plus a daily scheduled command: creates slots from opening hours × slot length for today … today + `rental_booking_horizon_days`, within the event's date range, `max_attendees = 1`.
- Changing hours never deletes a slot that has a booking; surplus slots without bookings are removed, ones with bookings are deactivated.

### Capacity

- `TimeSlot::getActiveBookedQuantity()` (the one owner) also counts holding bookings linked through `booking_time_slots` for rental events. Everything that asks "is this slot free" keeps calling it.

### Pricing (owner: `SeatAllocationService`)

- New `lockAndPriceRental(int $eventId, array $timeSlotIds, array $extraServiceCounts = [], bool $enforceCapacity = true)`, called inside the caller's `DB::transaction`:
  1. load and lock all slots `where event_id` **ordered by id** (same lock order as `createForSlots`, avoids deadlocks);
  2. reject unless slots are back-to-back on one date, count is one of `rental_durations`, each is available;
  3. price each slot: matching rule for (weekday, slot start) → `price_per_hour × slot_minutes / 60`, else base price;
  4. extras priced once per booking (they attach to the single booker attendee);
  5. return per-slot prices + totals in the same shape `lockAndPrice()` returns.
- Promo codes and commission apply to the total as today.

### Flows

- `HandlesEventBookingFlow` (web + kiosk): when `booking_type` is rental, step 2 becomes "pick start + duration" (grid shows free/taken, durations that don't fit are disabled), step 3 (tickets) is skipped, details step asks for booker name + phone only. `persistBooking()` uses `lockAndPriceRental()` and writes the pivot rows. Selected slot ids / duration are re-validated in the action (Livewire input is untrusted).
- Admin `BookingWizard` + `StaffBookingService`: a rental path taking `time_slot_ids`; `POST /api/admin/bookings` accepts `time_slot_ids` for rental events (422 if not contiguous / not allowed duration / taken).
- Payment: one booking, one gateway session, confirmed via `applyPaidSession()`. A late payment re-checks **all** linked slots under lock.

### Deposit online, rest at the field (user decision)

- Per rental event: `rental_payment_mode` = `full` (pay everything online) or `deposit` (pay a deposit online, the rest at the field); `rental_deposit_type` = `fixed` | `percent`, `rental_deposit_value`. Defaults come from General Settings.
- One owner for "what the customer pays online": `Booking::amountDueOnline()` = deposit (capped at total, rounded to 3 decimals) for deposit-mode rentals, else `total_price`. Store it on the booking at creation (`online_amount_due`) so later changes to the field's deposit don't change an open payment.
- All three gateways use it in place of `total_price`: `ThawaniService` (session amount), `NboService::initiate()`, `CCAvenueService`; and the amount checks in `NboCallbackController` / `CCAvenueCallbackController` compare against it. Ticket bookings are unaffected (`amountDueOnline() === total_price`).
- `applyPaidSession()` records a `BookingPayment` for the amount actually paid and confirms the booking. `payment_status` becomes `partial` via the existing `refreshPaymentStatus()`.
- Staff collect the balance at the field with the existing `BalanceDueBookingsWidget` / booking `PaymentsRelationManager`. No new collection screen.
- Customer sees on the summary, confirmation page, email and PDF: total, paid online, **balance to pay at the field**.
- Promo discount applies to the total; the deposit is computed from the discounted total.
- Kiosk: pays the full amount (customer is on site). Admin wizard: staff enter whatever was received, as today.
- Emails / PDF / booking pages show field name, date and range "16:00–18:00" instead of ticket lines.

### Settings (General Settings, `BookingSetting::get()`)

New section "Booking types": toggles `booking_type_tickets_enabled` (default on), `booking_type_time_rental_enabled` (default off); defaults `rental_default_slot_minutes` (60), `rental_default_durations` ([60,120]), `rental_booking_horizon_days` (30), `rental_default_payment_mode` (deposit), `rental_default_deposit_type` (percent), `rental_default_deposit_value` (30, i.e. 30% — user decision). The event form only offers enabled types; turning a type off hides it from new events, existing events keep selling (my call — safest for live bookings).

### Event form (Filament)

"Booking type" radio at the top. Time rental reveals: slot length, allowed durations, opening hours per weekday, base price per hour, price rules repeater (days, from, to, price/hour). Ticket types / attendee settings hidden for rentals.

### Admin views

Bookings list/detail show the slot range for rentals. A per-day grid view of a field is nice-to-have, not v1.

## Touch list (for the plan)

Migrations (events columns, `rental_price_rules`, `booking_time_slots`) + factories · `Event`, `TimeSlot`, `Booking` (`reschedule` guard, slots relation) · `SeatAllocationService` · `StaffBookingService` · `HandlesEventBookingFlow`, `EventBooking`, `KioskBooking` + Blade views · `BookingWizard` page · `Bookings/Api` create request + handler · `EventResource` form · `GeneralSettings` page · scheduler in `routes/console.php` · ticket email/PDF views · `ThawaniService`, `NboService`, `CCAvenueService`, `NboCallbackController`, `CCAvenueCallbackController` (amount = `amountDueOnline()`) · confirmation page / email / PDF balance line · `lang/en*` + `lang/ar*` · booking-platform skill table (register `lockAndPriceRental`).

## Tests (feature, written first)

- Free 2-slot booking prices peak + off-peak correctly across a boundary; weekend rule wins on its days.
- Non-contiguous / disallowed duration / one slot taken → rejected, nothing written.
- Two customers racing for overlapping ranges → only one succeeds.
- Pending rental holds every linked slot; expiry frees them all.
- Late payment on cancelled rental with a now-taken slot is refunded, not confirmed.
- Slot ids from another event rejected (web + API).
- Changing opening hours does not delete booked slots.
- Ticket events behave exactly as before (existing suite at baseline).
- New settings fields respect existing settings permissions.
- Deposit mode: gateway session amount = deposit; paid callback for the deposit confirms the booking with `payment_status = partial` and balance = total − deposit; a callback with the full total but expecting the deposit is rejected like any other amount mismatch (NBO, CCAvenue).
- Full mode and ticket events: gateway amount still equals `total_price`.
- Percent deposit on a discounted total rounds to 3 decimals and never exceeds the total.

## Left to the builder

Exact column names, Blade layout of the time grid, rule-overlap validation UX, the scheduled command's name and time.
