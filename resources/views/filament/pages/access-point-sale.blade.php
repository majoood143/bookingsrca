@php
    use App\Models\BookingSetting;

    $rtl = app()->getLocale() === 'ar';
    $today = today()->format('Y-m-d');
    $tomorrow = today()->addDay()->format('Y-m-d');
@endphp
<div class="aps" dir="{{ $rtl ? 'rtl' : 'ltr' }}" lang="{{ app()->getLocale() }}"
    style="--brand: {{ BookingSetting::get('primary_color', '#05602b') }}; --leaf: {{ BookingSetting::get('secondary_color', '#0da74c') }}">
    @vite('resources/css/access-point.css')

    <header>
        <div class="gate">
            @if ($this->point)
                @if ($this->accessPoints->count() > 1)
                    <button type="button" wire:click="chooseAccessPoint(null)" title="{{ __('access_point.sale.change_point') }}"><b>{{ $this->point->name }}</b></button>
                @else
                    <b>{{ $this->point->name }}</b>
                @endif
            @else
                <b>{{ __('access_point.sale.title') }}</b>
            @endif
            <small>{{ __('access_point.sale.signed_in', ['name' => auth()->user()->name]) }}</small>
        </div>
        <div class="mine">
            <div>{{ __('access_point.sale.my_cash') }}<b class="num" dir="ltr">{{ number_format($this->myMoney['cash'], 3) }}</b></div>
            <div>{{ __('access_point.sale.my_visa') }}<b class="num" dir="ltr">{{ number_format($this->myMoney['visa'], 3) }}</b></div>
        </div>
        <nav class="nav">
            @if ($this->point)
                <button type="button" wire:click="$set('recent', false)" aria-pressed="{{ $recent ? 'false' : 'true' }}">{{ __('access_point.sale.sell') }}</button>
                <button type="button" wire:click="$set('recent', true)" aria-pressed="{{ $recent ? 'true' : 'false' }}">{{ __('access_point.sale.recent') }}</button>
            @endif
            <button type="button" wire:click="switchLanguage('{{ $rtl ? 'en' : 'ar' }}')" lang="{{ $rtl ? 'en' : 'ar' }}">{{ $rtl ? 'English' : 'العربية' }}</button>
            <a class="home" href="{{ filament()->getUrl() }}">{{ __('access_point.sale.admin') }}</a>
        </nav>
    </header>

    @if ($problem)
        <p class="note bad top" role="alert">{{ $problem }}</p>
    @endif

    @if (! $this->point)
        <main class="sheet">
            <h2>{{ __('access_point.sale.choose_point') }}</h2>
            @if ($this->accessPoints->isEmpty())
                <p class="panel">{{ __('access_point.sale.no_points') }}</p>
            @endif
            <div class="events">
                @foreach ($this->accessPoints as $option)
                    <button type="button" class="pick" wire:key="point-{{ $option->id }}" wire:click="chooseAccessPoint({{ $option->id }})">{{ $option->name }}
                        @if ($option->event)<small>{{ $option->event->title }}</small>@endif
                    </button>
                @endforeach
            </div>
        </main>
    @elseif ($recent)
        @include('filament.pages.access-point-sale.recent')
    @else
        <main class="sell">
            {{-- Once sold, the choices wait for the next customer. --}}
            <div @if ($bookingId) inert class="waiting" @endif>
                <section>
                    <h2>{{ __('access_point.sale.event') }}</h2>
                    @if ($this->events->isEmpty())
                        <p class="panel">{{ __('access_point.sale.no_events') }}</p>
                    @endif
                    <div class="events">
                        @foreach ($this->events as $option)
                            <button type="button" class="pick" wire:key="event-{{ $option->id }}" wire:click="chooseEvent({{ $option->id }})" aria-pressed="{{ $eventId === $option->id ? 'true' : 'false' }}">{{ $option->title }}
                                <small>{{ __('access_point.sale.until', ['date' => $option->end_date->format('d/m/Y')]) }}</small>
                            </button>
                        @endforeach
                    </div>
                    @if ($this->shareUrl)
                        @include('filament.pages.access-point-sale.share')
                    @endif
                </section>

                @if ($this->event)
                    <section>
                        <div class="head">
                            <h2>{{ $this->event->dates_only ? __('access_point.sale.other_day') : __('access_point.sale.time') }}</h2>
                            <div class="days">
                                <button type="button" wire:click="chooseDate('{{ $today }}')" aria-pressed="{{ $date === $today ? 'true' : 'false' }}">{{ __('access_point.sale.today') }}</button>
                                <button type="button" wire:click="chooseDate('{{ $tomorrow }}')" aria-pressed="{{ $date === $tomorrow ? 'true' : 'false' }}">{{ __('access_point.sale.tomorrow') }}</button>
                                <input type="date" id="other-day" aria-label="{{ __('access_point.sale.other_day') }}" value="{{ $date }}" min="{{ $today }}" max="{{ $this->event->end_date->format('Y-m-d') }}" wire:change="chooseDate($event.target.value)" wire:key="day-{{ $date }}">
                            </div>
                        </div>
                        @if ($this->slots->isEmpty())
                            <p class="panel">{{ __('access_point.sale.no_times') }}</p>
                        @elseif (! $this->event->dates_only)
                            <div class="slots" data-slots>
                                @foreach ($this->slots as $slot)
                                    <button type="button" wire:key="slot-{{ $slot->id }}" wire:click="chooseSlot({{ $slot->id }})" aria-pressed="{{ $slotId === $slot->id ? 'true' : 'false' }}"
                                        @class(['pick', 'low' => $slot->left < $slot->max_attendees / 4, 'full' => $slot->left === 0]) @disabled($slot->left === 0 && ! auth()->user()->can('Oversell:Booking'))>
                                        <span class="num">{{ $slot->getTimeRange() }}</span>
                                        <small>{{ $slot->left ? __('access_point.sale.left', ['count' => $slot->left]) : __('access_point.sale.full') }}</small>
                                        <span class="bar"><i style="width: {{ min(100, $slot->left / max(1, $slot->max_attendees) * 100) }}%"></i></span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </section>

                    @foreach ([
                        ['tickets', $this->ticketTypes, $quantities, 'changeQuantity', null],
                        ['extras', $this->extraServices, $services, 'changeService', $this->ticketCount()],
                    ] as [$heading, $items, $counts, $action, $max])
                        @if ($items->isNotEmpty())
                            <section>
                                <h2>{{ __("access_point.sale.{$heading}") }}</h2>
                                <div class="rows">
                                    @foreach ($items as $item)
                                        @php $count = (int) ($counts[$item->id] ?? 0); @endphp
                                        <div @class(['row', 'on' => $count > 0]) wire:key="{{ $heading }}-{{ $item->id }}">
                                            <p>{{ $item->name }}<small class="price"><bdi dir="ltr">@include('partials.currency-amount', ['amount' => $item->price, 'free' => true])</bdi></small></p>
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
                    @endforeach
                @endif
            </div>

            @include('filament.pages.access-point-sale.ticket')
        </main>

        @unless ($bookingId)
            <div class="mbar">
                <span dir="ltr">@include('partials.currency-amount', ['amount' => $this->total()])</span>
                <a href="#stub">{{ __('access_point.sale.to_payment') }}</a>
            </div>
        @endunless
    @endif

    <x-filament-actions::modals />
</div>
