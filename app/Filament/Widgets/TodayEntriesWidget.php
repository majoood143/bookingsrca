<?php

namespace App\Filament\Widgets;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\Event;
use App\Models\TicketEntry;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Collection;

// One card per event with tickets dated today: entries so far, how many holders came, how many came back.
class TodayEntriesWidget extends BaseWidget
{
    use HasWidgetShield {
        canView as protected shieldCanView;
    }

    protected static ?int $sort = 2;

    protected ?string $pollingInterval = '30s';

    protected function getHeading(): ?string
    {
        return __('widgets.today_entries.heading');
    }

    public static function canView(): bool
    {
        return static::shieldCanView() && Booking::whereDate('event_date', today())->whereIn('status', ['confirmed', 'checked_in'])->exists();
    }

    public function todayStats(): Collection
    {
        $eventIds = Booking::whereDate('event_date', today())->whereIn('status', ['confirmed', 'checked_in'])->distinct()->pluck('event_id');

        return Event::whereIn('id', $eventIds)->orderBy('start_date')->get()->map(function (Event $event) {
            $tickets = BookingAttendee::whereHas('booking', fn ($q) => $q->where('event_id', $event->id));
            $entries = TicketEntry::whereIn('booking_attendee_id', (clone $tickets)->select('id'))
                ->whereDate('entered_at', today())
                ->get(['booking_attendee_id', 'entered_at']);
            $perTicket = $entries->countBy('booking_attendee_id');
            $perHour = $entries->countBy(fn ($e) => $e->entered_at->hour);

            return [
                'event' => $event,
                'entries' => $entries->count(),
                'holders' => $tickets->whereHas('booking', fn ($q) => $q->whereDate('event_date', today())->whereIn('status', ['confirmed', 'checked_in']))->count(),
                'came_in' => $perTicket->count(),
                'returned' => $perTicket->filter(fn ($n) => $n > 1)->count(),
                'hourly' => collect(range(0, now()->hour))->map(fn ($h) => $perHour[$h] ?? 0)->all(),
            ];
        });
    }

    protected function getStats(): array
    {
        return $this->todayStats()->map(fn (array $s) => Stat::make($s['event']->title, number_format($s['entries']).' '.__('widgets.today_entries.entries'))
            ->description(__('widgets.today_entries.description', ['came' => $s['came_in'], 'holders' => $s['holders'], 'returned' => $s['returned']]))
            ->descriptionIcon('heroicon-m-arrow-right-end-on-rectangle')
            ->chart($s['hourly'])
            ->color('success')
        )->all();
    }
}
