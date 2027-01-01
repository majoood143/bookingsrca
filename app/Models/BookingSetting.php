<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class BookingSetting extends Model
{
    use LogsActivity;

    protected $fillable = ['key', 'value', 'type', 'description'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['key', 'value', 'type', 'description'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    // Gateway credentials and tokens: never shown back (API) or written to the activity log.
    public static function isSecretKey(string $key): bool
    {
        return (bool) preg_match('/(secret|password|_token$|working_key|resource_key|access_code)/', $key);
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        if (! self::isSecretKey((string) $this->key)) {
            return;
        }

        $properties = $activity->properties->toArray();
        foreach (['attributes', 'old'] as $side) {
            if (filled($properties[$side]['value'] ?? null)) {
                $properties[$side]['value'] = '********';
            }
        }
        $activity->properties = collect($properties);
    }

    /**
     * Get a setting value by key with caching
     */
    public static function get(string $key, $default = null)
    {
        // Memoized: the cache is a database table here, and one page reads the same setting many times.
        return Cache::memo()->remember("booking_setting_{$key}", 3600, function () use ($key, $default) {
            $setting = self::where('key', $key)->first();

            if (! $setting) {
                return $default;
            }

            return match ($setting->type) {
                'number' => (int) $setting->value,
                'boolean' => filter_var($setting->value, FILTER_VALIDATE_BOOLEAN),
                default => $setting->value,
            };
        });
    }

    /**
     * Set a setting value
     */
    public static function set(string $key, $value): void
    {
        self::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );

        Cache::memo()->forget("booking_setting_{$key}");
    }

    /**
     * The currency symbol/code to display alongside amounts (e.g. "OMR").
     */
    /**
     * The admin's text for the current language (key_en / key_ar), or null when blank.
     */
    public static function localized(string $key): ?string
    {
        $value = self::get($key.'_'.(app()->getLocale() === 'ar' ? 'ar' : 'en'));

        return filled($value) ? (string) $value : null;
    }

    public static function isSiteInMaintenance(): bool
    {
        return filter_var(self::get('site_maintenance_enabled', false), FILTER_VALIDATE_BOOL);
    }

    /**
     * Why customers can't book right now (web + kiosk), or null when bookings are open.
     */
    public static function bookingsClosedMessage(): ?string
    {
        if (filter_var(self::get('bookings_open', true), FILTER_VALIDATE_BOOL)) {
            return null;
        }

        return self::localized('bookings_closed_message') ?? __('general_settings.bookings_closed_default');
    }

    /**
     * Whether staff must type the Visa receipt number to finish an access point sale.
     */
    public static function visaReferenceRequired(): bool
    {
        return filter_var(self::get('visa_reference_required', true), FILTER_VALIDATE_BOOL);
    }

    public static function currencySymbol(): string
    {
        return (string) self::get('currency_symbol', 'OMR');
    }

    /**
     * Whether times should be displayed in 12-hour (with AM/PM) rather than
     * 24-hour format. Applies to every time display across the admin panel,
     * reports/exports, online booking, and kiosk/signage screens.
     */
    public static function is12HourTime(): bool
    {
        return self::get('time_format', '24') === '12';
    }

    /**
     * The Carbon/date() format string matching the configured time format.
     */
    public static function timeFormat(): string
    {
        return self::is12HourTime() ? 'g:i A' : 'H:i';
    }

    /**
     * Format a time value for display using the configured time format.
     * Accepts anything Carbon::parse() understands (Carbon instance, string, etc).
     */
    public static function formatTime($time): string
    {
        if (! $time) {
            return '';
        }

        return Carbon::parse($time)->format(self::timeFormat());
    }

    /**
     * Base64 data URI of the uploaded currency SVG icon, or null if none is
     * configured. Embedding as a data URI (rather than linking the storage
     * URL) means it renders the same whether the caller is a browser page,
     * an email client, or a PDF engine (mPDF/browsershot) with no network
     * access back to this app.
     */
    public static function currencyIconDataUri(): ?string
    {
        $path = self::get('currency_icon', '');

        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return 'data:image/svg+xml;base64,'.base64_encode(Storage::disk('public')->get($path));
    }

    /**
     * The gateways enabled for online checkout, falling back to the legacy
     * single active_gateway value for installs that haven't saved the
     * payment gateways settings page since the multi-gateway option was
     * introduced. Shared by every online-payment flow (event booking, POS
     * shop checkout) so they all read the same admin-configured gateway list.
     */
    public static function enabledGateways(): array
    {
        $stored = self::get('enabled_gateways');
        $decoded = $stored ? json_decode($stored, true) : null;

        if (is_array($decoded) && ! empty($decoded)) {
            return array_values($decoded);
        }

        return [(string) self::get('active_gateway', 'free')];
    }

    public static function clearCache(): void
    {
        foreach (self::getCacheKeys() as $key) {
            Cache::memo()->forget("booking_setting_{$key}");
        }
    }

    private static function getCacheKeys(): array
    {
        return [
            'max_tickets_per_booking',
            'min_tickets_per_booking',
            'show_first_name',
            'show_last_name',
            'show_email',
            'show_phone',
            'show_date_of_birth',
            'show_gender',
            'show_nationality',
            'show_identity_number',
            'show_slot_end_time',
            'show_free_label',
            'visa_reference_required',
            'checkin_mode',
            'checkin_show_event_progress',
            'checkin_date_restriction_enabled',
            'checkin_date_restriction_mode',
            'checkin_date_grace_days',
            'max_attendee_age_years',
            'terms_en',
            'terms_ar',
            'terms_url_en',
            'terms_url_ar',
            'enabled_gateways',
            'pending_booking_expiry_minutes',
            'site_name_en',
            'site_name_ar',
            'site_logo',
            'primary_color',
            'secondary_color',
            'timezone',
            'time_format',
            'currency_code',
            'currency_symbol',
            'currency_icon',
            'app_logo',
            'favicon',
            'panel_primary_color',
            'module_kiosk_enabled',
            'module_extra_services_enabled',
            'module_private_events_enabled',
            'module_promo_codes_enabled',
            'module_expenses_enabled',
            'module_commission_enabled',
            'module_cms_enabled',
            'module_pos_enabled',
            'module_pos_shop_enabled',
            'module_games_enabled',
            'admin_login_captcha_enabled',
            'admin_login_max_attempts',
            'admin_2fa_required',
            'site_maintenance_enabled',
            'site_maintenance_message_en',
            'site_maintenance_message_ar',
            'bookings_open',
            'bookings_closed_message_en',
            'bookings_closed_message_ar',
            'whatsapp_enabled',
            'whatsapp_instance_id',
            'otp_sms_fallback_enabled',
            'sms_driver',
            'sms_phone_url',
            'sms_agent_token',
            'sms_tamimah_username',
            'sms_tamimah_password',
            'sms_tamimah_sender',
            'sms_tamimah_app_id',
            'sms_tamimah_endpoint',
            'sms_tamimah_success_codes',
            'sms_tamimah_priority',
            'booking_alerts_enabled',
            'booking_alert_sources',
            'booking_alert_whatsapp',
            'booking_alert_sms',
            'booking_alert_email',
            'ticket_email_enabled',
            'ticket_message_enabled',
            'ticket_message_sources',
            'ticket_sms_text_en',
            'ticket_sms_text_ar',
            'ticket_whatsapp_pdf_enabled',
            'pos_vat_registration_number',
            'pos_discount_approval_threshold',
            'pos_shift_variance_tolerance',
            'social_facebook_url',
            'social_instagram_url',
            'social_x_url',
            'social_linkedin_url',
            'social_youtube_url',
            'social_tiktok_url',
            'social_whatsapp_url',
            'seo_meta_description',
            'seo_og_image',
            'google_tag_manager_id',
            'success_page_back_url',
            'success_page_message_en',
            'success_page_message_ar',
            'success_page_message_color',
        ];
    }
}
