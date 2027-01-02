<?php

namespace App\Models;

use App\Jobs\GenerateAttendeeTicketAssets;
use App\Mail\IndividualTicket;
use App\Support\MpdfAlmarai;
use App\Support\PhoneNumber;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Exception;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Picqer\Barcode\BarcodeGenerator;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class BookingAttendee extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'booking_id',
        'ticket_type_id',  // Add this
        'ticket_price',    // Add this
        'first_name',
        'last_name',
        'email',
        'phone',
        'date_of_birth',
        'gender',
        'nationality',
        'identity_number',
        'passport_number',
        'identity_card_path',
        'passport_path',
        'ticket_number',
        'qr_code',
        'pdf_path',
        'email_sent',
        'email_sent_at',
        'checked_in',
        'checked_in_at',
    ];

    // The form may not ask for a name, and the columns are not nullable.
    protected $attributes = [
        'first_name' => '',
        'last_name' => '',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'ticket_price' => 'decimal:3',  // Add this
        'email_sent' => 'boolean',
        'email_sent_at' => 'datetime',
        'checked_in' => 'boolean',
        'checked_in_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['booking_id', 'ticket_type_id', 'first_name', 'last_name', 'email', 'phone', 'checked_in'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($attendee) {
            if (empty($attendee->ticket_number)) {
                $attendee->ticket_number = 'TKT-'.strtoupper(Str::random(10));
            }
        });

        static::created(function ($attendee) {
            // QR/PDF generation is slow (mPDF Arabic shaping in particular) and was
            // previously blocking the booking request — and the DB row locks it
            // holds — until it finished. Push it to the queue instead.
            GenerateAttendeeTicketAssets::dispatch($attendee->id)->afterCommit();
        });

        // Keeps the entry log true however checked_in is written: checked in means at least one entry.
        static::saved(function ($attendee) {
            if ($attendee->checked_in && ($attendee->wasRecentlyCreated || $attendee->wasChanged('checked_in'))) {
                if (! $attendee->entries()->exists()) {
                    $attendee->entries()->create(['entered_at' => $attendee->checked_in_at ?? now()]);
                }
            } elseif ($attendee->wasChanged('checked_in')) {
                $attendee->entries()->delete();
            }
        });
    }

    // Tickets whose entries count in totals: not cancelled, refunded or pending bookings.
    public function scopeCountedInEntries($query)
    {
        return $query->whereHas('booking', fn ($q) => $q->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN]));
    }

    // Relationships
    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function entries()
    {
        return $this->hasMany(TicketEntry::class);
    }

    // Add this relationship
    public function ticketType()
    {
        return $this->belongsTo(TicketType::class);
    }

    // Saved with its country code however it was typed or sold; what cannot be read stays as typed.
    public function setPhoneAttribute(?string $phone): void
    {
        $this->attributes['phone'] = PhoneNumber::normalize($phone) ?? $phone;
    }

    public function setFirstNameAttribute(?string $name): void
    {
        $this->attributes['first_name'] = (string) $name;
    }

    public function setLastNameAttribute(?string $name): void
    {
        $this->attributes['last_name'] = (string) $name;
    }

    // Helper methods
    public function getFullName()
    {
        return trim($this->first_name.' '.$this->last_name) ?: __('booking_attendee.fields.guest');
    }

    // Code128 of the ticket number for the thermal ticket, drawn at its printed size: 2 printer dots per bar.
    // shortcut: 378 dots wide, too wide for 58 mm paper; print only the QR there if that paper is ever used.
    public function getBarcodeBase64(): string
    {
        return 'data:image/png;base64,'.base64_encode(
            (new BarcodeGeneratorPNG)->getBarcode($this->ticket_number, BarcodeGenerator::TYPE_CODE_128, 2, 90)
        );
    }

    // Generate individual QR code
    public function generateQrCode()
    {
        try {
            // $qrData = json_encode([
            //     'ticket_number' => $this->ticket_number,
            //     'booking_ref' => $this->booking->booking_reference,
            //     'attendee' => $this->getFullName(),
            //     'event' => $this->booking->event->getTranslation('title', 'en'),
            //     'date' => $this->booking->event_date->format('Y-m-d'),
            //     'time' => $this->booking->timeSlot->getTimeRange(),
            // ]);

            // Per ticket, not per booking: a gate must tell a family's tickets apart.
            $qrData = $this->ticket_number;

            // $result = Builder::create()
            //     ->writer(new PngWriter())
            //     ->data($qrData)
            //     ->encoding(new Encoding('UTF-8'))
            //     ->errorCorrectionLevel(ErrorCorrectionLevel::Low)
            //     ->size(300)
            //     ->margin(10)
            //     ->roundBlockSizeMode(RoundBlockSizeMode::Margin)
            //     ->build();

            $result = (new Builder(
                writer: new PngWriter,
                data: $qrData,
                encoding: new Encoding('UTF-8'),
                errorCorrectionLevel: ErrorCorrectionLevel::Low,
                size: 300,
                margin: 10,
                roundBlockSizeMode: RoundBlockSizeMode::Margin
            ))->build();

            $qrCodePath = 'qr-codes/'.$this->ticket_number.'.png';
            Storage::disk('public')->put($qrCodePath, $result->getString());

            $this->update(['qr_code' => $qrCodePath]);

            return true;
        } catch (Exception $e) {
            Log::error('QR Code Generation Failed', [
                'attendee_id' => $this->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function getQrCodeUrl(): ?string
    {
        return $this->qr_code ? asset('storage/'.$this->qr_code) : null;
    }

    // Base64-encoded QR code image, used so mPDF can embed it without filesystem path lookups.
    public function getQrCodeBase64(): ?string
    {
        if (! $this->qr_code || ! Storage::disk('public')->exists($this->qr_code)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode(Storage::disk('public')->get($this->qr_code));
    }

    // Generate individual PDF ticket
    public function generatePdfTicket()
    {
        try {
            $locale = app()->getLocale();

            $html = view('tickets.individual', [
                'attendee' => $this,
                'booking' => $this->booking,
                'qrCode' => $this->getQrCodeBase64(),
                'headerBg' => $this->booking->getHeaderBackgroundBase64(),
                'locale' => $locale,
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

            if ($locale === 'ar') {
                MpdfAlmarai::applyArabicSettings($mpdf);
            }

            $mpdf->WriteHTML($html);

            $pdfPath = 'tickets/'.$this->ticket_number.'.pdf';
            Storage::disk('public')->put($pdfPath, $mpdf->Output($pdfPath, Destination::STRING_RETURN));

            $this->update(['pdf_path' => $pdfPath]);

            return true;
        } catch (Exception $e) {
            Log::error('PDF Generation Failed', [
                'attendee_id' => $this->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function getPdfUrl()
    {
        return $this->pdf_path ? asset('storage/'.$this->pdf_path) : null;
    }

    // Identity card / passport scans live on the private "local" disk (unlike
    // the public QR code and PDF ticket above) since they're sensitive personal
    // documents — never expose a direct asset() URL for these.
    public function hasIdentityCardUpload(): bool
    {
        return filled($this->identity_card_path) && Storage::disk('local')->exists($this->identity_card_path);
    }

    public function hasPassportUpload(): bool
    {
        return filled($this->passport_path) && Storage::disk('local')->exists($this->passport_path);
    }

    // Send individual ticket email
    // public function sendTicketEmail()
    // {
    //     try {
    //         Mail::to($this->email)->send(new \App\Mail\IndividualTicket($this));

    //         $this->update([
    //             'email_sent' => true,
    //             'email_sent_at' => now(),
    //         ]);

    //         return true;
    //     } catch (\Exception $e) {
    //         Log::error('Email Send Failed', [
    //             'attendee_id' => $this->id,
    //             'error' => $e->getMessage()
    //         ]);
    //         return false;
    //     }
    // }

    public function sendTicketEmail()
    {
        if (empty($this->email)) {
            return false;
        }

        try {
            Mail::to($this->email)->send(new IndividualTicket($this));

            $this->update([
                'email_sent' => true,
                'email_sent_at' => now(),
            ]);

            return true;
        } catch (Exception $e) {
            Log::error('Email Send Failed', [
                'attendee_id' => $this->id,
                'email' => $this->email,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    public function resendTicketEmail(): bool
    {
        return $this->sendTicketEmail();
    }

    // Admits this ticket once more and logs it, or returns why not ('limit_reached'
    // or 'too_soon'). The row lock stops two gates admitting the same ticket at once.
    public function enter(int $waitMinutes = 0): ?string
    {
        return DB::transaction(function () use ($waitMinutes) {
            $attendee = static::lockForUpdate()->findOrFail($this->id);
            $limit = $attendee->booking->event->entries_per_ticket;

            if ($limit > 0 && $attendee->entries()->count() >= $limit) {
                return 'limit_reached';
            }

            if ($waitMinutes > 0 && $attendee->entries()->where('entered_at', '>', now()->subMinutes($waitMinutes))->exists()) {
                return 'too_soon';
            }

            $attendee->entries()->create(['entered_at' => now()]);

            if (! $attendee->checked_in) {
                $attendee->checkIn();
            }

            return null;
        });
    }

    // Check in attendee
    public function checkIn()
    {
        $this->update([
            'checked_in' => true,
            'checked_in_at' => now(),
        ]);
    }

    // Bidirectional check-in state, used by the scan-based check-in page's toggle
    // switches. checkIn() above stays one-way for the existing attendee-list modal.
    // Undoing removes the latest entry; a ticket with earlier ones stays checked in.
    public function setCheckedIn(bool $state): void
    {
        if (! $state && $this->entries()->count() > 1) {
            $this->entries()->latest('id')->first()->delete();

            return;
        }

        $this->update([
            'checked_in' => $state,
            'checked_in_at' => $state ? now() : null,
        ]);
    }
}
