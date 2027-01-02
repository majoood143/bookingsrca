<x-filament-panels::page>

    <form wire:submit="save">
        {{ $this->form }}

        <div class="mt-6 flex justify-end">
            <x-filament::button type="submit" size="lg">
                {{ __('printer_settings.save') }}
            </x-filament::button>
        </div>
    </form>

    @include('filament.partials.browser-print')

</x-filament-panels::page>
