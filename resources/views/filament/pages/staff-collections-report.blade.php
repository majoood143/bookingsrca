<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit.prevent>{{ $this->form }}</form>
    </x-filament::section>

    @php
        $report = $this->getReportData();
        $totals = $report['totals'];
        // The "other" column only matters when the booking wizard recorded such a payment.
        $columns = array_filter(static::COLUMNS, fn ($column) => $column !== 'other' || $totals['other'] != 0);
    @endphp

    <p class="text-sm text-gray-600 dark:text-gray-400">
        <bdi>{{ $report['from']->format('Y-m-d') }} – {{ $report['to']->format('Y-m-d') }}</bdi>.
        {{ __('staff_collections.hint') }}
    </p>

    <dl class="grid overflow-hidden rounded-2xl text-white sm:grid-cols-3">
        @foreach ([
            ['cash_to_hand_over', $totals['cash_to_hand_over'], 'bg-[#05602b]'],
            ['visa_net', $totals['visa_net'], 'bg-[#1b4b91]'],
            ['total', $totals['cash_to_hand_over'] + $totals['visa_net'] + $totals['other'], 'bg-[#12251a]'],
        ] as [$key, $amount, $colour])
            <div class="px-6 py-5 {{ $colour }}">
                <dt>{{ __("staff_collections.columns.{$key}") }}</dt>
                <dd class="text-3xl font-extrabold tabular-nums" dir="ltr">@include('partials.currency-amount', ['amount' => $amount])</dd>
            </div>
        @endforeach
    </dl>

    @if ($report['rows']->isEmpty())
        <x-filament::section>{{ __('staff_collections.empty') }}</x-filament::section>
    @else
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-gray-600 dark:text-gray-400">
                        <th scope="col" class="px-4 py-3 text-start">{{ __('staff_collections.columns.name') }}</th>
                        @foreach ($columns as $column)
                            <th scope="col" class="whitespace-nowrap px-4 py-3 text-end">{{ __("staff_collections.columns.{$column}") }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report['rows'] as $row)
                        <tr class="border-t border-gray-100 dark:border-gray-800">
                            <th scope="row" class="px-4 py-3 text-start font-semibold">{{ $row['name'] }}</th>
                            @foreach ($columns as $column)
                                <td @class(['px-4 py-3 text-end tabular-nums', 'font-bold' => $column === 'cash_to_hand_over'])><bdi>{{ $column === 'sales' ? $row[$column] : number_format($row[$column], 3) }}</bdi></td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="border-t-2 border-gray-900 font-extrabold dark:border-gray-300">
                        <th scope="row" class="px-4 py-3 text-start">{{ __('staff_collections.all_staff') }}</th>
                        @foreach ($columns as $column)
                            <td class="px-4 py-3 text-end tabular-nums"><bdi>{{ $column === 'sales' ? $totals[$column] : number_format($totals[$column], 3) }}</bdi></td>
                        @endforeach
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</x-filament-panels::page>
