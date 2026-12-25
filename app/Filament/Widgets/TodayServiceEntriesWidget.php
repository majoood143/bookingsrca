<?php

namespace App\Filament\Widgets;

use App\Models\Booking;
use App\Models\ExtraService;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

// One card per extra service that requires check-in and has tickets dated today.
class TodayServiceEntriesWidget extends BaseWidget
{
    use HasWidgetShield {
        canView as protected shieldCanView;
    }

    protected static ?int $sort = 2;

    protected ?string $pollingInterval = '30s';

    protected function getHeading(): ?string
    {
        return __('widgets.today_service_entries.heading');
    }

    public static function canView(): bool
    {
        return static::shieldCanView() && static::services()->exists();
    }

    private static function services(): Builder
    {
        return ExtraService::where('requires_checkin', true)->whereHas('bookings', fn ($query) => $query
            ->whereDate('bookings.event_date', today())
            ->whereIn('bookings.status', [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN]));
    }

    protected function getStats(): array
    {
        $today = today()->format('Y-m-d');
        $figures = ExtraService::checkInFigures($today, $today);

        return static::services()->with('event')->orderBy('event_id')->orderBy('id')->get()
            ->map(fn (ExtraService $service) => Stat::make(
                $service->name.' — '.$service->event->title,
                __('widgets.today_service_entries.value', ['entered' => $figures[$service->id]['entered'], 'sold' => $figures[$service->id]['sold']]),
            )
                ->description(__('widgets.today_service_entries.description', [
                    'unused' => $figures[$service->id]['unused'],
                    'hour' => $figures[$service->id]['peak_hour'] ?? '—',
                ]))
                ->descriptionIcon('heroicon-m-ticket')
                ->color('success'))
            ->all();
    }
}
