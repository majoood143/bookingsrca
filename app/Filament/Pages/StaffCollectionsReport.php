<?php

namespace App\Filament\Pages;

use App\Exports\StaffCollectionsExport;
use App\Filament\Pages\Concerns\HasReportPeriodFilter;
use App\Models\AccessPoint;
use App\Models\User;
use App\Services\StaffCollections;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Maatwebsite\Excel\Facades\Excel;

// Cash and card money each staff member took, by payment time: who hands over how much.
class StaffCollectionsReport extends Page implements HasForms
{
    use HasPageShield;
    use HasReportPeriodFilter;
    use InteractsWithForms;

    public const COLUMNS = ['sales', 'cash', 'cash_refunds', 'cash_to_hand_over', 'visa', 'visa_refunds', 'visa_net', 'other'];

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-wallet';

    protected static string|\UnitEnum|null $navigationGroup = 'Booking Management';

    protected static ?int $navigationSort = 13;

    protected string $view = 'filament.pages.staff-collections-report';

    public ?array $data = [];

    public function getTitle(): string
    {
        return __('staff_collections.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('staff_collections.title');
    }

    public function mount(): void
    {
        $this->form->fill(['period' => 'today']);
    }

    public function form(Schema $schema): Schema
    {
        $custom = fn (callable $get) => $get('period') === 'custom';

        return $schema
            ->components([
                Grid::make(['default' => 1, 'sm' => 2, 'lg' => 5])
                    ->schema([
                        Select::make('period')
                            ->label(__('financial_report.filters.period'))
                            ->options(__('financial_report.periods'))
                            ->selectablePlaceholder(false)
                            ->live(),

                        Select::make('staff_id')
                            ->label(__('staff_collections.columns.name'))
                            ->options(fn () => User::orderBy('name')->pluck('name', 'id'))
                            ->placeholder(__('staff_collections.all_staff'))
                            ->searchable()
                            ->live(),

                        Select::make('access_point')
                            ->label(__('access_point.navigation.label'))
                            ->options(fn () => AccessPoint::orderBy('id')->get()->pluck('name', 'id')
                                ->put(StaffCollections::OFFICE, __('staff_collections.office')))
                            ->placeholder(__('staff_collections.all_places'))
                            ->live(),

                        DatePicker::make('date_from')->label(__('financial_report.filters.date_from'))->visible($custom)->live(),
                        DatePicker::make('date_to')->label(__('financial_report.filters.date_to'))->visible($custom)->live(),
                    ]),
            ])
            ->statePath('data');
    }

    public function getReportData(): array
    {
        [$from, $to] = $this->getDateRange();
        $rows = app(StaffCollections::class)->between($from, $to, ((int) ($this->data['staff_id'] ?? 0)) ?: null, ($this->data['access_point'] ?? null) ?: null);

        return [
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totals' => collect(self::COLUMNS)->mapWithKeys(fn ($column) => [$column => $rows->sum($column)])->all(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadExcel')
                ->label(__('financial_report.actions.download_excel'))
                ->icon('heroicon-o-table-cells')
                ->color('success')
                ->action(fn () => Excel::download(new StaffCollectionsExport($this->getReportData()), 'staff-collections-'.now()->format('Y-m-d').'.xlsx')),
        ];
    }
}
