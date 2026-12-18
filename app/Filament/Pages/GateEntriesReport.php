<?php

namespace App\Filament\Pages;

use App\Models\BookingAttendee;
use App\Models\Event;
use App\Models\TicketEntry;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\HtmlString;

// Who came through the gates, how often, and when. Filters drive both the summary and the table.
class GateEntriesReport extends Page implements HasTable
{
    use HasPageShield;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-right-end-on-rectangle';

    protected static string|\UnitEnum|null $navigationGroup = 'Booking Management';

    protected static ?int $navigationSort = 12;

    protected string $view = 'filament.pages.gate-entries-report';

    public function getTitle(): string
    {
        return __('gate_entries.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('gate_entries.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(BookingAttendee::query()
                ->countedInEntries()
                ->has('entries')
                ->with('booking.event')
                ->withCount('entries')
                ->withMin('entries', 'entered_at')
                ->withMax('entries', 'entered_at'))
            ->defaultSort('entries_count', 'desc')
            ->columns([
                TextColumn::make('ticket_number')->label(__('gate_entries.columns.ticket'))->searchable()->copyable(),
                TextColumn::make('first_name')->label(__('gate_entries.columns.name'))
                    ->formatStateUsing(fn (BookingAttendee $record) => trim($record->first_name.' '.$record->last_name))
                    ->searchable(['first_name', 'last_name', 'phone']),
                TextColumn::make('booking.event.title')->label(__('gate_entries.columns.event')),
                TextColumn::make('booking.event_date')->label(__('gate_entries.columns.ticket_date'))->date('Y-m-d'),
                TextColumn::make('entries_count')->label(__('gate_entries.columns.entries'))->badge()
                    ->color(fn (int $state) => $state > 1 ? 'warning' : 'gray')->sortable(),
                TextColumn::make('entries_min_entered_at')->label(__('gate_entries.columns.first_entry'))->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('entries_max_entered_at')->label(__('gate_entries.columns.last_entry'))->dateTime('Y-m-d H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('event')->label(__('gate_entries.columns.event'))
                    ->options(fn () => Event::orderByDesc('start_date')->get()->mapWithKeys(fn (Event $e) => [$e->id => $e->title]))
                    ->searchable()
                    ->query(fn (Builder $query, array $data) => $this->forEvent($query, $data['value'] ?? null)),
                Filter::make('ticket_date')
                    ->schema([
                        DatePicker::make('from')->label(__('gate_entries.filters.from')),
                        DatePicker::make('until')->label(__('gate_entries.filters.until')),
                    ])
                    ->query(fn (Builder $query, array $data) => $this->forDates($query, $data)),
                Filter::make('min_entries')
                    ->schema([
                        TextInput::make('min')->label(__('gate_entries.filters.min_entries'))->numeric()->minValue(1)->default(2),
                    ])
                    ->query(fn (Builder $query, array $data) => $query->has('entries', '>=', max(1, (int) ($data['min'] ?? 1)))),
            ])
            ->recordActions([
                Action::make('entries')->label(__('gate_entries.actions.view_entries'))->icon('heroicon-m-clock')
                    ->modalHeading(fn (BookingAttendee $record) => $record->ticket_number)
                    ->modalSubmitAction(false)
                    ->modalContent(fn (BookingAttendee $record) => new HtmlString('<ol class="list-decimal ps-6 space-y-1">'
                        .$record->entries()->orderBy('entered_at')->pluck('entered_at')
                            ->map(fn ($at) => '<li>'.$at->format('Y-m-d H:i:s').'</li>')->implode('')
                        .'</ol>')),
            ]);
    }

    private function forEvent(Builder $query, $eventId): Builder
    {
        return $eventId ? $query->whereHas('booking', fn ($q) => $q->where('event_id', $eventId)) : $query;
    }

    private function forDates(Builder $query, array $data): Builder
    {
        return $query->whereHas('booking', fn ($q) => $q
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('event_date', '>=', $d))
            ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('event_date', '<=', $d)));
    }

    // The summary follows the event and date filters but ignores the minimum-entries filter.
    public function summary(): array
    {
        $tickets = $this->forDates($this->forEvent(BookingAttendee::countedInEntries(), $this->tableFilters['event']['value'] ?? null), $this->tableFilters['ticket_date'] ?? []);
        // shortcut: loads every entry time into memory, move the counts into SQL if one filter covers 100k+ entries.
        $entries = TicketEntry::whereIn('booking_attendee_id', $tickets->select('id'))->get(['booking_attendee_id', 'entered_at']);
        $perTicket = $entries->countBy('booking_attendee_id');
        $peak = $entries->countBy(fn ($e) => $e->entered_at->format('H'))->sortDesc()->keys()->first();

        return [
            'entries' => $entries->count(),
            'came_in' => $perTicket->count(),
            'multi_entry' => $perTicket->filter(fn ($n) => $n > 1)->count(),
            'average' => $perTicket->count() ? round($entries->count() / $perTicket->count(), 1) : 0.0,
            'peak_hour' => $peak === null ? null : $peak.':00',
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadCsv')->label(__('gate_entries.actions.download_csv'))->icon('heroicon-o-arrow-down-tray')
                ->action(function () {
                    $rows = $this->getFilteredSortedTableQuery()->get();

                    return Response::streamDownload(function () use ($rows) {
                        $out = fopen('php://output', 'w');
                        fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads Arabic names
                        fputcsv($out, array_map(fn ($c) => __("gate_entries.columns.{$c}"), ['ticket', 'name', 'phone', 'event', 'ticket_date', 'entries', 'first_entry', 'last_entry']));
                        foreach ($rows as $a) {
                            fputcsv($out, [
                                $a->ticket_number, trim($a->first_name.' '.$a->last_name), $a->phone,
                                $a->booking?->event?->title, $a->booking?->event_date?->format('Y-m-d'), $a->entries_count,
                                $a->entries_min_entered_at, $a->entries_max_entered_at,
                            ]);
                        }
                        fclose($out);
                    }, 'gate-entries-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }
}
