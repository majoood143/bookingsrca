{{-- Reminds the customer, on every step after the date, who the chosen day is for. --}}
@if ($selectedDate && ($specialDay = $event->specialDay($selectedDate)))
    <div wire:key="special-day-banner" class="flex items-center gap-3 p-4 mb-6 bg-white border-2 rounded-2xl"
        style="border-color: {{ $specialDay['color'] }}; background-color: {{ $specialDay['color'] }}14;">
        <span class="text-3xl shrink-0" aria-hidden="true">{{ $specialDay['icon'] }}</span>
        <div>
            <p class="font-bold text-gray-900">{{ $specialDay['label'] }}
                · {{ \Carbon\Carbon::parse($selectedDate)->locale(app()->getLocale())->translatedFormat('l, j F') }}</p>
            @if ($specialDay['note'])
                <p class="text-sm text-gray-700">{{ $specialDay['note'] }}</p>
            @endif
        </div>
    </div>
@endif
