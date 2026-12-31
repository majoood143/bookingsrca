<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EventResource\Pages\CreateEvent;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Filament\Resources\EventResource\Pages\ListEventActivities;
use App\Filament\Resources\EventResource\Pages\ListEvents;
use App\Filament\Resources\EventResource\Pages\ViewEvent;
use App\Filament\Resources\EventResource\RelationManagers;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\EventFieldVisibilitySetting;
use App\Models\ExtraService;
use App\Models\PromoCode;
use App\Models\TicketType;
use App\Services\CommissionService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventResource extends Resource
{
    protected static ?string $model = Event::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return __('event.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('event.navigation.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('event.navigation.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('event_tabs')
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make(__('event.tabs.general'))
                            ->icon('heroicon-o-identification')
                            ->schema([
                                Section::make(__('event.sections.information'))
                                    ->description(__('event.sections.information_desc'))
                                    ->schema([
                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('title.en')
                                                    ->label(__('event.fields.title_en'))
                                                    ->required()
                                                    ->maxLength(255)
                                                    ->live(onBlur: true)
                                                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                                                        if (! $get('slug')) {
                                                            $set('slug', Str::slug($state));
                                                        }
                                                    }),

                                                TextInput::make('title.ar')
                                                    ->label(__('event.fields.title_ar'))
                                                    ->required()
                                                    ->maxLength(255),
                                            ]),

                                        TextInput::make('slug')
                                            ->required()
                                            ->unique(ignoreRecord: true)
                                            ->maxLength(255)
                                            ->helperText(__('event.fields.slug_helper')),

                                        Grid::make(2)
                                            ->schema([
                                                Textarea::make('description.en')
                                                    ->label(__('event.fields.description_en'))
                                                    ->required()
                                                    ->rows(4)
                                                    ->columnSpanFull(),

                                                Textarea::make('description.ar')
                                                    ->label(__('event.fields.description_ar'))
                                                    ->required()
                                                    ->rows(4)
                                                    ->columnSpanFull(),
                                            ]),

                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('organizer.en')
                                                    ->label(__('event.fields.organizer_en'))
                                                    ->required()
                                                    ->maxLength(255)
                                                    ->placeholder(__('event.placeholders.organizer_en')),

                                                TextInput::make('organizer.ar')
                                                    ->label(__('event.fields.organizer_ar'))
                                                    ->required()
                                                    ->maxLength(255)
                                                    ->placeholder(__('event.placeholders.organizer_ar')),
                                            ]),

                                        TextInput::make('organizer_phone')
                                            ->label(__('event.fields.organizer_phone'))
                                            ->tel()
                                            ->maxLength(50)
                                            ->placeholder('+968 1234 5678')
                                            ->helperText(__('event.fields.organizer_phone_helper')),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),
                            ]),

                        Tab::make(__('event.tabs.location_schedule'))
                            ->icon('heroicon-o-map-pin')
                            ->schema([
                                Section::make(__('event.sections.location_schedule'))
                                    ->description(__('event.sections.location_desc'))
                                    ->schema([
                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('location.en')
                                                    ->label(__('event.fields.location_en'))
                                                    ->required()
                                                    ->maxLength(255)
                                                    ->placeholder(__('event.placeholders.location_en')),

                                                TextInput::make('location.ar')
                                                    ->label(__('event.fields.location_ar'))
                                                    ->required()
                                                    ->maxLength(255)
                                                    ->placeholder(__('event.placeholders.location_ar')),
                                            ]),

                                        TextInput::make('location_link')
                                            ->label(__('event.fields.location_link'))
                                            ->url()
                                            ->maxLength(255)
                                            ->prefixIcon('heroicon-o-map')
                                            ->placeholder('https://maps.google.com/...')
                                            ->helperText(__('event.fields.location_link_helper')),

                                        Grid::make(3)
                                            ->schema([
                                                DatePicker::make('start_date')
                                                    ->label(__('event.fields.start_date'))
                                                    ->required()
                                                    ->native(false)
                                                    ->displayFormat('Y-m-d')
                                                    ->default(now())
                                                    ->live(),

                                                DatePicker::make('end_date')
                                                    ->label(__('event.fields.end_date'))
                                                    ->required()
                                                    ->native(false)
                                                    ->displayFormat('Y-m-d')
                                                    ->after('start_date')
                                                    ->default(now()->addDays(1))
                                                    ->live(),

                                                TextInput::make('max_attendees')
                                                    ->label(__('event.fields.max_attendees'))
                                                    ->required()
                                                    ->numeric()
                                                    ->default(100)
                                                    ->minValue(1)
                                                    ->suffix(__('event.suffix.people'))
                                                    ->helperText(__('event.fields.max_attendees_helper')),
                                            ]),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),

                                Section::make(__('event.sections.special_days'))
                                    ->description(__('event.sections.special_days_desc'))
                                    ->schema([
                                        Repeater::make('special_days')
                                            ->hiddenLabel()
                                            ->schema([
                                                // Kept across saves: ticket types point at a custom day by it.
                                                Hidden::make('id'),

                                                Select::make('type')
                                                    ->label(__('event.fields.special_day_type'))
                                                    ->options(fn () => collect(Event::SPECIAL_DAY_TYPES)
                                                        ->map(fn (array $type, string $key) => $type['icon'].' '.__("event.special_days.types.{$key}"))->all())
                                                    ->default('females')
                                                    ->required()
                                                    ->native(false)
                                                    ->live(),

                                                // The event's own days, so a day outside it or listed twice can't be saved.
                                                Select::make('dates')
                                                    ->label(__('event.fields.special_day_dates'))
                                                    ->options(fn (Get $get) => self::dayOptions($get('../../start_date'), $get('../../end_date')))
                                                    ->multiple()
                                                    ->required()
                                                    ->disableOptionsWhenSelectedInSiblingRepeaterItems(),

                                                Grid::make(2)
                                                    ->visible(fn (Get $get) => $get('type') === 'custom')
                                                    ->columnSpanFull()
                                                    ->schema([
                                                        TextInput::make('name.en')->label(__('event.fields.special_day_name_en'))->required()->maxLength(40),
                                                        TextInput::make('name.ar')->label(__('event.fields.special_day_name_ar'))->required()->maxLength(40),
                                                        TextInput::make('icon')->label(__('event.fields.special_day_icon'))->placeholder('⭐')->maxLength(12),
                                                        ColorPicker::make('color')->label(__('event.fields.special_day_color'))
                                                            ->default(Event::SPECIAL_DAY_TYPES['custom']['color'])
                                                            ->regex('/^#[0-9a-f]{6}$/i'),
                                                    ]),

                                                Textarea::make('note.en')->label(__('event.fields.special_day_note_en'))
                                                    ->placeholder(fn (Get $get) => self::specialDayNote($get('type'), 'en'))->rows(2)->maxLength(300),
                                                Textarea::make('note.ar')->label(__('event.fields.special_day_note_ar'))
                                                    ->placeholder(fn (Get $get) => self::specialDayNote($get('type'), 'ar'))->rows(2)->maxLength(300),

                                                // A court is booked by one person for players we don't know, so these don't apply there.
                                                Fieldset::make(__('event.admission.heading'))
                                                    ->visible(fn (Get $get) => $get('../../booking_type') !== Event::BOOKING_TYPE_TIME_RENTAL)
                                                    ->columnSpanFull()
                                                    ->columns(2)
                                                    ->schema([
                                                        Select::make('gender')
                                                            ->label(__('event.admission.gender'))
                                                            ->helperText(__('event.admission.gender_helper'))
                                                            ->placeholder(__('event.admission.everyone'))
                                                            ->options(['female' => __('event.admission.females'), 'male' => __('event.admission.males')])
                                                            ->native(false)
                                                            ->live(),
                                                        TextInput::make('gender_free_under')
                                                            ->label(__('event.admission.free_under'))
                                                            ->helperText(__('event.admission.free_under_helper'))
                                                            ->integer()->minValue(1)->maxValue(120)
                                                            ->visible(fn (Get $get) => filled($get('gender'))),
                                                        TextInput::make('min_age')->label(__('event.admission.min_age_label'))
                                                            ->integer()->minValue(1)->maxValue(120)->columnStart(1),
                                                        TextInput::make('max_age')->label(__('event.admission.max_age_label'))
                                                            ->helperText(__('event.admission.age_helper'))
                                                            ->integer()->minValue(fn (Get $get) => (int) $get('min_age') ?: 1)->maxValue(120),
                                                    ]),
                                            ])
                                            ->columns(2)
                                            ->defaultItems(0)
                                            ->reorderable(false)
                                            ->addActionLabel(__('event.fields.special_day_add')),

                                        Toggle::make('show_day_filter')
                                            ->label(__('event.fields.show_day_filter'))
                                            ->helperText(__('event.fields.show_day_filter_helper'))
                                            ->default(true),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),

                                Section::make(__('event.sections.booking_type'))
                                    ->description(__('event.sections.booking_type_desc'))
                                    ->schema([
                                        Radio::make('booking_type')
                                            ->label(__('event.fields.booking_type'))
                                            ->options(fn (?Event $record) => self::bookingTypeOptions($record))
                                            ->default(Event::BOOKING_TYPE_TICKETS)
                                            ->required()
                                            ->inline()
                                            ->live()
                                            ->disabled(fn (?Event $record) => (bool) $record?->hasUpcomingBookings())
                                            ->helperText(fn (?Event $record) => $record?->hasUpcomingBookings() ? __('event.fields.booking_type_locked') : null),

                                        Grid::make(3)
                                            ->visible(fn (Get $get) => $get('booking_type') === Event::BOOKING_TYPE_TIME_RENTAL)
                                            ->schema([
                                                Select::make('rental_slot_minutes')
                                                    ->label(__('event.fields.rental_slot_minutes'))
                                                    ->options(self::minuteOptions([30, 60, 90, 120]))
                                                    ->default(fn () => (string) Event::rentalDefaults()['rental_slot_minutes'])
                                                    ->required()
                                                    ->live(),

                                                TextInput::make('rental_base_price_per_hour')
                                                    ->label(__('event.fields.rental_base_price_per_hour'))
                                                    ->numeric()->minValue(0)->required()
                                                    ->prefix(fn () => BookingSetting::currencySymbol()),

                                                CheckboxList::make('rental_durations')
                                                    ->label(__('event.fields.rental_durations'))
                                                    ->options(self::minuteOptions([30, 60, 90, 120, 180]))
                                                    ->default(fn () => array_map('strval', Event::rentalDefaults()['rental_durations']))
                                                    ->required()
                                                    ->columns(5)
                                                    ->rule(fn (Get $get) => function (string $attribute, $value, $fail) use ($get) {
                                                        $length = (int) $get('rental_slot_minutes');
                                                        if ($length > 0 && collect($value)->contains(fn ($m) => (int) $m % $length !== 0)) {
                                                            $fail(__('event.validation.rental_duration_multiple'));
                                                        }
                                                    })
                                                    ->dehydrateStateUsing(fn ($state) => array_map('intval', array_values($state ?? [])))
                                                    ->columnSpanFull(),

                                                Radio::make('rental_payment_mode')
                                                    ->label(__('general_settings.fields.rental_default_payment_mode'))
                                                    ->options([
                                                        Event::RENTAL_PAYMENT_DEPOSIT => __('general_settings.options.rental_payment_deposit'),
                                                        Event::RENTAL_PAYMENT_FULL => __('general_settings.options.rental_payment_full'),
                                                    ])
                                                    ->default(fn () => Event::rentalDefaults()['rental_payment_mode'])
                                                    ->required()
                                                    ->live(),

                                                Radio::make('rental_deposit_type')
                                                    ->label(__('general_settings.fields.rental_default_deposit_type'))
                                                    ->options([
                                                        'percent' => __('general_settings.options.deposit_percent'),
                                                        'fixed' => __('general_settings.options.deposit_fixed'),
                                                    ])
                                                    ->default(fn () => Event::rentalDefaults()['rental_deposit_type'])
                                                    ->visible(fn (Get $get) => $get('rental_payment_mode') === Event::RENTAL_PAYMENT_DEPOSIT),

                                                // 0 would send customers to the gateway with nothing to charge.
                                                TextInput::make('rental_deposit_value')
                                                    ->label(__('general_settings.fields.rental_default_deposit_value'))
                                                    ->numeric()->required()->rule('gt:0')
                                                    ->default(fn () => Event::rentalDefaults()['rental_deposit_value'])
                                                    ->visible(fn (Get $get) => $get('rental_payment_mode') === Event::RENTAL_PAYMENT_DEPOSIT),
                                            ]),

                                        Fieldset::make(__('event.fields.rental_opening_hours'))
                                            ->visible(fn (Get $get) => $get('booking_type') === Event::BOOKING_TYPE_TIME_RENTAL)
                                            ->columns(4)
                                            ->schema(collect(range(0, 6))->flatMap(fn (int $day) => [
                                                TextInput::make("rental_opening_hours.{$day}.open")
                                                    ->label(Carbon::now()->startOfWeek(Carbon::SUNDAY)->addDays($day)->translatedFormat('l').' · '.__('event.fields.rental_open'))
                                                    ->placeholder(__('event.placeholders.rental_closed'))
                                                    ->regex(self::TIME_REGEX)
                                                    // A court with no open day gets no slots, and the nightly sync clears any made by hand.
                                                    ->required(fn (Get $get) => $day === 0 && ! collect($get('rental_opening_hours') ?? [])
                                                        ->contains(fn ($h) => filled($h['open'] ?? null) && filled($h['close'] ?? null)))
                                                    ->validationMessages(['required' => __('event.validation.rental_no_open_day')]),
                                                TextInput::make("rental_opening_hours.{$day}.close")
                                                    ->label(__('event.fields.rental_close'))
                                                    ->placeholder('24:00')
                                                    ->regex(self::TIME_REGEX)
                                                    ->requiredWith("rental_opening_hours.{$day}.open")
                                                    // A close before the open is the next day (16:00–02:00), up to 06:00.
                                                    ->rule(fn (Get $get) => function (string $attribute, $value, $fail) use ($get, $day) {
                                                        $open = (string) $get("rental_opening_hours.{$day}.open");
                                                        if (blank($value)) {
                                                            return;
                                                        }
                                                        if ($value === $open) {
                                                            $fail(__('event.validation.rental_close_after_open'));
                                                        } elseif ($value < $open && $value > '06:00') {
                                                            $fail(__('event.validation.rental_close_overnight_limit'));
                                                        }
                                                    }),
                                                // An optional daily break, e.g. 13:00-14:00: those hours are never offered.
                                                TextInput::make("rental_opening_hours.{$day}.break_from")
                                                    ->label(__('event.fields.rental_break_from'))
                                                    ->placeholder(__('event.placeholders.rental_no_break'))
                                                    ->regex(self::TIME_REGEX)
                                                    ->requiredWith("rental_opening_hours.{$day}.break_to"),
                                                TextInput::make("rental_opening_hours.{$day}.break_to")
                                                    ->label(__('event.fields.rental_break_to'))
                                                    ->regex(self::TIME_REGEX)
                                                    ->requiredWith("rental_opening_hours.{$day}.break_from")
                                                    ->different("rental_opening_hours.{$day}.break_from"),
                                            ])->all()),

                                        Repeater::make('rentalPriceRules')
                                            ->label(__('event.fields.rental_price_rules'))
                                            ->helperText(__('event.fields.rental_price_rules_helper'))
                                            ->relationship()
                                            ->visible(fn (Get $get) => $get('booking_type') === Event::BOOKING_TYPE_TIME_RENTAL)
                                            ->defaultItems(0)
                                            ->columns(4)
                                            ->rule(fn () => function (string $attribute, $value, $fail) {
                                                if ($error = self::priceRuleError(array_values($value ?? []))) {
                                                    $fail($error);
                                                }
                                            })
                                            ->schema([
                                                CheckboxList::make('days_of_week')
                                                    ->label(__('event.fields.rental_rule_days'))
                                                    ->helperText(__('event.fields.rental_rule_days_helper'))
                                                    ->options(collect(range(0, 6))->mapWithKeys(fn (int $d) => [(string) $d => Carbon::now()->startOfWeek(Carbon::SUNDAY)->addDays($d)->translatedFormat('D')])->all())
                                                    ->columns(7)
                                                    ->columnSpanFull(),
                                                TextInput::make('start_time')->label(__('event.fields.rental_rule_from'))->required()->regex(self::TIME_REGEX),
                                                TextInput::make('end_time')->label(__('event.fields.rental_rule_to'))->required()->regex(self::TIME_REGEX),
                                                TextInput::make('price_per_hour')->label(__('event.fields.rental_rule_price'))->numeric()->minValue(0)->required()
                                                    ->prefix(fn () => BookingSetting::currencySymbol()),
                                            ]),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),

                                Section::make(__('event.sections.dates_only'))
                                    ->description(__('event.sections.dates_only_desc'))
                                    ->hidden(fn (Get $get) => $get('booking_type') === Event::BOOKING_TYPE_TIME_RENTAL)
                                    ->schema([
                                        Toggle::make('dates_only')
                                            ->label(__('event.fields.dates_only'))
                                            ->helperText(fn (?Event $record) => $record?->hasUpcomingBookings()
                                                ? __('event.fields.dates_only_locked')
                                                : __('event.fields.dates_only_helper'))
                                            ->disabled(fn (?Event $record) => (bool) $record?->hasUpcomingBookings())
                                            ->default(false)
                                            ->live(),

                                        TextInput::make('daily_capacity')
                                            ->label(__('event.fields.daily_capacity'))
                                            ->helperText(__('event.fields.daily_capacity_helper'))
                                            ->required()
                                            ->integer()
                                            ->minValue(1)
                                            ->maxValue(10000)
                                            ->suffix(__('event.suffix.people'))
                                            ->visible(fn (Get $get) => (bool) $get('dates_only')),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),

                                Section::make(__('event.sections.entry'))
                                    ->description(__('event.sections.entry_desc'))
                                    ->schema([
                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('entries_per_ticket')
                                                    ->label(__('event.fields.entries_per_ticket'))
                                                    ->helperText(__('event.fields.entries_per_ticket_helper'))
                                                    ->required()
                                                    ->integer()
                                                    ->minValue(0)
                                                    ->maxValue(1000)
                                                    ->default(1),

                                                TextInput::make('reentry_wait_minutes')
                                                    ->label(__('event.fields.reentry_wait_minutes'))
                                                    ->helperText(__('event.fields.reentry_wait_minutes_helper'))
                                                    ->required()
                                                    ->integer()
                                                    ->minValue(0)
                                                    ->maxValue(1440)
                                                    ->default(5),
                                            ]),

                                        Select::make('checkin_mode')
                                            ->label(__('event.fields.checkin_mode'))
                                            ->helperText(__('event.fields.checkin_mode_helper'))
                                            ->placeholder(__('event.fields.checkin_mode_default'))
                                            ->options([
                                                'manual' => __('general_settings.fields.checkin_mode_manual'),
                                                'auto' => __('general_settings.fields.checkin_mode_auto'),
                                            ])
                                            ->native(false),

                                        TextInput::make('gate_token')
                                            ->label(__('event.fields.gate_token'))
                                            ->helperText(fn () => __('event.fields.gate_token_helper', ['url' => route('gate.scan')]))
                                            ->password()
                                            ->revealable()
                                            ->autocomplete('new-password')
                                            ->minLength(32)
                                            ->maxLength(255)
                                            ->unique(ignoreRecord: true)
                                            ->suffixAction(
                                                Action::make('generateGateToken')
                                                    ->icon('heroicon-o-arrow-path')
                                                    ->action(fn (Set $set) => $set('gate_token', Str::random(40)))
                                            ),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),

                                Section::make(__('event.sections.booking_cutoff'))
                                    ->description(__('event.sections.booking_cutoff_desc'))
                                    ->schema([
                                        Toggle::make('booking_cutoff_enabled')
                                            ->label(__('event.fields.booking_cutoff_enabled'))
                                            ->helperText(__('event.fields.booking_cutoff_enabled_helper'))
                                            ->default(false)
                                            ->live()
                                            ->columnSpanFull(),

                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('booking_cutoff_value')
                                                    ->label(__('event.fields.booking_cutoff_value'))
                                                    ->numeric()
                                                    ->minValue(1)
                                                    ->required(fn (Get $get) => $get('booking_cutoff_enabled')),

                                                Select::make('booking_cutoff_unit')
                                                    ->label(__('event.fields.booking_cutoff_unit'))
                                                    ->options([
                                                        'hours' => __('event.options.booking_cutoff_units.hours'),
                                                        'minutes' => __('event.options.booking_cutoff_units.minutes'),
                                                    ])
                                                    ->default('hours')
                                                    ->native(false)
                                                    ->required(fn (Get $get) => $get('booking_cutoff_enabled')),
                                            ])
                                            ->visible(fn (Get $get) => $get('booking_cutoff_enabled')),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),

                                Section::make(__('event.sections.recurring'))
                                    ->description(__('event.sections.recurring_desc'))
                                    ->schema([
                                        Toggle::make('is_recurring')
                                            ->label(__('event.fields.is_recurring'))
                                            ->helperText(__('event.fields.is_recurring_helper'))
                                            ->default(false)
                                            ->live()
                                            ->columnSpanFull(),

                                        CheckboxList::make('recurring_days')
                                            ->label(__('event.fields.recurring_days'))
                                            ->options(__('event.options.days'))
                                            ->columns(4)
                                            ->gridDirection('row')
                                            ->visible(fn (Get $get): bool => $get('is_recurring') === true)
                                            ->required(fn (Get $get): bool => $get('is_recurring') === true)
                                            ->helperText(__('event.fields.recurring_days_helper')),
                                    ])
                                    ->columns(1)
                                    ->collapsible()
                                    ->collapsed(),
                            ]),

                        Tab::make(__('event.tabs.content'))
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Section::make(__('event.sections.timeline'))
                                    ->description(__('event.sections.timeline_desc'))
                                    ->schema([
                                        RichEditor::make('timeline.en')
                                            ->label(__('event.fields.timeline_en'))
                                            ->fileAttachmentsDisk('public'),

                                        RichEditor::make('timeline.ar')
                                            ->label(__('event.fields.timeline_ar'))
                                            ->fileAttachmentsDisk('public'),
                                    ])
                                    ->columns(1)
                                    ->collapsible()
                                    ->collapsed(),

                                Section::make(__('event.sections.faq'))
                                    ->description(__('event.sections.faq_desc'))
                                    ->schema([
                                        Repeater::make('faq')
                                            ->label('')
                                            ->schema([
                                                Grid::make(2)
                                                    ->schema([
                                                        TextInput::make('question.en')
                                                            ->label(__('event.fields.faq_question_en'))
                                                            ->required()
                                                            ->maxLength(255),

                                                        TextInput::make('question.ar')
                                                            ->label(__('event.fields.faq_question_ar'))
                                                            ->required()
                                                            ->maxLength(255),
                                                    ]),

                                                Grid::make(2)
                                                    ->schema([
                                                        Textarea::make('answer.en')
                                                            ->label(__('event.fields.faq_answer_en'))
                                                            ->required()
                                                            ->rows(2),

                                                        Textarea::make('answer.ar')
                                                            ->label(__('event.fields.faq_answer_ar'))
                                                            ->required()
                                                            ->rows(2),
                                                    ]),
                                            ])
                                            ->itemLabel(fn (array $state): ?string => $state['question']['en'] ?? null)
                                            ->addActionLabel(__('event.fields.faq_add'))
                                            ->collapsible()
                                            ->reorderable()
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(1)
                                    ->collapsible()
                                    ->collapsed(),

                                Section::make(__('event.sections.terms'))
                                    ->description(__('event.sections.terms_desc'))
                                    ->schema([
                                        RichEditor::make('terms_and_conditions.en')
                                            ->label(__('event.fields.terms_en'))
                                            ->fileAttachmentsDisk('public'),

                                        RichEditor::make('terms_and_conditions.ar')
                                            ->label(__('event.fields.terms_ar'))
                                            ->fileAttachmentsDisk('public'),

                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('terms_url.en')
                                                    ->label(__('event.fields.terms_url_en'))
                                                    ->helperText(__('event.fields.terms_url_helper'))
                                                    ->url()
                                                    ->maxLength(255),

                                                TextInput::make('terms_url.ar')
                                                    ->label(__('event.fields.terms_url_ar'))
                                                    ->helperText(__('event.fields.terms_url_helper'))
                                                    ->url()
                                                    ->maxLength(255),
                                            ]),
                                    ])
                                    ->columns(1)
                                    ->collapsible()
                                    ->collapsed(),

                                Section::make(__('event.sections.promotional_video'))
                                    ->description(__('event.sections.promotional_video_desc'))
                                    ->schema([
                                        TextInput::make('promotional_video_url')
                                            ->label(__('event.fields.promotional_video'))
                                            ->url()
                                            ->maxLength(255)
                                            ->prefixIcon('heroicon-o-play-circle')
                                            ->placeholder('https://www.youtube.com/watch?v=...')
                                            ->helperText(__('event.fields.promotional_video_helper')),
                                    ])
                                    ->columns(1)
                                    ->collapsible()
                                    ->collapsed(),
                            ]),

                        Tab::make(__('event.tabs.admission_policies'))
                            ->icon('heroicon-o-clipboard-document-list')
                            ->schema([
                                Section::make(__('event.sections.admission_policies'))
                                    ->description(__('event.sections.admission_policies_desc'))
                                    ->schema([
                                        RichEditor::make('admission_policies.en')
                                            ->label(__('event.fields.admission_policies_en'))
                                            // ->toolbarButtons(['bold', 'italic', 'bulletList', 'orderedList', 'undo', 'redo'])
                                            ->helperText(__('event.fields.admission_policies_helper')),

                                        RichEditor::make('admission_policies.ar')
                                            ->label(__('event.fields.admission_policies_ar'))
                                            // ->toolbarButtons(['bold', 'italic', 'bulletList', 'orderedList', 'undo', 'redo'])
                                            ->helperText(__('event.fields.admission_policies_helper')),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),
                            ]),

                        Tab::make(__('event.tabs.media_status'))
                            ->icon('heroicon-o-photo')
                            ->schema([
                                Section::make(__('event.sections.media_status'))
                                    ->description(__('event.sections.media_desc'))
                                    ->schema([
                                        FileUpload::make('image')
                                            ->label(__('event.fields.image'))
                                            ->image()
                                            ->disk('public')
                                            ->directory('events')
                                            ->visibility('public')
                                            ->imageEditor()
                                            ->imageEditorAspectRatios([
                                                '16:9',
                                                '4:3',
                                                '1:1',
                                            ])
                                            ->maxSize(2048)
                                            ->helperText(__('event.fields.image_helper'))
                                            ->columnSpanFull(),

                                        Select::make('status')
                                            ->label(__('event.fields.status'))
                                            ->options(function () {
                                                $options = __('event.options.status');

                                                if (! BookingSetting::get('module_private_events_enabled', true)) {
                                                    unset($options['private']);
                                                }

                                                return $options;
                                            })
                                            ->default('draft')
                                            ->required()
                                            ->native(false)
                                            ->live()
                                            ->helperText(__('event.fields.status_helper')),

                                        TextInput::make('password')
                                            ->label(__('event.fields.password'))
                                            ->maxLength(255)
                                            ->password()
                                            ->revealable()
                                            ->visible(fn (Get $get): bool => $get('status') === 'private')
                                            ->required(fn (Get $get): bool => $get('status') === 'private')
                                            ->helperText(__('event.fields.password_helper')),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),
                            ]),

                        Tab::make(__('event.tabs.signage'))
                            ->icon('heroicon-o-computer-desktop')
                            ->schema([
                                Section::make(__('event.sections.signage'))
                                    ->description(__('event.sections.signage_desc'))
                                    ->relationship('signageSetting')
                                    ->schema([
                                        Grid::make(3)
                                            ->schema([
                                                FileUpload::make('logo_path')
                                                    ->label(__('event.fields.signage_logo'))
                                                    ->image()
                                                    ->disk('public')
                                                    ->directory('signage/logos')
                                                    ->visibility('public')
                                                    ->helperText(__('event.fields.signage_logo_helper')),

                                                FileUpload::make('background_image_path')
                                                    ->label(__('event.fields.signage_background'))
                                                    ->image()
                                                    ->disk('public')
                                                    ->directory('signage/backgrounds')
                                                    ->visibility('public')
                                                    ->helperText(__('event.fields.signage_background_helper')),

                                                FileUpload::make('qr_code_image_path')
                                                    ->label(__('event.fields.signage_qr'))
                                                    ->image()
                                                    ->disk('public')
                                                    ->directory('signage/qrcodes')
                                                    ->visibility('public')
                                                    ->helperText(__('event.fields.signage_qr_helper')),
                                            ]),

                                        TextInput::make('signage_video_url')
                                            ->label(__('event.fields.signage_video'))
                                            ->url()
                                            ->maxLength(255)
                                            ->prefixIcon('heroicon-o-play-circle')
                                            ->placeholder('https://www.youtube.com/watch?v=...')
                                            ->helperText(__('event.fields.signage_video_helper')),

                                        TextInput::make('contact_phone')
                                            ->label(__('event.fields.signage_phone'))
                                            ->tel()
                                            ->maxLength(50)
                                            ->placeholder('+968 1234 5678'),

                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('meeting_point.en')
                                                    ->label(__('event.fields.signage_meeting_point_en'))
                                                    ->maxLength(255),

                                                TextInput::make('meeting_point.ar')
                                                    ->label(__('event.fields.signage_meeting_point_ar'))
                                                    ->maxLength(255),
                                            ]),

                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make('welcome_message.en')
                                                    ->label(__('event.fields.signage_welcome_en'))
                                                    ->maxLength(255),

                                                TextInput::make('welcome_message.ar')
                                                    ->label(__('event.fields.signage_welcome_ar'))
                                                    ->maxLength(255),
                                            ]),

                                        TextInput::make('language_switch_seconds')
                                            ->label(__('event.fields.signage_language_switch'))
                                            ->numeric()
                                            ->minValue(0)
                                            ->default(10)
                                            ->suffix(__('event.suffix.seconds'))
                                            ->helperText(__('event.fields.signage_language_switch_helper')),

                                        Grid::make(5)
                                            ->schema([
                                                TextInput::make('early_arrival_minutes')
                                                    ->label(__('event.fields.signage_early_arrival'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->default(5),

                                                TextInput::make('gathering_alert_minutes')
                                                    ->label(__('event.fields.signage_gathering_alert'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->default(5),

                                                TextInput::make('ready_threshold_minutes')
                                                    ->label(__('event.fields.signage_ready_threshold'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->default(15),

                                                TextInput::make('soon_threshold_minutes')
                                                    ->label(__('event.fields.signage_soon_threshold'))
                                                    ->numeric()
                                                    ->minValue(0)
                                                    ->default(60),

                                                TextInput::make('upcoming_trips_count')
                                                    ->label(__('event.fields.signage_upcoming_count'))
                                                    ->numeric()
                                                    ->minValue(1)
                                                    ->maxValue(20)
                                                    ->default(4),
                                            ]),

                                        Toggle::make('is_enabled')
                                            ->label(__('event.fields.signage_enabled'))
                                            ->helperText(__('event.fields.signage_enabled_helper'))
                                            ->default(true),
                                    ])
                                    ->columns(1)
                                    ->collapsible()
                                    ->collapsed(),
                            ]),

                        Tab::make(__('event.tabs.field_visibility'))
                            ->icon('heroicon-o-adjustments-horizontal')
                            ->schema([
                                Section::make(__('event.sections.field_visibility'))
                                    ->description(__('event.sections.field_visibility_desc'))
                                    ->relationship('fieldVisibilitySetting')
                                    // Never configured shows as the default, so saving the event doesn't turn copying off.
                                    ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => [
                                        ...$data,
                                        'event_booking_copy_fields' => $data['event_booking_copy_fields'] ?? EventFieldVisibilitySetting::DEFAULT_COPY_FIELDS,
                                    ])
                                    ->schema([
                                        Section::make(__('event.sections.field_visibility_event_booking'))
                                            ->description(__('event.sections.field_visibility_event_booking_desc'))
                                            ->schema([
                                                Toggle::make('event_booking_override_enabled')
                                                    ->label(__('event.fields.field_visibility_override_enabled'))
                                                    ->helperText(__('event.fields.field_visibility_override_enabled_helper'))
                                                    ->live()
                                                    ->default(false)
                                                    ->columnSpanFull(),

                                                Grid::make(3)
                                                    ->schema(static::fieldVisibilityFieldset('event_booking'))
                                                    ->visible(fn (Get $get): bool => (bool) $get('event_booking_override_enabled')),

                                                CheckboxList::make('event_booking_copy_fields')
                                                    ->label(__('event.fields.copy_fields'))
                                                    ->helperText(__('event.fields.copy_fields_helper'))
                                                    ->options(collect(EventFieldVisibilitySetting::COPYABLE_FIELDS)
                                                        ->mapWithKeys(fn (string $field) => [$field => __("event.fields.field_{$field}")])
                                                        ->all())
                                                    ->default(EventFieldVisibilitySetting::DEFAULT_COPY_FIELDS)
                                                    ->columns(3),
                                            ])
                                            ->columns(1)
                                            ->collapsible(),

                                        Section::make(__('event.sections.field_visibility_kiosk'))
                                            ->description(__('event.sections.field_visibility_kiosk_desc'))
                                            ->schema([
                                                Toggle::make('kiosk_override_enabled')
                                                    ->label(__('event.fields.field_visibility_override_enabled'))
                                                    ->helperText(__('event.fields.field_visibility_override_enabled_helper'))
                                                    ->live()
                                                    ->default(false)
                                                    ->columnSpanFull(),

                                                Grid::make(3)
                                                    ->schema(static::fieldVisibilityFieldset('kiosk'))
                                                    ->visible(fn (Get $get): bool => (bool) $get('kiosk_override_enabled')),
                                            ])
                                            ->columns(1)
                                            ->collapsible(),
                                    ])
                                    ->columns(1)
                                    ->collapsible(),
                            ]),
                    ]),
            ])
            ->columns(1);
    }

    // Builds the Show/Required toggle pairs (one per attendee field) for a
    // given override scope ("event_booking" or "kiosk") on the Event form.
    protected static function fieldVisibilityFieldset(string $prefix): array
    {
        $fields = [
            'first_name' => __('event.fields.field_first_name'),
            'last_name' => __('event.fields.field_last_name'),
            'email' => __('event.fields.field_email'),
            'phone' => __('event.fields.field_phone'),
            'date_of_birth' => __('event.fields.field_date_of_birth'),
            'gender' => __('event.fields.field_gender'),
            'nationality' => __('event.fields.field_nationality'),
            'identity_number' => __('event.fields.field_identity_number'),
            'passport_number' => __('event.fields.field_passport_number'),
            'identity_card_upload' => __('event.fields.field_identity_card_upload'),
            'passport_upload' => __('event.fields.field_passport_upload'),
        ];

        return collect($fields)
            ->map(fn (string $label, string $key) => Fieldset::make($label)
                ->schema([
                    Toggle::make("{$prefix}_show_{$key}")
                        ->label(__('event.fields.field_show'))
                        ->default(true)
                        ->live(),

                    Toggle::make("{$prefix}_require_{$key}")
                        ->label(__('event.fields.field_required'))
                        ->default(true)
                        ->visible(fn (Get $get) => (bool) $get("{$prefix}_show_{$key}")),
                ])
                ->columns(2))
            ->values()
            ->all();
    }

    // On ticket types, extra services and promo codes: the kinds of day it is sold for, each with its own price that way.
    public static function dayTypesSelect(string $helper): Select
    {
        return Select::make('day_types')
            ->label(__('event.day_types.label'))
            ->helperText($helper)
            ->placeholder(__('event.day_types.all'))
            ->multiple()
            ->native(false)
            ->options(fn (Get $get) => Event::find($get('event_id'))?->dayTypeOptions() ?? Event::commonDayTypeOptions());
    }

    // The day types of a ticket type or service in a table, or null when it is sold every day.
    public static function dayTypesLabel(TicketType|ExtraService|PromoCode $record): ?string
    {
        return $record->day_types
            ? implode(', ', array_intersect_key($record->event?->dayTypeOptions() ?? Event::commonDayTypeOptions(), array_flip($record->day_types)))
            : null;
    }

    // Customers could pick these days and find nothing to buy.
    public static function warnAboutDaysWithoutTickets(?Event $event): void
    {
        if ($days = $event?->dayTypesWithoutTickets()) {
            Notification::make()
                ->warning()
                ->title(__('event.day_types.no_ticket'))
                ->body(implode(', ', $days))
                ->persistent()
                ->send();
        }
    }

    // Every day of the event, 'Y-m-d' => 'Wed 30 Dec 2026'.
    private static function dayOptions(?string $start, ?string $end): array
    {
        if (blank($start) || blank($end)) {
            return [];
        }

        $day = Carbon::parse($start)->startOfDay();
        // shortcut: lists the first two years only, raise it if a longer event needs special days.
        $last = Carbon::parse($end)->startOfDay()->min($day->copy()->addYears(2));

        for ($options = []; $day->lte($last); $day->addDay()) {
            $options[$day->format('Y-m-d')] = $day->translatedFormat('D j M Y');
        }

        return $options;
    }

    private static function specialDayNote(?string $type, string $locale): ?string
    {
        return $type && $type !== 'custom' ? __("event.special_days.notes.{$type}", [], $locale) : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image')
                    ->label(__('event.columns.image'))
                    ->disk('public')
                    ->circular()
                    ->defaultImageUrl(asset('storage/images/horizontalLogo-03.svg')),

                TextColumn::make('title')
                    ->label(__('event.columns.title'))
                    ->getStateUsing(fn ($record) => $record->getTranslation('title', app()->getLocale()))
                    ->searchable(['title->en', 'title->ar'])
                    ->sortable()
                    ->weight('bold')
                    ->wrap(),

                TextColumn::make('organizer')
                    ->label(__('event.columns.organizer'))
                    ->getStateUsing(fn ($record) => $record->getTranslation('organizer', app()->getLocale()))
                    ->searchable(['organizer->en', 'organizer->ar'])
                    ->toggleable(),

                TextColumn::make('location')
                    ->label(__('event.columns.location'))
                    ->getStateUsing(fn ($record) => $record->getTranslation('location', app()->getLocale()))
                    ->searchable(['location->en', 'location->ar'])
                    ->toggleable()
                    ->limit(30),

                TextColumn::make('start_date')
                    ->label(__('event.columns.start_date'))
                    ->date('M d, Y')
                    ->sortable(),

                TextColumn::make('end_date')
                    ->label(__('event.columns.end_date'))
                    ->date('M d, Y')
                    ->sortable(),

                IconColumn::make('is_recurring')
                    ->label(__('event.columns.is_recurring'))
                    ->boolean()
                    ->trueIcon('heroicon-o-arrow-path')
                    ->falseIcon('heroicon-o-calendar')
                    ->trueColor('info')
                    ->falseColor('gray')
                    ->toggleable(),

                BadgeColumn::make('status')
                    ->label(__('event.columns.status'))
                    ->colors([
                        'secondary' => 'draft',
                        'success' => 'published',
                        'danger' => 'cancelled',
                        'warning' => 'private',
                    ])
                    ->icons([
                        'heroicon-o-pencil' => 'draft',
                        'heroicon-o-check-circle' => 'published',
                        'heroicon-o-x-circle' => 'cancelled',
                        'heroicon-o-lock-closed' => 'private',
                    ]),

                TextColumn::make('bookings_count')
                    ->counts('bookings')
                    ->label(__('event.columns.bookings'))
                    ->badge()
                    ->color('primary')
                    ->sortable(),

                TextColumn::make('max_attendees')
                    ->label(__('event.columns.capacity'))
                    ->numeric()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('effective_commission')
                    ->label(__('event.columns.commission'))
                    ->getStateUsing(function (Event $record) {
                        $setting = app(CommissionService::class)->resolveForEvent($record);

                        return $setting?->formatted_rate;
                    })
                    ->badge()
                    ->color(fn ($state) => $state ? 'success' : 'gray')
                    ->placeholder(__('event.columns.no_commission'))
                    ->visible(fn () => (bool) BookingSetting::get('module_commission_enabled', true))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label(__('event.columns.created_at'))
                    ->dateTime('M d, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->label(__('event.columns.updated_at'))
                    ->dateTime('M d, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label(__('event.filters.status'))
                    ->options(__('event.options.status'))
                    ->multiple(),

                TernaryFilter::make('is_recurring')
                    ->label(__('event.filters.recurring'))
                    ->placeholder(__('event.filters.recurring_all'))
                    ->trueLabel(__('event.filters.recurring_true'))
                    ->falseLabel(__('event.filters.recurring_false')),

                Filter::make('start_date')
                    ->label(__('event.filters.start_date'))
                    ->schema([
                        DatePicker::make('start_from')
                            ->label(__('event.filters.start_from'))
                            ->native(false),
                        DatePicker::make('start_until')
                            ->label(__('event.filters.start_until'))
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['start_from'],
                                fn (Builder $query, $date): Builder => $query->whereDate('start_date', '>=', $date),
                            )
                            ->when(
                                $data['start_until'],
                                fn (Builder $query, $date): Builder => $query->whereDate('start_date', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if ($data['start_from'] ?? null) {
                            $indicators['start_from'] = __('event.filters.indicator_from', [
                                'date' => Carbon::parse($data['start_from'])->toFormattedDateString(),
                            ]);
                        }
                        if ($data['start_until'] ?? null) {
                            $indicators['start_until'] = __('event.filters.indicator_until', [
                                'date' => Carbon::parse($data['start_until'])->toFormattedDateString(),
                            ]);
                        }

                        return $indicators;
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    DeleteAction::make()
                        ->before(function (Event $record, $action) {
                            if ($record->bookings()->exists()) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('event.notifications.cannot_delete'))
                                    ->body(__('event.notifications.has_bookings'))
                                    ->send();

                                $action->cancel();
                            }
                        }),

                    Action::make('viewOnSite')
                        ->label(__('event.actions.view_on_site'))
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->color('info')
                        ->url(fn (Event $record): string => route('event.booking', $record->slug))
                        ->openUrlInNewTab(),

                    Action::make('duplicate')
                        ->label(__('event.actions.duplicate'))
                        ->icon('heroicon-o-document-duplicate')
                        ->color('secondary')
                        ->action(function (Event $record) {
                            $newEvent = DB::transaction(function () use ($record) {
                                // fresh(): drop table aggregates like bookings_count, which aren't real columns.
                                $newEvent = $record->fresh()->replicate();
                                $newEvent->slug = $record->slug.'-copy-'.time();
                                $newEvent->status = 'draft';
                                $newEvent->gate_token = null;
                                $newEvent->save();

                                // Copy what makes the event sellable, with sales counters reset.
                                foreach ($record->ticketTypes as $ticket) {
                                    $newEvent->ticketTypes()->save($ticket->replicate()->fill(['quantity_sold' => 0]));
                                }
                                foreach ($record->extraServices as $extra) {
                                    $newEvent->extraServices()->save($extra->replicate()->fill(['quantity_used' => 0]));
                                }
                                // All-day slots of dates-only events are generated on save.
                                foreach ($record->timeSlots()->where('is_all_day', false)->get() as $slot) {
                                    $newEvent->timeSlots()->save($slot->replicate()->fill(['current_bookings' => 0]));
                                }

                                return $newEvent;
                            });

                            Notification::make()
                                ->success()
                                ->title(__('event.notifications.duplicated'))
                                ->body(__('event.notifications.duplicated_body'))
                                ->send();

                            return redirect(static::getUrl('edit', ['record' => $newEvent]));
                        })
                        ->requiresConfirmation(),
                ])
                    ->label(__('event.actions.more_actions'))
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->size(Size::Small)
                    ->color('primary')
                    ->button(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->before(function ($records, $action) {
                            $hasBookings = $records->filter(fn (Event $record) => $record->bookings()->exists());

                            if ($hasBookings->isNotEmpty()) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('event.notifications.cannot_delete'))
                                    ->body(__('event.notifications.bulk_has_bookings', ['count' => $hasBookings->count()]))
                                    ->send();

                                $action->cancel();
                            }
                        }),

                    BulkAction::make('publish')
                        ->label(__('event.actions.publish_selected'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->action(function ($records) {
                            $records->each->update(['status' => 'published']);
                            Notification::make()
                                ->success()
                                ->title(__('event.notifications.published'))
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion()
                        ->requiresConfirmation(),

                    BulkAction::make('draft')
                        ->label(__('event.actions.move_to_draft'))
                        ->icon('heroicon-o-pencil')
                        ->color('secondary')
                        ->action(function ($records) {
                            $records->each->update(['status' => 'draft']);
                            Notification::make()
                                ->success()
                                ->title(__('event.notifications.moved_to_draft'))
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->emptyStateActions([
                CreateAction::make()
                    ->label(__('event.actions.create_first'))
                    ->icon('heroicon-o-plus'),
            ])
            ->emptyStateHeading(__('event.empty_state.heading'))
            ->emptyStateDescription(__('event.empty_state.description'))
            ->emptyStateIcon('heroicon-o-calendar-days');
    }

    // 'H:i' or '24:00' (midnight close).
    private const TIME_REGEX = '/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/';

    // Booking types the admin may pick: those enabled in General Settings, plus the
    // event's own type so turning a type off never changes an existing event.
    public static function bookingTypeOptions(?Event $record): array
    {
        $types = array_unique(array_filter([...Event::enabledBookingTypes(), $record?->booking_type]));

        return collect($types)->mapWithKeys(fn (string $type) => [$type => __("event.options.booking_type.{$type}")])->all();
    }

    private static function minuteOptions(array $minutes): array
    {
        return collect($minutes)->mapWithKeys(fn (int $m) => [(string) $m => __('general_settings.options.minutes', ['count' => $m])])->all();
    }

    // A rule's end must differ from its start (an earlier end runs past midnight). Two every-day
    // rules, or two weekday rules sharing a day, must not cover the same time; a weekday rule
    // over an every-day rule is fine, the weekday rule wins.
    public static function priceRuleError(array $rules): ?string
    {
        $span = function (array $rule): array {
            $toMinutes = fn ($t) => (int) substr((string) $t, 0, 2) * 60 + (int) substr((string) $t, 3, 2);
            [$start, $end] = [$toMinutes($rule['start_time'] ?? ''), $toMinutes($rule['end_time'] ?? '')];

            return [$start, $end <= $start ? $end + 1440 : $end];
        };
        // Both spans also compared a day later, so 22:00-02:00 meets 01:00-03:00.
        $overlap = fn (array $a, array $b) => collect([[0, 0], [1440, 0], [0, 1440]])
            ->contains(fn ($shift) => $a[0] + $shift[0] < $b[1] + $shift[1] && $b[0] + $shift[1] < $a[1] + $shift[0]);

        foreach ($rules as $i => $rule) {
            if (substr((string) ($rule['end_time'] ?? ''), 0, 5) === substr((string) ($rule['start_time'] ?? ''), 0, 5)) {
                return __('event.validation.rental_rule_end_after_start');
            }
            foreach (array_slice($rules, $i + 1) as $other) {
                $days = array_map('intval', $rule['days_of_week'] ?? []);
                $otherDays = array_map('intval', $other['days_of_week'] ?? []);
                $clash = ($days === [] && $otherDays === []) || array_intersect($days, $otherDays);
                if ($clash && $overlap($span($rule), $span($other))) {
                    return __('event.validation.rental_rule_overlap');
                }
            }
        }

        return null;
    }

    public static function getRelations(): array
    {
        return [
            // RelationManagers\TimeSlotsRelationManager::class,
            // RelationManagers\TicketTypesRelationManager::class,
            // RelationManagers\ExtraServicesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEvents::route('/'),
            'create' => CreateEvent::route('/create'),
            'edit' => EditEvent::route('/{record}/edit'),
            'view' => ViewEvent::route('/{record}'),
            'activities' => ListEventActivities::route('/{record}/activities'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::where('status', 'published')->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }
}
