<?php

namespace App\Models;

use App\Exceptions\SaleException;
use App\Jobs\GenerateAttendeeTicketAssets;
use App\Jobs\SendBookingAlert;
use App\Jobs\SendBookingTickets;
use App\Jobs\SendTicketMessage;
use App\Mail\AllTickets;
use App\Mail\BookingConfirmation;
use App\Services\PromoCodeService;
use App\Support\MessagingSettings;
use App\Support\MpdfAlmarai;
use App\Support\PhoneNumber;
use DeviceDetector\DeviceDetector;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Exception;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Picqer\Barcode\BarcodeGenerator;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Booking extends Model
{
    use HasFactory, Localizable, LogsActivity;

    // Values of the bookings.status enum. New and touched code uses these (AUDIT #22).
    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_CHECKED_IN = 'checked_in';

    public const STATUS_REFUNDED = 'refunded';

    public const SOURCE_ACCESS_POINT = 'access_point';

    // ticket_message_status / ticket_email_status
    public const SEND_SENDING = 'sending';

    public const SEND_SENT = 'sent';

    public const SEND_FAILED = 'failed';

    protected $fillable = [
        'booking_reference',
        'event_id',
        'time_slot_id',
        'ticket_type_id',
        'event_date',
        'quantity',
        'ticket_price',
        'services_price',
        'total_price',
        'online_amount_due',
        'reminder_sent_at',
        'promo_code_id',
        'discount_amount',
        'source',
        'created_by',
        'kiosk_id',
        'access_point_id',
        'sale_token',
        'parent_booking_id',
        'status',
        'confirmed_at',
        'cancelled_at',
        'cancellation_source',
        'refunded_at',
        'refunded_by',
        'refund_reason',
        // Note: attendee_id was removed from bookings table by create_booking_attendees migration
        // Attendee info is stored in booking_attendees table instead
        'payment_method',
        'payment_status',
        'payment_session_id',
        'payment_reference',
        'locale',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'event_date' => 'date',
        'ticket_price' => 'decimal:3',
        'services_price' => 'decimal:3',
        'total_price' => 'decimal:3',
        'online_amount_due' => 'decimal:3',
        'reminder_sent_at' => 'datetime',
        'discount_amount' => 'decimal:3',
        'confirmed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'refunded_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'status', 'payment_status', 'payment_method',
                'quantity', 'ticket_price', 'services_price', 'total_price',
                'event_date', 'source', 'locale', 'confirmed_at', 'cancelled_at', 'cancellation_source',
                'refunded_at', 'refund_reason',
            ])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($booking) {
            if (empty($booking->booking_reference)) {
                $booking->booking_reference = 'BK-'.strtoupper(Str::random(8));
            }
        });
    }

    // Relationships
    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function timeSlot()
    {
        return $this->belongsTo(TimeSlot::class);
    }

    public function isRental(): bool
    {
        return (bool) $this->event?->isTimeRental();
    }

    // The slots this booking takes capacity from: all rental slots, else its one slot.
    public function heldSlots(): Collection
    {
        return $this->isRental() ? $this->timeSlots()->get() : collect([$this->timeSlot])->filter();
    }

    // The booked time: a rental's first start to last end, else its slot's range.
    public function timeRangeLabel(?string $locale = null): string
    {
        if ($this->isRental() && ($slots = $this->timeSlots)->isNotEmpty()) {
            // Said against the business day: "00:00 (after midnight)", "23:00 - 01:00 (next day)".
            $first = $slots->first();
            $start = BookingSetting::formatTime($first->start_time).($first->isAfterMidnight() ? ' '.__('time_slot.suffix.after_midnight') : '');
            $rollsOver = ! $first->isAfterMidnight() && $slots->last()->getEndDateTime()->toDateString() > $first->date->toDateString();

            return $start.' - '.BookingSetting::formatTime($slots->last()->end_time).($rollsOver ? ' '.__('time_slot.suffix.next_day') : '');
        }

        return (string) $this->timeSlot?->getTimeRange($locale);
    }

    // All slots of a time-rental booking, in time order; empty for ticket bookings.
    public function timeSlots()
    {
        return $this->belongsToMany(TimeSlot::class, 'booking_time_slots')->withPivot('price')->withTimestamps()->orderBy('time_slots.date')->orderBy('time_slots.start_time');
    }

    public function ticketType()
    {
        return $this->belongsTo(TicketType::class);
    }

    public function entries()
    {
        return $this->hasManyThrough(TicketEntry::class, BookingAttendee::class);
    }

    public function attendees()
    {
        return $this->hasMany(BookingAttendee::class);
    }

    public function firstAttendee()
    {
        return $this->hasOne(BookingAttendee::class)->oldestOfMany();
    }

    // All of the ticket's own day, and past midnight until an overnight slot ends.
    public function isValidNow(): bool
    {
        return $this->event_date->isToday()
            || ($this->event_date->isPast() && now()->lt($this->timeSlot->getEndDateTime()));
    }

    public function extraServices()
    {
        return $this->belongsToMany(ExtraService::class, 'booking_extra_services')
            ->withPivot('quantity', 'price')
            ->withTimestamps();
    }

    /**
     * What the customer is told they bought, e.g. "Circus × 2", services sold later with the ticket included.
     *
     * @return Collection<int, string>
     */
    public function boughtServiceLabels(): Collection
    {
        return $this->laterSales->whereIn('status', [self::STATUS_CONFIRMED, self::STATUS_CHECKED_IN])
            ->prepend($this)
            ->flatMap->extraServices
            ->groupBy('id')
            ->map(fn (Collection $bought) => "{$bought->first()->name} × {$bought->sum('pivot.quantity')}")
            ->values();
    }

    // Written after the date wherever it is shown, e.g. " · Females only"; empty on a normal day.
    public function specialDaySuffix(?string $locale = null): string
    {
        $day = $this->event_date ? $this->event?->specialDay($this->event_date->format('Y-m-d'), $locale) : null;

        return $day ? " · {$day['label']}" : '';
    }

    // The text that takes the customer to their tickets, in their language.
    public function ticketMessage(): string
    {
        return $this->withLocale($this->locale ?: config('app.locale'), function () {
            $services = $this->boughtServiceLabels();

            return __('booking.ticket_message', [
                'reference' => $this->booking_reference,
                'event' => $this->event->title,
                'date' => $this->event_date->format('d/m/Y').$this->specialDaySuffix(),
                'time' => $this->timeRangeLabel(),
                'services' => $services->isEmpty() ? '' : "\n".__('booking.ticket_message_services', ['services' => $services->implode(', ')]),
                'link' => route('booking.success', $this->booking_reference),
            ]);
        });
    }

    // The same, short enough for SMS: the text set in General Settings, or the built-in one. The settings
    // page passes a language and an unsaved text to show what it would cost.
    public function ticketSms(?string $locale = null, ?string $template = null): string
    {
        return $this->withLocale($locale ?: ($this->locale ?: config('app.locale')), fn () => strtr(
            filled($template) ? $template : (BookingSetting::localized('ticket_sms_text') ?? __('booking.ticket_sms')), [
                ':reference' => $this->booking_reference,
                ':event' => $this->event->title,
                ':date' => $this->event_date->format('d/m/Y'),
                ':time' => $this->timeRangeLabel(),
                ':link' => route('booking.success', $this->booking_reference),
            ]));
    }

    // What the customer is told about a move to $to, in their language. Call it before reschedule():
    // it also says the old time. $template is the text staff wrote.
    public function rescheduleNotice(string $template, TimeSlot $to): string
    {
        return $this->withLocale($this->locale ?: config('app.locale'), fn () => strtr($template, [
            ':reference' => $this->booking_reference,
            ':event' => $this->event->title,
            ':old_date' => $this->event_date->format('d/m/Y'),
            ':old_time' => $this->timeRangeLabel(),
            ':date' => $to->date->format('d/m/Y'),
            ':time' => $to->getTimeRange(),
            ':link' => route('booking.success', $this->booking_reference),
        ]));
    }

    // How telling the customer about the move went: one channel that got through is enough. Null = not told.
    public function rescheduleNoticeStatus(): ?string
    {
        if ($this->reschedule_notice === null) {
            return null;
        }

        $sends = [$this->ticket_message_status, $this->ticket_email_status];

        return match (true) {
            in_array(self::SEND_SENT, $sends, true) => self::SEND_SENT,
            in_array(self::SEND_SENDING, $sends, true) => self::SEND_SENDING,
            default => self::SEND_FAILED,
        };
    }

    // The same as a query: confirmed customers whom no channel reached.
    public function scopeRescheduleNoticeFailed($query)
    {
        $query->where('status', self::STATUS_CONFIRMED)->whereNotNull('reschedule_notice');

        foreach (['ticket_message_status', 'ticket_email_status'] as $column) {
            $query->where(fn ($q) => $q->whereNull($column)->orWhere($column, self::SEND_FAILED));
        }
    }

    // Opens the chat with the customer, that text already written; staff press send. Null when there is
    // nobody to write to or the booking is not confirmed.
    public function whatsappUrl(): ?string
    {
        $phone = PhoneNumber::normalize($this->attendees->first()?->phone);

        return $phone && in_array($this->status, [self::STATUS_CONFIRMED, self::STATUS_CHECKED_IN], true)
            ? "https://wa.me/{$phone}?text=".rawurlencode($this->ticketMessage())
            : null;
    }

    public function payments()
    {
        return $this->hasMany(BookingPayment::class);
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function refundedBy()
    {
        return $this->belongsTo(User::class, 'refunded_by');
    }

    public function kiosk()
    {
        return $this->belongsTo(Kiosk::class);
    }

    public function accessPoint()
    {
        return $this->belongsTo(AccessPoint::class);
    }

    // Services sold later to someone who already had a ticket are a booking of their own, without
    // tickets, that points at the booking with the ticket: see StaffBookingService::addServices().
    public function parentBooking()
    {
        return $this->belongsTo(self::class, 'parent_booking_id');
    }

    public function laterSales()
    {
        return $this->hasMany(self::class, 'parent_booking_id');
    }

    // Their money is returned first, by hand: closing this booking would make them useless.
    private function assertNoLaterSales(): void
    {
        $open = $this->laterSales()->whereIn('status', [self::STATUS_CONFIRMED, self::STATUS_CHECKED_IN])->pluck('booking_reference');

        if ($open->isNotEmpty()) {
            throw new SaleException('later_sales', replace: ['references' => $open->implode(', ')]);
        }
    }

    public function promoCode()
    {
        return $this->belongsTo(PromoCode::class);
    }

    public function gatewayLogs()
    {
        return $this->hasMany(PaymentGatewayLog::class)->latest();
    }

    // Bookings that take up seats: confirmed or checked in, plus pending ones still awaiting payment.
    public function scopeHoldingCapacity($query)
    {
        return $query->where(fn ($q) => $q->whereIn('status', [self::STATUS_CONFIRMED, self::STATUS_CHECKED_IN])
            ->orWhere(fn ($q) => $q->where('status', self::STATUS_PENDING)->where('payment_status', '!=', 'failed')));
    }

    // Only unpaid leftovers (abandoned or test bookings) may be deleted; anything that took
    // money is cancelled or refunded instead, so the financial trail survives.
    public function canBeDeleted(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_CANCELLED], true)
            && ! $this->payments()->exists()
            && ! $this->gatewayLogs()->exists();
    }

    public function getTotalPaidAttribute(): float
    {
        return (float) $this->payments()->sum('amount');
    }

    // What the gateways charge: the rental deposit stored at booking time, else the total.
    public function amountDueOnline(): float
    {
        return (float) ($this->online_amount_due ?? $this->total_price);
    }

    public function getBalanceDueAttribute(): float
    {
        return max(0, round((float) $this->total_price - $this->total_paid, 3));
    }

    public function refreshPaymentStatus(): void
    {
        $totalPaid = $this->total_paid;

        $status = match (true) {
            $totalPaid <= 0 => 'pending',
            $totalPaid >= (float) $this->total_price => 'paid',
            default => 'partial',
        };

        $this->update(['payment_status' => $status]);
    }

    // Records a payment (when an amount is given) before confirming the booking,
    // so admins can settle the balance due as part of the confirmation step.
    public function recordPaymentAndConfirm(array $paymentData): void
    {
        if ((float) ($paymentData['amount'] ?? 0) > 0) {
            $this->payments()->create([
                'payment_method' => $paymentData['payment_method'],
                'amount' => $paymentData['amount'],
                'reference' => $paymentData['reference'] ?? null,
                'notes' => $paymentData['notes'] ?? null,
                'recorded_by' => auth()->id(),
            ]);
        }

        $this->confirm();
    }

    // $notify = false confirms without emailing the customer (used when repairing
    // old bookings whose event may already be over). $channels: see sendConfirmationNotifications().
    public function confirm(bool $notify = true, ?array $channels = null)
    {
        $this->update([
            'status' => 'confirmed',
            'confirmed_at' => now(),
        ]);

        $this->applyConfirmationCounters();

        if ($notify) {
            $this->sendConfirmationNotifications($channels);
            // Here, not in sendConfirmationNotifications(): that also runs when a booking is moved.
            DB::afterCommit(fn () => rescue(fn () => SendBookingAlert::dispatchFor($this)));
        }
    }

    // Capacity counters and promo usage that a confirmation is responsible for.
    // Split out of confirm() so a booking that was flipped to "confirmed" by
    // editing its status directly (which skips all of this) can be brought back
    // in line without re-sending anything.
    public function applyConfirmationCounters(): void
    {
        $this->heldSlots()->each->increment('current_bookings', $this->quantity);
        $this->adjustTicketTypeSold(1);

        foreach ($this->extraServices as $service) {
            $service->increment('quantity_used', $service->pivot->quantity);
        }

        if ($this->promo_code_id) {
            app(PromoCodeService::class)->recordUsage($this);
        }
    }

    // Moves each ticket type's quantity_sold by its own attendee count, so a
    // mixed booking doesn't charge every ticket to its first (primary) type.
    // Bookings without attendee rows fall back to the primary type.
    protected function adjustTicketTypeSold(int $direction): void
    {
        $counts = $this->attendees()->whereNotNull('ticket_type_id')
            ->selectRaw('ticket_type_id, COUNT(*) as aggregate')
            ->groupBy('ticket_type_id')
            ->pluck('aggregate', 'ticket_type_id');

        if ($counts->isEmpty()) {
            $counts = collect([$this->ticket_type_id => $this->quantity])->filter();
        }

        foreach ($counts as $typeId => $count) {
            TicketType::whereKey($typeId)->increment('quantity_sold', $direction * $count);
        }
    }

    // $channels limits it to 'message' (WhatsApp / SMS) and/or 'email'; null sends every enabled one
    // (see getsTicketMessage()). $notice: what to say instead of "confirmed", when the booking was moved.
    public function sendConfirmationNotifications(?array $channels = null, ?string $notice = null): void
    {
        // Services sold later have no tickets of their own.
        if ($this->attendees->isEmpty()) {
            return;
        }

        // The jobs read it from the booking.
        $this->forceFill(['reschedule_notice' => $notice])->save();

        $email = in_array('email', $channels ?? ['email'], true);
        $message = $channels === null ? $this->getsTicketMessage() : in_array('message', $channels, true);

        // Staff asked for these and are waiting to hear how it went.
        foreach ($channels ?? [] as $channel) {
            $this->forceFill(["ticket_{$channel}_status" => self::SEND_SENDING])->save();
        }

        // Send booking confirmation to the primary attendee. A mail failure must
        // not undo the confirmation (the payment has already been taken).
        $primary = $this->attendees->first();
        if ($email && $notice === null && $primary && ! empty($primary->email)) {
            try {
                Mail::to($primary->email)->send(new BookingConfirmation($this));
            } catch (Exception $e) {
                Log::error('Booking confirmation email failed', [
                    'booking_id' => $this->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Ticket assets are generated asynchronously (see BookingAttendee::boot())
        // and may not be ready yet, so chain the generation jobs ahead of the send —
        // each generation step is a no-op if its asset already exists.
        $jobs = $this->attendees
            ->map(fn (BookingAttendee $attendee) => new GenerateAttendeeTicketAssets($attendee->id))
            ->when($email, fn ($jobs) => $jobs->push(new SendBookingTickets($this->id)))
            ->when($message, fn ($jobs) => $jobs->push(new SendTicketMessage($this->id)))
            ->all();

        $id = $this->id;
        DB::afterCommit(fn () => Bus::chain($jobs)->catch(static function () use ($id) {
            // A step broke before the send could report: whatever still waits did not go out.
            foreach (['message', 'email'] as $channel) {
                static::whereKey($id)->where("ticket_{$channel}_status", self::SEND_SENDING)->update(["ticket_{$channel}_status" => self::SEND_FAILED]);
            }
        })->dispatch());
    }

    // Customers of a source switched off in the Messaging settings rely on the email, so without one they still get the message.
    private function getsTicketMessage(): bool
    {
        $source = $this->source ?? 'online';

        return ! in_array($source, MessagingSettings::TICKET_MESSAGE_SOURCES, true)
            || in_array($source, MessagingSettings::ticketMessageSources(), true)
            || ! MessagingSettings::ticketEmailsEnabled()
            || blank($this->attendees->first()?->email);
    }

    // Only a send that staff asked for is followed; the others leave no trace here.
    public function recordTicketSend(string $channel, bool $sent): void
    {
        static::whereKey($this->id)->whereNotNull("ticket_{$channel}_status")
            ->update(["ticket_{$channel}_status" => $sent ? self::SEND_SENT : self::SEND_FAILED]);
    }

    // Send every attendee's PDF ticket and QR code in a single email to the
    // first attendee, instead of one email per attendee, to stay well under
    // the mail provider's message submission rate limit.
    public function sendAllTickets(): bool
    {
        $primary = $this->attendees->first();

        if (! $primary || empty($primary->email)) {
            return false;
        }

        try {
            Mail::to($primary->email)->send(new AllTickets($this));

            foreach ($this->attendees as $attendee) {
                $attendee->update([
                    'email_sent' => true,
                    'email_sent_at' => now(),
                ]);
            }

            return true;
        } catch (Exception $e) {
            Log::error('Ticket Email Send Failed', [
                'booking_id' => $this->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    // $source records why the booking was cancelled (customer | expired |
    // gateway | admin | error) — see isSystemCancelled().
    /**
     * Move the booking to another slot of the same event. Price, attendees and services stay;
     * capacity is checked under a lock like a new sale.
     *
     * @throws Exception when the booking is closed or the slot is missing, inactive or full
     */
    public function reschedule(int $timeSlotId): void
    {
        DB::transaction(function () use ($timeSlotId) {
            $booking = static::lockForUpdate()->findOrFail($this->id);

            if (! in_array($booking->status, [self::STATUS_PENDING, self::STATUS_CONFIRMED], true)) {
                throw new Exception(__('booking.reschedule.closed'));
            }

            if ($booking->isRental()) {
                throw new Exception(__('booking.reschedule.rental'));
            }

            if ($booking->parent_booking_id) {
                throw new Exception(__('booking.reschedule.later_sale'));
            }

            $slot = TimeSlot::where('event_id', $booking->event_id)->lockForUpdate()->find($timeSlotId);

            if (! $slot || $slot->id === $booking->time_slot_id || ! $slot->isAvailable($booking->quantity)) {
                throw new Exception(__('booking.reschedule.unavailable'));
            }

            foreach ($booking->attendees as $attendee) {
                if ($problems = $booking->event->admissionProblems($slot->date->format('Y-m-d'), $attendee->only(['gender', 'date_of_birth']))) {
                    throw new Exception($attendee->getFullName().': '.reset($problems));
                }
            }

            // Live capacity follows time_slot_id; only the denormalized counter needs moving.
            if ($booking->status === self::STATUS_CONFIRMED) {
                $booking->timeSlot->decrement('current_bookings', $booking->quantity);
                $slot->increment('current_bookings', $booking->quantity);
            }

            // How earlier sends went says nothing about the new time.
            $booking->forceFill([
                'time_slot_id' => $slot->id,
                'event_date' => $slot->date,
                'reschedule_notice' => null,
                'ticket_message_status' => null,
                'ticket_email_status' => null,
            ])->save();
            $booking->laterSales()->update(['time_slot_id' => $slot->id, 'event_date' => $slot->date]);

            $booking->rebuildTicketPdfs();
            $this->setRawAttributes($booking->getAttributes(), true);
            $this->unsetRelation('timeSlot');
        });
    }

    /** @throws SaleException while services sold later to its tickets are not refunded */
    public function cancel(?string $source = null)
    {
        $this->assertNoLaterSales();

        if ($this->status === 'confirmed') {
            $this->heldSlots()->each->decrement('current_bookings', $this->quantity);
            $this->adjustTicketTypeSold(-1);

            foreach ($this->extraServices as $service) {
                $service->decrement('quantity_used', $service->pivot->quantity);
            }
        }

        $this->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_source' => $source,
        ]);
    }

    // True when the system (not an admin) cancelled this online booking, so a
    // later "paid" report from the gateway means the customer genuinely completed
    // checkout and the booking should be revived. Only bookings cancelled since
    // cancellation_source was introduced carry a source; older cancellations have
    // none and are deliberately left alone.
    public function isSystemCancelled(): bool
    {
        return $this->status === 'cancelled'
            && in_array($this->cancellation_source, ['customer', 'expired', 'gateway'], true);
    }

    /**
     * False when it was refunded already: nobody should hand the money back twice.
     *
     * @throws SaleException while services sold later to its tickets are not refunded
     */
    public function refund(?string $reason = null): bool
    {
        return DB::transaction(function () use ($reason) {
            $booking = static::lockForUpdate()->findOrFail($this->id);
            $booking->assertNoLaterSales();

            if ($booking->status === self::STATUS_CONFIRMED) {
                $booking->heldSlots()->each->decrement('current_bookings', $booking->quantity);
                $booking->adjustTicketTypeSold(-1);

                foreach ($booking->extraServices as $service) {
                    $service->decrement('quantity_used', $service->pivot->quantity);
                }
            }

            // Refunded already: keep who did it and when, the collections report counts on it.
            $refunds = $booking->status !== self::STATUS_REFUNDED;
            if ($refunds) {
                $booking->update([
                    'status' => self::STATUS_REFUNDED,
                    'refunded_at' => now(),
                    'refunded_by' => auth()->id(),
                    'refund_reason' => $reason,
                ]);
            }

            $this->setRawAttributes($booking->getAttributes(), true);

            return $refunds;
        });
    }

    /**
     * Puts one name, phone and email right on every ticket of the booking.
     *
     * @param  array{first_name: string, last_name: string, phone: ?string, email: string}  $contact
     */
    public function correctContact(array $contact): void
    {
        DB::transaction(function () use ($contact) {
            $this->attendees()->get()->each->update($contact);
            $this->rebuildTicketPdfs();
        });
        $this->unsetRelation('attendees');
    }

    // The ticket PDF prints the time and the name: drop the old files and build new ones.
    private function rebuildTicketPdfs(): void
    {
        $this->attendees()->update(['pdf_path' => null]);
        $attendeeIds = $this->attendees()->pluck('id');
        DB::afterCommit(fn () => $attendeeIds->each(fn ($id) => GenerateAttendeeTicketAssets::dispatch($id)));
    }

    // Parses the stored user agent with matomo/device-detector into a display-ready
    // breakdown of device, OS, and client info, or a bot flag if the UA is a known bot.
    public function getDeviceInfo(): array
    {
        if (empty($this->user_agent)) {
            return ['available' => false];
        }

        $dd = new DeviceDetector($this->user_agent);
        $dd->parse();

        if ($dd->isBot()) {
            $bot = $dd->getBot() ?: [];

            return [
                'available' => true,
                'is_bot' => true,
                'bot_name' => $bot['name'] ?? null,
                'bot_category' => $bot['category'] ?? null,
                'bot_producer' => $bot['producer']['name'] ?? null,
            ];
        }

        $client = $dd->getClient() ?: [];
        $os = $dd->getOs() ?: [];

        return [
            'available' => true,
            'is_bot' => false,
            'device_type' => $dd->getDeviceName() ?: null,
            'brand' => $dd->getBrandName() ?: null,
            'model' => $dd->getModel() ?: null,
            'is_mobile' => $dd->isMobile(),
            'is_desktop' => $dd->isDesktop(),
            'client_type' => $client['type'] ?? null,
            'client_name' => $client['name'] ?? null,
            'client_version' => $client['version'] ?? null,
            'client_engine' => $client['engine'] ?? null,
            'client_engine_version' => $client['engine_version'] ?? null,
            'os_name' => $os['name'] ?? null,
            'os_version' => $os['version'] ?? null,
            'os_platform' => $os['platform'] ?? null,
        ];
    }

    // Staff may scan the summary QR below, a link that ends in the booking reference; other codes pass unchanged.
    public static function codeFromScan(string $scanned): string
    {
        return Str::after(trim($scanned), '/booking/success/');
    }

    // Base64-encoded PNG QR code that links to the public booking verification page.
    public function getSummaryQrCodeBase64(): string
    {
        $result = (new Builder(
            writer: new PngWriter,
            data: route('booking.success', $this->booking_reference),
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 220,
            margin: 8,
            roundBlockSizeMode: RoundBlockSizeMode::Margin
        ))->build();

        return 'data:image/png;base64,'.base64_encode($result->getString());
    }

    // Base64-encoded Code128 barcode of the booking reference, printed on each attendee ticket receipt.
    public function getBookingReferenceBarcodeBase64(): string
    {
        $barcode = (new BarcodeGeneratorPNG)->getBarcode(
            $this->booking_reference,
            BarcodeGenerator::TYPE_CODE_128,
            2,
            60
        );

        return 'data:image/png;base64,'.base64_encode($barcode);
    }

    // Base64-encoded ticket header artwork used as the summary PDF banner background.
    // Cached since this static file is read and re-encoded once per attendee
    // ticket (queued one job per attendee) plus once per summary PDF.
    public function getHeaderBackgroundBase64(): ?string
    {
        return Cache::remember('ticket_header_background_opaque_base64', now()->addDay(), function () {
            $path = storage_path('app/public/avatars/MasarTicket.png');

            if (! is_file($path)) {
                return null;
            }

            $image = @imagecreatefrompng($path);

            if (! $image) {
                return 'data:image/png;base64,'.base64_encode(file_get_contents($path));
            }

            // Flattened on white: mPDF splits an alpha channel pixel by pixel, which
            // took ~35MB per ticket and crashed 128MB queue workers.
            $opaque = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($opaque, 0, 0, imagecolorallocate($opaque, 255, 255, 255));
            imagecopy($opaque, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

            ob_start();
            imagepng($opaque);

            return 'data:image/png;base64,'.base64_encode(ob_get_clean());
        });
    }

    // Renders the booking summary PDF with mPDF and returns the raw PDF binary.
    public function generateSummaryPdf(): ?string
    {
        try {
            $booking = $this->load(['event', 'timeSlot', 'ticketType', 'attendees.ticketType', 'extraServices']);

            $html = view('bookings.summary-pdf', [
                'booking' => $booking,
                'qrCode' => $booking->getSummaryQrCodeBase64(),
                'headerBg' => $this->getHeaderBackgroundBase64(),
            ])->render();

            $mpdf = new Mpdf(array_merge([
                'mode' => 'utf-8',
                'format' => 'A4',
                'margin_left' => 12,
                'margin_right' => 12,
                'margin_top' => 12,
                'margin_bottom' => 15,
                'default_font' => 'almarai',
            ], MpdfAlmarai::config()));

            // mPDF's line-box layout code emits benign "Undefined array key"
            // PHP warnings for certain content combinations (e.g. list/dottab
            // markers) even though rendering completes successfully. Laravel
            // promotes uncaught warnings to ErrorException, which would abort
            // generation here, so they're suppressed around the mPDF calls.
            @$mpdf->WriteHTML($html);

            return @$mpdf->Output('booking-'.$this->booking_reference.'.pdf', Destination::STRING_RETURN);
        } catch (Exception $e) {
            Log::error('PDF Generation Failed', [
                'booking_id' => $this->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
