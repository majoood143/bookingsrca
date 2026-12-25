# Access point sales

Date: 2026-12-25 · Status: draft for approval · Mockup: `2026-12-25-access-point-sales-mockup.html` (open in a browser; sample data)

Items marked **(call)** are proposals the owner has not discussed yet.

## Intent

Staff standing at an access point sell tickets and extra services to walk-in customers, take cash or Visa, send or print the tickets, and admit the customer, all from one screen. Each staff member keeps the cash they collect. At the end of the day the manager sees total cash and Visa, per person, in a report.

## Goals

1. A typical sale (one event, one time, tickets, cash, check-in) needs no page change.
2. A Visa sale cannot be saved without a reference number.
3. Cash and Visa totals per staff member are right for the day the money was taken.
4. Prices, stock and tickets follow the same rules as every other sale.

## Non-goals

- Shifts, opening cash and cash counting (owner's decision: staff keep their own cash, totals come from reports).
- Selling offline, card-machine integration, shop products in the same cart.
- Court / time-rental events **(call)**: they stay in the Booking Wizard. The screen lists ticket events only.
- Promo codes, and uploading ID or passport photos **(call)**: staff check the document by eye.
- Changing the customer kiosk or the Booking Wizard screens.

## Anti-goals

- No second way to price, lock stock, confirm or check in.
- No sale left half done: booking and payments save together or not at all.

## Approaches

| | Approach | Trade-off | Verdict |
|---|---|---|---|
| **A** | New full-screen staff page on the existing booking engine | One more screen to maintain | **Picked by owner** |
| B | Staff mode in the customer kiosk | Step by step, today only, public link | Rejected |
| C | Improve the Booking Wizard | Stays a multi-step office form; changes affect office staff | Rejected |

## Design

### 1. Access points
- New `access_points` table: name (en/ar), active, optional event (fixes the screen to it), and optional print token. Admin resource with policy and permissions.
- `bookings.access_point_id` (nullable, indexed). New booking source `access_point`, added to source labels, report labels and admin-alert sources in both languages.
- Staff choose their access point after login; the session remembers it. The server checks it is active on every sale.

### 2. Selling screen
Filament page, full-screen layout, `HasPageShield`. Built for a landscape tablet; stacks on a phone. English and Arabic, brand colours from settings, Almarai font.

- **Left:** event, day (today by default, later days allowed), time with places left, tickets, extra services. Steps with one possible answer are preselected. Dates-only events hide the time list.
- **Right:** the order as a paper ticket. The top half is the order and total; the stub holds customer, payment and options. On confirm the stub tears off and shows booking number, QR and what was done.
- The confirm button always says what is missing ("Enter the Visa reference").

### 3. Customer
- One name and phone for the whole group, copied to each ticket.
- Name is optional and saved as "Walk-in customer" **(call)**. Phone is required only for WhatsApp/SMS, email only for email.
- Any field the event's kiosk settings make required is asked for as well, except photo uploads **(call)**.

### 4. Payment
- Cash (`cash`), Visa (`credit_debit`) or split (one row of each). The full total must be covered; no part-payment at the gate. A free order asks for no payment.
- Cash received only calculates the change. The amount recorded is what the order cost, never the note handed over.
- Visa reference: required on the server too. If it is already on another card payment, staff see that booking's number and may still confirm (a warning, not a block).
- Each submission carries a one-time token, so a double tap or retry creates one booking.

### 5. Capacity
- Capacity is enforced under the stock lock.
- Overselling needs a new permission, `Oversell:Booking`. A user with it sees a clear "Sell anyway" confirmation **(call: permission on the user's own login, no supervisor PIN)**.

### 6. After the sale
- **Send:** staff choose WhatsApp/SMS and/or email for each sale. Only channels enabled in General Settings appear; those start selected when a phone or email is given. WhatsApp/SMS stays one option because SMS is the existing fallback. Unselected channels send nothing, including the confirmation email.
- **Print:** available when the access point has a printer.
- **Check in now:** only for bookings for today, everyone or selected people, through `BookingAttendee::enter()`. It uses one of the ticket's allowed entries, so a single-entry ticket will not open the gate again afterwards.
- A failed send, print or check-in never undoes the paid booking; staff see which one failed and can retry it.

### 7. Recent sales
- Staff see their own sales from today: reprint, resend, correct name/phone/email.
- Refund needs the existing `Refund:Booking` permission. A wrong payment method or reference is corrected in the existing booking payments screen by someone with access to it.

### 8. Printing per access point
- `print_jobs.access_point_id` (nullable). An access point's agent uses that point's own token and receives only its jobs.
- The current global token keeps working and receives only jobs with no access point, so today's printer setup is unchanged.

### 9. Staff collections report
- New admin page with its own permission. Filters: period, staff member, access point. Excel download.
- Counts payments by **the time they were recorded**, not the event date, grouped by `recorded_by`: sales, cash, Visa, refunds, cash to hand over. Online gateway payments are excluded.
- Covers Booking Wizard payments too (shown as "Office"), because the same person may take cash in both places **(call)**.
- **Refunds:** cash refunds reduce the cash of the person who made the refund, on the day it was made. Visa refunds reduce Visa. The amount and method come from the booking's recorded payments **(call)**.
- The "My cash today / My Visa today" figures on the selling screen use the same calculation.
- The Financial Report is not changed; it still reports by event date.

## What this touches

- `StaffBookingService`: accept source, access point, several payments and send choices; existing callers behave as before.
- `Booking::confirm()` / `sendConfirmationNotifications()`: optional choice of channels, default unchanged. These files have uncommitted messaging work, which must be kept.
- `PrintAgentController`, `ThermalPrintService`, `Kiosk`-style admin resource, role permissions, both languages, factories.
- `booking-platform` skill: register the new owners (access point sale, collections totals).

## Acceptance criteria (each gets a test)

1. A cash sale saves one confirmed booking with source, access point, staff member and a cash payment equal to the total.
2. A Visa or split sale without a reference is refused and saves nothing.
3. A split sale saves two payments that add up to the total.
4. A repeated reference warns and can still be confirmed.
5. The same submission twice creates one booking.
6. A full time is refused without `Oversell:Booking` and allowed with it.
7. Unselected channels send nothing; selected ones send once.
8. "Check in now" logs one entry per chosen ticket today and is refused for another day.
9. A gate's print agent never receives another gate's job; the global agent still works.
10. Money taken today for tomorrow's event is in today's report; a refund reduces the refunder's total.
11. Users without the page, report or refund permission get 403 or no action.
12. Existing wizard, API, kiosk and online confirmations behave as before.

## Left to the builder

Component structure, query design, exact wording, and matching the mockup's layout with the project's Tailwind setup.
