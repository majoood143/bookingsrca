<?php

namespace App\Filament\Pages;

use App\Models\Booking;
use App\Models\Event;
use App\Models\TimeSlot;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// One business day of every court: hours down, courts across; staff block or free time here.
class CourtSchedule extends Page
{
    use HasPageShield;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static string|\UnitEnum|null $navigationGroup = 'Booking Management';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.court-schedule';

    public string $date = '';

    public function mount(): void
    {
        $this->date = $this->defaultDate();
    }

    // Today, or last night while its after-midnight hours are still being played.
    public function defaultDate(): string
    {
        $yesterday = today()->subDay()->format('Y-m-d');
        $lastNight = TimeSlot::where('business_date', $yesterday)
            ->where('date', today()->format('Y-m-d'))
            ->whereHas('event', fn ($q) => $q->where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL))
            ->get()
            ->contains(fn (TimeSlot $slot) => $slot->getEndDateTime()->isFuture());

        return $lastNight ? $yesterday : today()->format('Y-m-d');
    }

    public function getTitle(): string
    {
        return __('court_schedule.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('court_schedule.navigation');
    }

    public function shiftDay(int $days): void
    {
        $this->date = Carbon::parse($this->date ?: today())->addDays($days)->format('Y-m-d');
    }

    /**
     * The day's grid. A booking spanning several rows is one cell (span) and the rows it covers
     * are 'covered'. Rows say whether they are past, now or later; summary totals the day.
     *
     * @return array{courts: Collection<int, Event>, rows: list<array>, summary: array{open_hours: float, booked_hours: float, percent: int, paid: float, to_collect: float}}
     */
    public static function grid(string $businessDate): array
    {
        $courts = Event::where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL)->where('status', 'published')->orderBy('id')->get();

        $slots = TimeSlot::whereIn('event_id', $courts->pluck('id'))
            ->where('business_date', $businessDate)
            ->orderBy('date')->orderBy('start_time')
            ->with(['rentalBookings' => fn ($q) => $q->whereIn('bookings.id', Booking::holdingCapacity()->select('id'))
                ->with(['firstAttendee', 'timeSlots'])->withSum('payments', 'amount')])
            ->get();

        $courtsById = $courts->keyBy('id');
        $rows = [];
        $openMinutes = $bookedMinutes = 0;
        $bookings = [];
        foreach ($slots as $slot) {
            $booking = $slot->rentalBookings->first();
            // A switched-off slot from an older grid is neither free nor blocked: leave it out.
            if (! $booking && ! $slot->is_active && ! $courtsById[$slot->event_id]->isOnRentalGrid($slot)) {
                continue;
            }
            $key = $slot->date->format('Y-m-d').' '.$slot->start_time->format('H:i');
            $rows[$key] ??= [
                'time' => $slot->start_time->format('H:i'),
                'label' => $slot->getStartTimeLabel(),
                'after_midnight' => $slot->isAfterMidnight(),
                'when' => match (true) {
                    $slot->getEndDateTime()->lte(now()) => 'past',
                    $slot->getStartDateTime()->lte(now()) => 'now',
                    default => 'later',
                },
                'cells' => [],
            ];

            $minutes = $slot->getStartDateTime()->diffInMinutes($slot->getEndDateTime());
            $cell = ['state' => $booking ? 'booked' : ($slot->is_active ? 'free' : 'blocked'), 'booking' => $booking, 'slot' => $slot, 'span' => 1];
            if ($booking) {
                $balance = max(0, round((float) $booking->total_price - (float) $booking->payments_sum_amount, 3));
                $cell['balance'] = $balance;
                $cell['payment'] = $booking->status === Booking::STATUS_PENDING ? 'unpaid' : ($balance > 0 ? 'balance' : 'paid');
                $bookings[$booking->id] = $cell;
                $bookedMinutes += $minutes;
            }
            if ($cell['state'] !== 'blocked') {
                $openMinutes += $minutes;
            }
            $rows[$key]['cells'][$slot->event_id] = $cell;
        }
        ksort($rows);
        $rows = array_values($rows);

        // One cell per booking: the first row spans down to its last row; rows between are covered.
        foreach ($courts as $court) {
            $first = [];
            foreach ($rows as $i => $row) {
                $id = ($row['cells'][$court->id]['booking'] ?? null)?->id;
                if ($id === null) {
                    continue;
                }
                if (! isset($first[$id])) {
                    $first[$id] = $i;

                    continue;
                }
                $rows[$first[$id]]['cells'][$court->id]['span'] = $i - $first[$id] + 1;
                for ($j = $first[$id] + 1; $j <= $i; $j++) {
                    $rows[$j]['cells'][$court->id] = ['state' => 'covered'];
                }
            }
        }

        $collect = collect($bookings);

        return [
            'courts' => $courts,
            'rows' => $rows,
            'summary' => [
                'open_hours' => round($openMinutes / 60, 1),
                'booked_hours' => round($bookedMinutes / 60, 1),
                'percent' => $openMinutes ? (int) round($bookedMinutes / $openMinutes * 100) : 0,
                'paid' => round((float) $collect->sum(fn ($c) => $c['booking']->payments_sum_amount), 3),
                'to_collect' => round((float) $collect->where('payment', 'balance')->sum('balance'), 3),
            ],
        ];
    }

    /**
     * Block (or free) a court's slots whose start falls in [$from, $to) of the business day. Times
     * before the day's opening are after midnight (00:00 on a 20:00-02:00 day), as is a $to at or
     * before $from. Slots holding a booking are never touched.
     *
     * @return array{changed: int, skipped: list<string>}
     */
    public static function blockRange(Event $court, string $businessDate, string $from, string $to, bool $block): array
    {
        $toMinutes = fn (?string $t) => (int) substr((string) $t, 0, 2) * 60 + (int) substr((string) $t, 3, 2);
        $open = $toMinutes(($court->rental_opening_hours ?? [])[(string) Carbon::parse($businessDate)->dayOfWeek]['open'] ?? '00:00');
        $start = $toMinutes($from) + ($toMinutes($from) < $open ? 1440 : 0);
        $end = $toMinutes($to) + ($toMinutes($to) < $open ? 1440 : 0);
        if ($end <= $start) {
            $end += 1440;
        }

        $ids = $court->timeSlots()->where('business_date', $businessDate)->get()
            ->filter(fn (TimeSlot $s) => $start <= $s->businessMinutes() && $s->businessMinutes() < $end)
            ->pluck('id')->all();

        return static::applyBlock($court, $ids, $block);
    }

    // Block or free one cell of the grid.
    public function setBlocked(int $slotId, bool $block): void
    {
        abort_unless(static::canAccess(), 403);

        $slot = TimeSlot::whereKey($slotId)->whereHas('event', fn ($q) => $q->where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL))->firstOrFail();
        $result = static::applyBlock($slot->event, [$slot->id], $block);

        if ($result['skipped']) {
            Notification::make()->title(__('court_schedule.notify.skipped', ['times' => implode(', ', $result['skipped'])]))->warning()->send();
        }
    }

    /**
     * @param  list<int>  $slotIds  slots of $court
     * @return array{changed: int, skipped: list<string>}
     */
    private static function applyBlock(Event $court, array $slotIds, bool $block): array
    {
        return DB::transaction(function () use ($court, $slotIds, $block) {
            // Same lock a sale takes first, so a booking and a block can't cross.
            $slots = $court->timeSlots()->whereIn('id', $slotIds)->orderBy('id')->lockForUpdate()->get();

            $held = DB::table('booking_time_slots')
                ->whereIn('time_slot_id', $slots->pluck('id'))
                ->whereIn('booking_id', Booking::holdingCapacity()->select('id'))
                ->pluck('time_slot_id')->all();

            $changed = 0;
            $skipped = [];
            foreach ($slots->sortBy(fn (TimeSlot $s) => $s->getStartDateTime()) as $slot) {
                if (in_array($slot->id, $held)) {
                    $skipped[] = $slot->getStartTimeLabel();
                } elseif (! $block && ! $court->isOnRentalGrid($slot)) {
                    continue; // left over from an older grid: the next sync removes it
                } elseif ($slot->is_active === $block) {
                    $slot->update(['is_active' => ! $block]);
                    $changed++;
                }
            }

            return ['changed' => $changed, 'skipped' => $block ? $skipped : []];
        });
    }

    protected function getHeaderActions(): array
    {
        return [$this->rangeAction('block', true), $this->rangeAction('unblock', false)];
    }

    private function rangeAction(string $name, bool $block): Action
    {
        $time = ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];

        return Action::make($name)
            ->label(__("court_schedule.actions.{$name}"))
            ->icon($block ? 'heroicon-o-no-symbol' : 'heroicon-o-check-circle')
            ->color($block ? 'danger' : 'success')
            ->schema([
                Select::make('court')->label(__('court_schedule.fields.court'))->required()
                    ->options(fn () => Event::where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL)->where('status', 'published')
                        ->get()->mapWithKeys(fn (Event $e) => [$e->id => $e->title])),
                DatePicker::make('date')->label(__('court_schedule.fields.date'))->required()->default(fn () => $this->date),
                TextInput::make('from')->label(__('court_schedule.fields.from'))->placeholder('18:00')->rules($time),
                TextInput::make('to')->label(__('court_schedule.fields.to'))->placeholder('20:00')->helperText(__('court_schedule.fields.to_helper'))->rules($time),
            ])
            ->action(function (array $data) use ($block) {
                $court = Event::where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL)->findOrFail($data['court']);
                $result = static::blockRange($court, Carbon::parse($data['date'])->format('Y-m-d'), $data['from'], $data['to'], $block);

                Notification::make()
                    ->title(__($block ? 'court_schedule.notify.blocked' : 'court_schedule.notify.unblocked', ['count' => $result['changed']]))
                    ->body($result['skipped'] ? __('court_schedule.notify.skipped', ['times' => implode(', ', $result['skipped'])]) : null)
                    ->color($result['skipped'] ? 'warning' : 'success')
                    ->send();
            });
    }
}
