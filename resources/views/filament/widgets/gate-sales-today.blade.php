@php
    use App\Filament\Pages\StaffCollectionsReport;

    $gates = $this->gates();
    $money = ['cash_to_hand_over' => __('access_point.sale.cash'), 'visa_net' => __('access_point.sale.visa')];
@endphp
<x-filament-widgets::widget wire:poll.30s>
    <x-filament::section :heading="$this->getHeading()">
        @if (StaffCollectionsReport::canAccess())
            <x-slot name="afterHeader">
                <x-filament::link :href="StaffCollectionsReport::getUrl()">{{ __('staff_collections.title') }}</x-filament::link>
            </x-slot>
        @endif

        @if ($gates->isEmpty())
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('access_point.sale.no_sales') }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-gray-600 dark:text-gray-400">
                            <th scope="col" class="py-2 pe-4 text-start">{{ __('access_point.navigation.label') }}</th>
                            <th scope="col" class="px-4 py-2 text-end">{{ __('staff_collections.columns.sales') }}</th>
                            @foreach ($money as $label)
                                <th scope="col" class="px-4 py-2 text-end">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($gates as $id => $gate)
                            <tr class="border-t border-gray-100 dark:border-gray-800" wire:key="gate-{{ $id }}">
                                <th scope="row" class="py-3 pe-4 text-start font-semibold">{{ $gate['name'] }}</th>
                                <td class="px-4 py-3 text-end tabular-nums">{{ $gate['sales'] }}</td>
                                @foreach ($money as $column => $label)
                                    <td class="px-4 py-3 text-end tabular-nums"><bdi dir="ltr">{{ number_format($gate[$column], 3) }}</bdi></td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t-2 border-gray-900 text-base font-extrabold dark:border-gray-300">
                            <th scope="row" class="py-3 pe-4 text-start">{{ __('access_point.sale.total') }}</th>
                            <td class="px-4 py-3 text-end tabular-nums">{{ $gates->sum('sales') }}</td>
                            @foreach ($money as $column => $label)
                                <td class="px-4 py-3 text-end tabular-nums"><bdi dir="ltr">@include('partials.currency-amount', ['amount' => $gates->sum($column)])</bdi></td>
                            @endforeach
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('access_point.widget.hint') }}</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
