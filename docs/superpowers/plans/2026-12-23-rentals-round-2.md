# Court rentals round 2 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Overnight court hours under the evening's day, weekday-over-every-day price rules, correct deposit status on unhonourable late payments, a staff day schedule with block/unblock, and WhatsApp reminders for court bookings.

**Architecture:** A slot keeps its real `date`/time; a new `time_slots.business_date` names the day it is sold under (= `date` for every non-overnight slot, so ticket events are untouched). Every "slots of a chosen day" query switches from `date` to `business_date`. Prices and run contiguity move to business-day minutes / real datetimes inside the existing owners (`Event`, `SeatAllocationService::lockAndPriceRental`).

**Tech Stack:** Laravel 12, Filament 4 (Shield), Livewire 3, PHPUnit (SQLite in-memory).

**Spec:** `docs/superpowers/specs/2026-12-23-rentals-round-2-design.md`

## Global Constraints

- Project rules in `.claude/skills/booking-platform/SKILL.md`: one owner per concern, test first, new migrations only, `lockForUpdate` in transactions, no side effects under a lock.
- Every user-facing string in both `lang/en/*` and `lang/ar/*`.
- Suite stays at baseline: only `ExampleTest` and "install route itself is reachable when not installed" fail.
- Never commit the user's uncommitted hunk in `app/Filament/Resources/EventResource.php` (duplicate action + `->disk('public')`); stage own hunks via the scratchpad base copy.
- No new dependency.

## Review Focus

1. A Thursday 23:00 + Friday 00:00 run is one booking: contiguous, priced by Thursday's rules, `event_date` = Thursday — test in Task 1.
2. The 00:10 daily sync must not delete last night's still-future after-midnight slots (they have `date` = today, `business_date` = yesterday) — test in Task 1.
3. A ticket-event slot edited to a new `date` keeps `business_date` in step — test in Task 1.
4. Blocking never deactivates a slot that holds a booking; unblock never resurrects slots outside the range — test in Task 5.
5. A reminder is sent once even when the command runs every 5 minutes, and never for a cancelled booking or one already started — test in Task 6.

---

### Task 1: Overnight slots, runs and prices (model layer)

**Files:**
- Create: `database/migrations/2026_12_23_000006_add_business_date_to_time_slots.php`
- Modify: `app/Models/TimeSlot.php`, `app/Models/Event.php`, `app/Models/RentalPriceRule.php`, `app/Models/Booking.php`, `app/Services/SeatAllocationService.php`, `database/factories/TimeSlotFactory.php` (if it sets `date`, nothing else needed — the hook fills it)
- Test: `tests/Feature/TimeRentalOvernightTest.php`

**Interfaces:**
- Produces:
  - column `time_slots.business_date` (date, indexed, filled = `date` by a `saving` hook when empty or when `date` changed without `business_date`)
  - `TimeSlot::isAfterMidnight(): bool` (`business_date` ≠ `date`)
  - `TimeSlot::businessMinutes(): int` (start minutes of day, +1440 when after midnight)
  - `RentalPriceRule::covers(int $dayOfWeek, int $businessMinutes): bool` (signature change; `end <= start` = runs past midnight; an after-midnight minute also matches as `m - 1440`)
  - `Event::rentalSlotPrice(TimeSlot $slot): float` — price of one slot (hourly rate × length / 60, rounded 3); the one place used by `lockAndPriceRental`, `HandlesEventBookingFlow::rentalSlotsPrice`, `BookingWizard::calculateTotal`. Replaces `rentalPricePerHourAt()` (delete it; update all callers).
  - Slots ordered by real time everywhere: `orderBy('date')->orderBy('start_time')`; `Booking::timeSlots()` uses that order.

- [ ] **Step 1: Write the failing tests** in `TimeRentalOvernightTest` (uses `MakesRentalEvents`; court Thursday-only `['4' => ['open' => '20:00', 'close' => '02:00']]`, base 15/h; pick the next Thursday `$thu`, `$fri = $thu+1`):
  - `test_overnight_hours_make_after_midnight_slots_under_the_evening`: slots for business date `$thu` = 20:00…01:00 (6 slots); the 00:00 and 01:00 slots have `date` = `$fri`, `business_date` = `$thu`, `isAfterMidnight()` true.
  - `test_a_run_across_midnight_is_one_contiguous_booking`: `rentalRunFrom(slot 23:00, 120)` returns [23:00 Thu, 00:00 Fri]; `lockAndPriceRental` on those ids prices 30.000 and does not throw.
  - `test_price_rule_crossing_midnight_prices_after_midnight_slots`: rule every day `22:00`→`02:00` @ 20 → 01:00 slot priced 20.000, 21:00 slot priced 15.000; weekday rule Thursday `00:00`→`02:00` @ 25 → 01:00 slot priced 25.000 (Thursday rule = business day).
  - `test_daily_sync_keeps_last_nights_future_slots`: travel to `$fri 00:30`, booking-free 01:00 slot (business `$thu`) still exists after `syncRentalSlots()`.
  - `test_ticket_slot_business_date_follows_its_date`: a non-rental `TimeSlot` created with `date` D has `business_date` D; after `update(['date' => D+1])` it has D+1.
  - `test_booking_slots_are_in_real_time_order`: booking holding 00:00 Fri and 23:00 Thu → `timeSlots->pluck('start_time')` first is 23:00; `timeRangeLabel()` starts with the 23:00 label.

- [ ] **Step 2: Run** `php artisan test --filter=TimeRentalOvernightTest` — Expected: FAIL (no `business_date` column).

- [ ] **Step 3: Implement**
  - Migration: add `business_date` nullable date after `date`, index `['event_id','business_date']`, backfill `UPDATE time_slots SET business_date = date`.
  - `TimeSlot`: fillable + `'business_date' => 'date'` cast + normaliser like `setDateAttribute`; `static::saving` fills it (`isDirty('date') && ! isDirty('business_date')` or empty); `isAfterMidnight()`, `businessMinutes()`.
  - `Event::rentalSlotTimesFor()` returns `[date 'Y-m-d', start 'H:i:s', end 'H:i:s']` for one business date; close `<=` open = next day; minutes ≥ 1440 go to `date+1`; an end at exactly 1440 stays `24:00:00` on the evening's date only when the slot starts before midnight. Duplicate `date start` keys across business days: first one wins.
  - `Event::syncRentalSlots()`: create with `business_date`; existing = `where('business_date', '>=', today)`; fit also requires same `business_date`; horizon by `business_date`; clash check compares real start/end datetimes (`getStartDateTime()` / `getEndDateTime()` for booked, same math for wanted).
  - `Event::rentalRunFrom()`: slots of `$start->business_date` ordered by real time, from `$start` take `$count`; contiguity = previous `getEndDateTime()` equals next `getStartDateTime()`.
  - `lockAndPriceRental`: sort by real start; contiguity = same `business_date` + end==start datetimes; price via `rentalSlotPrice()`.
  - `Event::rentalSlotPrice()`: weekday of `business_date`, `businessMinutes()`; weekday rule beats every-day rule (existing sort).
  - Update `rentalSlotsPrice()` in the trait and `BookingWizard::calculateTotal` to `rentalSlotPrice()`; grep `rentalPricePerHourAt` → zero hits.

- [ ] **Step 4: Run** `php artisan test --filter=TimeRental` — Expected: all pass.

- [ ] **Step 5: Commit** `feat: overnight rental slots under the evening's day`

### Task 2: Overnight on the screens and the event form

**Files:**
- Modify: `app/Livewire/Concerns/HandlesEventBookingFlow.php` (`selectDate` dates-only lookup, `selectSlot`, `rentalSlotIds`), `app/Livewire/EventBooking.php:318`, `app/Livewire/Kiosk/KioskBooking.php:452`, `app/Models/Event.php` (`getBookableDates`, `getSoldOutDates` group by `business_date`), `app/Services/StaffBookingService.php:86` (compare `business_date`), `app/Filament/Pages/BookingWizard.php` (slot options for a date by `business_date`, ordered by real time), `resources/views/livewire/partials/booking-wizard-steps.blade.php` (after-midnight label on slot buttons), `app/Filament/Resources/EventResource.php` (opening-hours close rule), `lang/{en,ar}/event.php`, `lang/{en,ar}/time_slot.php`
- Test: `tests/Feature/TimeRentalOvernightTest.php` (append)

**Interfaces:**
- Consumes: `business_date`, `isAfterMidnight()` from Task 1.
- Produces: lang keys `time_slot.suffix.after_midnight`, `event.validation.rental_close_overnight_limit`.

- [ ] **Step 1: Write the failing tests** (append):
  - `test_web_flow_lists_after_midnight_slots_under_the_evening`: Livewire `EventBooking` on the overnight court, `selectDate($thu)` then `set('rentalDuration', 120)`, `selectSlot(23:00 id)` → step advances, `persistBooking` path (reuse the helper used in `TimeRentalBookingFlowTest`) creates a booking with `event_date` = `$thu` holding both slots.
  - `test_bookable_dates_use_the_business_date`: travel to `$thu 12:00`; `getBookableDates()` contains `$thu`, not `$fri` (Friday has no own hours).
  - `test_staff_rental_accepts_after_midnight_slots_for_the_evening`: `StaffBookingService::createRental(['event_date' => $thu, 'time_slot_ids' => [23:00, 00:00]] …)` succeeds.
  - `test_event_form_accepts_overnight_close_up_to_six`: `EventResource` create form with Thursday `20:00`→`02:00` saves; `20:00`→`07:00` errors `rental_opening_hours.4.close`; `20:00`→`20:00` errors.

- [ ] **Step 2: Run** `php artisan test --filter=TimeRentalOvernightTest` — Expected: the 4 new tests FAIL.

- [ ] **Step 3: Implement** the `date` → `business_date` swaps listed above (order slot lists by `date`, `start_time`); slot button shows `__('time_slot.suffix.after_midnight')` when `isAfterMidnight()` (en "(after midnight)", ar "(بعد منتصف الليل)"); close rule: `close == open` → existing `rental_close_after_open` message reworded "must differ from opening"; `close < open` allowed only when `close <= '06:00'` else `rental_close_overnight_limit` (en "Overnight closing must be 06:00 or earlier.", ar "يجب أن يكون الإغلاق بعد منتصف الليل الساعة 06:00 أو قبلها.").

- [ ] **Step 4: Run** `php artisan test --filter=TimeRental` — Expected: all pass.

- [ ] **Step 5: Commit** `feat: overnight rental hours on booking screens and event form` (own hunks only for EventResource).

### Task 3: Price rules — weekday may overlap every-day, rules may cross midnight

**Files:**
- Modify: `app/Filament/Resources/EventResource.php` (`priceRuleError`), `lang/{en,ar}/event.php` (drop `rental_rule_end_after_start` wording → "must differ")
- Test: `tests/Feature/TimeRentalPricingTest.php` (append)

- [ ] **Step 1: Write the failing tests:**
  - `test_weekday_rule_may_overlap_every_day_rule`: `priceRuleError([[days [], 16:00–23:00], [days [5], 18:00–22:00]])` → null; and the Friday slot at 19:00 is priced by the Friday rule.
  - `test_same_specificity_rules_may_not_overlap`: two every-day 18–22 / 20–23 → overlap error; two rules with days [5] and [4,5] overlapping times → overlap error; [4] and [5] overlapping times → null.
  - `test_rule_crossing_midnight_is_valid_and_overlap_aware`: every-day 22:00–02:00 alone → null; with every-day 01:00–03:00 → overlap error; `start == end` → error.

- [ ] **Step 2: Run** `php artisan test --filter=TimeRentalPricingTest` — Expected: new tests FAIL.

- [ ] **Step 3: Implement:** compare in business minutes (end ≤ start → end+1440); overlap only when both rules every-day, or both have days and share one.

- [ ] **Step 4: Run** same — Expected: PASS.

- [ ] **Step 5: Commit** `fix: weekday price rules may overlap every-day rules`

### Task 4: Deposit status on an unhonourable late payment

**Files:**
- Modify: `app/Services/ThawaniService.php` (`ACTION_NO_CAPACITY` / `ACTION_ADMIN_CANCELLED` case)
- Test: `tests/Feature/TimeRentalGatewayTest.php` (append)

- [ ] **Step 1: Write the failing test** `test_late_deposit_on_unrevivable_rental_records_the_deposit`: rental booking total 30, `online_amount_due` 9, cancelled `cancellation_source` admin; `applyPaidSession($b, ['invoice' => 'INV1'])` → action `ACTION_ADMIN_CANCELLED`, `payment_status` 'partial', one payment row amount 9.000 method thawani; a second call → `ACTION_NONE`, still one payment row.

- [ ] **Step 2: Run** `php artisan test --filter=TimeRentalGatewayTest` — Expected: FAIL (status 'paid', no row).

- [ ] **Step 3: Implement:** in that case use `$this->paidStatus($locked)` and `$this->recordPayment(...)`.

- [ ] **Step 4: Run** `php artisan test --filter='TimeRentalGatewayTest|ThawaniLatePaymentTest|PaymentSecurityTest'` — Expected: PASS. If an existing test asserts no payment row for a ticket booking, Ruling needed (keep ticket behaviour unchanged by recording only when status is 'partial').

- [ ] **Step 5: Commit** `fix: record the deposit on a late payment that can't be honoured`

### Task 5: Court day schedule + block/unblock

**Files:**
- Create: `app/Filament/Pages/CourtSchedule.php`, `resources/views/filament/pages/court-schedule.blade.php`, `lang/en/court_schedule.php`, `lang/ar/court_schedule.php`
- Modify: `.claude/skills/booking-platform/SKILL.md` (table row: "Block court time / day schedule → `CourtSchedule::blockRange()`")
- Test: `tests/Feature/CourtScheduleTest.php`

**Interfaces:**
- Produces: `CourtSchedule::grid(string $businessDate): array{courts: Collection<Event>, rows: list<array{label: string, cells: array<int eventId, array{state: 'free'|'blocked'|'booked'|'none', booking?: Booking, slot?: TimeSlot}>}>}` and `public static function blockRange(Event $court, string $businessDate, string $from, string $to, bool $block): array{changed: int, skipped: list<string>}` (from/to are business-day 'H:i', to ≤ from = past midnight; touches slots whose business start minute is in [from, to)).

- [ ] **Step 1: Write the failing tests:**
  - `test_schedule_requires_page_permission`: no permission → 403 on `/admin/court-schedule`; `View:CourtSchedule` → 200.
  - `test_grid_shows_free_booked_and_blocked`: two courts; a confirmed booking 18:00–20:00 on court 1 (booker "Ali", phone), slot 21:00 court 2 inactive → grid row 18:00 court1 state booked with that booking, row 19:00 same booking, court2 21:00 blocked, others free.
  - `test_block_skips_booked_slots`: `blockRange(court, $d, '18:00', '21:00', true)` → 18,19 booked skipped (listed), 20:00 deactivated, `changed` 1.
  - `test_unblock_only_touches_the_range`: block 16–22, unblock 20–22 → 20,21 active, 16–19 still inactive.

- [ ] **Step 2: Run** `php artisan test --filter=CourtScheduleTest` — Expected: FAIL (class missing).

- [ ] **Step 3: Implement:** page with `HasPageShield`, nav group 'Booking Management', `public string $date` (default today, `Y-m-d`), prev/next buttons, `wire:poll.60s`; data: published time-rental events + their slots for `business_date` with `rentalBookings` constrained to `Booking::holdingCapacity()` + `firstAttendee` eager-loaded (fixed query count); header actions "Block time" / "Unblock time" (Select court, TimePickers/TextInputs from/to with `TIME_REGEX`-like rule) calling `blockRange` and a `Notification` listing skipped times; booked cells link to `BookingResource::getUrl('view', …)` (use the existing booking view/edit route); booked cells show name, phone, `balance_due` via `partials/currency-amount` or "paid". Run `php artisan shield:generate --all --panel=admin` and give `super_admin` (it bypasses via gate anyway — confirm). Strings in both languages.

- [ ] **Step 4: Run** `php artisan test --filter=CourtScheduleTest` — Expected: PASS.

- [ ] **Step 5: Commit** `feat: court day schedule with block and unblock`

### Task 6: WhatsApp reminders for court bookings

**Files:**
- Create: `database/migrations/2026_12_23_000007_add_reminder_sent_at_to_bookings.php`, `app/Console/Commands/SendRentalReminders.php`
- Modify: `app/Models/Booking.php` (fillable/cast), `app/Models/Event.php` (`rentalReminderHours(): int`, setting `rental_reminder_hours` default 3), `app/Filament/Pages/Settings/GeneralSettings.php` (field in Booking types section, saved with the other rental defaults), `routes/console.php` (`everyFiveMinutes()->withoutOverlapping()`), `lang/{en,ar}/booking.php` (`rental.reminder` message), `lang/{en,ar}/general_settings.php`
- Test: `tests/Feature/TimeRentalReminderTest.php`

**Interfaces:**
- Produces: `rentals:send-reminders`; message key `booking.rental.reminder` with `:court :date :time :balance`.

- [ ] **Step 1: Write the failing tests** (bind a fake `CustomerMessenger` via `$this->mock(CustomerMessenger::class)` expecting `send`; check its real constructor/`MessageResult` for a return value):
  - `test_reminder_sent_once_within_window`: confirmed rental starting in 2h, booker phone `96891234567`, locale 'ar' → `send` called once with that phone, type `booking_reminder`, message containing the court's Arabic title and balance; `reminder_sent_at` set; second run → not called.
  - `test_no_reminder_outside_window_or_when_not_confirmed`: starting in 5h → none; cancelled starting in 1h → none; started 10 min ago → none; ticket event booking → none.
  - `test_zero_hours_turns_reminders_off`: setting 0 → none.

- [ ] **Step 2: Run** `php artisan test --filter=TimeRentalReminderTest` — Expected: FAIL.

- [ ] **Step 3: Implement:** query confirmed bookings of time-rental events, `reminder_sent_at` null, `event_date` between yesterday and today+1 (business date), eager `timeSlots`, `firstAttendee`, `event`; filter first slot `getStartDateTime()` in (now, now+N h]; skip empty phone; for each, set `reminder_sent_at` (update, outside any transaction) then send in `App::setLocale($booking->locale ?? config('app.locale'))`, restoring locale after; message uses `$booking->timeRangeLabel()`, date `translatedFormat`, `balance_due`. Setting in General Settings: numeric 0–48.

- [ ] **Step 4: Run** `php artisan test --filter=TimeRentalReminderTest` — Expected: PASS. Then full `php artisan test` — Expected: baseline only.

- [ ] **Step 5: Commit** `feat: WhatsApp reminders before court bookings`
