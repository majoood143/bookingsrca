@php
    use App\Models\LuckyDraw;
    $rolling = $phase === LuckyDraw::PHASE_ROLLING;
@endphp
<x-filament-panels::page>
    <div
        wire:poll.5s
        x-data
        x-on:keydown.window="
            if (['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName) || $event.repeat) return;
            if ($event.code === 'Space') { $event.preventDefault(); $wire.toggle(); }
            if ($event.key === 's') $wire.shuffle();
            if ($event.key === 'w') $wire.board();
        "
        class="grid gap-6 lg:grid-cols-5"
    >
        <div class="flex flex-col gap-6 lg:col-span-3">
            <x-filament::section>
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ $prize ? __('lucky_draw.run.prize_of', ['n' => $prizeNumber, 'total' => count($draw->prizes)]) : __('lucky_draw.run.next_prize') }}
                        </p>
                        <p class="text-3xl font-extrabold text-gray-950 dark:text-white">
                            {{ $prize ?? __('lucky_draw.run.all_drawn') }}
                        </p>
                    </div>
                    <div class="text-end">
                        <p class="text-4xl font-extrabold tabular-nums text-primary-600 dark:text-primary-400">{{ $entries }}</p>
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('lucky_draw.fields.entries') }}</p>
                    </div>
                </div>

                <div class="mt-6">
                    @if ($rolling)
                        <button type="button" wire:click="stop" wire:loading.attr="disabled"
                            class="w-full rounded-xl bg-danger-600 px-6 py-8 text-2xl font-extrabold text-white shadow-lg ring-4 ring-danger-600/30 transition hover:bg-danger-500 focus-visible:outline-none focus-visible:ring-8 animate-pulse disabled:opacity-60">
                            {{ __('lucky_draw.actions.stop') }}
                        </button>
                        <p class="mt-3 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('lucky_draw.run.rolling') }}</p>
                    @else
                        <button type="button" wire:click="start" wire:loading.attr="disabled" @disabled(! $prize || ! $entries)
                            class="w-full rounded-xl bg-primary-600 px-6 py-8 text-2xl font-extrabold text-white shadow-lg transition hover:bg-primary-500 focus-visible:outline-none focus-visible:ring-8 focus-visible:ring-primary-600/30 disabled:cursor-not-allowed disabled:opacity-40">
                            {{ __('lucky_draw.actions.start') }}
                        </button>
                    @endif
                </div>

                <div class="mt-4 grid grid-cols-3 gap-3">
                    <x-filament::button wire:click="shuffle" color="gray" size="xl" icon="heroicon-o-arrows-right-left" :disabled="$rolling">
                        {{ __('lucky_draw.actions.shuffle') }}
                    </x-filament::button>
                    <x-filament::button wire:click="board" color="gray" size="xl" icon="heroicon-o-trophy" :disabled="$rolling">
                        {{ __('lucky_draw.actions.board') }}
                    </x-filament::button>
                    <x-filament::button wire:click="idle" color="gray" size="xl" icon="heroicon-o-queue-list" :disabled="$rolling">
                        {{ __('lucky_draw.actions.idle') }}
                    </x-filament::button>
                </div>
                <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">{{ __('lucky_draw.run.tips') }}</p>
            </x-filament::section>

            @if ($phase === LuckyDraw::PHASE_WINNER && $onScreen && ! $onScreen->removed_at)
                <x-filament::section :heading="__('lucky_draw.run.on_screen')">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $onScreen->prize }}</p>
                            <p class="text-2xl font-extrabold text-gray-950 dark:text-white">{{ LuckyDraw::present($onScreen->attendee)['name'] }}</p>
                            <p class="text-lg tabular-nums text-gray-700 dark:text-gray-300" dir="ltr">{{ $phone($onScreen) }}</p>
                        </div>
                        <x-filament::button color="danger" size="xl" icon="heroicon-o-user-minus"
                            wire:click="removeWinner({{ $onScreen->id }})"
                            wire:confirm="{{ __('lucky_draw.actions.remove_confirm', ['name' => LuckyDraw::present($onScreen->attendee)['name'], 'prize' => $onScreen->prize]) }}">
                            {{ __('lucky_draw.actions.remove') }}
                        </x-filament::button>
                    </div>
                </x-filament::section>
            @endif
        </div>

        <x-filament::section :heading="__('lucky_draw.fields.winners')" class="lg:col-span-2">
            @forelse ($winners as $winner)
                <div @class(['flex items-center justify-between gap-3 border-b border-gray-100 py-3 last:border-0 dark:border-white/10', 'opacity-50' => $winner->removed_at])>
                    <div class="min-w-0">
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $winner->prize }}</p>
                        <p @class(['font-bold text-gray-950 dark:text-white', 'line-through' => $winner->removed_at])>{{ LuckyDraw::present($winner->attendee)['name'] }}</p>
                        <p class="text-sm tabular-nums text-gray-600 dark:text-gray-400" dir="ltr">{{ $phone($winner) }}</p>
                    </div>
                    @if ($winner->removed_at)
                        <x-filament::badge color="gray">{{ __('lucky_draw.run.removed') }}</x-filament::badge>
                    @else
                        <x-filament::icon-button icon="heroicon-o-user-minus" color="danger" :label="__('lucky_draw.actions.remove')"
                            wire:click="removeWinner({{ $winner->id }})"
                            wire:confirm="{{ __('lucky_draw.actions.remove_confirm', ['name' => LuckyDraw::present($winner->attendee)['name'], 'prize' => $winner->prize]) }}" />
                    @endif
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('lucky_draw.run.no_winners') }}</p>
            @endforelse
        </x-filament::section>
    </div>
</x-filament-panels::page>
