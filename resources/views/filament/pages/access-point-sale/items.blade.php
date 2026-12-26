{{-- Tickets or services with − and +. $heading, $items, $counts, $action; services stop at mostOf(). --}}
@if ($items->isNotEmpty())
    <section wire:key="{{ $heading }}">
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
                    <div class="step">
                        <button type="button" wire:click="{{ $action }}({{ $item->id }}, -1)" @disabled($count === 0) aria-label="{{ __('access_point.sale.remove', ['name' => $item->name]) }}">−</button>
                        <output class="num">{{ $count }}</output>
                        <button type="button" wire:click="{{ $action }}({{ $item->id }}, 1)" @disabled($max !== null && $count >= $max) aria-label="{{ __('access_point.sale.add', ['name' => $item->name]) }}">+</button>
                    </div>
                </div>
            @endforeach
        </div>
    </section>
@endif
