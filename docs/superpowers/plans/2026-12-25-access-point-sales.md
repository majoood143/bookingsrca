# Access Point Sales Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A full-screen staff page that sells tickets and extra services to walk-ins for cash or Visa, sends/prints tickets and checks in, plus a report of cash and Visa per staff member.

**Architecture:** A Filament page collects input and calls `StaffBookingService::createSale()`, which prices, locks, records payments and confirms in one transaction through the existing owners. Sending, printing and check-in run after the commit, so their failure never undoes a paid booking. One `StaffCollections` service computes the money for both the report and the page header.

**Tech Stack:** Laravel 12, Filament 4 (Shield), Livewire 3, Tailwind 4, Maatwebsite Excel, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-25-access-point-sales-design.md` · **Look:** `docs/superpowers/specs/2026-12-25-access-point-sales-mockup.html`

## Global Constraints

- Follow `.claude/skills/booking-platform/SKILL.md`: one owner per concern, test first, new migrations only, constants for statuses, no mail/HTTP/rendering under a lock.
- Every user-facing string in both `lang/en` and `lang/ar`. New strings go in `access_point.php` and `staff_collections.php`.
- Existing callers (wizard, API, kiosk, online gateways, reschedule) behave exactly as before; new parameters are optional and last.
- Payment methods: cash = `cash`, Visa = `credit_debit`. Booking source: `Booking::SOURCE_ACCESS_POINT = 'access_point'`.
- Suite baseline: 2 known failures (`ExampleTest`, "install route itself is reachable"). `vendor/bin/pint --dirty` clean.
- No new dependency. Stage only this feature's files and hunks.

## Rules settled while planning

- **Extra fields:** only an event's own kiosk override (`$event->fieldVisibilityOverridesFor('kiosk')`) can add required fields. The global defaults require email, phone and gender, which would defeat the approved quick entry. Phone and email are asked once; birth date, gender, nationality, ID and passport number are asked per ticket.
- **Times offered:** published, non-rental events; `sellable()` slots that are `isBookableAtKiosk()` and whose `getSalesEndDateTime()` is in the future. The advance-booking cutoff does not apply to staff.
- **Supervisors** (`Refund:Booking`) see everyone's sales today at the chosen access point, otherwise they could not refund a colleague's sale. Others see only their own.
- **Partial check-in:** the "Check in now" option admits everyone. To admit some, leave it off and use the per-ticket button on the confirmation or in Recent sales.
- Wizard payments saved with method `partial` appear in an "Other" column, so the money is visible without being guessed as cash.

## Review Focus

1. The price changes between display and confirm: refuse and show the new total; never record money the customer did not pay (Task 3).
2. The network drops after a sale and staff press Confirm again: return the first booking, no second charge (Task 3).
3. A page left open overnight, or an access point switched off mid-shift: refuse with a clear message (Tasks 3 and 6).
4. A booking refunded twice, or by two people at once: one refund only (Task 7).
5. A refund made today for a sale from yesterday: reduces today's cash of the refunder; yesterday's report does not change (Task 5).

## Files

| File | Responsibility |
|---|---|
| `app/Models/AccessPoint.php` | Access point record and print token |
| `app/Services/StaffBookingService.php` | + `createSale()` |
| `app/Services/StaffCollections.php` | Cash/Visa per person |
| `app/Filament/Pages/AccessPointSale.php` + `resources/views/filament/pages/access-point-sale.blade.php` | Selling screen |
| `resources/views/filament/pages/access-point-sale/{ticket,recent}.blade.php` | Order ticket, recent sales |
| `app/Filament/Pages/StaffCollectionsReport.php` + view, `app/Exports/StaffCollectionsExport.php` | Report |
| `app/Filament/Resources/AccessPointResource.php` + `Pages/` | Manage access points |

---

### Task 0: Clear the way

- [ ] **Step 1:** Ask the owner to commit, or approve committing, the pending messaging work (`Booking.php`, `MessagingSettings.php`, `SendBookingAlert`, `SendTicketMessage`, `SendWhatsAppTicket`, settings, languages, `BookingAlertsTest`). Do not start Task 1 while it is uncommitted: Tasks 1 and 2 edit the same files.
- [ ] **Step 2:** Run `php artisan test`. Expected: only the 2 baseline failures. Record the totals.
- [ ] **Step 3:** Commit the spec, mockup and this plan: `docs: access point sales design and plan`

### Task 1: Access points

**Files:**
- Create: `database/migrations/2026_12_25_000001_create_access_points.php`, `database/migrations/2026_12_25_000002_create_access_point_permissions.php`, `app/Models/AccessPoint.php`, `app/Policies/AccessPointPolicy.php`, `app/Filament/Resources/AccessPointResource.php` with List/Create/Edit pages, `lang/{en,ar}/access_point.php`
- Modify: `app/Models/Booking.php`, `app/Support/MessagingSettings.php` (`ALERT_SOURCES`), `config/filament-shield.php` (`custom_permissions`), `lang/{en,ar}/booking.php` and `financial_report.php` (source label), source badge colours in `BookingResource` and `BalanceDueBookingsWidget`
- Test: `tests/Feature/AccessPointTest.php`

**Interfaces — Produces:**
- `access_points`: `name` json, `is_active` bool default true, `event_id` nullable FK `nullOnDelete`, `has_printer` bool default false, `print_token` nullable string(64) unique, timestamps
- `bookings.access_point_id` nullable indexed FK `restrictOnDelete`; `bookings.sale_token` nullable uuid **unique**; index on `booking_payments.reference`; index on `booking_payments(recorded_by, created_at)`
- `Booking::SOURCE_ACCESS_POINT`; `Booking::accessPoint(): BelongsTo`; `AccessPoint::bookings(): HasMany`; `AccessPoint::scopeActive($query)`
- Permissions: Shield set for `AccessPoint`, `View:AccessPointSale`, `View:StaffCollectionsReport`, `Oversell:Booking`

- [ ] **Step 1: Write the failing tests**
  - `test_resource_needs_permission`: user without `ViewAny:AccessPoint` gets 403 on the list; with it, 200.
  - `test_access_point_with_bookings_cannot_be_deleted`: deleting one that has a booking throws `QueryException`; the resource hides Delete for it.
  - `test_source_is_labelled_in_both_languages`: `booking.options.source.access_point` and `financial_report.sources.access_point` resolve in `en` ("Access point") and `ar` ("نقطة الدخول").
  - `test_print_token_is_generated_when_a_printer_is_enabled`: saving `has_printer = true` with no token stores a 40-character token; the token is absent from the activity log.
- [ ] **Step 2:** Run `php artisan test --filter=AccessPointTest`. Expected: FAIL, class `AccessPoint` not found.
- [ ] **Step 3: Implement.** Copy the shape of `KioskPolicy`, `KioskResource` (without its overrides) and the permission migration `2026_12_17_000001` (including its fresh-install guard). Grant the new permissions to `super_admin` only.
- [ ] **Step 4:** Run the filter again, then `--filter=BookingAlertsTest`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: access points`

### Task 2: Choose the ticket channels per booking

**Files:**
- Modify: `app/Models/Booking.php`, `app/Support/MessagingSettings.php`
- Test: `tests/Feature/BookingAlertsTest.php` (append)

**Interfaces — Produces:**
- `Booking::confirm(bool $notify = true, ?array $channels = null)`
- `Booking::sendConfirmationNotifications(?array $channels = null): void` — `null` = today's behaviour; otherwise a list drawn from `['message', 'email']`. `email` covers `BookingConfirmation` and `SendBookingTickets`; `message` covers `SendTicketMessage`. Ticket assets are always generated.
- `MessagingSettings::ticketChannels(): array` — `message` when ticket messages are on and WhatsApp or SMS fallback is on; `email` when ticket emails are on.

- [ ] **Step 1: Write the failing tests**
  - `test_only_chosen_channels_are_sent`: `confirm(channels: ['message'])` logs one `tickets` message and queues no `BookingConfirmation` or `AllTickets`; `['email']` the reverse; `[]` sends neither.
  - `test_admin_alert_is_sent_whatever_the_ticket_channels`: `confirm(channels: [])` still dispatches `SendBookingAlert`.
  - `test_ticket_channels_follow_the_settings`: all four on/off combinations of messages and email.
- [ ] **Step 2:** Run `--filter=BookingAlertsTest`. Expected: the 3 new tests FAIL.
- [ ] **Step 3: Implement** the signatures above.
- [ ] **Step 4:** Run `--filter='BookingAlertsTest|StaffBookingTest|KioskBookingTest|ThawaniLatePaymentTest'`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: choose ticket channels per booking`

### Task 3: The sale

**Files:**
- Modify: `app/Services/StaffBookingService.php`
- Create: `app/Exceptions/SaleException.php`
- Test: `tests/Feature/AccessPointSaleServiceTest.php` (fixtures as in `StaffBookingTest`)

**Interfaces**
- Consumes: Task 1 columns and constant; `Booking::confirm(channels:)`.
- Produces:

```php
/**
 * @param array{event_id:int, time_slot_id:int, event_date:string} $data
 * @param list<array<string,mixed>> $attendees           as in create(); a service id may repeat in extra_service_ids
 * @param array{method:'cash'|'visa'|'split', cash_part?:float, reference?:?string} $payment
 * @param list<string> $channels
 * @throws SaleException message is safe to show to staff
 */
public function createSale(AccessPoint $point, array $data, array $attendees, array $payment,
    float $expectedTotal, string $saleToken, array $channels = [], bool $oversell = false): Booking

public static function bookingWithReference(string $reference): ?Booking  // latest credit_debit payment with it
```

`SaleException extends \Exception` with `public readonly string $reason`: `price_changed`, `reference_required`, `invalid_split`, `inactive_point`, `event_unavailable`, `slot_closed`, `sold_out`.

- [ ] **Step 1: Write the failing tests**
  - `test_cash_sale`: 2 adults at 15 + 1 guide at 4 → confirmed, source `access_point`, access point and `created_by` set, `payment_status` paid, one `cash` payment of 34.000 with `recorded_by`.
  - `test_visa_needs_a_reference`: blank or whitespace → `reference_required`; zero bookings and payments saved.
  - `test_split_sale`: cash part 10 of 34 → `cash` 10.000 and `credit_debit` 24.000 with the reference. Cash part 0, 34 or 40 → `invalid_split`.
  - `test_free_order_takes_no_payment`: total 0 → confirmed, paid, no payment row, no reference needed.
  - `test_same_token_returns_the_first_booking`: two calls → same id, one booking, stock moved once.
  - `test_changed_price_is_refused`: expected 34 after the adult price becomes 16 → `price_changed`, nothing saved.
  - `test_full_slot`: → `sold_out`; with `oversell: true` it succeeds.
  - `test_refuses_what_is_not_for_sale`: inactive point; event other than the point's fixed event; unpublished event; rental event; slot already started; online-only slot.
  - `test_reference_lookup`: finds the earlier booking for a Visa reference, ignores the same text on a cash payment.
- [ ] **Step 2:** Run `--filter=AccessPointSaleServiceTest`. Expected: FAIL, method not defined.
- [ ] **Step 3: Implement.** Return an existing `sale_token` booking first; then one `DB::transaction`: checks → `createPending()` (extend it with an `array $attributes = []` merged into `Booking::create`) → compare totals in rounded 3-decimal form → payment rows → `confirm(channels: $channels)`. If the insert hits the unique `sale_token`, return the booking that won. Translate capacity failures to `sold_out`.
- [ ] **Step 4:** Run `--filter='AccessPointSaleServiceTest|StaffBookingTest|TimeRentalStaffBookingTest'`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: access point sale with cash, Visa and split payment`

### Task 4: Print at the right gate

**Files:**
- Create: `database/migrations/2026_12_25_000003_add_access_point_to_print_jobs.php` (nullable indexed FK, `nullOnDelete`)
- Modify: `app/Models/PrintJob.php`, `app/Services/Printing/ThermalPrintService.php`, `app/Http/Controllers/PrintAgentController.php`, `AccessPointResource` (show token with a copy button), `print-agent/README.md`
- Test: `tests/Feature/PrintAgentTest.php`

**Interfaces — Produces:** `ThermalPrintService::enqueueAttendeeTickets(Booking $booking, ?int $accessPointId = null): PrintJob`

- [ ] **Step 1: Write the failing tests** (create `PrintJob` rows directly; no Chrome needed)
  - `test_a_gate_agent_gets_only_its_own_jobs`: jobs for gate 1, gate 2 and none → gate 1's token receives only gate 1's, then 204.
  - `test_the_global_agent_gets_only_unassigned_jobs`: same data, global token → only the unassigned job.
  - `test_expired_claims_stay_with_their_gate`: a gate 2 job claimed 3 minutes ago is not given to gate 1.
  - `test_a_gate_cannot_acknowledge_another_gates_job`: 404, job unchanged.
  - `test_wrong_blank_or_inactive_token_is_refused`: 401.
- [ ] **Step 2:** Run `--filter=PrintAgentTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** `authorizeAgent()` returns `?AccessPoint` (null = global). Group the existing `status … orWhere …` conditions in one closure before adding the access point condition; ungrouped, the `orWhere` leaks other gates' jobs.
- [ ] **Step 4:** Run the filter. Expected: PASS.
- [ ] **Step 5: Commit** `feat: print queue per access point`

### Task 5: Staff collections report

**Files:**
- Create: `app/Services/StaffCollections.php`, `app/Filament/Pages/StaffCollectionsReport.php`, `resources/views/filament/pages/staff-collections-report.blade.php`, `app/Exports/StaffCollectionsExport.php`, `lang/{en,ar}/staff_collections.php`
- Test: `tests/Feature/StaffCollectionsTest.php`

**Interfaces — Produces:**

```php
/** @return Collection<int, array{user_id:int, name:string, sales:int, cash:float, visa:float, other:float,
 *   cash_refunds:float, visa_refunds:float, cash_to_hand_over:float, visa_net:float}> keyed by user id */
public function between(Carbon $from, Carbon $to, ?int $userId = null, int|string|null $accessPoint = null): Collection
// $accessPoint: id, 'office' (bookings with none), or null for all
```

Rules: payments by `created_at` and `recorded_by`; `cash` → cash, `credit_debit` → visa, `partial` → other; gateway methods and payments without `recorded_by` excluded. `sales` = distinct bookings. Refunds = the same payment rows of bookings with status refunded, dated `refunded_at`, charged to `refunded_by`. Net = taken − refunded.

- [ ] **Step 1: Write the failing tests**
  - `test_money_counts_on_the_day_it_was_taken`: cash today for tomorrow's event → in today, not tomorrow.
  - `test_totals_per_person_and_method`: two staff, one split sale → correct cash, Visa and `sales` (a split counts once).
  - `test_refund_reduces_the_refunders_money_today`: Ahmed sold 34 cash yesterday, Salma refunds today → yesterday Ahmed 34; today Salma −34, Ahmed absent.
  - `test_online_payments_are_excluded` and `test_wizard_payments_show_under_office`.
  - `test_report_access`: 403 without `View:StaffCollectionsReport`, 200 with it; the Excel download has the same totals.
- [ ] **Step 2:** Run `--filter=StaffCollectionsTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** Two grouped queries, no per-booking loop. Page: `HasPageShield`, `HasReportPeriodFilter` (default `today`), staff and access point filters, layout as the mockup's report tab. Navigation group "Booking Management".
- [ ] **Step 4:** Run the filter. Expected: PASS.
- [ ] **Step 5: Commit** `feat: staff collections report`

### Task 6: Selling screen

**Files:**
- Create: `app/Filament/Pages/AccessPointSale.php`, `resources/views/filament/pages/access-point-sale.blade.php`, `resources/views/filament/pages/access-point-sale/ticket.blade.php`
- Modify: `lang/{en,ar}/access_point.php`
- Test: `tests/Feature/AccessPointSalePageTest.php`

**Interfaces**
- Consumes: `createSale()`, `bookingWithReference()`, `ticketChannels()`, `enqueueAttendeeTickets()`, `StaffCollections::between()`, `BookingAttendee::enter()`.
- Produces — public state: `?int $eventId`, `string $date`, `?int $slotId`, `array $quantities` `[typeId => n]`, `array $services` `[serviceId => n]`, `array $customer`, `array $personal` (per ticket), `string $method`, `string $cashPart`, `string $cashReceived`, `string $reference`, `bool $checkIn`, `bool $print`, `array $channels`; `#[Locked]`: `?int $accessPointId`, `string $saleToken`, `?int $bookingId`, `array $results`.
- Actions: `chooseAccessPoint(int $id)`, `chooseEvent(int $id)`, `chooseDate(string $date)`, `chooseSlot(int $id)`, `changeQuantity(int $typeId, int $by)`, `changeService(int $serviceId, int $by)`, `confirm(bool $oversell = false)`, `runAfterSale()`, `checkInAttendee(int $attendeeId)`, `nextCustomer()`; computed `total(): float`, `missing(): ?string`.

- [ ] **Step 1: Write the failing tests**
  - `test_access`: 403 without `View:AccessPointSale`, 200 with it.
  - `test_opens_ready_to_sell`: with one active point, one event and one future slot, all are preselected and the date is today; a dates-only event shows no time list.
  - `test_cash_sale_from_the_screen`: quantities → `confirm` → booking exists, name "Walk-in customer", page shows its reference; `nextCustomer` clears everything except access point, event and slot, and makes a new token.
  - `test_missing_says_what_to_fix`: in order: no ticket, bad split, cash received too low, no reference, no phone while `message` is chosen, no email while `email` is chosen.
  - `test_repeated_reference_warns_but_confirms`: the earlier booking's reference is shown; `confirm` succeeds.
  - `test_required_event_fields_are_asked`: kiosk override requiring nationality → `confirm` errors on `personal.0.nationality`; global defaults alone do not.
  - `test_oversell_is_checked_on_the_server`: `confirm(oversell: true)` without `Oversell:Booking` is refused, with it succeeds.
  - `test_check_in_now`: today's booking → one entry per ticket; tomorrow's → none, option disabled.
  - `test_a_failed_print_keeps_the_sale`: `ThermalPrintService` mocked to throw → booking confirmed, `results.print` failed, retry offered.
  - `test_switched_off_access_point_stops_sales`: point deactivated after mount → message, no booking.
  - `test_page_left_open_overnight`: travel to the next day → yesterday's slot is refused and the date returns to today.
  - `test_prices_and_ids_from_the_browser_are_not_trusted`: another event's ticket type or service id → refused.
- [ ] **Step 2:** Run `--filter=AccessPointSalePageTest`. Expected: FAIL.
- [ ] **Step 3: Implement the class.** Session key `access_point_id`, re-checked as active on every action. Assign services to attendees by repeating the id on the first ticket. `confirm()` only sells; the confirmation panel then calls `runAfterSale()` through `wire:init`, which does check-in and printing once each and fills `$results`. Printing renders with Chrome and takes seconds, so it must not delay the confirmation. Check-in allowed only when `event_date` is today.
- [ ] **Step 4: Build the view** to match the mockup: Filament base layout without sidebar, brand colours from `BookingSetting` `primary_color` / `secondary_color`, logical (`start`/`end`) utilities for Arabic, 44px minimum targets, visible focus, tear animation off under reduced motion. Change due is calculated in Alpine; quantities use `wire:click` with `wire:loading` disabling Confirm. Header: access point (tap to change), staff name, my cash, my Visa, Recent sales, language, link back to admin.
- [ ] **Step 5:** Run the filter. Expected: PASS.
- [ ] **Step 6: Commit** `feat: access point selling screen`

### Task 7: Recent sales

**Files:**
- Create: `resources/views/filament/pages/access-point-sale/recent.blade.php`
- Modify: `app/Filament/Pages/AccessPointSale.php`, `app/Models/Booking.php` (`refund()`), languages
- Test: `tests/Feature/AccessPointSalePageTest.php` (append)

**Interfaces — Produces:** `recentSales(): Collection`, `reprint(int $bookingId)`, `resend(int $bookingId, array $channels)`, `updateCustomer(int $bookingId, array $customer)`, `refundAction(): Action` (confirmation and reason). Every action loads the booking through the same scope as `recentSales()`.

- [ ] **Step 1: Write the failing tests**
  - `test_staff_see_only_their_own_sales_today`; `test_supervisor_sees_all_sales_at_the_point`.
  - `test_cannot_act_on_a_sale_outside_the_list`: a colleague's booking id passed to `resend`, `updateCustomer` or `reprint` → 404, nothing changed.
  - `test_correcting_a_phone_then_resending`: message goes to the new number, once.
  - `test_reprint_uses_the_current_gate`: job has the chosen access point's id.
  - `test_refund_needs_permission`: not visible and not callable without `Refund:Booking`.
  - `test_refunding_twice_changes_stock_once`: second `refund()` on a refunded booking is a no-op; `current_bookings`, `refunded_at` and `refunded_by` unchanged.
- [ ] **Step 2:** Run the filter. Expected: new tests FAIL.
- [ ] **Step 3: Implement.** `Booking::refund()` locks the row in a transaction, re-reads the status and returns if already refunded. Correcting the customer updates every ticket of the booking and regenerates the ticket PDFs.
- [ ] **Step 4:** Run `--filter='AccessPointSalePageTest|StaffBookingTest|GateEntryTest|PosTransactionServiceTest'`. Expected: PASS.
- [ ] **Step 5: Commit** `feat: recent sales at the access point`

### Task 8: Finish and prove it

**Files:** Modify `.claude/skills/booking-platform/SKILL.md`: owners for access point sale (`createSale()`), staff money (`StaffCollections`), ticket channels and per-gate print jobs.

- [ ] **Step 1:** Run `php artisan test` and `vendor/bin/pint --dirty`. Expected: only the 2 baseline failures; Pint clean. Quote the totals.
- [ ] **Step 2:** Run the policy sweep from the project skill. Expected: prints nothing.
- [ ] **Step 3:** Run `npm run build`, open the screen on a local copy of the database, and take screenshots at 1366, 1024 and 390 px in English and Arabic. Compare with the mockup.
- [ ] **Step 4:** By hand: one cash, one Visa and one split sale, then check the header figures against the report.
- [ ] **Step 5:** List for the owner what cannot be proven here: a real tablet, a real printer at two gates, a real WhatsApp send.
- [ ] **Step 6: Commit** `docs: register access point sales owners`

## After release (owner)

1. Run the migrations and rebuild assets on the server.
2. Create the access points, and set up a print agent with each gate's own token.
3. In Roles, give gate staff `View:AccessPointSale`; give supervisors also `Refund:Booking`, `Oversell:Booking` and `View:StaffCollectionsReport`.
