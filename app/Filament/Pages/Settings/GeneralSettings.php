<?php

namespace App\Filament\Pages\Settings;

use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Sms\SmsManager;
use App\Support\MessagingSettings;
use App\Support\PhoneNumber;
use App\Support\SmsText;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use WallaceMartinss\FilamentEvolution\Models\WhatsappInstance;
use WallaceMartinss\FilamentEvolution\Services\EvolutionClient;

class GeneralSettings extends Page implements HasForms
{
    use HasPageShield;
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.settings.general-settings';

    public ?array $data = [];

    public function getTitle(): string
    {
        return __('general_settings.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('general_settings.title');
    }

    public function mount(): void
    {
        if (blank(BookingSetting::get('sms_agent_token'))) {
            BookingSetting::set('sms_agent_token', Str::random(40));
        }

        $this->form->fill([
            'site_name_en' => BookingSetting::get('site_name_en', 'Bookings'),
            'site_name_ar' => BookingSetting::get('site_name_ar', 'الحجوزات'),
            'timezone' => BookingSetting::get('timezone', 'Asia/Muscat'),
            'time_format' => BookingSetting::get('time_format', '24'),
            'currency_code' => BookingSetting::get('currency_code', 'OMR'),
            'currency_symbol' => BookingSetting::get('currency_symbol', 'OMR'),
            'currency_icon' => BookingSetting::get('currency_icon'),

            'site_logo' => BookingSetting::get('site_logo'),
            'app_logo' => BookingSetting::get('app_logo'),
            'favicon' => BookingSetting::get('favicon'),
            'lucky_draw_applause' => BookingSetting::get('lucky_draw_applause'),
            'primary_color' => BookingSetting::get('primary_color', '#05602b'),
            'secondary_color' => BookingSetting::get('secondary_color', '#0da74c'),
            'panel_primary_color' => BookingSetting::get('panel_primary_color', '#16a34a'),

            'min_tickets_per_booking' => (string) BookingSetting::get('min_tickets_per_booking', 1),
            'max_tickets_per_booking' => (string) BookingSetting::get('max_tickets_per_booking', 10),
            'max_attendee_age_years' => (string) BookingSetting::get('max_attendee_age_years', 75),
            'pending_booking_expiry_minutes' => (string) BookingSetting::get('pending_booking_expiry_minutes', 15),

            'show_first_name' => (bool) BookingSetting::get('show_first_name', true),
            'show_last_name' => (bool) BookingSetting::get('show_last_name', true),
            'show_email' => (bool) BookingSetting::get('show_email', true),
            'show_phone' => (bool) BookingSetting::get('show_phone', true),
            'show_date_of_birth' => (bool) BookingSetting::get('show_date_of_birth', true),
            'show_gender' => (bool) BookingSetting::get('show_gender', true),
            'show_nationality' => (bool) BookingSetting::get('show_nationality', true),
            'show_identity_number' => (bool) BookingSetting::get('show_identity_number', true),
            'show_slot_end_time' => (bool) BookingSetting::get('show_slot_end_time', true),
            'show_free_label' => (bool) BookingSetting::get('show_free_label', true),
            'visa_reference_required' => BookingSetting::visaReferenceRequired(),

            'checkin_mode' => BookingSetting::get('checkin_mode', 'manual'),
            'checkin_show_event_progress' => filter_var(BookingSetting::get('checkin_show_event_progress', true), FILTER_VALIDATE_BOOL),
            'checkin_date_restriction_enabled' => (bool) BookingSetting::get('checkin_date_restriction_enabled', false),
            'checkin_date_restriction_mode' => BookingSetting::get('checkin_date_restriction_mode', 'block'),
            'checkin_date_grace_days' => (string) BookingSetting::get('checkin_date_grace_days', 0),

            'terms_en' => BookingSetting::get('terms_en', ''),
            'terms_ar' => BookingSetting::get('terms_ar', ''),
            'terms_url_en' => BookingSetting::get('terms_url_en', ''),
            'terms_url_ar' => BookingSetting::get('terms_url_ar', ''),

            'module_kiosk_enabled' => (bool) BookingSetting::get('module_kiosk_enabled', true),
            'module_extra_services_enabled' => (bool) BookingSetting::get('module_extra_services_enabled', true),
            'module_private_events_enabled' => (bool) BookingSetting::get('module_private_events_enabled', true),
            'module_promo_codes_enabled' => (bool) BookingSetting::get('module_promo_codes_enabled', true),
            'module_expenses_enabled' => (bool) BookingSetting::get('module_expenses_enabled', true),
            'module_commission_enabled' => (bool) BookingSetting::get('module_commission_enabled', true),
            'module_cms_enabled' => (bool) BookingSetting::get('module_cms_enabled', true),
            'module_pos_enabled' => (bool) BookingSetting::get('module_pos_enabled', true),
            'module_pos_shop_enabled' => (bool) BookingSetting::get('module_pos_shop_enabled', true),
            'admin_login_captcha_enabled' => filter_var(BookingSetting::get('admin_login_captcha_enabled', true), FILTER_VALIDATE_BOOL),
            'admin_2fa_required' => filter_var(BookingSetting::get('admin_2fa_required', false), FILTER_VALIDATE_BOOL),
            'admin_login_max_attempts' => (string) BookingSetting::get('admin_login_max_attempts', 5),
            'site_maintenance_enabled' => BookingSetting::isSiteInMaintenance(),
            'site_maintenance_message_en' => BookingSetting::get('site_maintenance_message_en', ''),
            'site_maintenance_message_ar' => BookingSetting::get('site_maintenance_message_ar', ''),
            'bookings_open' => filter_var(BookingSetting::get('bookings_open', true), FILTER_VALIDATE_BOOL),
            'bookings_closed_message_en' => BookingSetting::get('bookings_closed_message_en', ''),
            'bookings_closed_message_ar' => BookingSetting::get('bookings_closed_message_ar', ''),
            'module_games_enabled' => (bool) BookingSetting::get('module_games_enabled', true),

            'booking_type_tickets_enabled' => in_array(Event::BOOKING_TYPE_TICKETS, Event::enabledBookingTypes(), true),
            'booking_type_time_rental_enabled' => in_array(Event::BOOKING_TYPE_TIME_RENTAL, Event::enabledBookingTypes(), true),
            'rental_default_slot_minutes' => (string) Event::rentalDefaults()['rental_slot_minutes'],
            'rental_default_durations' => array_map('strval', Event::rentalDefaults()['rental_durations']),
            'rental_booking_horizon_days' => (string) Event::rentalBookingHorizonDays(),
            'rental_reminder_hours' => (string) Event::rentalReminderHours(),
            'rental_default_payment_mode' => Event::rentalDefaults()['rental_payment_mode'],
            'rental_default_deposit_type' => Event::rentalDefaults()['rental_deposit_type'],
            'rental_default_deposit_value' => (string) (0 + Event::rentalDefaults()['rental_deposit_value']),

            'whatsapp_enabled' => MessagingSettings::whatsappEnabled(),
            'whatsapp_instance_id' => MessagingSettings::whatsappInstanceId(),
            'otp_sms_fallback_enabled' => MessagingSettings::smsFallbackEnabled(),
            'sms_driver' => MessagingSettings::smsDriver() ?: null,
            'sms_phone_url' => BookingSetting::get('sms_phone_url', ''),
            'sms_agent_token' => BookingSetting::get('sms_agent_token', ''),
            'sms_tamimah_username' => BookingSetting::get('sms_tamimah_username', ''),
            'sms_tamimah_password' => '',
            'sms_tamimah_sender' => BookingSetting::get('sms_tamimah_sender', ''),
            'sms_tamimah_app_id' => BookingSetting::get('sms_tamimah_app_id', ''),
            'sms_tamimah_endpoint' => BookingSetting::get('sms_tamimah_endpoint', ''),
            'sms_tamimah_success_codes' => BookingSetting::get('sms_tamimah_success_codes', ''),
            'sms_tamimah_priority' => (string) BookingSetting::get('sms_tamimah_priority', 0),

            'social_facebook_url' => BookingSetting::get('social_facebook_url', ''),
            'social_instagram_url' => BookingSetting::get('social_instagram_url', ''),
            'social_x_url' => BookingSetting::get('social_x_url', ''),
            'social_linkedin_url' => BookingSetting::get('social_linkedin_url', ''),
            'social_youtube_url' => BookingSetting::get('social_youtube_url', ''),
            'social_tiktok_url' => BookingSetting::get('social_tiktok_url', ''),
            'social_whatsapp_url' => BookingSetting::get('social_whatsapp_url', ''),

            'seo_meta_description' => BookingSetting::get('seo_meta_description', ''),
            'seo_og_image' => BookingSetting::get('seo_og_image'),

            'google_tag_manager_id' => BookingSetting::get('google_tag_manager_id', ''),

            'success_page_back_url' => BookingSetting::get('success_page_back_url', ''),
            'success_page_message_en' => BookingSetting::get('success_page_message_en', ''),
            'success_page_message_ar' => BookingSetting::get('success_page_message_ar', ''),
            'success_page_message_color' => BookingSetting::get('success_page_message_color', 'blue'),

            // Left out for everyone else: form state is readable in the browser.
            ...(self::canManageBookingAlerts() ? [
                'booking_alerts_enabled' => MessagingSettings::bookingAlertsEnabled(),
                'booking_alert_sources' => MessagingSettings::bookingAlertSources(),
                'booking_alert_whatsapp' => MessagingSettings::bookingAlertRecipients('whatsapp'),
                'booking_alert_sms' => MessagingSettings::bookingAlertRecipients('sms'),
                'booking_alert_email' => MessagingSettings::bookingAlertRecipients('email'),
                'ticket_email_enabled' => MessagingSettings::ticketEmailsEnabled(),
                'ticket_message_enabled' => MessagingSettings::ticketMessagesEnabled(),
                'ticket_message_sources' => MessagingSettings::ticketMessageSources(),
                'ticket_sms_text_en' => BookingSetting::get('ticket_sms_text_en') ?: __('booking.ticket_sms', locale: 'en'),
                'ticket_sms_text_ar' => BookingSetting::get('ticket_sms_text_ar') ?: __('booking.ticket_sms', locale: 'ar'),
                'ticket_whatsapp_pdf_enabled' => MessagingSettings::whatsappTicketPdfsEnabled(),
            ] : []),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('settings')
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make(__('general_settings.tabs.general'))
                            ->icon('heroicon-o-identification')
                            ->schema([
                                Section::make(__('general_settings.sections.site_identity'))
                                    ->description(__('general_settings.sections.site_identity_desc'))
                                    ->schema([
                                        Grid::make(2)->schema([
                                            TextInput::make('site_name_en')
                                                ->label(__('general_settings.fields.site_name_en'))
                                                ->required()
                                                ->maxLength(255),

                                            TextInput::make('site_name_ar')
                                                ->label(__('general_settings.fields.site_name_ar'))
                                                ->required()
                                                ->maxLength(255),
                                        ]),
                                    ]),

                                Section::make(__('general_settings.sections.localization'))
                                    ->description(__('general_settings.sections.localization_desc'))
                                    ->schema([
                                        Grid::make(3)->schema([
                                            Select::make('timezone')
                                                ->label(__('general_settings.fields.timezone'))
                                                ->options(collect(\DateTimeZone::listIdentifiers())
                                                    ->mapWithKeys(fn ($tz) => [$tz => $tz]))
                                                ->searchable()
                                                ->required()
                                                ->native(false),

                                            Select::make('time_format')
                                                ->label(__('general_settings.fields.time_format'))
                                                ->options([
                                                    '24' => __('general_settings.fields.time_format_24'),
                                                    '12' => __('general_settings.fields.time_format_12'),
                                                ])
                                                ->required()
                                                ->native(false),

                                            Select::make('currency_code')
                                                ->label(__('general_settings.fields.currency_code'))
                                                ->options([
                                                    'OMR' => 'OMR — Omani Rial',
                                                    'USD' => 'USD — US Dollar',
                                                    'AED' => 'AED — UAE Dirham',
                                                    'SAR' => 'SAR — Saudi Riyal',
                                                    'QAR' => 'QAR — Qatari Riyal',
                                                    'KWD' => 'KWD — Kuwaiti Dinar',
                                                    'BHD' => 'BHD — Bahraini Dinar',
                                                    'EUR' => 'EUR — Euro',
                                                    'GBP' => 'GBP — British Pound',
                                                ])
                                                ->searchable()
                                                ->required()
                                                ->live()
                                                ->native(false)
                                                ->afterStateUpdated(fn ($state, $set) => $set('currency_symbol', $state)),

                                            TextInput::make('currency_symbol')
                                                ->label(__('general_settings.fields.currency_symbol'))
                                                ->required()
                                                ->maxLength(10),

                                        ]),

                                        FileUpload::make('currency_icon')
                                            ->label(__('general_settings.fields.currency_icon'))
                                            ->helperText(__('general_settings.fields.currency_icon_helper'))
                                            ->acceptedFileTypes(['image/svg+xml'])
                                            ->disk('public')
                                            ->directory('branding')
                                            ->visibility('public'),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.branding'))
                            ->icon('heroicon-o-paint-brush')
                            ->schema([
                                Section::make(__('general_settings.sections.logos'))
                                    ->description(__('general_settings.sections.logos_desc'))
                                    ->schema([
                                        Grid::make(3)->schema([
                                            FileUpload::make('site_logo')
                                                ->label(__('general_settings.fields.site_logo'))
                                                ->helperText(__('general_settings.fields.site_logo_helper'))
                                                ->image()
                                                ->disk('public')
                                                ->directory('branding')
                                                ->visibility('public'),

                                            FileUpload::make('app_logo')
                                                ->label(__('general_settings.fields.app_logo'))
                                                ->helperText(__('general_settings.fields.app_logo_helper'))
                                                ->image()
                                                ->disk('public')
                                                ->directory('branding')
                                                ->visibility('public'),

                                            FileUpload::make('favicon')
                                                ->label(__('general_settings.fields.favicon'))
                                                ->helperText(__('general_settings.fields.favicon_helper'))
                                                ->image()
                                                ->disk('public')
                                                ->directory('branding')
                                                ->visibility('public'),
                                        ]),
                                    ]),

                                Section::make(__('general_settings.sections.lucky_draw'))
                                    ->schema([
                                        FileUpload::make('lucky_draw_applause')
                                            ->label(__('general_settings.fields.lucky_draw_applause'))
                                            ->helperText(__('general_settings.fields.lucky_draw_applause_helper'))
                                            ->acceptedFileTypes(['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/ogg', 'audio/mp4', 'audio/x-m4a', 'audio/aac'])
                                            ->maxSize(10240)
                                            ->disk('public')
                                            ->directory('branding')
                                            ->visibility('public'),
                                    ]),

                                Section::make(__('general_settings.sections.colors'))
                                    ->description(__('general_settings.sections.colors_desc'))
                                    ->schema([
                                        Grid::make(3)->schema([
                                            ColorPicker::make('primary_color')
                                                ->label(__('general_settings.fields.primary_color'))
                                                ->helperText(__('general_settings.fields.primary_color_helper')),

                                            ColorPicker::make('secondary_color')
                                                ->label(__('general_settings.fields.secondary_color'))
                                                ->helperText(__('general_settings.fields.secondary_color_helper')),

                                            ColorPicker::make('panel_primary_color')
                                                ->label(__('general_settings.fields.panel_primary_color'))
                                                ->helperText(__('general_settings.fields.panel_primary_color_helper')),
                                        ]),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.booking_rules'))
                            ->icon('heroicon-o-ticket')
                            ->schema([
                                Section::make(__('general_settings.sections.booking_rules'))
                                    ->schema([
                                        Grid::make(2)->schema([
                                            TextInput::make('min_tickets_per_booking')
                                                ->label(__('general_settings.fields.min_tickets_per_booking'))
                                                ->numeric()
                                                ->minValue(1)
                                                ->required(),

                                            TextInput::make('max_tickets_per_booking')
                                                ->label(__('general_settings.fields.max_tickets_per_booking'))
                                                ->numeric()
                                                ->minValue(1)
                                                ->maxValue(1000)
                                                ->required(),

                                            TextInput::make('max_attendee_age_years')
                                                ->label(__('general_settings.fields.max_attendee_age_years'))
                                                ->numeric()
                                                ->minValue(1)
                                                ->maxValue(120)
                                                ->required(),

                                            TextInput::make('pending_booking_expiry_minutes')
                                                ->label(__('general_settings.fields.pending_booking_expiry_minutes'))
                                                ->helperText(__('general_settings.fields.pending_booking_expiry_minutes_helper'))
                                                ->numeric()
                                                ->minValue(1)
                                                ->required(),
                                        ]),

                                        Toggle::make('show_slot_end_time')
                                            ->label(__('general_settings.fields.show_slot_end_time'))
                                            ->helperText(__('general_settings.fields.show_slot_end_time_helper')),

                                        Toggle::make('show_free_label')
                                            ->label(__('general_settings.fields.show_free_label'))
                                            ->helperText(__('general_settings.fields.show_free_label_helper')),

                                        Toggle::make('visa_reference_required')
                                            ->label(__('general_settings.fields.visa_reference_required'))
                                            ->helperText(__('general_settings.fields.visa_reference_required_helper')),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.check_in'))
                            ->icon('heroicon-o-qr-code')
                            ->schema([
                                Section::make(__('general_settings.sections.check_in_display'))
                                    ->schema([
                                        Select::make('checkin_mode')
                                            ->label(__('general_settings.fields.checkin_mode'))
                                            ->helperText(__('general_settings.fields.checkin_mode_helper'))
                                            ->options([
                                                'manual' => __('general_settings.fields.checkin_mode_manual'),
                                                'auto' => __('general_settings.fields.checkin_mode_auto'),
                                            ])
                                            ->native(false)
                                            ->required(),

                                        Toggle::make('checkin_show_event_progress')
                                            ->label(__('general_settings.fields.checkin_show_event_progress'))
                                            ->helperText(__('general_settings.fields.checkin_show_event_progress_helper')),
                                    ]),

                                Section::make(__('general_settings.sections.check_in'))
                                    ->description(__('general_settings.sections.check_in_desc'))
                                    ->schema([
                                        Toggle::make('checkin_date_restriction_enabled')
                                            ->label(__('general_settings.fields.checkin_date_restriction_enabled'))
                                            ->helperText(__('general_settings.fields.checkin_date_restriction_enabled_helper'))
                                            ->live(),

                                        Grid::make(2)
                                            ->schema([
                                                Select::make('checkin_date_restriction_mode')
                                                    ->label(__('general_settings.fields.checkin_date_restriction_mode'))
                                                    ->helperText(__('general_settings.fields.checkin_date_restriction_mode_helper'))
                                                    ->options([
                                                        'block' => __('general_settings.fields.checkin_date_restriction_mode_block'),
                                                        'warn' => __('general_settings.fields.checkin_date_restriction_mode_warn'),
                                                    ])
                                                    ->native(false)
                                                    ->required(),

                                                TextInput::make('checkin_date_grace_days')
                                                    ->label(__('general_settings.fields.checkin_date_grace_days'))
                                                    ->helperText(__('general_settings.fields.checkin_date_grace_days_helper'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->maxValue(30)
                                                    ->required(),
                                            ])
                                            ->visible(fn (Get $get) => (bool) $get('checkin_date_restriction_enabled')),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.attendee_fields'))
                            ->icon('heroicon-o-user-circle')
                            ->schema([
                                Section::make(__('general_settings.sections.attendee_fields'))
                                    ->description(__('general_settings.sections.attendee_fields_desc'))
                                    ->schema([
                                        Grid::make(3)->schema([
                                            Toggle::make('show_first_name')
                                                ->label(__('general_settings.fields.show_first_name')),

                                            Toggle::make('show_last_name')
                                                ->label(__('general_settings.fields.show_last_name')),

                                            Toggle::make('show_email')
                                                ->label(__('general_settings.fields.show_email')),

                                            Toggle::make('show_phone')
                                                ->label(__('general_settings.fields.show_phone')),

                                            Toggle::make('show_date_of_birth')
                                                ->label(__('general_settings.fields.show_date_of_birth')),

                                            Toggle::make('show_gender')
                                                ->label(__('general_settings.fields.show_gender')),

                                            Toggle::make('show_nationality')
                                                ->label(__('general_settings.fields.show_nationality')),

                                            Toggle::make('show_identity_number')
                                                ->label(__('general_settings.fields.show_identity_number')),
                                        ]),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.terms'))
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Section::make(__('general_settings.fields.terms_en'))
                                    ->schema([
                                        RichEditor::make('terms_en')
                                            ->label('')
                                            ->fileAttachmentsDisk('public'),
                                    ]),

                                Section::make(__('general_settings.fields.terms_ar'))
                                    ->schema([
                                        RichEditor::make('terms_ar')
                                            ->label('')
                                            ->fileAttachmentsDisk('public'),
                                    ]),

                                Section::make(__('general_settings.sections.terms_url'))
                                    ->description(__('general_settings.sections.terms_url_desc'))
                                    ->schema([
                                        Grid::make(2)->schema([
                                            TextInput::make('terms_url_en')
                                                ->label(__('general_settings.fields.terms_url_en'))
                                                ->url()
                                                ->maxLength(255),

                                            TextInput::make('terms_url_ar')
                                                ->label(__('general_settings.fields.terms_url_ar'))
                                                ->url()
                                                ->maxLength(255),
                                        ]),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.modules'))
                            ->icon('heroicon-o-squares-2x2')
                            ->schema([
                                Section::make(__('general_settings.sections.modules'))
                                    ->description(__('general_settings.sections.modules_desc'))
                                    ->schema([
                                        Toggle::make('module_kiosk_enabled')
                                            ->label(__('general_settings.fields.module_kiosk_enabled'))
                                            ->helperText(__('general_settings.fields.module_kiosk_enabled_helper')),

                                        Toggle::make('module_extra_services_enabled')
                                            ->label(__('general_settings.fields.module_extra_services_enabled'))
                                            ->helperText(__('general_settings.fields.module_extra_services_enabled_helper')),

                                        Toggle::make('module_private_events_enabled')
                                            ->label(__('general_settings.fields.module_private_events_enabled'))
                                            ->helperText(__('general_settings.fields.module_private_events_enabled_helper')),

                                        Toggle::make('module_promo_codes_enabled')
                                            ->label(__('general_settings.fields.module_promo_codes_enabled'))
                                            ->helperText(__('general_settings.fields.module_promo_codes_enabled_helper')),

                                        Toggle::make('module_expenses_enabled')
                                            ->label(__('general_settings.fields.module_expenses_enabled'))
                                            ->helperText(__('general_settings.fields.module_expenses_enabled_helper')),

                                        Toggle::make('module_commission_enabled')
                                            ->label(__('general_settings.fields.module_commission_enabled'))
                                            ->helperText(__('general_settings.fields.module_commission_enabled_helper')),

                                        Toggle::make('module_cms_enabled')
                                            ->label(__('general_settings.fields.module_cms_enabled'))
                                            ->helperText(__('general_settings.fields.module_cms_enabled_helper')),

                                        Toggle::make('module_pos_enabled')
                                            ->label(__('general_settings.fields.module_pos_enabled'))
                                            ->helperText(__('general_settings.fields.module_pos_enabled_helper')),

                                        Toggle::make('module_pos_shop_enabled')
                                            ->label(__('general_settings.fields.module_pos_shop_enabled'))
                                            ->helperText(__('general_settings.fields.module_pos_shop_enabled_helper')),

                                        Toggle::make('module_games_enabled')
                                            ->label(__('general_settings.fields.module_games_enabled'))
                                            ->helperText(__('general_settings.fields.module_games_enabled_helper')),
                                    ]),

                                Section::make(__('general_settings.sections.booking_types'))
                                    ->description(__('general_settings.sections.booking_types_desc'))
                                    ->schema([
                                        Toggle::make('booking_type_tickets_enabled')
                                            ->label(__('general_settings.fields.booking_type_tickets_enabled')),

                                        Toggle::make('booking_type_time_rental_enabled')
                                            ->label(__('general_settings.fields.booking_type_time_rental_enabled'))
                                            ->helperText(__('general_settings.fields.booking_type_time_rental_enabled_helper'))
                                            ->live(),

                                        Grid::make(2)
                                            ->visible(fn (Get $get) => (bool) $get('booking_type_time_rental_enabled'))
                                            ->schema([
                                                Select::make('rental_default_slot_minutes')
                                                    ->label(__('general_settings.fields.rental_default_slot_minutes'))
                                                    ->options(self::minuteOptions([30, 60, 90, 120]))
                                                    ->required(),

                                                TextInput::make('rental_booking_horizon_days')
                                                    ->label(__('general_settings.fields.rental_booking_horizon_days'))
                                                    ->numeric()->integer()->minValue(1)->maxValue(365)->required(),

                                                TextInput::make('rental_reminder_hours')
                                                    ->label(__('general_settings.fields.rental_reminder_hours'))
                                                    ->helperText(__('general_settings.fields.rental_reminder_hours_helper'))
                                                    ->numeric()->integer()->minValue(0)->maxValue(48)->required(),

                                                CheckboxList::make('rental_default_durations')
                                                    ->label(__('general_settings.fields.rental_default_durations'))
                                                    ->options(self::minuteOptions([30, 60, 90, 120, 180]))
                                                    ->columns(5)->required()->columnSpanFull(),

                                                Radio::make('rental_default_payment_mode')
                                                    ->label(__('general_settings.fields.rental_default_payment_mode'))
                                                    ->options([
                                                        Event::RENTAL_PAYMENT_DEPOSIT => __('general_settings.options.rental_payment_deposit'),
                                                        Event::RENTAL_PAYMENT_FULL => __('general_settings.options.rental_payment_full'),
                                                    ])->required()->live(),

                                                Radio::make('rental_default_deposit_type')
                                                    ->label(__('general_settings.fields.rental_default_deposit_type'))
                                                    ->options([
                                                        'percent' => __('general_settings.options.deposit_percent'),
                                                        'fixed' => __('general_settings.options.deposit_fixed'),
                                                    ])
                                                    ->visible(fn (Get $get) => $get('rental_default_payment_mode') === Event::RENTAL_PAYMENT_DEPOSIT),

                                                TextInput::make('rental_default_deposit_value')
                                                    ->label(__('general_settings.fields.rental_default_deposit_value'))
                                                    ->numeric()->rule('gt:0')
                                                    ->visible(fn (Get $get) => $get('rental_default_payment_mode') === Event::RENTAL_PAYMENT_DEPOSIT),
                                            ]),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.social_media'))
                            ->icon('heroicon-o-share')
                            ->schema([
                                Section::make(__('general_settings.sections.social_media'))
                                    ->description(__('general_settings.sections.social_media_desc'))
                                    ->schema([
                                        Grid::make(2)->schema([
                                            TextInput::make('social_facebook_url')
                                                ->label(__('general_settings.fields.social_facebook_url'))
                                                ->url()
                                                ->maxLength(255),

                                            TextInput::make('social_instagram_url')
                                                ->label(__('general_settings.fields.social_instagram_url'))
                                                ->url()
                                                ->maxLength(255),

                                            TextInput::make('social_x_url')
                                                ->label(__('general_settings.fields.social_x_url'))
                                                ->url()
                                                ->maxLength(255),

                                            TextInput::make('social_linkedin_url')
                                                ->label(__('general_settings.fields.social_linkedin_url'))
                                                ->url()
                                                ->maxLength(255),

                                            TextInput::make('social_youtube_url')
                                                ->label(__('general_settings.fields.social_youtube_url'))
                                                ->url()
                                                ->maxLength(255),

                                            TextInput::make('social_tiktok_url')
                                                ->label(__('general_settings.fields.social_tiktok_url'))
                                                ->url()
                                                ->maxLength(255),

                                            TextInput::make('social_whatsapp_url')
                                                ->label(__('general_settings.fields.social_whatsapp_url'))
                                                ->helperText(__('general_settings.fields.social_whatsapp_url_helper'))
                                                ->url()
                                                ->maxLength(255),
                                        ]),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.success_page'))
                            ->icon('heroicon-o-check-circle')
                            ->schema([
                                Section::make(__('general_settings.sections.success_page_link'))
                                    ->description(__('general_settings.sections.success_page_link_desc'))
                                    ->schema([
                                        TextInput::make('success_page_back_url')
                                            ->label(__('general_settings.fields.success_page_back_url'))
                                            ->helperText(__('general_settings.fields.success_page_back_url_helper'))
                                            ->url()
                                            ->maxLength(255),
                                    ]),

                                Section::make(__('general_settings.sections.success_page_message'))
                                    ->description(__('general_settings.sections.success_page_message_desc'))
                                    ->schema([
                                        Grid::make(2)->schema([
                                            Textarea::make('success_page_message_en')
                                                ->label(__('general_settings.fields.success_page_message_en'))
                                                ->maxLength(500)
                                                ->rows(3),

                                            Textarea::make('success_page_message_ar')
                                                ->label(__('general_settings.fields.success_page_message_ar'))
                                                ->maxLength(500)
                                                ->rows(3),
                                        ]),

                                        Select::make('success_page_message_color')
                                            ->label(__('general_settings.fields.success_page_message_color'))
                                            ->options([
                                                'gray' => __('general_settings.fields.color_gray'),
                                                'blue' => __('general_settings.fields.color_blue'),
                                                'green' => __('general_settings.fields.color_green'),
                                                'red' => __('general_settings.fields.color_red'),
                                                'yellow' => __('general_settings.fields.color_yellow'),
                                                'purple' => __('general_settings.fields.color_purple'),
                                            ])
                                            ->native(false)
                                            ->required(),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.seo'))
                            ->icon('heroicon-o-magnifying-glass')
                            ->schema([
                                Section::make(__('general_settings.sections.seo'))
                                    ->description(__('general_settings.sections.seo_desc'))
                                    ->schema([
                                        Textarea::make('seo_meta_description')
                                            ->label(__('general_settings.fields.seo_meta_description'))
                                            ->helperText(__('general_settings.fields.seo_meta_description_helper'))
                                            ->maxLength(300)
                                            ->rows(3),

                                        FileUpload::make('seo_og_image')
                                            ->label(__('general_settings.fields.seo_og_image'))
                                            ->helperText(__('general_settings.fields.seo_og_image_helper'))
                                            ->image()
                                            ->disk('public')
                                            ->directory('branding')
                                            ->visibility('public'),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.messaging'))
                            ->icon('heroicon-o-chat-bubble-left-right')
                            ->schema([
                                Section::make(__('general_settings.sections.whatsapp'))
                                    ->description(__('general_settings.sections.whatsapp_desc'))
                                    ->schema([
                                        Toggle::make('whatsapp_enabled')
                                            ->label(__('general_settings.fields.whatsapp_enabled'))
                                            ->helperText(fn () => $this->evolutionConfigured()
                                                ? __('general_settings.fields.whatsapp_enabled_helper')
                                                : __('general_settings.fields.whatsapp_not_configured'))
                                            ->live(),

                                        Select::make('whatsapp_instance_id')
                                            ->label(__('general_settings.fields.whatsapp_instance_id'))
                                            ->helperText(__('general_settings.fields.whatsapp_instance_id_helper'))
                                            ->options(fn () => rescue(fn () => WhatsappInstance::query()->pluck('name', 'id')->all(), [], false))
                                            ->visible(fn (Get $get) => (bool) $get('whatsapp_enabled'))
                                            ->native(false),
                                    ]),

                                Section::make(__('general_settings.sections.sms'))
                                    ->description(__('general_settings.sections.sms_desc'))
                                    ->schema([
                                        Toggle::make('otp_sms_fallback_enabled')
                                            ->label(__('general_settings.fields.otp_sms_fallback_enabled'))
                                            ->helperText(__('general_settings.fields.otp_sms_fallback_enabled_helper'))
                                            ->live(),

                                        Select::make('sms_driver')
                                            ->label(__('general_settings.fields.sms_driver'))
                                            ->options(SmsManager::driverOptions())
                                            ->visible(fn (Get $get) => (bool) $get('otp_sms_fallback_enabled'))
                                            ->required(fn (Get $get) => (bool) $get('otp_sms_fallback_enabled'))
                                            ->live()
                                            ->native(false),

                                        TextInput::make('sms_phone_url')
                                            ->label(__('general_settings.fields.sms_phone_url'))
                                            ->helperText(__('general_settings.fields.sms_phone_url_helper'))
                                            ->placeholder('http://192.168.1.50:8080')
                                            ->visible(fn (Get $get) => $get('otp_sms_fallback_enabled') && in_array($get('sms_driver'), [SmsManager::PHONE, SmsManager::PHONE_AGENT], true))
                                            ->required()
                                            ->url()
                                            ->maxLength(255)
                                            ->extraInputAttributes(['dir' => 'ltr']),

                                        TextInput::make('sms_agent_token')
                                            ->label(__('general_settings.fields.sms_agent_token'))
                                            ->helperText(fn () => __('general_settings.fields.sms_agent_token_helper', [
                                                'seen' => SmsManager::agentSeenAt()?->diffForHumans() ?? __('general_settings.fields.sms_agent_never_seen'),
                                            ]))
                                            ->visible(fn (Get $get) => $get('otp_sms_fallback_enabled') && $get('sms_driver') === SmsManager::PHONE_AGENT)
                                            ->password()
                                            ->revealable()
                                            ->readOnly()
                                            ->dehydrated(false)
                                            ->suffixAction(Action::make('regenerateSmsAgentToken')
                                                ->label(__('general_settings.fields.sms_agent_token_regenerate'))
                                                ->icon('heroicon-o-arrow-path')
                                                ->requiresConfirmation()
                                                ->modalDescription(__('general_settings.fields.sms_agent_token_regenerate_confirm'))
                                                ->action(function (Set $set): void {
                                                    BookingSetting::set('sms_agent_token', $token = Str::random(40));
                                                    $set('sms_agent_token', $token);
                                                })),

                                        Grid::make(2)
                                            ->visible(fn (Get $get) => $get('otp_sms_fallback_enabled') && $get('sms_driver') === SmsManager::TAMIMAH)
                                            ->schema([
                                                TextInput::make('sms_tamimah_username')
                                                    ->label(__('general_settings.fields.sms_tamimah_username'))
                                                    ->maxLength(100),

                                                TextInput::make('sms_tamimah_password')
                                                    ->label(__('general_settings.fields.sms_tamimah_password'))
                                                    ->helperText(__('general_settings.fields.sms_tamimah_password_helper'))
                                                    ->password()
                                                    ->revealable()
                                                    ->maxLength(100),

                                                TextInput::make('sms_tamimah_sender')
                                                    ->label(__('general_settings.fields.sms_tamimah_sender'))
                                                    ->maxLength(20),

                                                TextInput::make('sms_tamimah_app_id')
                                                    ->label(__('general_settings.fields.sms_tamimah_app_id'))
                                                    ->maxLength(100),

                                                TextInput::make('sms_tamimah_endpoint')
                                                    ->label(__('general_settings.fields.sms_tamimah_endpoint'))
                                                    ->url()
                                                    ->maxLength(255),

                                                TextInput::make('sms_tamimah_success_codes')
                                                    ->label(__('general_settings.fields.sms_tamimah_success_codes'))
                                                    ->helperText(__('general_settings.fields.sms_tamimah_success_codes_helper'))
                                                    ->maxLength(100),

                                                TextInput::make('sms_tamimah_priority')
                                                    ->label(__('general_settings.fields.sms_tamimah_priority'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->maxValue(9),
                                            ]),
                                    ]),

                                Section::make(__('general_settings.sections.booking_alerts'))
                                    ->description(__('general_settings.sections.booking_alerts_desc'))
                                    ->visible(fn () => self::canManageBookingAlerts())
                                    ->schema([
                                        Toggle::make('booking_alerts_enabled')
                                            ->label(__('general_settings.fields.booking_alerts_enabled'))
                                            ->live(),

                                        // Hidden with CSS, so switching alerts off keeps the saved lists.
                                        Grid::make(1)
                                            ->extraAttributes(fn (Get $get) => $get('booking_alerts_enabled') ? [] : ['style' => 'display: none'])
                                            ->schema([
                                                TagsInput::make('booking_alert_whatsapp')
                                                    ->label(__('general_settings.fields.booking_alert_whatsapp'))
                                                    ->helperText(__('general_settings.fields.booking_alert_whatsapp_helper'))
                                                    ->placeholder('9XXXXXXX')
                                                    ->nestedRecursiveRules([self::phoneRule()]),
                                                TagsInput::make('booking_alert_sms')
                                                    ->label(__('general_settings.fields.booking_alert_sms'))
                                                    ->helperText(__('general_settings.fields.booking_alert_sms_helper'))
                                                    ->placeholder('9XXXXXXX')
                                                    ->nestedRecursiveRules([self::phoneRule()]),
                                                TagsInput::make('booking_alert_email')
                                                    ->label(__('general_settings.fields.booking_alert_email'))
                                                    ->placeholder('name@example.com')
                                                    ->nestedRecursiveRules(['email']),
                                                CheckboxList::make('booking_alert_sources')
                                                    ->label(__('general_settings.fields.booking_alert_sources'))
                                                    ->options(collect(MessagingSettings::ALERT_SOURCES)
                                                        ->mapWithKeys(fn (string $source) => [$source => __("booking.options.source.{$source}")])->all())
                                                    ->columns(4),
                                            ]),
                                    ]),

                                Section::make(__('general_settings.sections.customer_tickets'))
                                    ->description(__('general_settings.sections.customer_tickets_desc'))
                                    ->visible(fn () => self::canManageBookingAlerts())
                                    ->schema([
                                        Toggle::make('ticket_email_enabled')
                                            ->label(__('general_settings.fields.ticket_email_enabled')),
                                        Toggle::make('ticket_message_enabled')
                                            ->label(__('general_settings.fields.ticket_message_enabled'))
                                            ->helperText(__('general_settings.fields.ticket_message_enabled_helper')),
                                        CheckboxList::make('ticket_message_sources')
                                            ->label(__('general_settings.fields.ticket_message_sources'))
                                            ->helperText(__('general_settings.fields.ticket_message_sources_helper'))
                                            ->options(collect(MessagingSettings::TICKET_MESSAGE_SOURCES)
                                                ->mapWithKeys(fn (string $source) => [$source => __("booking.options.source.{$source}")])->all())
                                            ->columns(3),
                                        $this->ticketSmsField('en'),
                                        $this->ticketSmsField('ar'),
                                        Toggle::make('ticket_whatsapp_pdf_enabled')
                                            ->label(__('general_settings.fields.ticket_whatsapp_pdf_enabled'))
                                            ->helperText(__('general_settings.fields.ticket_whatsapp_pdf_enabled_helper')),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.site_status'))
                            ->icon('heroicon-o-signal')
                            ->schema([
                                Section::make(__('general_settings.sections.maintenance'))
                                    ->description(__('general_settings.sections.maintenance_desc'))
                                    ->schema([
                                        Toggle::make('site_maintenance_enabled')
                                            ->label(__('general_settings.fields.site_maintenance_enabled'))
                                            ->helperText(__('general_settings.fields.site_maintenance_enabled_helper'))
                                            ->live(),
                                        Grid::make(2)
                                            ->visible(fn (Get $get) => (bool) $get('site_maintenance_enabled'))
                                            ->schema([
                                                Textarea::make('site_maintenance_message_en')
                                                    ->label(__('general_settings.fields.message_en'))
                                                    ->placeholder(__('errors.503.description', [], 'en'))
                                                    ->maxLength(500),
                                                Textarea::make('site_maintenance_message_ar')
                                                    ->label(__('general_settings.fields.message_ar'))
                                                    ->placeholder(__('errors.503.description', [], 'ar'))
                                                    ->maxLength(500)
                                                    ->extraInputAttributes(['dir' => 'rtl']),
                                            ]),
                                    ]),

                                Section::make(__('general_settings.sections.bookings_availability'))
                                    ->description(__('general_settings.sections.bookings_availability_desc'))
                                    ->schema([
                                        Toggle::make('bookings_open')
                                            ->label(__('general_settings.fields.bookings_open'))
                                            ->helperText(__('general_settings.fields.bookings_open_helper'))
                                            ->live(),
                                        Grid::make(2)
                                            ->visible(fn (Get $get) => ! $get('bookings_open'))
                                            ->schema([
                                                Textarea::make('bookings_closed_message_en')
                                                    ->label(__('general_settings.fields.message_en'))
                                                    ->placeholder(__('general_settings.bookings_closed_default', [], 'en'))
                                                    ->maxLength(500),
                                                Textarea::make('bookings_closed_message_ar')
                                                    ->label(__('general_settings.fields.message_ar'))
                                                    ->placeholder(__('general_settings.bookings_closed_default', [], 'ar'))
                                                    ->maxLength(500)
                                                    ->extraInputAttributes(['dir' => 'rtl']),
                                            ]),
                                    ]),

                                Section::make(__('general_settings.sections.admin_login'))
                                    ->description(__('general_settings.sections.admin_login_desc'))
                                    ->schema([
                                        Toggle::make('admin_login_captcha_enabled')
                                            ->label(__('general_settings.fields.admin_login_captcha_enabled'))
                                            ->helperText(__('general_settings.fields.admin_login_captcha_enabled_helper')),
                                        Toggle::make('admin_2fa_required')
                                            ->label(__('general_settings.fields.admin_2fa_required'))
                                            ->helperText(__('general_settings.fields.admin_2fa_required_helper')),
                                        TextInput::make('admin_login_max_attempts')
                                            ->label(__('general_settings.fields.admin_login_max_attempts'))
                                            ->helperText(__('general_settings.fields.admin_login_max_attempts_helper'))
                                            ->numeric()
                                            ->integer()
                                            ->minValue(1)
                                            ->maxValue(100)
                                            ->required(),
                                    ]),
                            ]),

                        Tab::make(__('general_settings.tabs.integrations'))
                            ->icon('heroicon-o-puzzle-piece')
                            ->schema([
                                Section::make(__('general_settings.sections.google_tag_manager'))
                                    ->description(__('general_settings.sections.google_tag_manager_desc'))
                                    ->schema([
                                        TextInput::make('google_tag_manager_id')
                                            ->label(__('general_settings.fields.google_tag_manager_id'))
                                            ->helperText(__('general_settings.fields.google_tag_manager_id_helper'))
                                            ->regex('/^GTM-[A-Za-z0-9]+$/')
                                            ->maxLength(20)
                                            ->placeholder('GTM-XXXXXXX')
                                            ->extraInputAttributes(['dir' => 'ltr']),
                                    ]),
                            ]),
                    ])
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    private function ticketSmsField(string $locale): Textarea
    {
        return Textarea::make("ticket_sms_text_{$locale}")
            ->label(__("general_settings.fields.ticket_sms_text_{$locale}"))
            ->hint(__('general_settings.fields.ticket_sms_text_hint'))
            ->helperText(fn (?string $state) => $this->ticketSmsCount($locale, $state))
            ->live(debounce: 400)
            ->rows(4)
            ->maxLength(500)
            ->extraInputAttributes(['dir' => $locale === 'ar' ? 'rtl' : 'ltr'])
            // Without the link the customer never gets to the tickets. Blank goes back to the built-in text.
            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                if (filled($value) && ! str_contains((string) $value, ':link')) {
                    $fail(__('general_settings.fields.ticket_sms_text_needs_link'));
                }
            });
    }

    /** What the text costs, filled in with the latest confirmed booking. */
    private function ticketSmsCount(string $locale, ?string $template): string
    {
        $booking = once(fn () => Booking::with(['event', 'timeSlot', 'timeSlots'])->where('status', Booking::STATUS_CONFIRMED)->latest('id')->first());
        $text = $booking?->ticketSms($locale, $template) ?? (string) $template;

        return __('general_settings.fields.ticket_sms_text_count', [...SmsText::measure($text), 'example' => $text]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('testMessage')
                ->label(__('general_settings.notifications.test_message'))
                ->icon('heroicon-o-paper-airplane')
                ->color('gray')
                ->schema([
                    TextInput::make('phone')
                        ->label(__('general_settings.notifications.test_phone'))
                        ->placeholder('9XXXXXXX')
                        ->required()
                        ->maxLength(20),
                ])
                ->action(function (array $data, CustomerMessenger $messenger): void {
                    $result = $messenger->send($data['phone'], __('general_settings.notifications.test_text', [
                        'site' => BookingSetting::get('site_name_'.app()->getLocale(), config('app.name')),
                    ]), 'test');

                    $notification = Notification::make();

                    match (true) {
                        ! $result->ok => $notification->danger()->title(__('general_settings.notifications.test_failed', ['error' => $result->error])),
                        $result->queuedLogId !== null => $notification->info()->title(__('general_settings.notifications.test_queued')),
                        default => $notification->success()->title(__('general_settings.notifications.test_sent', ['channel' => $result->demo ? 'SMS (demo)' : strtoupper((string) $result->channel)])),
                    };

                    $notification->send();
                }),
        ];
    }

    /** Whether EVOLUTION_URL / EVOLUTION_API_KEY are set; the WhatsApp switch is useless without them. */
    protected function evolutionConfigured(): bool
    {
        return (bool) rescue(fn () => app(EvolutionClient::class)->isConfigured(), false, false);
    }

    public function save(): void
    {
        $state = $this->form->getState();

        foreach ([
            'site_name_en',
            'site_name_ar',
            'timezone',
            'time_format',
            'currency_code',
            'currency_symbol',
            'currency_icon',
            'site_logo',
            'app_logo',
            'favicon',
            'lucky_draw_applause',
            'primary_color',
            'secondary_color',
            'panel_primary_color',
            'min_tickets_per_booking',
            'max_tickets_per_booking',
            'max_attendee_age_years',
            'pending_booking_expiry_minutes',
            'checkin_mode',
            'checkin_date_restriction_mode',
            'checkin_date_grace_days',
            'terms_en',
            'terms_ar',
            'terms_url_en',
            'terms_url_ar',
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
            'whatsapp_instance_id',
            'admin_login_max_attempts',
            'site_maintenance_message_en',
            'site_maintenance_message_ar',
            'bookings_closed_message_en',
            'bookings_closed_message_ar',
        ] as $key) {
            BookingSetting::set($key, (string) ($state[$key] ?? ''));
        }

        // Hidden gateway fields are not in the state: switching gateway keeps the other one's details.
        foreach ([
            'sms_driver',
            'sms_phone_url',
            'sms_tamimah_username',
            'sms_tamimah_sender',
            'sms_tamimah_app_id',
            'sms_tamimah_endpoint',
            'sms_tamimah_success_codes',
            'sms_tamimah_priority',
        ] as $key) {
            if (array_key_exists($key, $state)) {
                BookingSetting::set($key, (string) $state[$key]);
            }
        }

        // Rental defaults keep their saved value when the rental section is hidden (type turned off).
        foreach ([
            'rental_default_slot_minutes',
            'rental_booking_horizon_days',
            'rental_reminder_hours',
            'rental_default_payment_mode',
            'rental_default_deposit_type',
            'rental_default_deposit_value',
        ] as $key) {
            if (filled($state[$key] ?? null)) {
                BookingSetting::set($key, (string) $state[$key]);
            }
        }
        if (! empty($state['rental_default_durations'])) {
            BookingSetting::set('rental_default_durations', json_encode(array_map('intval', array_values($state['rental_default_durations']))));
        }

        // A blank password field keeps the saved one; a new one is stored encrypted.
        if (filled($state['sms_tamimah_password'] ?? null)) {
            BookingSetting::set('sms_tamimah_password', MessagingSettings::encryptSecret((string) $state['sms_tamimah_password']));
            $this->data['sms_tamimah_password'] = '';
        }

        foreach ([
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
            'checkin_show_event_progress',
            'checkin_date_restriction_enabled',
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
            'booking_type_tickets_enabled',
            'booking_type_time_rental_enabled',
            'admin_login_captcha_enabled',
            'admin_2fa_required',
            'site_maintenance_enabled',
            'bookings_open',
            'whatsapp_enabled',
            'otp_sms_fallback_enabled',
        ] as $key) {
            BookingSetting::set($key, ! empty($state[$key]) ? 'true' : 'false');
        }

        if (self::canManageBookingAlerts()) {
            foreach (['booking_alerts_enabled', 'ticket_email_enabled', 'ticket_message_enabled', 'ticket_whatsapp_pdf_enabled'] as $key) {
                BookingSetting::set($key, ! empty($state[$key]) ? 'true' : 'false');
            }
            foreach (['ticket_sms_text_en', 'ticket_sms_text_ar'] as $key) {
                BookingSetting::set($key, trim((string) ($state[$key] ?? '')));
            }
            foreach (['booking_alert_whatsapp', 'booking_alert_sms'] as $key) {
                $state[$key] = array_map(PhoneNumber::normalize(...), $state[$key] ?? []);
            }
            foreach (['booking_alert_whatsapp', 'booking_alert_sms', 'booking_alert_email', 'booking_alert_sources', 'ticket_message_sources'] as $key) {
                BookingSetting::set($key, json_encode(array_values(array_unique($state[$key] ?? []))));
            }
        }

        BookingSetting::clearCache();

        Notification::make()
            ->title(__('general_settings.notifications.updated'))
            ->success()
            ->send();
    }

    /** Booking alerts and ticket sending are the super admin's alone, whoever else may open this page. */
    private static function canManageBookingAlerts(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    private static function phoneRule(): \Closure
    {
        return fn () => function (string $attribute, mixed $value, \Closure $fail): void {
            if (PhoneNumber::normalize((string) $value) === null) {
                $fail(__('general_settings.fields.booking_alert_phone_invalid', ['number' => $value]));
            }
        };
    }

    // [60 => '60 min', …] for the rental slot length / duration pickers.
    private static function minuteOptions(array $minutes): array
    {
        return collect($minutes)->mapWithKeys(fn (int $m) => [(string) $m => __('general_settings.options.minutes', ['count' => $m])])->all();
    }
}
