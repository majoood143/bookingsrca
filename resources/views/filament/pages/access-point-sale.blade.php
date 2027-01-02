@php
    use App\Models\BookingSetting;

    $rtl = app()->getLocale() === 'ar';
    $today = today()->format('Y-m-d');
    $tomorrow = today()->addDay()->format('Y-m-d');
@endphp
<div class="aps" dir="{{ $rtl ? 'rtl' : 'ltr' }}" lang="{{ app()->getLocale() }}"
    style="--brand: {{ BookingSetting::get('primary_color', '#05602b') }}; --leaf: {{ BookingSetting::get('secondary_color', '#0da74c') }}">
    @vite('resources/css/access-point.css')
    <div class="progress" wire:loading.delay aria-hidden="true"></div>

    <header>
        <div class="gate">
            @if ($this->point)
                @if ($this->accessPoints->count() > 1)
                    <button type="button" wire:click="chooseAccessPoint(null)" title="{{ __('access_point.sale.change_point') }}"><b>{{ $this->point->name }} <x-heroicon-o-chevron-up-down aria-hidden="true" /></b></button>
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
                <button type="button" wire:click="$set('recent', false)" aria-pressed="{{ $recent ? 'false' : 'true' }}"><x-heroicon-o-ticket aria-hidden="true" />{{ __('access_point.sale.sell') }}</button>
                <button type="button" wire:click="$set('recent', true)" aria-pressed="{{ $recent ? 'true' : 'false' }}"><x-heroicon-o-clock aria-hidden="true" />{{ __('access_point.sale.recent') }}</button>
            @endif
            <button type="button" wire:click="switchLanguage('{{ $rtl ? 'en' : 'ar' }}')" lang="{{ $rtl ? 'en' : 'ar' }}" class="brief"><x-heroicon-o-language aria-hidden="true" /><span>{{ $rtl ? 'English' : 'العربية' }}</span></button>
            <a class="home brief" href="{{ filament()->getUrl() }}"><x-heroicon-o-squares-2x2 aria-hidden="true" /><span>{{ __('access_point.sale.admin') }}</span></a>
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
        <main class="sell" x-data="{ paying: false }">
            {{-- Once sold, the choices wait for the next customer. --}}
            <div @if ($bookingId) inert class="waiting" @endif>
                <div class="ways">
                    <button type="button" wire:click="$set('hasTicket', false)" aria-pressed="{{ $hasTicket ? 'false' : 'true' }}"><x-heroicon-o-ticket aria-hidden="true" />{{ __('access_point.sale.new_tickets') }}</button>
                    <button type="button" wire:click="$set('hasTicket', true)" aria-pressed="{{ $hasTicket ? 'true' : 'false' }}"><x-heroicon-o-qr-code aria-hidden="true" />{{ __('access_point.sale.has_ticket') }}</button>
                </div>
                @if ($hasTicket)
                    @include('filament.pages.access-point-sale.has-ticket')
                @else
                <section wire:key="new-event">
                    <div class="head">
                        <h2>{{ __('access_point.sale.event') }}</h2>
                        @if ($this->shareUrl && ! $sharing)
                            <button type="button" class="small share-open" wire:click="openShare"><x-heroicon-o-share aria-hidden="true" />{{ __('access_point.sale.share') }}</button>
                        @endif
                    </div>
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
                    @if ($this->shareUrl && $sharing)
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
                        @if ($specialDay = $this->event->specialDay($date))
                            <p class="panel"><strong>{{ $specialDay['icon'] }} {{ $specialDay['label'] }}</strong> {{ $specialDay['note'] }}</p>
                        @endif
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

                    @include('filament.pages.access-point-sale.items', ['heading' => 'tickets', 'items' => $this->ticketTypes, 'counts' => $quantities, 'action' => 'changeQuantity'])
                    @include('filament.pages.access-point-sale.items', ['heading' => 'extras', 'items' => $this->extraServices, 'counts' => $services, 'action' => 'changeService'])
                @endif
                @endif
            </div>

            @include('filament.pages.access-point-sale.ticket')

            {{-- Phones: the order at a glance until the confirm button itself is on screen. --}}
            @unless ($bookingId)
                @php $chosenSlot = $hasTicket || $this->event?->dates_only ? null : $this->slots->firstWhere('id', $slotId); @endphp
                <div class="mbar" x-show="! paying">
                    <span><bdi dir="ltr">@include('partials.currency-amount', ['amount' => $this->total()])</bdi>
                        @if ($chosenSlot)<small><bdi>{{ \Illuminate\Support\Carbon::parse($date)->format('d/m') }}</bdi> <bdi>{{ $chosenSlot->getTimeRange() }}</bdi></small>@endif</span>
                    <a href="#stub"><x-heroicon-o-arrow-down aria-hidden="true" />{{ __('access_point.sale.to_payment') }}</a>
                </div>
            @endunless
        </main>
    @endif

    <x-filament-actions::modals />

    @script
    <script>
        // Chrome started with --kiosk-printing prints this without a dialog.
        $wire.on('print-tickets', ({ html }) => {
            const frame = document.createElement('iframe');
            frame.style.cssText = 'position: fixed; width: 0; height: 0; border: 0';
            frame.setAttribute('aria-hidden', 'true');
            frame.tabIndex = -1;
            frame.srcdoc = html;
            frame.onload = () => {
                frame.contentWindow.onafterprint = () => setTimeout(() => frame.remove());
                frame.contentWindow.print();
            };
            document.body.append(frame);
        });
    </script>
    @endscript
</div>
