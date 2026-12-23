<x-filament-panels::page>
    @php
        $grid = static::grid($date);
        $courts = $grid['courts'];
    @endphp

    <div wire:poll.60s class="space-y-4">
        <div class="flex items-center gap-2">
            <x-filament::button color="gray" icon="heroicon-o-chevron-left" wire:click="shiftDay(-1)">{{ __('court_schedule.previous') }}</x-filament::button>
            <input type="date" wire:model.live="date" class="rounded-lg border-gray-300 text-sm dark:border-gray-700 dark:bg-gray-900" />
            <x-filament::button color="gray" icon="heroicon-o-chevron-right" icon-position="after" wire:click="shiftDay(1)">{{ __('court_schedule.next') }}</x-filament::button>
            <span class="text-sm text-gray-500">{{ \Illuminate\Support\Carbon::parse($date)->locale(app()->getLocale())->translatedFormat('l j F Y') }}</span>
        </div>

        @if ($courts->isEmpty() || empty($grid['rows']))
            <x-filament::section>{{ __('court_schedule.empty') }}</x-filament::section>
        @else
            <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-700">
                            <th class="p-2 text-start font-medium text-gray-500">{{ __('court_schedule.time') }}</th>
                            @foreach ($courts as $court)
                                <th class="p-2 text-start font-semibold">{{ $court->title }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($grid['rows'] as $row)
                            <tr class="border-b border-gray-100 align-top dark:border-gray-800">
                                <td class="whitespace-nowrap p-2 font-medium" dir="ltr">
                                    {{ $row['label'] }}
                                    @if ($row['after_midnight'])
                                        <span class="block text-xs text-gray-500">{{ __('time_slot.suffix.after_midnight') }}</span>
                                    @endif
                                </td>
                                @foreach ($courts as $court)
                                    @php $cell = $row['cells'][$court->id] ?? null; @endphp
                                    <td class="p-1">
                                        @if (! $cell)
                                            <span class="block p-2 text-gray-300">—</span>
                                        @elseif ($cell['state'] === 'booked')
                                            @php
                                                $booking = $cell['booking'];
                                                $balance = max(0, round((float) $booking->total_price - (float) $booking->payments_sum_amount, 3));
                                            @endphp
                                            <a href="{{ \App\Filament\Resources\BookingResource::getUrl('view', ['record' => $booking]) }}"
                                                class="block rounded-lg bg-primary-50 p-2 hover:bg-primary-100 dark:bg-primary-950 dark:hover:bg-primary-900">
                                                <span class="block font-semibold">{{ trim(($booking->firstAttendee?->first_name ?? '').' '.($booking->firstAttendee?->last_name ?? '')) }}</span>
                                                <span class="block text-xs" dir="ltr">{{ $booking->firstAttendee?->phone }}</span>
                                                <span class="block text-xs {{ $balance > 0 ? 'text-warning-600' : 'text-success-600' }}">
                                                    @if ($balance > 0)
                                                        {{ __('court_schedule.balance') }} @include('partials.currency-amount', ['amount' => $balance])
                                                    @else
                                                        {{ __('court_schedule.paid') }}
                                                    @endif
                                                </span>
                                            </a>
                                        @elseif ($cell['state'] === 'blocked')
                                            <span class="block rounded-lg bg-gray-100 p-2 text-gray-500 dark:bg-gray-800">{{ __('court_schedule.blocked') }}</span>
                                        @else
                                            <span class="block rounded-lg border border-dashed border-gray-200 p-2 text-success-600 dark:border-gray-700">{{ __('court_schedule.free') }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-filament-panels::page>
