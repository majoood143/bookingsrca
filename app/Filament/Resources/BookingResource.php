<?php

namespace App\Filament\Resources;

use App\Exceptions\SaleException;
use App\Filament\Resources\BookingResource\Pages\EditBooking;
use App\Filament\Resources\BookingResource\Pages\ListBookingActivities;
use App\Filament\Resources\BookingResource\Pages\ListBookings;
use App\Filament\Resources\BookingResource\Pages\ViewBooking;
use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\BookingSetting;
use App\Models\ExtraService;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\Printing\ThermalPrintService;
use App\Support\MessagingSettings;
use App\Support\SmsText;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class BookingResource extends Resource
{
    protected static ?string $model = Booking::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return __('booking.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('booking.navigation.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('booking.navigation.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([

                Section::make(__('booking.sections.event_selection'))
                    ->schema([
                        Select::make('event_id')
                            ->label(__('booking.fields.event'))
                            ->relationship('event', 'title', fn ($query) => $query->where('status', 'published'))
                            ->getOptionLabelFromRecordUsing(fn ($record) => $record->getTranslation('title', 'en'))
                            ->disabled()
                            ->native(false),

                        DatePicker::make('event_date')
                            ->label(__('booking.fields.event_date'))
                            ->disabled()
                            ->native(false)
                            ->displayFormat('Y-m-d'),

                        Select::make('time_slot_id')
                            ->label(__('booking.fields.time_slot'))
                            ->options(function (Get $get) {
                                if (! $get('event_id') || ! $get('event_date')) {
                                    return [];
                                }

                                return TimeSlot::where('event_id', $get('event_id'))
                                    ->where('is_active', true)
                                    ->where('business_date', $get('event_date'))
                                    ->orderBy('date')->orderBy('start_time')
                                    ->get()
                                    ->mapWithKeys(fn ($slot) => [
                                        $slot->id => $slot->getTimeRange().' ('.$slot->getRemainingCapacity().' available)',
                                    ]);
                            })
                            ->disabled()
                            ->native(false),

                        TextInput::make('quantity')
                            ->label(__('booking.fields.quantity'))
                            ->disabled(),
                    ])
                    ->columns(2)
                    ->collapsible(),

                Section::make(__('booking.sections.extra_services'))
                    ->schema([
                        CheckboxList::make('extra_services')
                            ->label(__('booking.fields.extra_services'))
                            ->options(function (Get $get) {
                                if (! $get('event_id')) {
                                    return [];
                                }

                                return ExtraService::where('event_id', $get('event_id'))
                                    ->where('is_active', true)
                                    ->get()
                                    ->mapWithKeys(fn ($service) => [
                                        $service->id => $service->getTranslation('name', 'en').
                                            ' — OMR '.number_format($service->price, 3),
                                    ]);
                            })
                            ->columns(2)
                            ->disabled(),
                    ])
                    ->visible(fn (Get $get) => BookingSetting::get('module_extra_services_enabled', true) && filled($get('event_id')))
                    ->collapsible()
                    ->collapsed(),

                Section::make(__('booking.sections.attendee_details'))
                    ->description(fn (Get $get) => __('booking.attendee_details_description', ['count' => (int) $get('quantity') ?: 1]))
                    ->schema([
                        Repeater::make('attendees')
                            ->label('')
                            ->id('attendees_repeater')
                            ->relationship('attendees')
                            ->schema([
                                Grid::make(2)
                                    ->schema([
                                        TextInput::make('first_name')
                                            ->label(__('booking.fields.first_name'))
                                            // Sold without a name (the event didn't ask for it): the booking must still save.
                                            ->required(fn (?BookingAttendee $record) => ! $record || filled($record->first_name))
                                            ->visible(fn () => (bool) BookingSetting::get('show_first_name', true))
                                            ->maxLength(255)
                                            ->placeholder(__('booking.placeholders.first_name')),

                                        TextInput::make('last_name')
                                            ->label(__('booking.fields.last_name'))
                                            // Sold without a name (the event didn't ask for it): the booking must still save.
                                            ->required(fn (?BookingAttendee $record) => ! $record || filled($record->last_name))
                                            ->visible(fn () => (bool) BookingSetting::get('show_last_name', true))
                                            ->maxLength(255)
                                            ->placeholder(__('booking.placeholders.last_name')),
                                    ]),

                                Grid::make(2)
                                    ->schema([
                                        TextInput::make('email')
                                            ->label(__('booking.fields.email'))
                                            ->email()
                                            ->required()
                                            ->maxLength(255)
                                            ->placeholder(__('booking.placeholders.email')),

                                        TextInput::make('phone')
                                            ->label(__('booking.fields.phone'))
                                            ->tel()
                                            ->maxLength(20)
                                            ->placeholder(__('booking.placeholders.phone'))
                                            ->helperText(__('event_booking.step5.phone_hint')),
                                    ]),

                                Grid::make(3)
                                    ->schema([
                                        DatePicker::make('date_of_birth')
                                            ->label(__('booking.fields.date_of_birth'))
                                            ->native(false)
                                            ->maxDate(now())
                                            ->minDate(fn () => now()->subYears((int) BookingSetting::get('max_attendee_age_years', 75)))
                                            ->placeholder(__('booking.placeholders.date'))
                                            ->visible(fn () => (bool) BookingSetting::get('show_date_of_birth', true)),

                                        Select::make('gender')
                                            ->label(__('booking.fields.gender'))
                                            ->options(__('booking.options.gender'))
                                            ->native(false)
                                            ->placeholder(__('booking.placeholders.gender'))
                                            ->visible(fn () => (bool) BookingSetting::get('show_gender', true)),

                                        Select::make('nationality')
                                            ->label(__('booking.fields.nationality'))
                                            ->required()
                                            ->searchable()
                                            ->native(false)
                                            ->options(__('booking.options.nationality'))
                                            ->placeholder(__('booking.placeholders.nationality'))
                                            ->visible(fn () => (bool) BookingSetting::get('show_nationality', true)),
                                    ]),

                                Grid::make(2)
                                    ->schema([
                                        Select::make('ticket_type_id')
                                            ->label(__('booking.fields.ticket_type'))
                                            ->options(function (Get $get) {
                                                $eventId = $get('../../event_id');
                                                if (! $eventId) {
                                                    return [];
                                                }

                                                return TicketType::where('event_id', $eventId)
                                                    ->where('is_active', true)
                                                    ->get()
                                                    ->mapWithKeys(fn ($ticket) => [
                                                        $ticket->id => $ticket->getTranslation('name', 'en').
                                                            ' - '.BookingSetting::currencySymbol().' '.number_format($ticket->price, 3).
                                                            ' ('.$ticket->getRemainingQuantity().' available)',
                                                    ]);
                                            })
                                            ->disabled()
                                            ->native(false)
                                            ->helperText(__('booking.ticket_type_helper')),

                                        TextInput::make('ticket_price')
                                            ->label(__('booking.fields.ticket_price'))
                                            // ->numeric()
                                            ->prefix(fn () => new HtmlString(view('partials.currency-label')->render()))
                                            ->disabled()
                                            ->formatStateUsing(fn ($state) => number_format((float) ($state ?? 0), 3, '.', ''))
                                            ->visible(fn (Get $get) => filled($get('ticket_type_id'))),
                                    ]),

                                Placeholder::make('ticket_info')
                                    ->label(__('booking.fields.ticket_info'))
                                    ->content(function ($record) {
                                        if (! $record) {
                                            return new HtmlString("
                                <div class='text-sm text-gray-500 italic'>
                                    ".__('booking.ticket_info.will_generate').'
                                </div>
                            ');
                                        }

                                        $emailStatus = $record->email_sent
                                            ? '<span class="text-green-600">✓ '.__('booking.ticket_info.sent_on', ['date' => $record->email_sent_at->format('M d, H:i')]).'</span>'
                                            : '<span class="text-gray-500">'.__('booking.ticket_info.not_sent').'</span>';

                                        $checkinStatus = $record->checked_in
                                            ? '<span class="text-blue-600">✓ '.__('booking.ticket_info.checked_in_on', ['date' => $record->checked_in_at->format('M d, H:i')]).'</span>'
                                            : '<span class="text-gray-500">'.__('booking.ticket_info.not_checked_in').'</span>';

                                        return new HtmlString("
                            <div class='space-y-2 text-sm'>
                                <div class='flex items-center gap-2'>
                                    <span class='font-semibold'>".__('booking.ticket_info.ticket_number')."</span>
                                    <code class='bg-gray-100 px-2 py-1 rounded'>{$record->ticket_number}</code>
                                </div>
                                <div class='flex items-center gap-2'>
                                    <span class='font-semibold'>".__('booking.ticket_info.email_label')."</span>
                                    {$emailStatus}
                                </div>
                                <div class='flex items-center gap-2'>
                                    <span class='font-semibold'>".__('booking.ticket_info.checkin_label')."</span>
                                    {$checkinStatus}
                                </div>
                            </div>
                        ");
                                    })
                                    ->visible(fn ($record) => $record !== null),
                            ])
                            ->itemLabel(
                                fn (array $state): ?string => ($name = trim(($state['first_name'] ?? '').' '.($state['last_name'] ?? ''))) !== ''
                                    ? '👤 '.$name
                                    : (isset($state['id'])
                                        ? __('booking.attendee_id', ['id' => $state['id']])
                                        : __('booking.attendee_new'))
                            )
                            ->defaultItems(function (Get $get, $record) {
                                if ($record) {
                                    return count($record->attendees ?? []);
                                }

                                return (int) $get('quantity') ?: 1;
                            })
                            ->columnSpanFull()
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->cloneable(false),
                    ])
                    ->visible(fn (Get $get) => filled($get('quantity')) && (int) $get('quantity') > 0)
                    ->collapsible(),

                Section::make(__('booking.sections.pricing'))
                    ->schema([
                        TextInput::make('ticket_price')
                            ->label(__('booking.fields.ticket_price'))
                            // ->numeric()
                            ->step(0.001)
                            ->prefix(fn () => new HtmlString(view('partials.currency-label')->render()))
                            ->disabled()
                            ->formatStateUsing(fn ($state) => number_format((float) ($state ?? 0), 3, '.', '')),

                        TextInput::make('services_price')
                            ->label(__('booking.fields.services_price'))
                            // ->numeric()
                            ->step(0.001)
                            ->prefix(fn () => new HtmlString(view('partials.currency-label')->render()))
                            ->disabled()
                            ->formatStateUsing(fn ($state) => number_format((float) ($state ?? 0), 3, '.', '')),

                        TextInput::make('total_price')
                            ->label(__('booking.fields.total_price'))
                            // ->numeric()
                            ->step(0.001)
                            ->prefix(fn () => new HtmlString(view('partials.currency-label')->render()))
                            ->disabled()
                            ->formatStateUsing(fn ($state) => number_format((float) ($state ?? 0), 3, '.', '')),
                    ])
                    ->columns(3)
                    ->collapsible(),

                Section::make(__('booking.sections.booking_settings'))
                    ->schema([
                        TextInput::make('booking_reference')
                            ->label(__('booking.fields.booking_reference'))
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn ($record) => $record !== null),

                        Select::make('source')
                            ->label(__('booking.fields.source'))
                            ->options(__('booking.options.source'))
                            ->disabled()
                            ->dehydrated(false)
                            ->native(false)
                            ->visible(fn ($record) => $record !== null),

                        TextInput::make('created_by')
                            ->label(__('booking.fields.created_by'))
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn ($record) => $record?->createdBy?->name ?? __('booking.fields.created_by_online'))
                            ->visible(fn ($record) => $record !== null && $record->source === 'admin'),

                        TextInput::make('added_to')
                            ->label(__('booking.fields.added_to'))
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn ($record) => $record?->parentBooking?->booking_reference)
                            ->visible(fn ($record) => (bool) $record?->parent_booking_id),

                        TextInput::make('later_sales')
                            ->label(__('booking.fields.later_sales'))
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn ($record) => $record?->laterSales->map(fn (Booking $sale) => $sale->booking_reference.' ('.__("booking.options.status.{$sale->status}").')')->implode(', '))
                            ->visible(fn ($record) => (bool) $record?->laterSales->isNotEmpty()),

                    ])
                    ->columns(2)
                    ->visible(fn ($record) => $record !== null)
                    ->collapsible(),

                Section::make(__('booking.payments.title'))
                    ->schema([
                        TextInput::make('total_paid')
                            ->label(__('booking.payments.summary.total_paid'))
                            ->prefix(fn () => new HtmlString(view('partials.currency-label')->render()))
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn ($record) => number_format($record?->total_paid ?? 0, 3)),

                        TextInput::make('balance_due')
                            ->label(__('booking.payments.summary.balance_due'))
                            ->prefix(fn () => new HtmlString(view('partials.currency-label')->render()))
                            ->disabled()
                            ->dehydrated(false)
                            ->formatStateUsing(fn ($record) => number_format($record?->balance_due ?? 0, 3)),
                    ])
                    ->columns(2)
                    ->visible(fn ($record) => $record !== null)
                    ->collapsible(),
            ])
            ->columns(1);
    }

    /** @param  Collection<int, Booking>  $records  a slot is offered when at least one of them can move to it */
    protected static function rescheduleSlotOptions(Collection $records, ?string $date): Collection
    {
        // A slot belongs to one event, so bookings of several have none in common.
        if ($records->pluck('event_id')->unique()->count() !== 1) {
            return collect();
        }

        return TimeSlot::where('event_id', $records->first()->event_id)
            ->where('date', $date ? Carbon::parse($date)->toDateString() : null)
            ->sellable()
            ->orderBy('start_time')
            ->get()
            ->filter(function (TimeSlot $slot) use ($records) {
                $left = $slot->getRemainingCapacity();

                return $records->contains(fn (Booking $record) => $record->time_slot_id !== $slot->id && $record->quantity <= $left);
            })
            ->mapWithKeys(fn (TimeSlot $slot) => [$slot->id => __('booking.reschedule.slot_option', [
                'time' => $slot->getTimeRange(),
                'left' => $slot->getRemainingCapacity(),
            ])]);
    }

    // Who the new day is for, and whether what was bought is normally sold then: moving keeps the price paid.
    protected static function rescheduleDayHint(Collection $records, ?string $date): ?string
    {
        if (! $date || $records->isEmpty()) {
            return null;
        }

        $date = substr($date, 0, 10);
        $event = $records->first()->event;
        $day = $event->specialDay($date);
        $otherPrice = $records->contains(fn (Booking $record) => $record->attendees->pluck('ticketType')->filter()
            ->concat($record->extraServices)->contains(fn ($item) => ! $event->sellsOn($item, $date)));

        return implode(' · ', array_filter([
            $day ? "{$day['icon']} {$day['label']}" : null,
            $otherPrice ? __('booking.reschedule.other_price') : null,
        ])) ?: null;
    }

    /** @return array<string, string> the ways staff can reach customers now */
    protected static function noticeChannels(): array
    {
        return collect(MessagingSettings::ticketChannels())
            ->mapWithKeys(fn (string $channel) => [$channel => __("access_point.sale.{$channel}")])->all();
    }

    // The form of the single and the bulk reschedule.
    protected static function rescheduleSchema(Collection $records): array
    {
        $told = $records->where('status', Booking::STATUS_CONFIRMED);
        $channels = self::noticeChannels();

        return [
            DatePicker::make('event_date')
                ->label(__('booking.reschedule.date'))
                ->helperText(fn (Get $get) => self::rescheduleDayHint($records, $get('event_date')))
                ->native(false)
                ->minDate(today())
                ->default($records->first()?->event_date)
                ->required()
                ->live()
                ->afterStateUpdated(function (Set $set, ?string $state) use ($records) {
                    $options = self::rescheduleSlotOptions($records, $state);
                    $set('time_slot_id', $options->count() === 1 ? $options->keys()->first() : null);
                }),
            Select::make('time_slot_id')
                ->label(__('booking.reschedule.slot'))
                ->helperText($records->pluck('event_id')->unique()->count() > 1 ? __('booking.reschedule.one_event') : null)
                ->options(fn (Get $get) => self::rescheduleSlotOptions($records, $get('event_date')))
                ->required()
                ->live()
                ->native(false),
            CheckboxList::make('channels')
                ->label(__('booking.reschedule.channels'))
                ->helperText(__('booking.reschedule.channels_help'))
                ->options($channels)
                ->default(array_keys($channels))
                ->live()
                ->visible($told->isNotEmpty() && $channels !== []),
            // Only the languages these customers booked in.
            ...$told->groupBy(fn (Booking $record) => self::noticeLanguage($record))
                ->flatMap(fn (Collection $customers, string $language) => self::noticeFields($customers, $language))->all(),
        ];
    }

    protected static function noticeLanguage(Booking $record): string
    {
        return $record->locale === 'ar' ? 'ar' : 'en';
    }

    /** The text in one language and, under it, what the first of its customers would read. */
    protected static function noticeFields(Collection $customers, string $language): array
    {
        $field = "notice_{$language}";
        $example = $customers->first();
        $direction = $language === 'ar' ? 'rtl' : 'ltr';

        return [
            Textarea::make($field)
                ->label(__("booking.reschedule.{$field}"))
                ->hint(__('booking.reschedule.notice_hint'))
                ->default(__('booking.reschedule.notice', locale: $language))
                ->rows(6)
                ->maxLength(1000)
                ->required()
                ->live(debounce: 400)
                ->extraInputAttributes(['dir' => $direction])
                // By phone the link is the only way to the new tickets; the email has them attached.
                ->rule(fn (Get $get) => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                    if (in_array('message', $get('channels') ?? [], true) && ! str_contains((string) $value, ':link')) {
                        $fail(__('general_settings.fields.ticket_sms_text_needs_link'));
                    }
                })
                ->visible(fn (Get $get) => filled($get('channels'))),
            Placeholder::make("preview_{$language}")
                ->label(__('booking.reschedule.preview', ['reference' => $example->booking_reference]))
                ->content(function (Get $get) use ($customers, $example, $field, $direction) {
                    $slot = TimeSlot::where('event_id', $example->event_id)->find($get('time_slot_id'));

                    if (! $slot) {
                        return __('booking.reschedule.preview_wait');
                    }

                    $text = $example->rescheduleNotice((string) $get($field), $slot);

                    return new HtmlString('<div dir="'.$direction.'">'.nl2br(e($text)).'</div><small>'
                        .e(__('booking.reschedule.preview_count', ['customers' => $customers->count(), ...SmsText::measure($text)])).'</small>');
                })
                ->visible(fn (Get $get) => filled($get('channels'))),
        ];
    }

    /**
     * Moves one booking and, when it is confirmed and a channel was chosen, tells the customer.
     *
     * @return bool whether a message is on its way
     *
     * @throws \Exception when it cannot move, see Booking::reschedule()
     */
    protected static function moveAndTell(Booking $record, array $data): bool
    {
        $slot = TimeSlot::findOrFail($data['time_slot_id']);
        $template = $data['notice_'.self::noticeLanguage($record)] ?? null;
        $notice = filled($template) ? $record->rescheduleNotice($template, $slot) : null;

        $record->reschedule($slot->id);

        if ($notice === null || empty($data['channels']) || $record->status !== Booking::STATUS_CONFIRMED || $record->attendees->isEmpty()) {
            return false;
        }

        $record->sendConfirmationNotifications($data['channels'], $notice);

        return true;
    }

    protected static function noticeQueuedText(int $count): ?string
    {
        return $count ? __('booking.reschedule.notice_queued', ['count' => $count, 'filter' => __('booking.reschedule.notice_failed_filter')]) : null;
    }

    // Cancels or refunds from the table or the view page; a refusal is shown and stops the action.
    public static function closeOrExplain(Action $action, Closure $close): void
    {
        try {
            $close();
        } catch (SaleException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
            $action->cancel();
        }
    }

    // Shared by the bookings table and the booking view page.
    public static function rescheduleAction(): Action
    {
        return Action::make('reschedule')
            ->label(__('booking.reschedule.label'))
            ->icon('heroicon-o-calendar-days')
            ->color('warning')
            ->modalDescription(__('booking.reschedule.description'))
            ->schema(fn (Booking $record) => self::rescheduleSchema(collect([$record])))
            ->action(function (Booking $record, array $data, Action $action) {
                try {
                    $told = self::moveAndTell($record, $data);
                } catch (\Exception $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('booking.reschedule.done'))->body(self::noticeQueuedText((int) $told))->send();
            })
            ->visible(fn (Booking $record) => in_array($record->status, [Booking::STATUS_PENDING, Booking::STATUS_CONFIRMED], true)
                && ! $record->parent_booking_id
                && (auth()->user()?->can('update', $record) ?? false));
    }

    // Each booking moves on its own, so one that does not fit holds back nobody else.
    public static function bulkRescheduleAction(): BulkAction
    {
        return BulkAction::make('reschedule')
            ->label(__('booking.reschedule.label'))
            ->icon('heroicon-o-calendar-days')
            ->color('warning')
            ->modalDescription(fn (Collection $records) => __('booking.reschedule.bulk_description', ['bookings' => $records->count(), 'places' => $records->sum('quantity')]))
            ->schema(fn (Collection $records) => self::rescheduleSchema($records))
            ->action(function (Collection $records, array $data) {
                $moved = $told = 0;
                $refused = [];

                foreach ($records->sortBy('id') as $record) {
                    try {
                        $told += (int) self::moveAndTell($record, $data);
                        $moved++;
                    } catch (\Exception $e) {
                        $refused[$e->getMessage()][] = $record->booking_reference;
                    }
                }

                $body = collect($refused)->map(fn (array $references, string $why) => e($why).' '.implode(', ', $references))
                    ->prepend(self::noticeQueuedText($told))->filter()->implode('<br>');

                Notification::make()
                    ->status(match (true) {
                        $refused === [] => 'success',
                        $moved === 0 => 'danger',
                        default => 'warning',
                    })
                    ->title(__('booking.reschedule.bulk_done', ['moved' => $moved, 'failed' => $records->count() - $moved]))
                    ->body($body)
                    ->persistent()
                    ->send();
            })
            ->visible(fn () => auth()->user()?->can('update', new Booking) ?? false)
            ->deselectRecordsAfterCompletion();
    }

    public static function resendNoticeAction(): Action
    {
        return self::configureResend(Action::make('resend_reschedule_notice'))
            ->action(fn (Booking $record, array $data) => self::resendNotices(collect([$record]), $data['channels']))
            ->visible(fn (Booking $record) => $record->status === Booking::STATUS_CONFIRMED
                && $record->rescheduleNoticeStatus() === Booking::SEND_FAILED
                && self::noticeChannels() !== []
                && (auth()->user()?->can('update', $record) ?? false));
    }

    public static function bulkResendNoticeAction(): BulkAction
    {
        return self::configureResend(BulkAction::make('resend_reschedule_notice'), [
            Toggle::make('include_sent')
                ->label(__('booking.reschedule.include_sent'))
                ->helperText(__('booking.reschedule.include_sent_help')),
        ])
            ->action(fn (Collection $records, array $data) => self::resendNotices($records, $data['channels'], $data['include_sent'] ?? false))
            ->visible(fn () => self::noticeChannels() !== [] && (auth()->user()?->can('update', new Booking) ?? false))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * @template T of Action
     *
     * @param  T  $action
     * @return T
     */
    protected static function configureResend(Action $action, array $extraFields = []): Action
    {
        return $action
            ->label(__('booking.reschedule.resend'))
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->modalDescription(__('booking.reschedule.resend_description'))
            ->schema([
                CheckboxList::make('channels')
                    ->label(__('booking.reschedule.channels'))
                    ->options(self::noticeChannels())
                    ->default(array_keys(self::noticeChannels()))
                    ->required(),
                ...$extraFields,
            ]);
    }

    protected static function resendNotices(Collection $records, array $channels, bool $includeSent = false): void
    {
        // Read again: a send may have gone through since the table was loaded.
        $groups = Booking::whereKey($records->pluck('id'))->with('attendees')->get()
            ->groupBy(fn (Booking $record) => $record->status === Booking::STATUS_CONFIRMED ? ($record->rescheduleNoticeStatus() ?? 'none') : 'none');

        // One still on its way is never sent twice.
        $again = collect([Booking::SEND_FAILED, ...($includeSent ? [Booking::SEND_SENT] : [])])->flatMap(fn (string $status) => $groups->pull($status, []));
        $again->each(fn (Booking $record) => $record->sendConfirmationNotifications($channels, $record->reschedule_notice));

        $skipped = collect([Booking::SEND_SENT, Booking::SEND_SENDING, 'none'])->filter(fn (string $why) => $groups->has($why))
            ->map(fn (string $why) => __("booking.reschedule.skipped.{$why}", ['count' => $groups[$why]->count()]));

        Notification::make()
            ->status($again->isEmpty() ? 'warning' : 'success')
            ->title(__('booking.reschedule.resent', ['count' => $again->count()]))
            ->body($skipped->implode('<br>'))
            ->persistent()
            ->send();
    }

    public static function whatsappAction(): Action
    {
        return Action::make('whatsapp_chat')
            ->label(__('booking.actions.whatsapp_chat'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('success')
            ->url(fn (Booking $record) => $record->whatsappUrl(), shouldOpenInNewTab: true)
            ->visible(fn (Booking $record) => $record->whatsappUrl() !== null)
            ->tooltip(__('booking.tooltips.whatsapp_chat'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['event', 'attendees', 'timeSlot', 'timeSlots', 'extraServices', 'laterSales.extraServices']))
            ->columns([
                TextColumn::make('booking_reference')
                    ->label(__('booking.columns.reference'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->toggleable()
                    ->copyable(),

                TextColumn::make('attendees_count')
                    ->counts('attendees')
                    ->label(__('booking.columns.attendees'))
                    ->badge()
                    ->color('primary')
                    ->toggleable()
                    ->summarize(Sum::make()),

                TextColumn::make('firstAttendee.phone')
                    ->label(__('booking.columns.attendee_phone'))
                    ->placeholder('—')
                    ->searchable()
                    ->copyable()
                    ->badge()
                    ->color('primary')
                    ->toggleable(),

                TextColumn::make('firstAttendee.identity_number')
                    ->label(__('booking.columns.attendee_identity'))
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable()
                    ->visible(fn () => (bool) BookingSetting::get('show_identity_number', true)),

                TextColumn::make('firstAttendee.email')
                    ->label(__('booking.columns.attendee_email'))
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('event.title')
                    ->label(__('booking.columns.event'))
                    ->getStateUsing(fn ($record) => $record->event->getTranslation('title', app()->getLocale()))
                    ->searchable()
                    ->toggleable()
                    ->wrap()
                    ->limit(30),

                TextColumn::make('event_date')
                    ->label(__('booking.columns.date'))
                    ->date('M d, Y')
                    ->toggleable()
                    ->sortable(),

                TextColumn::make('timeSlot.time_range')
                    ->label(__('booking.columns.time'))
                    ->getStateUsing(fn ($record) => $record->timeRangeLabel())
                    ->badge()
                    ->toggleable()
                    ->color('info'),

                // TextColumn::make('quantity')
                //     ->label(__('booking.columns.quantity'))
                //     ->alignCenter(),

                TextColumn::make('total_price')
                    ->label(__('booking.columns.total'))
                    ->html()
                    ->formatStateUsing(fn ($state) => view('partials.currency-amount', ['amount' => (float) $state])->render())
                    ->weight('bold')
                    ->color('success')
                    ->toggleable()
                    ->summarize(Sum::make()),

                BadgeColumn::make('status')
                    ->label(__('booking.columns.status'))
                    ->toggleable()
                    ->colors([
                        'warning' => 'pending',
                        'success' => 'confirmed',
                        'danger' => 'cancelled',
                        'primary' => 'checked_in',
                        'gray' => 'refunded',
                    ]),

                BadgeColumn::make('source')
                    ->label(__('booking.columns.source'))
                    ->formatStateUsing(fn ($state) => __('booking.options.source')[$state] ?? $state)
                    ->toggleable()
                    ->colors([
                        'info' => 'online',
                        'gray' => 'admin',
                        'success' => 'kiosk',
                        'warning' => Booking::SOURCE_ACCESS_POINT,
                    ]),

                TextColumn::make('reschedule_notice_status')
                    ->label(__('booking.reschedule.notice_status'))
                    ->getStateUsing(fn (Booking $record) => $record->rescheduleNoticeStatus())
                    ->formatStateUsing(fn (string $state) => __("booking.reschedule.notice_statuses.{$state}"))
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        Booking::SEND_SENT => 'success',
                        Booking::SEND_FAILED => 'danger',
                        default => 'gray',
                    })
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('createdBy.name')
                    ->label(__('booking.columns.created_by'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label(__('booking.columns.booked_at'))
                    ->dateTime('M d, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label(__('booking.fields.status'))
                    ->options(__('booking.options.status'))
                    ->multiple(),

                SelectFilter::make('source')
                    ->label(__('booking.fields.source'))
                    ->options(__('booking.options.source'))
                    ->multiple(),

                SelectFilter::make('event')
                    ->label(__('booking.fields.event'))
                    ->relationship('event', 'title')
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->getTranslation('title', 'en'))
                    ->searchable()
                    ->preload()
                    ->multiple(),

                Filter::make('event_date')
                    ->label(__('booking.fields.event_date'))
                    ->schema([
                        DatePicker::make('event_date_from')
                            ->label(__('booking.filters.event_date_from'))
                            ->native(false),
                        DatePicker::make('event_date_until')
                            ->label(__('booking.filters.event_date_until'))
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['event_date_from'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('event_date', '>=', $date),
                            )
                            ->when(
                                $data['event_date_until'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('event_date', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['event_date_from'] ?? null) {
                            $indicators[] = __('booking.filters.event_date_from').' '.$data['event_date_from'];
                        }

                        if ($data['event_date_until'] ?? null) {
                            $indicators[] = __('booking.filters.event_date_until').' '.$data['event_date_until'];
                        }

                        return $indicators;
                    }),

                SelectFilter::make('time_slot_id')
                    ->label(__('booking.fields.time_slot'))
                    ->options(function ($livewire) {
                        $eventDateFilter = $livewire->getTableFilterState('event_date') ?? [];
                        $from = $eventDateFilter['event_date_from'] ?? null;
                        $until = $eventDateFilter['event_date_until'] ?? null;

                        return TimeSlot::query()
                            ->when($from, fn ($query, $date) => $query->whereDate('date', '>=', $date))
                            ->when($until, fn ($query, $date) => $query->whereDate('date', '<=', $date))
                            ->orderBy('date')
                            ->orderBy('start_time')
                            ->get()
                            ->mapWithKeys(fn ($slot) => [
                                $slot->id => $slot->date->format('Y-m-d').' - '.$slot->getTimeRange(),
                            ])
                            ->toArray();
                    })
                    ->searchable()
                    ->multiple(),

                Filter::make('booked_at')
                    ->label(__('booking.filters.booked_at'))
                    ->schema([
                        DatePicker::make('booked_at_from')
                            ->label(__('booking.filters.booked_date_from'))
                            ->native(false),
                        DatePicker::make('booked_at_until')
                            ->label(__('booking.filters.booked_date_until'))
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['booked_at_from'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date),
                            )
                            ->when(
                                $data['booked_at_until'] ?? null,
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['booked_at_from'] ?? null) {
                            $indicators[] = __('booking.filters.booked_date_from').' '.$data['booked_at_from'];
                        }

                        if ($data['booked_at_until'] ?? null) {
                            $indicators[] = __('booking.filters.booked_date_until').' '.$data['booked_at_until'];
                        }

                        return $indicators;
                    }),

                Filter::make('reschedule_notice_failed')
                    ->label(__('booking.reschedule.notice_failed_filter'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->rescheduleNoticeFailed()),

                // Thawani took the money but the booking couldn't be revived (its
                // seats were resold, or it had been cancelled by an admin) — these
                // need a manual refund or a manual confirmation.
                Filter::make('paid_but_cancelled')
                    ->label(__('booking.filters.paid_but_cancelled'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('status', 'cancelled')->where('payment_status', 'paid')),

            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),

                    self::whatsappAction(),

                    Action::make('resend_tickets')
                        ->label(__('booking.actions.resend_tickets'))
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->action(function (Booking $record) {
                            if ($record->sendAllTickets()) {
                                Notification::make()
                                    ->success()
                                    ->title(__('booking.notifications.tickets_sent'))
                                    ->body(__('booking.notifications.tickets_sent_body', ['count' => $record->attendees->count()]))
                                    ->send();
                            } else {
                                Notification::make()
                                    ->danger()
                                    ->title(__('booking.notifications.tickets_partial'))
                                    ->body(__('booking.notifications.tickets_partial_body'))
                                    ->send();
                            }
                        })
                        ->requiresConfirmation()
                        ->modalHeading(__('booking.modals.resend_tickets_heading'))
                        ->modalDescription(
                            fn ($record) => __('booking.modals.resend_tickets_description', ['count' => $record->attendees->count()])
                        )
                        ->modalSubmitActionLabel(__('booking.modals.resend_tickets_submit'))
                        ->visible(fn (Booking $record) => in_array($record->status, ['confirmed', 'checked_in']))
                        ->tooltip(__('booking.tooltips.resend_tickets')),

                    Action::make('download_pdf')
                        ->label(__('booking.actions.download_pdf'))
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('info')
                        ->action(function (Booking $record) {
                            return response()->streamDownload(
                                function () use ($record) {
                                    echo $record->generateSummaryPdf();
                                },
                                'booking-'.$record->booking_reference.'.pdf'
                            );
                        })
                        ->disabled(fn (Booking $record) => in_array($record->status, ['cancelled', 'refunded']))
                        ->tooltip(__('booking.tooltips.download_pdf')),

                    Action::make('print_receipt')
                        ->label(__('booking.actions.print_receipt'))
                        ->icon('heroicon-o-printer')
                        ->color('gray')
                        ->action(function (Booking $record) {
                            try {
                                app(ThermalPrintService::class)->enqueueReceipt($record);

                                Notification::make()
                                    ->success()
                                    ->title(__('booking.notifications.receipt_queued'))
                                    ->send();
                            } catch (\Throwable $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('booking.notifications.receipt_queue_failed'))
                                    ->body($e->getMessage())
                                    ->send();
                            }
                        })
                        ->disabled(fn (Booking $record) => in_array($record->status, ['cancelled', 'refunded']))
                        ->tooltip(__('booking.tooltips.print_receipt')),

                    Action::make('print_tickets')
                        ->label(__('booking.actions.print_tickets'))
                        ->icon('heroicon-o-ticket')
                        ->color('gray')
                        ->action(function (Booking $record) {
                            try {
                                app(ThermalPrintService::class)->enqueueAttendeeTickets($record);

                                Notification::make()
                                    ->success()
                                    ->title(__('booking.notifications.tickets_queued'))
                                    ->send();
                            } catch (\Throwable $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('booking.notifications.tickets_queue_failed'))
                                    ->body($e->getMessage())
                                    ->send();
                            }
                        })
                        ->disabled(fn (Booking $record) => in_array($record->status, ['cancelled', 'refunded']))
                        ->tooltip(__('booking.tooltips.print_tickets')),

                    Action::make('view_attendees')
                        ->label(__('booking.actions.view_attendees'))
                        ->icon('heroicon-o-users')
                        ->color('info')
                        ->modalHeading(fn ($record) => __('booking.actions.view_attendees').' - '.$record->booking_reference)
                        ->modalContent(function ($record) {
                            return view('filament.modals.booking-attendees-wrapper', [
                                'booking' => $record,
                            ]);
                        })
                        ->modalWidth('5xl')
                        ->slideOver(),

                    Action::make('view_agent_details')
                        ->label(__('booking.actions.view_agent_details'))
                        ->icon('heroicon-o-device-phone-mobile')
                        ->color('gray')
                        ->modalHeading(fn ($record) => __('booking.actions.view_agent_details').' - '.$record->booking_reference)
                        ->modalContent(fn ($record) => view('filament.modals.booking-agent-details', [
                            'booking' => $record,
                            'device' => $record->getDeviceInfo(),
                        ]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('booking.actions.close'))
                        ->modalWidth('lg')
                        ->tooltip(__('booking.tooltips.view_agent_details'))
                        ->slideOver(),

                    Action::make('view_gateway_logs')
                        ->label(__('booking.actions.view_gateway_logs'))
                        ->icon('heroicon-o-shield-exclamation')
                        ->color('gray')
                        ->modalHeading(fn ($record) => __('booking.actions.view_gateway_logs').' - '.$record->booking_reference)
                        ->modalContent(fn ($record) => view('filament.modals.payment-gateway-logs', [
                            'logs' => $record->gatewayLogs,
                        ]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel(__('booking.actions.close'))
                        ->modalWidth('5xl')
                        ->visible(function () {
                            /** @var User|null $user */
                            $user = Auth::user();

                            return $user?->hasRole('super_admin') ?? false;
                        })
                        ->tooltip(__('booking.tooltips.view_gateway_logs'))
                        ->slideOver(),

                    Action::make('confirm')
                        ->label(__('booking.actions.confirm'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->schema([
                            Grid::make(2)->schema([
                                Select::make('payment_method')
                                    ->label(__('booking.payments.fields.method'))
                                    ->options([
                                        'cash' => __('booking.payments.methods.cash'),
                                        'credit_debit' => __('booking.payments.methods.credit_debit'),
                                        'partial' => __('booking.payments.methods.partial'),
                                    ])
                                    ->default('cash')
                                    ->required()
                                    ->native(false)
                                    ->live(),

                                TextInput::make('amount')
                                    ->label(__('booking.payments.fields.amount'))
                                    ->numeric()
                                    ->prefix(fn () => new HtmlString(view('partials.currency-label')->render()))
                                    ->minValue(0)
                                    ->required()
                                    ->default(fn (Booking $record) => round($record->balance_due, 3))
                                    ->helperText(fn (Booking $record) => __('booking.payments.summary.balance_due').': '.BookingSetting::currencySymbol().' '.number_format($record->balance_due, 3)),
                            ]),

                            TextInput::make('reference')
                                ->label(__('booking.payments.fields.reference'))
                                ->required(fn (Get $get) => $get('payment_method') === 'credit_debit')
                                ->maxLength(255),

                            Textarea::make('notes')
                                ->label(__('booking.payments.fields.notes'))
                                ->rows(2),
                        ])
                        ->action(function (Booking $record, array $data) {
                            $record->recordPaymentAndConfirm($data);
                            Notification::make()
                                ->success()
                                ->title(__('booking.notifications.booking_confirmed'))
                                ->body(__('booking.notifications.booking_confirmed_body'))
                                ->send();
                        })
                        ->requiresConfirmation()
                        ->modalHeading(__('booking.modals.confirm_payment_heading'))
                        ->modalDescription(fn (Booking $record) => __('booking.modals.confirm_payment_description', ['amount' => number_format($record->balance_due, 3)]))
                        ->modalSubmitActionLabel(__('booking.modals.confirm_payment_submit'))
                        ->visible(fn (Booking $record) => $record->status === 'pending'),

                    self::rescheduleAction(),

                    self::resendNoticeAction(),

                    Action::make('cancel')
                        ->label(__('booking.actions.cancel'))
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->action(function (Booking $record, Action $action) {
                            self::closeOrExplain($action, fn () => $record->cancel('admin'));
                            Notification::make()
                                ->success()
                                ->title(__('booking.notifications.booking_cancelled'))
                                ->send();
                        })
                        ->requiresConfirmation()
                        ->visible(fn (Booking $record) => in_array($record->status, ['pending', 'confirmed'])),

                    Action::make('refund')
                        ->label(__('booking.actions.refund'))
                        ->icon('heroicon-o-receipt-refund')
                        ->color('gray')
                        ->schema([
                            Textarea::make('reason')
                                ->label(__('booking.modals.refund_reason'))
                                ->rows(2),
                        ])
                        ->action(function (Booking $record, array $data, Action $action) {
                            self::closeOrExplain($action, fn () => $record->refund($data['reason'] ?? null));
                            Notification::make()
                                ->success()
                                ->title(__('booking.notifications.booking_refunded'))
                                ->send();
                        })
                        ->requiresConfirmation()
                        ->modalHeading(__('booking.modals.refund_heading'))
                        ->modalDescription(__('booking.modals.refund_description'))
                        ->visible(fn (Booking $record) => $record->status === 'confirmed' && (auth()->user()?->can('refund', $record) ?? false)),
                ])
                    ->label(__('booking.actions.more_actions'))
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->size(Size::Small)
                    ->color('primary')
                    ->button(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('confirm')
                        ->label(__('booking.actions.confirm_selected'))
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->action(function ($records) {
                            $records->each(function ($record) {
                                if ($record->status === 'pending') {
                                    $record->confirm();
                                }
                            });
                            Notification::make()
                                ->success()
                                ->title(__('booking.notifications.bookings_confirmed'))
                                ->send();
                        })
                        ->requiresConfirmation(),

                    self::bulkRescheduleAction(),

                    self::bulkResendNoticeAction(),

                    DeleteBulkAction::make()
                        ->before(function ($records, $action) {
                            $blocked = $records->reject(fn (Booking $record) => $record->canBeDeleted());

                            if ($blocked->isNotEmpty()) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('booking.notifications.cannot_delete'))
                                    ->body(__('booking.notifications.cannot_delete_body', ['count' => $blocked->count()]))
                                    ->send();

                                $action->cancel();
                            }
                        }),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBookings::route('/'),
            'edit' => EditBooking::route('/{record}/edit'),
            'view' => ViewBooking::route('/{record}'),
            'activities' => ListBookingActivities::route('/{record}/activities'),
        ];
    }

    public static function getRelations(): array
    {
        // Filament resolves getRelations() while booting the panel (to register
        // relation-manager Livewire components), not lazily per-request. Guard
        // against a not-yet-migrated settings table the same way
        // AppServiceProvider does, so a fresh install/test database can boot at
        // all before its first migration runs.
        try {
            $expensesEnabled = (bool) BookingSetting::get('module_expenses_enabled', true);
        } catch (\Throwable $e) {
            $expensesEnabled = true;
        }

        return array_filter([
            BookingResource\RelationManagers\PaymentsRelationManager::class,
            $expensesEnabled ? BookingResource\RelationManagers\ExpensesRelationManager::class : null,
        ]);
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    public static function getGloballySearchableAttributes(): array
    {
        return [
            'booking_reference',
            'attendees.phone',
            'attendees.email',
            'attendees.identity_number',
        ];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record->booking_reference;
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        $attendee = $record->firstAttendee;

        return [
            __('booking.fields.event') => $record->event?->getTranslation('title', app()->getLocale()),
            __('booking.fields.phone') => $attendee?->phone,
            __('booking.fields.email') => $attendee?->email,
            __('booking.fields.identity_number') => $attendee?->identity_number,
        ];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['event', 'firstAttendee']);
    }
}
