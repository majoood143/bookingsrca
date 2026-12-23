# Court rentals — round 2: launch fixes + first month

Date: 2026-12-23 · Status: draft for approval · Builds on `2026-12-23-time-rental-booking-type-design.md`

## Intent

Make the court-rental feature ready to run a real Gulf court business: sell the after-midnight hours, let staff see and manage the day at a glance, cut no-shows, and close the two money/price defects found in review.

## Scope (user decision: "launch + first month")

1. Overnight opening hours, shown under the evening's day (user decision).
2. Price rules: a weekday rule may overlap an every-day rule (weekday wins).
3. Late payment that can't be honoured records the amount actually paid (deposit), not "paid in full".
4. Staff day schedule: courts × hours grid.
5. Block / unblock time on a court from the schedule.
6. WhatsApp reminder before a court booking, rentals only (user decision).

## Non-goals (next round)

Customer accounts, weekly regular bookings, customer self-cancel/reschedule and the deposit/no-show policy, "any free court", holiday prices, court reports, reminders for ticket events.

## Anti-goals

- No second pricing/capacity/payment path. Overnight slots go through the same `lockAndPriceRental()`, `getActiveBookedQuantity()`, gateways.
- No mass messaging to ticket events.

## Approaches considered (overnight — the only non-obvious one)

| | Approach | Trade-off | Verdict |
|---|---|---|---|
| A | Store after-midnight slots on the real calendar date, show them under that date | Simplest; players don't find "Thursday night" hours under Thursday | Rejected by user |
| **B** | **Store slots on the real date/time + a `business_date` (the evening's day); customer and staff screens group by `business_date`** | Start/end instants, sales cut-off, cutoff rules stay correct because `date` stays real; one new column | **Picked** |
| C | Store on the evening's date with times past 24:00 (25:00) | Breaks `time` columns, start-datetime math and every existing slot query | Rejected |

Other items have one sensible way; stated below as the builder's calls.

## Design

### 1. Overnight hours
- `time_slots.business_date` (date, indexed; backfilled = `date`; set to `date` on create when empty, so ticket events are unaffected).
- Opening hours: `close <= open` means "closes next day" (e.g. 16:00 → 02:00). Form validation drops the "close after open" rule, keeps `close != open`. `24:00` still accepted.
- `Event::syncRentalSlots()` generates per business day; slots past midnight get `date = next day`, `business_date = the evening`. Booked-overlap protection compares real datetimes.
- Runs may cross midnight (23:00 → 01:00 is one booking): `Event::rentalRunFrom()` and `lockAndPriceRental()` require the same `business_date` and back-to-back by real datetime (end of one = start of next, `24:00` ≡ next day `00:00`).
- Customer wizard (web + kiosk), admin wizard, sold-out dates and the bookable-date calendar use `business_date` for rentals. After-midnight slots show "(after midnight)".
- `bookings.event_date` = business date (the day the customer chose).
- Price rules use the same convention: `end <= start` = runs past midnight; a slot is matched by minutes since the business day's start (after-midnight slot = +24h) and the business day's weekday.

### 2. Price-rule overlap
Reject overlap only between two every-day rules, or two weekday rules sharing a day. A weekday rule over an every-day rule is allowed; the weekday rule wins (existing sort).

### 3. Deposit on an unhonourable late payment
`ACTION_NO_CAPACITY` / `ACTION_ADMIN_CANCELLED`: record the payment row for the amount actually charged (`amountDueOnline()`) and set status via the same partial/paid rule. The existing "already handled" guard keeps sweeps idempotent.

### 4. Staff day schedule (Filament page `CourtSchedule`)
- Date picker (default today), prev/next day.
- Columns: published time-rental events (courts). Rows: hours of that business day. Cell: free / blocked / booked (booker name, phone, "paid" or "balance X"), booked cells link to the booking. A booking spanning 2h shows in both rows.
- Data loaded in a fixed number of queries (slots + pivot + bookings for the day), not per cell.
- `HasPageShield`; permission `View:CourtSchedule` for `super_admin` (other roles assigned in Roles).

### 5. Block / unblock
Header actions on the schedule: court, from, to (business day). Block = `is_active = false` on slots in range that hold no booking (booked ones skipped and listed in the notification). Unblock = `is_active = true` for the range. Same permission as the page.

### 6. Reminders
- Setting `rental_reminder_hours` (General Settings → Booking types; default 3; 0 = off).
- `bookings.reminder_sent_at` (nullable timestamp).
- Command `rentals:send-reminders`, every 5 min, `withoutOverlapping()`: confirmed rental bookings starting within the next N hours and not yet started, `reminder_sent_at` null → `CustomerMessenger::send()` to the booker's phone (type `booking_reminder`), message in the booking's locale with court, date, time range and balance to pay at the field. `reminder_sent_at` set after a send attempt (sent or failed — never retried in a loop; failures are in `MessageLog`).

## Constraints
Project rules (`.claude/skills/booking-platform/SKILL.md`), both languages, tests first, suite at baseline, no new dependency.

## Builder's calls
Grid styling; "(after midnight)" wording; reminder message wording; schedule refresh behaviour (poll every 60 s).
