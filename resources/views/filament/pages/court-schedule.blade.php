<x-filament-panels::page>
    @php
        $grid = static::grid($date);
        $courts = $grid['courts'];
        $summary = $grid['summary'];
        $canBook = \App\Filament\Pages\BookingWizard::canAccess();
        $isToday = $date === today()->format('Y-m-d');
        $money = fn ($amount) => trim(view('partials.currency-amount', ['amount' => $amount])->render());
    @endphp

    <style>
        .cs-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
        .cs-date { border-radius: .5rem; border: 1px solid rgb(209 213 219); padding: .4rem .6rem; font-size: .875rem; background: transparent; }
        .cs-day { font-size: .875rem; color: rgb(107 114 128); }
        [dir=rtl] .cs-flip { transform: scaleX(-1); }
        .cs-stats { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); }
        .cs-stat { border-radius: .75rem; border: 1px solid rgb(229 231 235); padding: .75rem 1rem; background: white; }
        .dark .cs-stat, .dark .cs-wrap { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .cs-stat-label { font-size: .75rem; color: rgb(107 114 128); }
        .cs-stat-value { font-size: 1.25rem; font-weight: 700; }
        .cs-meter { height: .375rem; border-radius: 9999px; background: rgb(229 231 235); margin-top: .4rem; overflow: hidden; }
        .cs-meter > span { display: block; height: 100%; background: rgb(22 163 74); }
        .cs-legend { display: flex; flex-wrap: wrap; gap: .75rem; font-size: .75rem; color: rgb(75 85 99); }
        .dark .cs-legend { color: rgb(156 163 175); }
        .cs-legend span { display: inline-flex; align-items: center; gap: .35rem; }
        .cs-legend i { width: .75rem; height: .75rem; border-radius: .2rem; display: inline-block; }
        .cs-wrap { overflow: auto; max-height: 75vh; border-radius: .75rem; border: 1px solid rgb(229 231 235); background: white; }
        .cs-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .875rem; }
        .cs-table th { position: sticky; top: 0; z-index: 2; background: inherit; padding: .6rem .5rem; text-align: start; font-weight: 600; border-bottom: 1px solid rgb(229 231 235); background: white; }
        .dark .cs-table th, .dark .cs-time { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .cs-table td { padding: .25rem; border-bottom: 1px solid rgb(243 244 246); vertical-align: top; min-width: 9rem; }
        .dark .cs-table td { border-color: rgb(31 41 55); }
        .cs-time { position: sticky; inset-inline-start: 0; z-index: 1; background: white; white-space: nowrap; font-weight: 600; min-width: 5.5rem !important; padding-inline: .6rem !important; }
        .cs-table th.cs-time { z-index: 3; }
        .cs-past td { opacity: .45; }
        .cs-table td.cs-playing { opacity: 1; }
        .cs-now td.cs-time { box-shadow: inset 3px 0 0 rgb(220 38 38); color: rgb(220 38 38); }
        [dir=rtl] .cs-now td.cs-time { box-shadow: inset -3px 0 0 rgb(220 38 38); }
        .cs-now td { background: rgb(254 242 242 / .5); }
        .dark .cs-now td { background: rgb(127 29 29 / .15); }
        .cs-now-badge { display: inline-block; margin-inline-start: .35rem; font-size: .65rem; font-weight: 700; color: white; background: rgb(220 38 38); border-radius: 9999px; padding: 0 .4rem; }
        .cs-sub { display: block; font-size: .7rem; font-weight: 400; color: rgb(107 114 128); }
        .cs-cell { display: block; width: 100%; height: 100%; min-height: 2.6rem; border-radius: .5rem; padding: .45rem .6rem; text-align: start; }
        .cs-free { border: 1px dashed rgb(209 213 219); color: rgb(22 163 74); cursor: pointer; }
        .cs-free:hover { background: rgb(240 253 244); border-color: rgb(22 163 74); }
        .dark .cs-free:hover { background: rgb(20 83 45 / .3); }
        .cs-blocked { cursor: pointer; color: rgb(107 114 128); background: repeating-linear-gradient(45deg, rgb(243 244 246), rgb(243 244 246) 6px, rgb(229 231 235) 6px, rgb(229 231 235) 12px); }
        .dark .cs-blocked { background: repeating-linear-gradient(45deg, rgb(31 41 55), rgb(31 41 55) 6px, rgb(55 65 81) 6px, rgb(55 65 81) 12px); }
        .cs-booked { border-inline-start: 4px solid; }
        .cs-booked:hover { filter: brightness(.97); }
        .cs-paid { background: rgb(220 252 231); border-color: rgb(22 163 74); color: rgb(20 83 45); }
        .cs-balance { background: rgb(254 243 199); border-color: rgb(217 119 6); color: rgb(120 53 15); }
        .cs-unpaid { background: rgb(243 244 246); border-color: rgb(156 163 175); color: rgb(55 65 81); border-style: dashed; }
        .dark .cs-paid { background: rgb(20 83 45 / .4); color: rgb(187 247 208); }
        .dark .cs-balance { background: rgb(120 53 15 / .4); color: rgb(253 230 138); }
        .dark .cs-unpaid { background: rgb(55 65 81 / .5); color: rgb(209 213 219); }
        .cs-name { display: block; font-weight: 700; }
        .cs-tag { display: inline-block; margin-top: .25rem; font-size: .7rem; font-weight: 700; border-radius: 9999px; padding: .05rem .5rem; background: rgb(255 255 255 / .6); }
        .dark .cs-tag { background: rgb(0 0 0 / .25); }
        .cs-empty { color: rgb(209 213 219); padding: .45rem .6rem; display: block; }
    </style>

    <div wire:poll.60s class="space-y-4">
        <div class="cs-bar">
            <x-filament::icon-button icon="heroicon-o-chevron-left" class="cs-flip" color="gray" wire:click="shiftDay(-1)" :label="__('court_schedule.previous')" />
            <input type="date" wire:model.live="date" value="{{ $date }}" class="cs-date" aria-label="{{ __('court_schedule.fields.date') }}" />
            <x-filament::icon-button icon="heroicon-o-chevron-right" class="cs-flip" color="gray" wire:click="shiftDay(1)" :label="__('court_schedule.next')" />
            @unless ($isToday)
                <x-filament::button size="sm" color="gray" wire:click="$set('date', '{{ today()->format('Y-m-d') }}')">{{ __('court_schedule.today') }}</x-filament::button>
            @endunless
            <span class="cs-day">{{ \Illuminate\Support\Carbon::parse($date)->locale(app()->getLocale())->translatedFormat('l j F Y') }}</span>
        </div>

        @if ($courts->isEmpty() || empty($grid['rows']))
            <x-filament::section>{{ __('court_schedule.empty') }}</x-filament::section>
        @else
            <div class="cs-stats">
                <div class="cs-stat">
                    <div class="cs-stat-label">{{ __('court_schedule.summary.booked') }}</div>
                    <div class="cs-stat-value" dir="ltr">{{ 0 + $summary['booked_hours'] }} / {{ 0 + $summary['open_hours'] }} {{ __('court_schedule.summary.hours') }}</div>
                </div>
                <div class="cs-stat">
                    <div class="cs-stat-label">{{ __('court_schedule.summary.occupancy') }}</div>
                    <div class="cs-stat-value">{{ $summary['percent'] }}%</div>
                    <div class="cs-meter"><span style="width: {{ min(100, $summary['percent']) }}%"></span></div>
                </div>
                <div class="cs-stat">
                    <div class="cs-stat-label">{{ __('court_schedule.summary.paid') }}</div>
                    <div class="cs-stat-value">{!! $money($summary['paid']) !!}</div>
                </div>
                <div class="cs-stat">
                    <div class="cs-stat-label">{{ __('court_schedule.summary.to_collect') }}</div>
                    <div class="cs-stat-value" style="color: rgb(217 119 6)">{!! $money($summary['to_collect']) !!}</div>
                </div>
            </div>

            <div class="cs-legend">
                <span><i style="border: 1px dashed rgb(22 163 74)"></i>{{ __('court_schedule.free') }}</span>
                <span><i style="background: rgb(220 252 231); border: 1px solid rgb(22 163 74)"></i>{{ __('court_schedule.paid') }}</span>
                <span><i style="background: rgb(254 243 199); border: 1px solid rgb(217 119 6)"></i>{{ __('court_schedule.balance') }}</span>
                <span><i style="background: rgb(243 244 246); border: 1px dashed rgb(156 163 175)"></i>{{ __('court_schedule.awaiting_payment') }}</span>
                <span><i class="cs-blocked"></i>{{ __('court_schedule.blocked') }}</span>
            </div>

            <div class="cs-wrap">
                <table class="cs-table">
                    <thead>
                        <tr>
                            <th class="cs-time">{{ __('court_schedule.time') }}</th>
                            @foreach ($courts as $court)
                                <th>{{ $court->title }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($grid['rows'] as $row)
                            <tr wire:key="row-{{ $loop->index }}-{{ $row['time'] }}" @class(['cs-past' => $row['when'] === 'past', 'cs-now' => $row['when'] === 'now'])>
                                <td class="cs-time" dir="ltr">
                                    {{ $row['label'] }}
                                    @if ($row['when'] === 'now')
                                        <span class="cs-now-badge">{{ __('court_schedule.now') }}</span>
                                    @endif
                                    @if ($row['after_midnight'])
                                        <span class="cs-sub">{{ __('time_slot.suffix.after_midnight') }}</span>
                                    @endif
                                </td>
                                @foreach ($courts as $court)
                                    @php $cell = $row['cells'][$court->id] ?? null; @endphp
                                    @continue(($cell['state'] ?? null) === 'covered')
                                    {{-- A booking that started in a past row but hasn't ended is still on court: don't fade it. --}}
                                    <td @if (($cell['span'] ?? 1) > 1) rowspan="{{ $cell['span'] }}" @endif
                                        @class(['cs-playing' => ($cell['state'] ?? null) === 'booked' && $cell['booking']->timeSlots->last()?->getEndDateTime()->isFuture()])>
                                        @if (! $cell)
                                            <span class="cs-empty">—</span>
                                        @elseif ($cell['state'] === 'booked')
                                            @php $booking = $cell['booking']; $guest = $booking->firstAttendee; @endphp
                                            <a href="{{ \App\Filament\Resources\BookingResource::getUrl('view', ['record' => $booking]) }}"
                                                class="cs-cell cs-booked cs-{{ $cell['payment'] }}">
                                                <span class="cs-name">{{ trim(($guest?->first_name ?? '').' '.($guest?->last_name ?? '')) ?: $booking->booking_reference }}</span>
                                                <span class="cs-sub" dir="ltr">{{ $guest?->phone }}</span>
                                                @if ($cell['span'] > 1)
                                                    <span class="cs-sub" dir="ltr">{{ $booking->timeRangeLabel() }}</span>
                                                @endif
                                                <span class="cs-tag">
                                                    @if ($cell['payment'] === 'unpaid')
                                                        {{ __('court_schedule.awaiting_payment') }}
                                                    @elseif ($cell['payment'] === 'balance')
                                                        {{ __('court_schedule.balance') }} {!! $money($cell['balance']) !!}
                                                    @else
                                                        {{ __('court_schedule.paid') }}
                                                    @endif
                                                </span>
                                            </a>
                                        @elseif ($row['when'] === 'past')
                                            <span class="cs-empty">{{ $cell['state'] === 'blocked' ? __('court_schedule.blocked') : '—' }}</span>
                                        @else
                                            <x-filament::dropdown placement="bottom-start" teleport>
                                                <x-slot name="trigger">
                                                    <button type="button" @class(['cs-cell', 'cs-free' => $cell['state'] === 'free', 'cs-blocked' => $cell['state'] === 'blocked'])>
                                                        {{ $cell['state'] === 'free' ? '+ '.__('court_schedule.free') : __('court_schedule.blocked') }}
                                                    </button>
                                                </x-slot>
                                                <x-filament::dropdown.list>
                                                    @if ($cell['state'] === 'free')
                                                        @if ($canBook)
                                                            <x-filament::dropdown.list.item tag="a" icon="heroicon-o-plus-circle"
                                                                :href="\App\Filament\Pages\BookingWizard::getUrl(['time_slot_id' => $cell['slot']->id])">
                                                                {{ __('court_schedule.actions.book_hour') }}
                                                            </x-filament::dropdown.list.item>
                                                        @endif
                                                        <x-filament::dropdown.list.item icon="heroicon-o-no-symbol" color="danger"
                                                            wire:click="setBlocked({{ $cell['slot']->id }}, true)">
                                                            {{ __('court_schedule.actions.block_hour') }}
                                                        </x-filament::dropdown.list.item>
                                                    @else
                                                        <x-filament::dropdown.list.item icon="heroicon-o-check-circle" color="success"
                                                            wire:click="setBlocked({{ $cell['slot']->id }}, false)">
                                                            {{ __('court_schedule.actions.unblock_hour') }}
                                                        </x-filament::dropdown.list.item>
                                                    @endif
                                                </x-filament::dropdown.list>
                                            </x-filament::dropdown>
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
