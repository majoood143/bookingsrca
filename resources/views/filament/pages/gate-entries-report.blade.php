<x-filament-panels::page>
    @php $summary = $this->summary(); @endphp

    <div class="grid grid-cols-2 gap-4 sm:grid-cols-5">
        @foreach ([
            ['label' => __('gate_entries.stats.entries'), 'value' => number_format($summary['entries'])],
            ['label' => __('gate_entries.stats.came_in'), 'value' => number_format($summary['came_in'])],
            ['label' => __('gate_entries.stats.multi_entry'), 'value' => number_format($summary['multi_entry'])],
            ['label' => __('gate_entries.stats.average'), 'value' => $summary['average']],
            ['label' => __('gate_entries.stats.peak_hour'), 'value' => $summary['peak_hour'] ?? '—'],
        ] as $stat)
            <div class="rounded-xl p-4 bg-blue-100 dark:bg-blue-900/40 flex flex-col gap-1 shadow-sm">
                <span class="text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wide leading-tight">{{ $stat['label'] }}</span>
                <span class="text-2xl font-bold text-blue-700 dark:text-blue-300">{{ $stat['value'] }}</span>
            </div>
        @endforeach
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('gate_entries.hint') }}</p>

    {{ $this->table }}
</x-filament-panels::page>
