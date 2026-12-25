<?php

namespace App\Filament\Widgets;

use App\Services\StaffCollections;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

// Cash and card money taken at each access point today, as the Staff collections report counts it.
class GateSalesTodayWidget extends Widget
{
    use HasWidgetShield {
        canView as protected shieldCanView;
    }

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.gate-sales-today';

    // Also its name on the Roles page.
    public function getHeading(): string
    {
        return __('access_point.widget.heading');
    }

    public static function canView(): bool
    {
        return static::shieldCanView() && static::today()->isNotEmpty();
    }

    public function gates(): Collection
    {
        return static::today();
    }

    private static function today(): Collection
    {
        return app(StaffCollections::class)->perAccessPoint(today(), today()->endOfDay());
    }
}
