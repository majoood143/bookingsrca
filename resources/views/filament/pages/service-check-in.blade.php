<x-filament-panels::page>
    <div class="space-y-4">
        @if ($this->services->isEmpty())
            <p>{{ __('service_check_in.no_services') }}</p>
        @else
            <div class="space-y-1">
                <label for="service" class="text-sm font-medium">{{ __('service_check_in.service') }}</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="service" wire:model.live="serviceId">
                        <option value="">{{ __('service_check_in.choose') }}</option>
                        @foreach ($this->services as $service)
                            <option value="{{ $service->id }}">{{ $service->name }} — {{ $service->event->title }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>

            @if ($this->services->has($serviceId))
                @php $today = $this->today(); @endphp
                <p class="text-lg font-bold">
                    {{ __('service_check_in.today', ['entered' => $today['entered'], 'sold' => $today['sold']]) }}
                </p>

                @include('filament.partials.scan-camera')

                @foreach ($candidates as $attendeeId => $label)
                    <x-filament::button color="gray" size="xl" class="w-full" wire:key="candidate-{{ $attendeeId }}" wire:click="chooseCandidate({{ $attendeeId }})" wire:loading.attr="disabled">
                        {{ $label }}
                    </x-filament::button>
                @endforeach

                @if ($lastEntryId)
                    <x-filament::button color="gray" size="xl" class="w-full" wire:click="undo" wire:loading.attr="disabled">
                        {{ __('service_check_in.undo') }}
                    </x-filament::button>
                @endif

                <form wire:submit.prevent="search" x-on:keydown.enter.prevent="$wire.search()">
                    {{ $this->form }}
                </form>
            @endif
        @endif
    </div>
</x-filament-panels::page>
