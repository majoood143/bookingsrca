<?php

namespace App\Filament\Pages;

use App\Models\Event;
use App\Models\ExtraService;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

// Per controlled extra service: units sold, people let in, units not used yet and the busiest hour.
class ServiceEntriesReport extends Page implements HasTable
{
    use HasPageShield;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|\UnitEnum|null $navigationGroup = 'Booking Management';

    protected static ?int $navigationSort = 13;

    protected string $view = 'filament.pages.service-entries-report';

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $figures = [];

    public function getTitle(): string
    {
        return __('service_entries.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('service_entries.title');
    }

    public function table(Table $table): Table
    {
        return $table
            // A service whose check-in was switched off later keeps its history here.
            ->query(ExtraService::query()->with('event')->where(fn ($query) => $query->where('requires_checkin', true)->orHas('entries')))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label(__('service_entries.columns.service'))->weight('bold'),
                TextColumn::make('event.title')->label(__('service_entries.columns.event')),
                TextColumn::make('sold')->label(__('service_entries.columns.sold'))->state(fn (ExtraService $record) => $this->figure($record, 'sold') ?? 0),
                TextColumn::make('entered')->label(__('service_entries.columns.entered'))->state(fn (ExtraService $record) => $this->figure($record, 'entered') ?? 0)
                    ->badge()->color('success'),
                TextColumn::make('unused')->label(__('service_entries.columns.unused'))->state(fn (ExtraService $record) => $this->figure($record, 'unused') ?? 0),
                TextColumn::make('peak_hour')->label(__('service_entries.columns.peak_hour'))->state(fn (ExtraService $record) => $this->figure($record, 'peak_hour'))
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('event')->label(__('service_entries.columns.event'))
                    ->options(fn () => Event::orderByDesc('start_date')->get()->mapWithKeys(fn (Event $event) => [$event->id => $event->title]))
                    ->searchable()
                    ->attribute('event_id'),
                // Narrows the figures, not the list of services: see figure().
                Filter::make('ticket_date')
                    ->schema([
                        DatePicker::make('from')->label(__('service_entries.filters.from')),
                        DatePicker::make('until')->label(__('service_entries.filters.until')),
                    ])
                    ->query(fn ($query) => $query),
            ]);
    }

    private function figure(ExtraService $service, string $key): mixed
    {
        $dates = $this->tableFilters['ticket_date'] ?? [];
        $from = $dates['from'] ?? null;
        $until = $dates['until'] ?? null;

        return ($this->figures["{$from}|{$until}"] ??= ExtraService::checkInFigures($from, $until))[$service->id][$key] ?? null;
    }
}
