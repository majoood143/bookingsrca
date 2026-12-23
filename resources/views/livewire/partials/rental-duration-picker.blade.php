{{-- Time rental: how long to book; start times that don't fit the duration are disabled. --}}
<div class="mb-6">
    <p class="mb-2 text-sm font-semibold text-gray-700">{{ __('event_booking.rental.duration') }}</p>
    <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('event_booking.rental.duration') }}">
        @foreach ($this->event->rental_durations ?? [] as $minutes)
            <button type="button" role="radio" aria-checked="{{ (int) $rentalDuration === (int) $minutes ? 'true' : 'false' }}"
                wire:click="$set('rentalDuration', {{ (int) $minutes }})"
                class="touch-manipulation px-4 py-2 rounded-xl border-2 text-sm font-bold transition-colors
                    {{ (int) $rentalDuration === (int) $minutes ? 'border-brand-hover bg-brand-hover/10 text-gray-900' : 'border-gray-200 bg-white text-gray-600 hover:border-brand-hover/45' }}">
                {{ $minutes % 60 === 0 ? __('event_booking.rental.hours', ['count' => $minutes / 60]) : __('event_booking.rental.minutes', ['count' => $minutes]) }}
            </button>
        @endforeach
    </div>
    <p class="mt-3 text-sm text-gray-500">{{ __('event_booking.rental.pick_start') }}</p>
</div>
