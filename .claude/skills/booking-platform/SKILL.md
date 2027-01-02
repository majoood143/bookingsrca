---
name: booking-platform
description: Use when changing, adding to, planning or reviewing anything in this Laravel event-booking / POS / shop / games app — booking wizard, kiosk, payment gateways (Thawani, NBO, CCAvenue), shop orders, capacity, admin resources, CMS/SEO, translations — or when tempted to write a new service, helper, controller or status string here.
---

# Booking platform

Laravel 12 + Filament 4 (admin at `/admin`) + Livewire 3 (public pages). MySQL. Database cache, session and queue. Arabic + English. Open security/performance gaps: [AUDIT.md](AUDIT.md).

## How work is done here

Every change follows these five steps in order. No step is optional for a change that touches money, capacity, access or data. A one-line copy or style fix needs only steps 2 and 5.

1. **Spec.** Write down, before any code: what the user can do after the change, the acceptance criteria as testable sentences ("a cancelled booking paid late is refunded, not confirmed"), and what is out of scope. If a criterion is unknown, ask. Do not guess business rules (prices, capacity, refunds, who may see what).
2. **Find the owner.** Look up the concern in *One place per concern* below and `grep` for the behaviour. If an owner exists, change it or call it. A second implementation is a defect, even if it is "just a small variant".
3. **Touch list.** List every file the change must reach: callers (`grep` the method name), Filament resource + its `Api/` handler, Livewire component + Blade view, both `lang/en*` and `lang/ar*` files, migration, factory, tests, `routes/console.php` if scheduled. The change is not done until each item is handled.
4. **Test first** for any branch, money, capacity, permission or state transition: a failing feature test in `tests/Feature/`, then the code. Bug fix = a test that reproduces the bug first.
5. **Verify.** Run `php artisan test` and `vendor/bin/pint --dirty`. Compare against the baseline (2 known failures: `ExampleTest`, "install route itself is reachable"). Report the real numbers. A new failure means the work is not done.

**Done** = acceptance criteria each covered by a test or a stated manual check, the full suite at baseline, Pint clean, no TODOs left in the diff, both languages translated.

## One place per concern

| Concern | The one owner | Never |
|---|---|---|
| Price + lock stock for a sale (web, kiosk **and admin**) | `SeatAllocationService::lockAndPrice()` inside `DB::transaction`; admin overbooking = `enforceCapacity: false` | price math in a component, controller or Filament page; trusting form-state prices |
| Create a staff / integration booking (admin wizard, `POST /api/admin/bookings`) | `StaffBookingService::create($data, $attendees, $payment, $enforceCapacity)`; several slots for one customer = `createForSlots()` (one booking per slot, all or none) | `Booking::create()` from a page or API handler; a resource Create page; editable event/slot/quantity/ticket/service/price fields on the edit form |
| Sell services to someone who already has a ticket | `StaffBookingService::addServices()` (own booking, `parent_booking_id`, `quantity` 0, no attendees); limit = `ExtraService::allowanceFor()`; refund / cancel it before the booking with the ticket | editing the original booking's services or total; a free ticket type (its QR opens the gate) |
| Confirm a paid online booking (all 3 gateways) | `ThawaniService::applyPaidSession($booking, $data, gateway: '…')` | `$booking->confirm()` from a controller |
| Classify a logged gateway response (admin views, reports) | `Support\ClassifiesGatewayOutcome` (trait on both log models) | per-gateway status checks in resources |
| Start an NBO payment | `NboService::initiate()` | copying the booking variant for orders |
| Mark a shop order paid | `PosOrder::markPaid()` (locks the row) | writing `payment_status` directly |
| Stock movement | `PosProduct::applyStockMovement()` | `decrement('stock')` |
| Kiosk wallet balance | `KioskCard::applyTransaction()` | editing `balance` |
| Promo codes | `PromoCodeService::validate()` / `recordUsage()` | limit checks that ignore pending bookings (AUDIT #25) |
| Commission | `CommissionService::resolveAndCalculate()` | |
| Booking status change | `Booking::confirm()` / `cancel()` / `refund()` (Filament actions, API `PUT`); values `Booking::STATUS_*` |
| Move a booking to another slot | `Booking::reschedule($slotId)` (locks slot, checks capacity, moves `current_bookings`, rebuilds ticket PDFs); UI `BookingResource::rescheduleAction()` / `bulkRescheduleAction()`; the customer is told in staff's words with `rescheduleNotice()` (before the move) + `sendConfirmationNotifications($channels, $notice)`, outcome = `rescheduleNoticeStatus()` / `rescheduleNoticeFailed()` | editing `time_slot_id` / `event_date` directly | writing `status` directly, status dropdowns, `fill($request->all())` |
| Capacity counts | `TimeSlot::getActiveBookedQuantity`, `TicketType::getActiveSoldQuantity` (from `booking_attendees`), `ExtraService::getActiveUsedQuantity` | reading `current_bookings` / `quantity_sold` (denormalized counters only) |
| Dates-only events (no time step) | `events.dates_only` + `daily_capacity`; `Event::syncAllDaySlots()` (on save) keeps one `is_all_day` slot per date; list slots to sell with `TimeSlot::sellable()`, sales end with `getSalesEndDateTime()` | `where('is_active', true)` or `start_time` checks when offering slots |
| Admit a ticket (gate or staff) | `BookingAttendee::enter()` (row lock, `events.entries_per_ticket`, logs `ticket_entries`); undo `setCheckedIn(false)`; gates = `POST /api/gate/scan` (`GateController`, per-event `gate_token`, 200 = open) | bulk `update(['checked_in' => …])` (skips the entry log); counting people from `ticket_entries` |
| Admit to an extra service (circus, rides…) | `ExtraService::admit()` (booking row lock, any ticket of the booking, one entry per unit bought, logs `service_entries`); on per service with `requires_checkin`; screen `Filament\Pages\ServiceCheckIn`; figures = `ExtraService::checkInFigures()` | `ticket_entries` / `checked_in` for a service; writing `service_entries` elsewhere |
| Which entries count in totals | `BookingAttendee::countedInEntries()` (confirmed / checked-in bookings only) | `TicketEntry::count()` in a report or widget |
| Booking wizard steps (web + kiosk) | `Livewire/Concerns/HandlesEventBookingFlow` | logic in only one of `EventBooking` / `KioskBooking` |
| Private-event access | `Livewire/Concerns/GuardsPrivateEvents` | |
| Settings, gateway keys, secrets | `BookingSetting::get()` (cached 1 h) | `env()` outside `config/`, new settings tables |
| Phone numbers | `Support\PhoneNumber` (adds 968 to 8 digits, 971 to UAE mobiles; others need + or 00); saved on `BookingAttendee` with the code | ad-hoc regex |
| Text with the ticket link, and opening WhatsApp with it | `Booking::ticketMessage()` / `whatsappUrl()`; by SMS the shorter `ticketSms()` (text in General Settings, parts counted by `Support\SmsText`) | building the message or a `wa.me` link elsewhere |
| Money display | `partials/currency-amount` / `currency-label` | `number_format` in views |
| AR target index → item (MindAR) | `ArZone::target_order` via `storeCompiledTargets()` / `scannerCards()` | mapping indexes from current item order |
| Lucky draw (TV prize draw among the checked-in attendees of `draw_date`–`draw_date_to`; one chance per ticket, one win per mobile number) | `LuckyDraw::entries()` / `start()` / `stop()` (picks the winner under a row lock) / `removeWinner()`; TV `/draw/{public_token}` polls `screenPayload()` (masked phones only); remote = `RunLuckyDraw` page | picking a winner in the browser; full phones in the public feed |
| Booking type of an event (tickets / time rental) | `events.booking_type` (`Event::BOOKING_TYPE_*`, `isTimeRental()`); types offered = `Event::enabledBookingTypes()` (General Settings) | branching on ticket-type names or `max_attendees` to guess a rental |
| Rental slots (hourly grid from opening hours, minus each day's optional `break_from`/`break_to`) | `Event::syncRentalSlots()` (on save + daily `rentals:sync-slots`); contiguous run from a start = `Event::rentalRunFrom()` | creating rental slots by hand; deleting booked slots |
| Price + lock a time rental (web, kiosk, admin, API) | `SeatAllocationService::lockAndPriceRental()` (one slot's price = `Event::rentalSlotPrice()`, peak/off-peak rules by business day); staff/API = `StaffBookingService::createRental()` | pricing hours in a component; `lockAndPrice()` per slot for a rental |
| Slots a booking holds | `Booking::heldSlots()` (rental = `booking_time_slots` pivot, else `time_slot_id`); capacity still via `TimeSlot::getActiveBookedQuantity()` | counting rental capacity from `bookings.time_slot_id` |
| Amount charged online (deposit) | `Booking::amountDueOnline()` (`online_amount_due` stored at booking, else total); deposit = `Event::rentalDepositFor()` | `total_price` in a gateway request or amount check |
| A booking's time for display | `Booking::timeRangeLabel()` (full range for rentals) | `$booking->timeSlot->getTimeRange()` in views/exports |
| Day a slot is sold under (overnight court hours) | `time_slots.business_date` (= `date` except after-midnight hours, filled on save); slots of a chosen day = `where('business_date', …)`, ordered by `date`, `start_time` | `where('date', …)` to list a customer's or staff's day; comparing bare `start_time` across midnight |
| Court day schedule, block / unblock court time | `Filament\Pages\CourtSchedule::grid()` / `blockRange()` (slot row locks, booked slots skipped) | toggling rental slots' `is_active` from elsewhere |
| Special days of an event (females only, kids day, custom…) | `events.special_days`; read with `Event::specialDay($date)`, presets in `Event::SPECIAL_DAY_TYPES`; after a booking's date = `Booking::specialDaySuffix()`. Who may be booked (gender, age by date of birth; all optional) = `Event::admissionRules()` / `admissionProblems()`, checked by the booking flow, `StaffBookingService` and `reschedule()` | reading the JSON in a view; a column or flag per audience |
| Price per kind of day | one ticket type or extra service per price, its `day_types` (promo codes have it too: `PromoCode::allowsDate()`) (null = every day; keys from `Event::dayTypeOptions()`); offered / refused by `Event::sellsOn()`, enforced in `SeatAllocationService` even for staff; `reschedule()` keeps the price paid | a price override per date; filtering types in a view |
| Send an SMS | `SmsManager::send()` (via `CustomerMessenger`); with the `phone_agent` driver it waits in `message_logs` until `sms-agent/` fetches it (`SmsAgentController`), ends in `MessageLog::settle()` / `settleStale()`; send again = `CustomerMessenger::retrySms()` | calling a gateway directly; writing a queued log's status elsewhere; calling a queued message "sent" |
| Admin alert for a confirmed booking | `SendBookingAlert::dispatchFor()`, called by `Booking::confirm()`; recipients in `MessagingSettings` (super admin only) | alerting from a controller, page or component |
| Whether an event sells on its public page now / sharing that link at a gate | `Event::sellsOnline()`; `AccessPointSale::sendLink()` (via `CustomerMessenger`, rate limited, holds no place) | sending the link from elsewhere; treating a shared link as a booking |
| Tickets to the customer | `Booking::sendConfirmationNotifications(?array $channels)` (email job + `SendTicketMessage` for WhatsApp / SMS); null = every channel (phone message only for `MessagingSettings::ticketMessageSources()` or when there is no email), channels staff may pick = `MessagingSettings::ticketChannels()`; how a send staff asked for went = `ticket_message_status` / `ticket_email_status` (`Booking::SEND_*`) | sending tickets from elsewhere |
| Correct the customer on a sold booking | `Booking::correctContact()` (every ticket, rebuilds the PDFs) | updating attendees one by one and leaving old PDFs |
| Sell at an access point (cash / Visa / split) | `StaffBookingService::createSale()` (payments and booking in one transaction, sale token = one booking per sale, refuses with `SaleException`); screen `Filament\Pages\AccessPointSale` | `Booking::create()`, payments added after the fact, trusting the browser's total |
| Cash / Visa each staff member holds | `StaffCollections::between()` (by the time money was taken, refunds off the refunder) for the report, its Excel and the selling screen; per gate = `StaffCollections::perAccessPoint()` (dashboard widget) | summing `booking_payments` in a page; the Financial Report (by event date) for cash hand-over |
| Ticket print jobs per gate | `ThermalPrintService::enqueueAttendeeTickets($booking, $accessPointId)`; an access point's `print_token` polls only its own jobs, the global token only jobs without one; with `access_points.browser_print` the sales screen prints `attendeeTicketsHtml()` itself and no job is made. What a printed ticket shows = `ThermalPrintService::ticketSettings()` (Printer Settings) | a `print_jobs` query that ignores `access_point_id` |
| Every outbound gateway call | logged to `PaymentGatewayLog` (bookings) / `PosOrderGatewayLog` (shop) | silent HTTP calls |

Adding a new concern: put it in a Service (`app/Services`) if it spans models or calls outside, a model method if it changes one model's own state. Register it in this table in the same change.

## Coding rules

- **Statuses and types are constants, not literals.** Games models do this (`GameAttempt::STATUS_STARTED`). Bookings still use bare `'pending'` / `'confirmed'` strings (228 places); new or changed booking code adds and uses `Booking::STATUS_*` constants. Do not mass-rewrite old call sites outside the task.
- **Validate at the edge, trust nothing from the browser.** Form Requests or `$this->validate()` with explicit rules; never `$request->all()` into `fill()`/`create()`. Livewire public properties are user input: anything that decides money, access or flow is `#[Locked]` or re-checked in the action that uses it.
- **State changes are transactions.** Lock the row (`lockForUpdate`), re-read status, then write. Idempotent: running it twice gives the same result as once.
- **No side effects under a lock.** Mail implements `ShouldQueue`; HTTP calls happen before or after the transaction, never inside.
- **Stop a Filament action with `$action->cancel()`.** A `->before()` hook's `return false` is ignored and the action still runs.
- **Money records are never hard-deleted.** Bookings, payments, attendees and gateway logs use `restrictOnDelete()` foreign keys; cancel or refund instead of delete.
- **Schema changes are new migrations.** Never edit a shipped migration. Index every column used in a `where` on callbacks, webhooks and sweeps. Add/extend the factory in the same change.
- **Authorization through policies** (`app/Policies`, Filament Shield). No `if ($user->email === …)`.
- **Every new admin resource or page ships with its permissions, in the same change.** Filament allows *any* panel user when a resource's model has no policy or a page has no Shield check, so a missing guard fails open.
  - Resource: a Shield policy in `app/Policies` (copy `CmsRedirectPolicy`). A model outside `App\Models` (vendor, e.g. `Spatie\Tags\Tag`) is not auto-discovered: register it with `Gate::policy()` in `AppServiceProvider`.
  - Page: `use HasPageShield`. If the page needs its own `canAccess()`, alias the trait (`use HasPageShield { canAccess as shieldCanAccess; }`) and call `static::shieldCanAccess() && …`. `parent::canAccess()` skips Shield and lets everyone in (see `CmsSettings`).
  - Run `php artisan shield:generate --all --panel=admin` so the permissions exist, then give them to the right roles (ask which roles if not stated; `super_admin` gets everything).
  - Test: a user without the permission gets 403, a user with it gets 200 (copy `tests/Feature/CmsAccessTest.php`).
  - Sweep for gaps: `php artisan tinker --execute='foreach (Filament\Facades\Filament::getPanel("admin")->getResources() as $r) if (! Gate::getPolicyFor($r::getModel())) echo $r, PHP_EOL;'` must print nothing.
- **Translations:** every user-facing string goes through `__()` and is added to both `lang/en*` and `lang/ar*` in the same change.
- **Delete, don't park.** No `.backup` / `.old` files, no commented-out code, no empty stub classes. Git is the history.
- **No new dependency** for something Laravel, Filament or an installed package already does.

## Rules for money paths

1. Settle only from an authenticated source: a signed gateway message (CCAvenue GCM, Thawani signed webhook) or our own server-to-server lookup (`ThawaniService::getSession`). The browser redirect is a hint.
2. An empty webhook secret must reject in production.
3. Every id from the client is scoped to its event / owner before use (`->where('event_id', $eventId)`).
4. A late payment on a cancelled booking re-checks capacity under the lock before confirming.
5. Ticket stock is counted from `booking_attendees.ticket_type_id`; `bookings.ticket_type_id` is only the first type of a mixed booking.

## Red flags — stop and go back to step 2

| You are about to… | Instead |
|---|---|
| write a new helper/service "because it's faster than finding the old one" | `grep` the behaviour; extend the owner |
| copy a method and tweak it | extract the shared part into the owner, call it from both |
| fix only the web booking flow | the kiosk uses the same trait — fix it there |
| say "should work" / "looks right" | run the test and quote the result |
| skip the test "because it's a small change" to money/capacity/access | write the test; small money bugs are free tickets |
| invent a rule (refund window, VAT, limits) | ask the user |
| add a column or setting that already exists under another name | check the model's `$fillable` and `booking_settings` keys first |
| add a new booking entry point (page, API, import) | route it through `lockAndPrice()` + the Booking state methods |
| leave a TODO "for later" | finish it, or list it in AUDIT.md with file:line |

## Review checklist

Design
- [ ] Does an owner for this already exist (table above)? Is anything implemented twice?
- [ ] Is every item on the touch list handled (callers, Api handler, both languages, factory, tests)?
- [ ] New status/type string? Is it a constant?

Security
- [ ] New Filament resource/page: policy registered (or `HasPageShield` not bypassed by `parent::canAccess()`), permissions generated and given to roles, 403/200 test?
- [ ] New Livewire public property — can `$wire.set()` it bypass something?
- [ ] New route excluded from CSRF in `bootstrap/app.php` — what authenticates it instead?
- [ ] Payment status change — authenticated source, row lock, idempotent?
- [ ] Public URL with a guessable id? Personal files on the `local` disk, never `public`?
- [ ] Rate limit on anything that sends SMS/email or holds capacity?

Performance
- [ ] Hot-path `where` columns indexed; no query per row in loops (`withSum`, grouped sums — see `Event::getSoldOutDates`).
- [ ] Scheduled commands calling gateways use `withoutOverlapping()`.

## Map

| Area | Entry points | Core logic |
|---|---|---|
| Online booking | `/events/{slug}` → `Livewire\EventBooking` | `HandlesEventBookingFlow::persistBooking()`, `SeatAllocationService` |
| Kiosk | `/kiosk/{code}` → `Livewire/Kiosk/KioskBooking`; optional `kiosks.device_token` (`?token=` once, then session) | same trait; `KioskCard::applyTransaction()` |
| Thawani | `ThawaniCallbackController` (callback, cancel, webhook) | `ThawaniService::reconcileBooking()` / `applyPaidSession()` |
| NBO | `NboCallbackController`, `PosOrderPaymentController::nboCallback` | `NboService` |
| CCAvenue | `CCAvenueCallbackController`, `PosOrderPaymentController::ccavenueCallback` | `CCAvenueService` (AES-GCM) |
| Shop | `/shop*` → `Livewire/Shop/*` | `PosOrder::markPaid()`, `PosProduct::applyStockMovement()` |
| Games | `/play/{campaign}` → `Controllers/Games/*` | `Services/Games/*`, `Messaging/OtpService` |
| Print agent | `/print-agent/*` (bearer token) | `PrintAgentController` |
| Admin REST API | `/api/admin/*` (Sanctum + Shield) | `Filament/Resources/*/Api/Handlers` |
| Installer | `/install` → `Livewire/Installer/InstallWizard`, gated by `storage/installed` | `Middleware/EnsureAppIsInstalled` |
| AR explore | `/explore*` → `ArExploreController`; admin compiles `.mind` in browser → `ArZoneTargetsController` | `ArZone`, `resources/js/ar/*` (MindAR from CDN, no three.js) |
| Scheduler | `routes/console.php` | expire bookings (5 min), recover late Thawani payments, reports, CMS publish, games |

Admin API for integrations (Sanctum token of a user with Shield permissions; handlers save `validated()` input only):
- `POST /api/admin/bookings` `{event_id, time_slot_id, event_date: Y-m-d, attendees: [{ticket_type_id, first_name, last_name, email?, phone?, extra_service_ids?: []}], payment?: {method, amount, reference?, notes?}}` → 201, confirmed, priced from the DB; 422 when full or a type/service is not the event's.
- `PUT /api/admin/bookings/{id}` `{status: confirmed|cancelled|refunded, refund_reason?, payment?}` → runs the Booking method; refund needs `Refund:Booking`. No other fields are writable.
- `PUT /api/admin/bookings/{id}` `{time_slot_id, notify?: true}` → `Booking::reschedule()` (same event, capacity enforced, price unchanged; emails new tickets to a confirmed customer unless `notify: false`). 422 when full. Send either `status` or `time_slot_id`, not both.
- `DELETE /api/admin/bookings/{id}` → 422 unless `canBeDeleted()` (pending/cancelled, no money).

Booking lifecycle: `pending` (holds capacity) → `confirmed` → `checked_in`, or `cancelled` / `refunded`. Capacity = live SUM over confirmed + non-failed pending bookings.

Filament layout: `XResource.php` + `XResource/` (pages, relation managers) is the admin UI; the plural folder (`Bookings/`, `Events/`…) holds only its `Api/`. Add admin features to the resource, API endpoints to `Api/`; never a third place.

## SEO

Indexable: `/`, `/events/{slug}`, `/shop`, `/shop/{slug}`, `/blog*`, `/explore*` (not `/explore/*/scan/`), CMS `/{slug}`. Head comes from `components/layouts/app.blade.php`: `<title>` via `->title()` in `render()`, the rest via `@push('meta')` inside the component root.

- Each indexable page: `->title()`, meta description (`Str::squish()->limit(160)`), self canonical without query string, og/twitter tags, JSON-LD where a schema.org type fits. Copy the event or product-detail view.
- Language is per session, not per URL — no `hreflang`.
- `/robots.txt` and `/sitemap.xml` are routes in `CmsFrontendController`; never add the static files to `public/`.
- New public slug model → add to `sitemap()` (published only). New transactional/device/token URL → `Disallow:` in `robots()` or `noindex`.
- Tests: `tests/Feature/SeoTest.php`.

## Tests

`php artisan test` (baseline 2 failures, above). New feature tests use `RefreshDatabase` (`EnsureAppIsInstalledMiddlewareTest` is the one existing exception). Payments: `PaymentSecurityTest.php`, `CCAvenuePaymentTest.php`, `ThawaniLatePaymentTest.php`, `PosShopTest.php`. Kiosk: `KioskBookingTest.php`. Games: `tests/Feature/Games/`. NBO callbacks still have no tests — add one with any NBO change.
