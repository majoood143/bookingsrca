{{-- Tickets or services with − and +. $heading, $items, $counts, $action; services stop at mostOf(). --}}
@if ($items->isNotEmpty())
    <section id="{{ $heading }}" wire:key="{{ $heading }}">
        <h2>{{ __("access_point.sale.{$heading}") }}</h2>
        <div class="rows">
            @foreach ($items as $item)
                @php
                    $count = (int) ($counts[$item->id] ?? 0);
                    $max = $action === 'changeService' ? $this->mostOf($item->id) : null;
                    $has = $action === 'changeService' && $this->owner ? $item->boughtBy($this->owner) : 0;
                @endphp
                <div @class(['row', 'on' => $count > 0]) wire:key="{{ $heading }}-{{ $item->id }}">
                    <p>{{ $item->name }}<small class="price"><bdi dir="ltr">@include('partials.currency-amount', ['amount' => $item->price, 'free' => true])</bdi></small>
                        @if ($has)<small>{{ $max ? __('access_point.sale.has_already', ['count' => $has]) : __('access_point.sale.no_more') }}</small>@endif</p>
                    {{-- The number moves with the finger; the server's answer then replaces it. --}}
                    <div class="step" x-data="{ taps: 0, add(by) { this.taps += by; $wire.{{ $action }}({{ $item->id }}, by).finally(() => this.taps -= by) } }">
                        <button type="button" x-on:click="add(-1)" @disabled($count === 0) aria-label="{{ __('access_point.sale.remove', ['name' => $item->name]) }}"><x-heroicon-o-minus aria-hidden="true" /></button>
                        <output class="num" x-text="Math.max(0, ($wire.{{ $action === 'changeService' ? 'services' : 'quantities' }}[{{ $item->id }}] ?? 0) + taps)">{{ $count }}</output>
                        <button type="button" x-on:click="add(1)" @disabled($max !== null && $count >= $max) aria-label="{{ __('access_point.sale.add', ['name' => $item->name]) }}"><x-heroicon-o-plus aria-hidden="true" /></button>
                    </div>
                </div>
            @endforeach
        </div>
    </section>
@endif
