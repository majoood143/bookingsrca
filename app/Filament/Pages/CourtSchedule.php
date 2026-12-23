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
     * @return array{courts: Collection<int, Event>, rows: list<array{time: string, label: string, after_midnight: bool, cells: array<int, array{state: string, booking: ?Booking, slot: TimeSlot}>}>}
     */
    public static function grid(string $businessDate): array
    {
        $courts = Event::where('booking_type', Event::BOOKING_TYPE_TIME_RENTAL)->where('status', 'published')->orderBy('id')->get();

        $slots = TimeSlot::whereIn('event_id', $courts->pluck('id'))
            ->where('business_date', $businessDate)
            ->orderBy('date')->orderBy('start_time')
            ->with(['rentalBookings' => fn ($q) => $q->whereIn('bookings.id', Booking::holdingCapacity()->select('id'))
                ->with('firstAttendee')->withSum('payments', 'amount')])
            ->get();

        $courtsById = $courts->keyBy('id');
        $rows = [];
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
                'cells' => [],
            ];
            $rows[$key]['cells'][$slot->event_id] = [
                'state' => $booking ? 'booked' : ($slot->is_active ? 'free' : 'blocked'),
                'booking' => $booking,
                'slot' => $slot,
            ];
        }
        ksort($rows);

        return ['courts' => $courts, 'rows' => array_values($rows)];
    }

    /**
     * Block (or free) a court's slots whose start falls in [$from, $to) of the business day; a $to
     * at or before $from runs past midnight. Slots holding a booking are never touched.
     *
     * @return array{changed: int, skipped: list<string>}
     */
    public static function blockRange(Event $court, string $businessDate, string $from, string $to, bool $block): array
    {
        $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $start = $toMinutes($from);
        $end = $toMinutes($to);
        if ($end <= $start) {
            $end += 1440;
        }

        return DB::transaction(function () use ($court, $businessDate, $start, $end, $block) {
            // Same lock a sale takes first, so a booking and a block can't cross.
            $slots = $court->timeSlots()->where('business_date', $businessDate)
                ->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (TimeSlot $s) => $start <= $s->businessMinutes() && $s->businessMinutes() < $end);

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
