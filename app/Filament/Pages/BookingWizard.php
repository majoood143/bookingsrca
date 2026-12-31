<?php

namespace App\Filament\Pages;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Services\Printing\ThermalPrintService;
use App\Services\StaffBookingService;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Carbon\Carbon;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

class BookingWizard extends Page implements HasForms
{
    use HasPageShield;
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-device-tablet';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.booking-wizard';

    public ?array $data = [];

    /** @var Collection<int, Booking>|null one booking per selected slot */
    #[Locked]
    public ?Collection $createdBookings = null;

    public static function getNavigationGroup(): ?string
    {
        return __('booking.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('booking.wizard.navigation_label');
    }

    public function getTitle(): string
    {
        return __('booking.wizard.title');
    }

    public function mount(): void
    {
        $this->resetWizardForm();
        $this->prefillCourtHour((int) request()->query('time_slot_id'));
    }

    // "Book this hour" on the court schedule: start with that court, its day and the hour picked.
    protected function prefillCourtHour(int $slotId): void
    {
        $slot = $slotId ? TimeSlot::with('event')->find($slotId) : null;
        if (! $slot?->event?->isTimeRental()) {
            return;
        }

        $this->data['event_id'] = $slot->event_id;
        $this->form->callAfterStateUpdated('data.event_id');
        $this->data['event_date'] = $slot->business_date->format('Y-m-d');
        $this->data['time_slot_id'] = $slot->id;
        $this->form->callAfterStateUpdated('data.time_slot_id');
    }

    protected function resetWizardForm(): void
    {
        $this->createdBookings = null;

        $this->form->fill([
            'event_date' => now()->toDateString(),
            'extra_time_slot_ids' => [],
            'ticket_quantities' => [],
            'attendees' => [],
            'payment_method' => 'cash',
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Wizard::make([
                    Step::make(__('booking.wizard.steps.event'))
                        ->icon('heroicon-o-calendar-days')
                        ->description(__('booking.wizard.steps.event_description'))
                        ->schema([
                            Section::make()
                                ->schema([
                                    Select::make('event_id')
                                        ->label(__('booking.fields.event'))
                                        ->options(fn () => Event::where('status', 'published')
                                            ->get()
                                            ->mapWithKeys(fn ($event) => [
                                                $event->id => $event->getTranslation('title', app()->getLocale()),
                                            ]))
                                        ->searchable()
                                        ->preload()
                                        ->required()
                                        ->live()
                                        ->native(false)
                                        ->extraInputAttributes(['class' => 'text-lg'])
                                        ->afterStateUpdated(function (Set $set, Get $get) {
                                            $set('time_slot_id', null);
                                            $set('extra_time_slot_ids', []);
                                            $set('ticket_quantities', []);
                                            $set('attendees', []);
                                            // A rental has one booker on the hidden rental rate.
                                            if ($rental = self::rentalEvent($get('event_id'))) {
                                                $set('rental_duration', min($rental->rental_durations ?: [0]) ?: null);
                                                $set('ticket_quantities', [$rental->rentalTicketType()->id => 1]);
                                                self::syncAttendeesFromQuantities($set, $get);
                                            }
                                            self::autoSelectTimeSlot($set, $get);
                                            self::calculateTotal($set, $get);
                                        }),

                                    DatePicker::make('event_date')
                                        ->label(__('booking.fields.event_date'))
                                        ->required()
                                        ->native(false)
                                        ->displayFormat('Y-m-d')
                                        ->default(fn () => now()->toDateString())
                                        ->helperText(function (Get $get) {
                                            $day = $get('event_date') ? Event::find($get('event_id'))?->specialDay(substr($get('event_date'), 0, 10)) : null;

                                            return $day ? trim("{$day['icon']} {$day['label']} · {$day['note']}", ' ·') : null;
                                        })
                                        ->live()
                                        ->extraInputAttributes(['class' => 'text-lg'])
                                        ->afterStateUpdated(function (Set $set, Get $get) {
                                            $set('time_slot_id', null);
                                            self::dropWhatThatDayDoesNotSell($set, $get);
                                            self::autoSelectTimeSlot($set, $get);
                                            self::dropMainSlotFromExtras($set, $get);
                                            self::calculateTotal($set, $get);
                                        }),

                                    Select::make('time_slot_id')
                                        ->label(__('booking.fields.time_slot'))
                                        ->options(function (Get $get) {
                                            if (! $get('event_id') || ! $get('event_date')) {
                                                return [];
                                            }

                                            return TimeSlot::where('event_id', $get('event_id'))
                                                ->sellable()
                                                ->where('business_date', $get('event_date'))
                                                ->orderBy('date')->orderBy('start_time')
                                                ->get()
                                                ->mapWithKeys(function ($slot) use ($get) {
                                                    $label = $slot->getTimeRange().' ('.$slot->getRemainingCapacity().' '.__('booking.wizard.available').')';

                                                    if (! self::isSlotBookable($slot, $get('event_date'))) {
                                                        $label .= ' — '.__('booking.wizard.past_slot');
                                                    }

                                                    return [$slot->id => $label];
                                                });
                                        })
                                        ->required()
                                        ->native(false)
                                        ->live()
                                        ->afterStateUpdated(function (Set $set, Get $get) {
                                            self::dropMainSlotFromExtras($set, $get);
                                            self::calculateTotal($set, $get);
                                        })
                                        ->extraInputAttributes(['class' => 'text-lg']),

                                    Select::make('rental_duration')
                                        ->label(__('event_booking.rental.duration'))
                                        ->visible(fn (Get $get) => (bool) self::rentalEvent($get('event_id')))
                                        ->options(fn (Get $get) => collect(self::rentalEvent($get('event_id'))?->rental_durations ?? [])
                                            ->mapWithKeys(fn ($m) => [(int) $m => __('event_booking.rental.minutes', ['count' => (int) $m])])->all())
                                        ->required(fn (Get $get) => (bool) self::rentalEvent($get('event_id')))
                                        ->native(false)
                                        ->live()
                                        ->afterStateUpdated(fn (Set $set, Get $get) => self::calculateTotal($set, $get)),

                                    Select::make('extra_time_slot_ids')
                                        ->label(__('booking.wizard.extra_slots'))
                                        ->helperText(__('booking.wizard.extra_slots_helper'))
                                        ->multiple()
                                        ->searchable()
                                        ->optionsLimit(1000)
                                        ->visible(fn (Get $get) => filled($get('event_id')) && ! self::rentalEvent($get('event_id')))
                                        ->options(fn (Get $get) => Arr::except(self::extraSlotOptions($get('event_id')), (int) $get('time_slot_id')))
                                        ->live()
                                        ->afterStateUpdated(fn (Set $set, Get $get) => self::calculateTotal($set, $get))
                                        ->columnSpanFull(),
                                ])
                                ->columns(2),

                            Section::make(__('booking.wizard.select_tickets'))
                                ->visible(fn (Get $get) => filled($get('event_id')) && ! self::rentalEvent($get('event_id')))
                                ->schema(function (Get $get) {
                                    $eventId = $get('event_id');

                                    if (! $eventId) {
                                        return [];
                                    }

                                    return self::ticketTypesFor($eventId, $get('event_date'))->map(fn (TicketType $ticketType) => self::ticketQuantityCard($ticketType))->all();
                                })
                                ->columns(1),

                            Section::make()
                                ->visible(fn (Get $get) => collect($get('ticket_quantities') ?? [])->sum() > 0)
                                ->schema([
                                    Placeholder::make('tickets_running_total')
                                        ->label('')
                                        ->content(fn (Get $get) => self::renderTicketsRunningTotal($get)),
                                ]),
                        ]),

                    Step::make(__('booking.wizard.steps.attendees'))
                        ->icon('heroicon-o-users')
                        ->description(fn (Get $get) => __('booking.attendee_details_description', [
                            'count' => collect($get('ticket_quantities') ?? [])->sum() ?: 1,
                        ]))
                        ->schema([
                            Grid::make(['default' => 1, 'lg' => 3])
                                ->schema([
                                    Group::make(function (Get $get) {
                                        $components = [
                                            Checkbox::make('copy_contact_to_all')
                                                ->label(__('booking.wizard.copy_contact_to_all'))
                                                ->live()
                                                ->dehydrated(false)
                                                ->visible(fn (Get $get) => collect($get('ticket_quantities') ?? [])->sum() > 1
                                                    // It copies the names only.
                                                    && (BookingSetting::get('show_first_name', true) || BookingSetting::get('show_last_name', true)))
                                                ->afterStateUpdated(function (Set $set, Get $get, $state) {
                                                    if ($state) {
                                                        self::applyMainAttendeeNameToAll($set, $get);
                                                    }
                                                }),
                                        ];

                                        $eventId = $get('event_id');
                                        $quantities = collect($get('ticket_quantities') ?? []);

                                        if ($eventId) {
                                            $ticketTypes = ($rental = self::rentalEvent($eventId))
                                                ? collect([$rental->rentalTicketType()])
                                                : TicketType::where('event_id', $eventId)
                                                    ->where('is_active', true)
                                                    ->orderBy('id')
                                                    ->get();

                                            foreach ($ticketTypes as $ticketType) {
                                                $qty = (int) ($quantities->get($ticketType->id) ?? 0);

                                                if ($qty <= 0) {
                                                    continue;
                                                }

                                                $components[] = Section::make(
                                                    $ticketType->getTranslation('name', app()->getLocale())." ({$qty})"
                                                )->schema([
                                                    self::attendeeRepeater($ticketType->id, $qty),
                                                ]);
                                            }
                                        }

                                        return $components;
                                    })->columnSpan(['lg' => 2]),

                                    Section::make(__('booking.wizard.summary_heading'))
                                        ->columnSpan(['lg' => 1])
                                        ->extraAttributes(['class' => 'lg:sticky lg:top-20 self-start'])
                                        ->schema([
                                            Placeholder::make('express_summary')
                                                ->label('')
                                                ->content(fn (Get $get) => self::renderExpressSummary($get)),
                                        ]),
                                ]),
                        ]),

                    Step::make(__('booking.wizard.steps.review'))
                        ->icon('heroicon-o-receipt-percent')
                        ->description(__('booking.wizard.steps.review_description'))
                        ->schema([
                            Section::make(__('booking.wizard.summary_heading'))
                                ->schema([
                                    Placeholder::make('booking_summary')
                                        ->label('')
                                        ->content(fn (Get $get) => self::renderSummary($get)),
                                ]),

                            Section::make(__('booking.sections.pricing'))
                                ->schema([
                                    TextInput::make('ticket_price')
                                        ->label(__('booking.fields.ticket_price'))
                                        // ->numeric()
                                        ->step(0.001)
                                        ->prefix(fn () => BookingSetting::currencySymbol())
                                        ->disabled()
                                        ->dehydrated()
                                        ->live()
                                        ->default(0)
                                        ->formatStateUsing(fn ($state) => number_format((float) ($state ?? 0), 3, '.', '')),

                                    TextInput::make('services_price')
                                        ->label(__('booking.fields.services_price'))
                                        // ->numeric()
                                        ->step(0.001)
                                        ->prefix(fn () => BookingSetting::currencySymbol())
                                        ->disabled()
                                        ->dehydrated()
                                        ->live()
                                        ->default(0)
                                        ->formatStateUsing(fn ($state) => number_format((float) ($state ?? 0), 3, '.', '')),

                                    TextInput::make('total_price')
                                        ->label(__('booking.fields.total_price'))
                                        // ->numeric()
                                        ->step(0.001)
                                        ->prefix(fn () => BookingSetting::currencySymbol())
                                        ->disabled()
                                        ->dehydrated()
                                        ->live()
                                        ->default(0)
                                        ->formatStateUsing(fn ($state) => number_format((float) ($state ?? 0), 3, '.', ''))
                                        ->extraInputAttributes(['class' => 'text-lg font-bold']),
                                ])
                                ->columns(3),

                            Section::make(__('booking.payments.title'))
                                ->schema([
                                    Select::make('payment_method')
                                        ->label(__('booking.payments.fields.method'))
                                        ->options(__('booking.payments.methods'))
                                        ->default('cash')
                                        ->required()
                                        ->native(false)
                                        ->extraInputAttributes(['class' => 'text-lg']),

                                    TextInput::make('payment_amount')
                                        ->label(__('booking.wizard.amount_received'))
                                        ->rule('numeric')
                                        ->prefix(fn () => BookingSetting::currencySymbol())
                                        ->default(0)
                                        ->extraInputAttributes(['class' => 'text-lg']),

                                    TextInput::make('payment_reference')
                                        ->label(__('booking.payments.fields.reference'))
                                        ->maxLength(255),

                                    Textarea::make('payment_notes')
                                        ->label(__('booking.payments.fields.notes'))
                                        ->rows(2),
                                ])
                                ->columns(2),
                        ]),
                ])
                    ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                        <x-filament::button type="submit" size="lg" icon="heroicon-o-check-circle" color="success">
                            {{ __('booking.wizard.confirm_button') }}
                        </x-filament::button>
                    BLADE)))
                    ->persistStepInQueryString(),
            ])
            ->statePath('data');
    }

    // A slot is bookable if active, and—when the chosen date is today—its
    // sales haven't ended (start time, or midnight for an all-day slot).
    protected static function isSlotBookable(TimeSlot $slot, ?string $date): bool
    {
        if ($date && Carbon::parse($date)->isToday()) {
            return $slot->getSalesEndDateTime()->isFuture();
        }

        return true;
    }

    // Upcoming slots of the event on any date; seats are summed in one query, not per slot.
    protected static function extraSlotOptions(int|string|null $eventId): array
    {
        return TimeSlot::where('event_id', $eventId)
            ->sellable()
            ->where('date', '>=', now()->toDateString())
            ->withSum(['bookings as held_quantity' => fn ($query) => $query->holdingCapacity()], 'quantity')
            ->orderBy('date')
            ->orderBy('start_time')
            ->get()
            ->mapWithKeys(fn (TimeSlot $slot) => [
                $slot->id => self::slotDateTime($slot)
                    .' ('.max(0, $slot->max_attendees - (int) $slot->held_quantity).' '.__('booking.wizard.available').')'
                    .(self::isSlotBookable($slot, $slot->date->toDateString()) ? '' : ' — '.__('booking.wizard.past_slot')),
            ])
            ->all();
    }

    protected static function slotDateTime(TimeSlot $slot): string
    {
        return $slot->date->format('Y-m-d').' · '.$slot->getTimeRange();
    }

    // The main slot plus the extra ones; a slot picked in both fields counts once.
    protected static function selectedSlotIds(mixed $mainId, ?array $extraIds): array
    {
        return collect([$mainId, ...($extraIds ?? [])])->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    protected static function dropMainSlotFromExtras(Set $set, Get $get): void
    {
        $set('extra_time_slot_ids', array_values(array_diff($get('extra_time_slot_ids') ?? [], [$get('time_slot_id')])));
    }

    /** @return Collection<int, TicketType> */
    protected static function ticketTypesFor(int|string $eventId, ?string $date): Collection
    {
        $types = TicketType::where('event_id', $eventId)->where('is_active', true)->orderBy('id')->get();
        $event = $date ? Event::find($eventId) : null;

        return $event ? $types->filter(fn (TicketType $type) => $event->sellsOn($type, substr($date, 0, 10)))->values() : $types;
    }

    /** @return Collection<int, ExtraService> */
    protected static function servicesFor(int|string|null $eventId, ?string $date): Collection
    {
        $services = ExtraService::where('event_id', $eventId)->where('is_active', true)->get();
        $event = $date ? Event::find($eventId) : null;

        return $event ? $services->filter(fn (ExtraService $service) => $event->sellsOn($service, substr($date, 0, 10)))->values() : $services;
    }

    protected static function dropWhatThatDayDoesNotSell(Set $set, Get $get): void
    {
        if (! $get('event_id')) {
            return;
        }

        $services = self::servicesFor($get('event_id'), $get('event_date'))->modelKeys();
        $attendees = $get('attendees') ?? [];
        foreach ($attendees as $typeId => $group) {
            foreach ($group as $i => $attendee) {
                if ($attendee['extra_service_ids'] ?? []) {
                    $attendees[$typeId][$i]['extra_service_ids'] = array_values(array_intersect($attendee['extra_service_ids'], $services));
                }
            }
        }
        $set('attendees', $attendees);

        $quantities = $get('ticket_quantities') ?? [];
        if (! $quantities || self::rentalEvent($get('event_id'))) {
            return;
        }

        $kept = array_intersect_key($quantities, self::ticketTypesFor($get('event_id'), $get('event_date'))->keyBy('id')->all());

        if (count($kept) !== count($quantities)) {
            $set('ticket_quantities', $kept);
            self::syncAttendeesFromQuantities($set, $get);
        }
    }

    // Auto-selects the time slot when only one is available for the chosen
    // event/date, saving admins a click on the overwhelmingly common case.
    protected static function autoSelectTimeSlot(Set $set, Get $get): void
    {
        $eventId = $get('event_id');
        $eventDate = $get('event_date');

        if (! $eventId || ! $eventDate) {
            return;
        }

        $slots = TimeSlot::where('event_id', $eventId)
            ->sellable()
            ->where('business_date', $eventDate)
            ->get();

        if ($slots->count() === 1) {
            $set('time_slot_id', $slots->first()->id);
        }
    }

    protected static function ticketQuantityCard(TicketType $ticketType): Grid
    {
        $locale = app()->getLocale();
        $key = "ticket_quantities.{$ticketType->id}";

        return Grid::make(1)
            ->extraAttributes(fn (Get $get) => [
                'class' => 'rounded-2xl border-2 p-4 transition-colors '
                    .(((int) ($get($key) ?? 0)) > 0
                        ? 'border-primary-500 bg-primary-50 dark:bg-primary-500/10'
                        : 'border-gray-200 dark:border-gray-700'),
            ])
            ->schema([
                Placeholder::make("ticket_type_{$ticketType->id}_info")
                    ->label('')
                    ->content(fn () => new HtmlString(
                        '<div class="flex items-center justify-between gap-4">'
                        .'<div>'
                        .'<div class="font-bold text-base">'.e($ticketType->getTranslation('name', $locale)).'</div>'
                        .'<div class="text-sm text-gray-500 dark:text-gray-400">'.self::money($ticketType->price, free: true)
                        .' &middot; '.$ticketType->getRemainingQuantity().' '.e(__('booking.wizard.available')).'</div>'
                        .'</div>'
                        .'</div>'
                    )),

                TextInput::make($key)
                    ->label(__('booking.fields.quantity'))
                    ->numeric()
                    ->default(0)
                    ->minValue(0)
                    ->live(onBlur: true)
                    ->extraInputAttributes(['class' => 'text-lg text-center'])
                    ->prefixAction(
                        Action::make("decrease_{$ticketType->id}")
                            ->icon('heroicon-o-minus')
                            ->action(function (Set $set, Get $get) use ($key) {
                                $new = max(0, ((int) $get($key)) - 1);
                                $set($key, $new);
                                self::syncAttendeesFromQuantities($set, $get);
                            })
                    )
                    ->suffixAction(
                        Action::make("increase_{$ticketType->id}")
                            ->icon('heroicon-o-plus')
                            ->action(function (Set $set, Get $get) use ($key) {
                                $set($key, ((int) $get($key)) + 1);
                                self::syncAttendeesFromQuantities($set, $get);
                            })
                    )
                    ->afterStateUpdated(function (Set $set, Get $get, $state) use ($key) {
                        $set($key, max(0, (int) $state));
                        self::syncAttendeesFromQuantities($set, $get);
                    }),
            ]);
    }

    protected static function attendeeRepeater(int $ticketTypeId, int $qty): Repeater
    {
        // Named attendees.{type}: fields inside an item reach the form root with ../../../ (one level deeper than a plain repeater).
        return Repeater::make("attendees.{$ticketTypeId}")
            ->label('')
            ->schema([
                Hidden::make('ticket_type_id'),
                Hidden::make('ticket_price'),
                Hidden::make('_number'),
                Hidden::make('_is_main'),

                Grid::make(2)
                    ->schema([
                        TextInput::make('first_name')
                            ->label(__('booking.fields.first_name'))
                            ->required()
                            ->visible(fn (Get $get) => (bool) BookingSetting::get('show_first_name', true) || self::rentalEvent($get('../../../event_id')))
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->extraInputAttributes(['class' => 'text-lg'])
                            ->placeholder(__('booking.placeholders.first_name'))
                            ->autofocus(fn (Get $get) => (bool) $get('_is_main'))
                            ->disabled(fn (Get $get) => $get('../../../copy_contact_to_all') && ! $get('_is_main'))
                            ->dehydrated()
                            ->afterStateUpdated(function (Set $set, Get $get) {
                                if ($get('_is_main') && $get('../../../copy_contact_to_all')) {
                                    self::applyMainAttendeeNameToAll($set, $get, '../../../');
                                }
                            }),

                        TextInput::make('last_name')
                            ->label(__('booking.fields.last_name'))
                            ->required()
                            ->visible(fn (Get $get) => (bool) BookingSetting::get('show_last_name', true) || self::rentalEvent($get('../../../event_id')))
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->extraInputAttributes(['class' => 'text-lg'])
                            ->placeholder(__('booking.placeholders.last_name'))
                            ->disabled(fn (Get $get) => $get('../../../copy_contact_to_all') && ! $get('_is_main'))
                            ->dehydrated()
                            ->afterStateUpdated(function (Set $set, Get $get) {
                                if ($get('_is_main') && $get('../../../copy_contact_to_all')) {
                                    self::applyMainAttendeeNameToAll($set, $get, '../../../');
                                }
                            }),
                    ]),

                Grid::make(2)
                    ->schema([
                        TextInput::make('email')
                            ->label(__('booking.fields.email'))
                            ->email()
                            ->maxLength(255)
                            ->extraInputAttributes(['class' => 'text-lg'])
                            ->placeholder(__('booking.placeholders.email'))
                            ->helperText(__('booking.wizard.main_contact_email_helper'))
                            ->visible(fn (Get $get) => (bool) $get('_is_main')),

                        TextInput::make('phone')
                            ->label(__('booking.fields.phone'))
                            ->tel()
                            ->maxLength(20)
                            ->extraInputAttributes(['class' => 'text-lg'])
                            ->placeholder(__('booking.placeholders.phone'))
                            ->helperText(__('event_booking.step5.phone_hint')),
                    ]),

                // A field booker needs a name and phone only.
                Grid::make(3)
                    ->hidden(fn (Get $get) => (bool) self::rentalEvent($get('../../../event_id')))
                    ->schema([
                        DatePicker::make('date_of_birth')
                            ->label(__('booking.fields.date_of_birth'))
                            ->maxDate(now())
                            ->minDate(fn () => now()->subYears((int) BookingSetting::get('max_attendee_age_years', 75)))
                            ->placeholder(__('booking.placeholders.date'))
                            ->visible(fn () => (bool) BookingSetting::get('show_date_of_birth', true)),

                        Select::make('gender')
                            ->label(__('booking.fields.gender'))
                            ->options(__('booking.options.gender'))
                            ->placeholder(__('booking.placeholders.gender'))
                            ->visible(fn () => (bool) BookingSetting::get('show_gender', true)),

                        Select::make('nationality')
                            ->label(__('booking.fields.nationality'))
                            ->required()
                            ->options(__('booking.options.nationality'))
                            ->placeholder(__('booking.placeholders.nationality'))
                            ->visible(fn () => (bool) BookingSetting::get('show_nationality', true)),
                    ]),

                Grid::make(1)
                    ->visible(fn (Get $get) => (bool) BookingSetting::get('show_identity_number', true) && ! self::rentalEvent($get('../../../event_id')))
                    ->schema([
                        TextInput::make('identity_number')
                            ->label(__('booking.fields.identity_number'))
                            ->maxLength(50)
                            ->placeholder(__('booking.placeholders.identity_number')),
                    ]),

                CheckboxList::make('extra_service_ids')
                    ->label(__('booking.fields.extra_services'))
                    ->options(function (Get $get) {
                        $eventId = $get('../../../event_id');
                        if (! $eventId) {
                            return [];
                        }

                        return self::servicesFor($eventId, $get('../../../event_date'))
                            ->mapWithKeys(fn ($service) => [
                                $service->id => $service->getTranslation('name', app()->getLocale()).
                                    ' — '.BookingSetting::currencySymbol().' '.number_format($service->price, 3),
                            ]);
                    })
                    ->columns(2)
                    ->gridDirection('row')
                    ->live()
                    ->afterStateUpdated(fn (Set $set, Get $get) => self::calculateTotal($set, $get, '../../../'))
                    ->visible(fn (Get $get) => filled($get('../../../event_id')) && self::servicesFor($get('../../../event_id'), $get('../../../event_date'))->isNotEmpty())
                    ->columnSpanFull(),
            ])
            ->itemLabel(fn (array $state): ?string => trim(
                __('booking.attendee_id', ['id' => $state['_number'] ?? '?'])
                .(($state['_is_main'] ?? false) ? __('booking.wizard.main_contact_suffix') : '')
            ))
            ->defaultItems($qty)
            ->columnSpanFull()
            ->cloneable(false)
            ->addable(false)
            ->deletable(false)
            ->reorderable(false);
    }

    // Rebuilds the nested `attendees` array (keyed by ticket_type_id) to match
    // `ticket_quantities`, preserving already-entered rows by index and
    // re-numbering every attendee sequentially across all groups.
    protected static function syncAttendeesFromQuantities(Set $set, Get $get, string $prefix = ''): void
    {
        $eventId = $get($prefix.'event_id');
        $quantities = collect($get($prefix.'ticket_quantities') ?? []);
        $existingAttendees = $get($prefix.'attendees') ?? [];

        $ticketTypes = $eventId
            ? TicketType::where('event_id', $eventId)->where('is_active', true)->orderBy('id')->get()
            : collect();

        $attendees = [];
        $number = 0;

        foreach ($ticketTypes as $ticketType) {
            $qty = (int) ($quantities->get($ticketType->id) ?? 0);

            if ($qty <= 0) {
                continue;
            }

            $existingGroup = $existingAttendees[$ticketType->id] ?? [];
            $group = [];

            for ($i = 0; $i < $qty; $i++) {
                $row = $existingGroup[$i] ?? [];
                $number++;
                $isMain = $number === 1;

                $row['ticket_type_id'] = $ticketType->id;
                $row['ticket_price'] = $ticketType->price;
                $row['_number'] = $number;
                $row['_is_main'] = $isMain;

                if (! array_key_exists('nationality', $row)) {
                    $row['nationality'] = 'OM';
                }

                $group[] = $row;
            }

            $attendees[$ticketType->id] = $group;
        }

        $set($prefix.'attendees', $attendees);

        self::calculateTotal($set, $get, $prefix);

        if ($get($prefix.'copy_contact_to_all')) {
            self::applyMainAttendeeNameToAll($set, $get, $prefix);
        }
    }

    // Copies the main (first) attendee's first/last name onto every other
    // attendee across all ticket-type groups.
    protected static function applyMainAttendeeNameToAll(Set $set, Get $get, string $prefix = ''): void
    {
        $attendees = $get($prefix.'attendees') ?? [];

        $mainFirstName = null;
        $mainLastName = null;

        foreach ($attendees as $group) {
            foreach ($group as $row) {
                if (! empty($row['_is_main'])) {
                    $mainFirstName = $row['first_name'] ?? null;
                    $mainLastName = $row['last_name'] ?? null;
                    break 2;
                }
            }
        }

        if ($mainFirstName === null && $mainLastName === null) {
            return;
        }

        foreach ($attendees as $ticketTypeId => $group) {
            foreach ($group as $index => $row) {
                if (! empty($row['_is_main'])) {
                    continue;
                }

                $attendees[$ticketTypeId][$index]['first_name'] = $mainFirstName;
                $attendees[$ticketTypeId][$index]['last_name'] = $mainLastName;
            }
        }

        $set($prefix.'attendees', $attendees);
    }

    protected static function rentalEvent(int|string|null $eventId): ?Event
    {
        $event = $eventId ? Event::find($eventId) : null;

        return $event?->isTimeRental() ? $event : null;
    }

    // The slots a rental covers from the picked start for the picked duration.
    protected static function rentalSlotIds(Get|\Closure $get, string $prefix = ''): array
    {
        $event = self::rentalEvent($get($prefix.'event_id'));
        $start = $event ? TimeSlot::where('event_id', $event->id)->find($get($prefix.'time_slot_id')) : null;

        return $start ? ($event->rentalRunFrom($start, (int) $get($prefix.'rental_duration'))?->pluck('id')->all() ?? []) : [];
    }

    protected static function calculateTotal(Set $set, Get $get, string $prefix = ''): void
    {
        $ticketPrice = 0;
        $servicesPrice = 0;

        $attendees = collect($get($prefix.'attendees') ?? [])->flatMap(fn ($group) => $group);

        $serviceIds = $attendees->flatMap(fn ($a) => $a['extra_service_ids'] ?? [])->unique();
        $services = ExtraService::whereIn('id', $serviceIds)->get()->keyBy('id');

        foreach ($attendees as $attendee) {
            if (isset($attendee['ticket_price'])) {
                $ticketPrice += (float) $attendee['ticket_price'];
            }

            foreach ($attendee['extra_service_ids'] ?? [] as $serviceId) {
                if (isset($services[$serviceId])) {
                    $servicesPrice += (float) $services[$serviceId]->price;
                }
            }
        }

        if ($rental = self::rentalEvent($get($prefix.'event_id'))) {
            // Display only: createRental() prices again under lock.
            $rental->load('rentalPriceRules');
            $ticketPrice = TimeSlot::findMany(self::rentalSlotIds($get, $prefix))->sum(fn (TimeSlot $slot) => $rental->rentalSlotPrice($slot));
        } else {
            // Every slot is a full-price booking of its own.
            $slotCount = max(1, count(self::selectedSlotIds($get($prefix.'time_slot_id'), $get($prefix.'extra_time_slot_ids'))));
            $ticketPrice *= $slotCount;
            $servicesPrice *= $slotCount;
        }

        $set($prefix.'ticket_price', number_format($ticketPrice, 3, '.', ''));
        $set($prefix.'services_price', number_format($servicesPrice, 3, '.', ''));
        $set($prefix.'total_price', number_format($ticketPrice + $servicesPrice, 3, '.', ''));

        $set($prefix.'payment_amount', number_format($ticketPrice + $servicesPrice, 3, '.', ''));
    }

    // Rendered HTML (may hold the currency icon): concatenate unescaped.
    protected static function money(mixed $amount, bool $free = false): string
    {
        return trim(view('partials.currency-amount', ['amount' => (float) ($amount ?: 0), 'free' => $free])->render());
    }

    protected static function renderTicketsRunningTotal(Get $get): HtmlString
    {
        $count = collect($get('ticket_quantities') ?? [])->sum();
        $slots = count(self::selectedSlotIds($get('time_slot_id'), $get('extra_time_slot_ids')));
        $label = __('booking.wizard.tickets_selected', ['count' => $count])
            .($slots > 1 ? ' × '.$slots.' '.__('booking.wizard.slot_count') : '');

        return new HtmlString(
            '<div class="flex items-center justify-between">'
            .'<span class="font-medium">'.e($label).'</span>'
            .'<span class="text-xl font-bold">'.self::money($get('ticket_price')).'</span>'
            .'</div>'
        );
    }

    protected static function renderExpressSummary(Get $get): HtmlString
    {
        $totalTickets = collect($get('ticket_quantities') ?? [])->sum();

        $rows = [
            ['label' => __('booking.wizard.express_summary.total_tickets'), 'value' => e((string) $totalTickets)],
            ['label' => __('booking.wizard.express_summary.subtotal'), 'value' => self::money($get('ticket_price'))],
            ['label' => __('booking.wizard.express_summary.services'), 'value' => self::money($get('services_price'))],
        ];

        $html = '<div class="grid grid-cols-1 gap-1 text-sm">';
        foreach ($rows as $row) {
            $html .= '<div class="flex justify-between gap-4 py-1 border-b border-gray-100 dark:border-gray-700">'
                .'<span class="font-medium text-gray-500 dark:text-gray-400">'.e($row['label']).'</span>'
                .'<span class="text-gray-800 dark:text-gray-100 text-right">'.$row['value'].'</span>'
                .'</div>';
        }
        $html .= '<div class="flex justify-between gap-4 pt-2 mt-1">'
            .'<span class="font-bold">'.e(__('booking.wizard.express_summary.total')).'</span>'
            .'<span class="text-lg font-bold">'.self::money($get('total_price')).'</span>'
            .'</div>';
        $html .= '</div>';

        return new HtmlString($html);
    }

    protected static function renderSummary(Get $get): HtmlString
    {
        $event = $get('event_id') ? Event::find($get('event_id')) : null;
        $slots = TimeSlot::whereIn('id', self::selectedSlotIds($get('time_slot_id'), $get('extra_time_slot_ids')))
            ->orderBy('date')->orderBy('start_time')->get();
        $attendees = collect($get('attendees') ?? [])->flatMap(fn ($group) => $group);
        $serviceIds = $attendees->flatMap(fn ($a) => $a['extra_service_ids'] ?? [])->unique();
        $services = ExtraService::whereIn('id', $serviceIds)->get();

        $quantities = collect($get('ticket_quantities') ?? [])->filter(fn ($qty) => (int) $qty > 0);
        $ticketTypes = TicketType::whereIn('id', $quantities->keys())->get()->keyBy('id');

        $rows = [];
        $rows[] = ['label' => __('booking.fields.event'), 'value' => $event?->getTranslation('title', app()->getLocale()) ?? '—'];
        $rows[] = ['label' => __('booking.fields.time_slot'), 'value' => $slots->map(fn ($slot) => self::slotDateTime($slot))->implode(', ') ?: '—'];
        if ($slots->count() > 1) {
            $rows[] = ['label' => __('booking.wizard.slot_count'), 'value' => $slots->count()];
        }
        $rows[] = ['label' => __('booking.fields.quantity'), 'value' => $attendees->count() ?: '—'];

        $ticketBreakdown = $quantities->map(function ($qty, $typeId) use ($ticketTypes) {
            $ticketType = $ticketTypes->get($typeId);

            return $ticketType ? $ticketType->getTranslation('name', app()->getLocale()).' × '.$qty : null;
        })->filter()->implode(', ');
        $rows[] = ['label' => __('booking.wizard.tickets_heading'), 'value' => $ticketBreakdown ?: '—'];

        $attendeeNames = $attendees
            ->map(fn ($a) => trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? '')))
            ->filter()
            ->implode(', ');

        $rows[] = ['label' => __('booking.wizard.attendee_names'), 'value' => $attendeeNames ?: '—'];

        $serviceNames = $services->map(fn ($s) => $s->getTranslation('name', app()->getLocale()))->implode(', ');
        $rows[] = ['label' => __('booking.fields.extra_services'), 'value' => $serviceNames ?: '—'];

        $html = '<div class="grid grid-cols-1 gap-1 text-sm">';
        foreach ($rows as $row) {
            $html .= '<div class="flex justify-between gap-4 py-1 border-b border-gray-100 dark:border-gray-700">'
                .'<span class="font-medium text-gray-500 dark:text-gray-400">'.e($row['label']).'</span>'
                .'<span class="text-gray-800 dark:text-gray-100 text-right">'.e($row['value']).'</span>'
                .'</div>';
        }
        $html .= '</div>';

        return new HtmlString($html);
    }

    public function createBooking(): void
    {
        $data = $this->form->getState();

        $attendeesData = collect($data['attendees'] ?? [])
            ->flatMap(fn ($group) => $group)
            ->map(fn ($attendee) => Arr::except($attendee, ['_number', '_is_main']))
            ->values()
            ->all();

        $payment = [
            'payment_method' => $data['payment_method'] ?? 'cash',
            'amount' => $data['payment_amount'] ?? 0,
            'reference' => $data['payment_reference'] ?? null,
            'notes' => $data['payment_notes'] ?? null,
        ];

        if (self::rentalEvent($data['event_id'] ?? null)) {
            $this->createRentalBooking($data, $attendeesData[0] ?? null, $payment);

            return;
        }

        $quantity = count($attendeesData);
        $minQty = (int) BookingSetting::get('min_tickets_per_booking', 1);

        if ($quantity < 1) {
            Notification::make()
                ->danger()
                ->title(__('booking.wizard.no_tickets_selected'))
                ->send();

            return;
        }

        if ($quantity < $minQty) {
            Notification::make()
                ->danger()
                ->title(__('booking.wizard.min_tickets_required', ['min' => $minQty]))
                ->send();

            return;
        }

        // The main slot keeps the chosen date, so a slot that doesn't match it is still refused.
        $slots = TimeSlot::whereIn('id', self::selectedSlotIds($data['time_slot_id'], $data['extra_time_slot_ids'] ?? []))
            ->orderBy('date')
            ->orderBy('start_time')
            ->get()
            ->map(fn (TimeSlot $slot) => [
                'event_id' => $data['event_id'],
                'time_slot_id' => $slot->id,
                'event_date' => $slot->id === (int) $data['time_slot_id'] ? $data['event_date'] : $slot->date->toDateString(),
            ])
            ->all();

        try {
            // Admin bookings may overbook (enforceCapacity: false); prices always come from the database.
            $bookings = app(StaffBookingService::class)->createForSlots(
                slots: $slots,
                attendees: $attendeesData,
                payment: $payment,
                enforceCapacity: false,
            );
        } catch (QueryException $e) {
            report($e);
            Notification::make()
                ->danger()
                ->title(__('booking.wizard.notifications.save_failed'))
                ->send();

            return;
        } catch (Exception $e) {
            Notification::make()
                ->danger()
                ->title($e->getMessage())
                ->send();

            return;
        }

        $this->createdBookings = new Collection($bookings);

        Notification::make()
            ->success()
            ->title(__('booking.wizard.notifications.created'))
            ->body(__('booking.wizard.notifications.created_body', ['reference' => $this->createdBookings->pluck('booking_reference')->implode(', ')]))
            ->send();
    }

    // A field can't be shared: rentals keep the capacity check even for staff.
    protected function createRentalBooking(array $data, ?array $booker, array $payment): void
    {
        $slotIds = self::rentalSlotIds(fn (string $key) => $data[$key] ?? null);

        if (! $booker || ! $slotIds) {
            Notification::make()->danger()->title(__('event_booking.rental.not_available'))->send();

            return;
        }

        try {
            $booking = app(StaffBookingService::class)->createRental(
                data: [
                    'event_id' => $data['event_id'],
                    'event_date' => $data['event_date'],
                    'time_slot_ids' => $slotIds,
                    'extra_service_counts' => array_count_values($booker['extra_service_ids'] ?? []),
                ],
                booker: $booker,
                payment: $payment,
            );
        } catch (Exception $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        $this->createdBookings = new Collection([$booking]);

        Notification::make()
            ->success()
            ->title(__('booking.wizard.notifications.created'))
            ->body(__('booking.wizard.notifications.created_body', ['reference' => $booking->booking_reference]))
            ->send();
    }

    public function startNewBooking(): void
    {
        $this->resetWizardForm();
    }

    public function printAttendeeTickets(): void
    {
        if (! $this->createdBookings) {
            return;
        }

        try {
            $this->createdBookings->each(fn (Booking $booking) => app(ThermalPrintService::class)->enqueueAttendeeTickets($booking));

            Notification::make()
                ->success()
                ->title(__('booking.notifications.tickets_queued'))
                ->send();
        } catch (Exception $e) {
            Notification::make()
                ->danger()
                ->title(__('booking.notifications.tickets_queue_failed'))
                ->body($e->getMessage())
                ->send();
        }
    }

    public function printReceipt(): void
    {
        if (! $this->createdBookings) {
            return;
        }

        try {
            $this->createdBookings->each(fn (Booking $booking) => app(ThermalPrintService::class)->enqueueReceipt($booking));

            Notification::make()
                ->success()
                ->title(__('booking.notifications.receipt_queued'))
                ->send();
        } catch (Exception $e) {
            Notification::make()
                ->danger()
                ->title(__('booking.notifications.receipt_queue_failed'))
                ->body($e->getMessage())
                ->send();
        }
    }

    public function getViewBookingUrl(Booking $booking): string
    {
        return BookingResource::getUrl('view', ['record' => $booking]);
    }
}
