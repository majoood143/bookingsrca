@if ($sold = $this->booking)
    <div class="ticket done" wire:key="sold-{{ $sold->id }}" wire:init="runAfterSale" x-init="matchMedia('(max-width: 759px)').matches && scrollTo(0, 0)">
        <div class="body">
            @unless ($sold->parent_booking_id)
                <img class="qr" src="{{ $sold->getSummaryQrCodeBase64() }}" alt="{{ $sold->booking_reference }}">
            @endunless
            <h2 role="status">{{ $sold->parent_booking_id ? __('access_point.sale.added') : __('access_point.sale.confirmed') }}</h2>
            <div class="t-event num">{{ $sold->booking_reference }}</div>
            <div class="t-when">{{ $sold->event->title }}<br><bdi>{{ $sold->event_date->format('d/m/Y') }}</bdi>{{ $sold->specialDaySuffix() }} <bdi>{{ $sold->timeRangeLabel() }}</bdi></div>
        </div>
        <div class="stub">
            @if ($sold->parent_booking_id)
                <p class="note good">{{ __('access_point.sale.same_qr') }}</p>
            @endif
            <ul class="ok">
                @if ($sold->parent_booking_id)
                    @foreach ($sold->extraServices as $service)
                        <li><span><span class="num">{{ $service->pivot->quantity }}</span> × {{ $service->name }}</span></li>
                    @endforeach
                @endif
                @foreach ($sold->payments as $payment)
                    <li>{{ __('access_point.sale.paid', ['method' => __('access_point.sale.'.($payment->payment_method === 'cash' ? 'cash' : 'visa'))]) }}<b dir="ltr">@include('partials.currency-amount', ['amount' => $payment->amount])</b></li>
                @endforeach
                @foreach ($sold->attendees as $attendee)
                    <li wire:key="who-{{ $attendee->id }}"><span>{{ $attendee->ticketType?->name }}</span>
                        @if ($attendee->checked_in)
                            <b>{{ __('access_point.sale.checked_in') }}</b>
                        @elseif ($sold->event_date->isToday())
                            <button type="button" class="small" wire:click="checkInAttendee({{ $attendee->id }})" wire:loading.attr="disabled"><x-heroicon-o-check-badge aria-hidden="true" />{{ __('access_point.sale.check_in_one') }}</button>
                        @endif
                    </li>
                @endforeach
                @if (($results['print'] ?? null) === 'done')
                    <li>{{ __('access_point.sale.printing') }}</li>
                @endif
            </ul>
            @include('filament.pages.access-point-sale.sends', ['sale' => $sold])
            @if ($chat = $sold->whatsappUrl())
                <a class="small chat" href="{{ $chat }}" target="_blank" rel="noopener"><x-heroicon-o-chat-bubble-left-right aria-hidden="true" />{{ __('booking.actions.whatsapp_chat') }}</a>
            @endif
            @if (($results['check_in'] ?? null) === 'failed')
                <p class="note" role="alert">{{ __('access_point.sale.check_in_failed') }}</p>
            @endif
            @if (($results['print'] ?? null) === 'failed')
                <p class="note who" role="alert">{{ __('access_point.sale.print_failed') }}
                    <button type="button" class="small" wire:click="printTickets" wire:loading.attr="disabled"><x-heroicon-o-printer aria-hidden="true" />{{ __('access_point.sale.print_again') }}</button></p>
            @endif
            {{-- Same event and time: a phone goes straight to the tickets. --}}
            <button type="button" class="go" x-on:click="$wire.nextCustomer().then(() => $nextTick(() => matchMedia('(max-width: 759px)').matches && document.getElementById('tickets')?.scrollIntoView()))"><x-heroicon-o-user-plus aria-hidden="true" />{{ __('access_point.sale.next') }}</button>
            @unless ($sold->parent_booking_id)
                <p class="hint">{{ __('access_point.sale.fix_later') }}</p>
            @endunless
        </div>
    </div>
@else
    @php
        $total = $this->total();
        $missing = $this->missing();
        $slot = $this->slots->firstWhere('id', $slotId);
        $isToday = $date === today()->format('Y-m-d');
        $offered = $this->offeredChannels();
        $personalFields = $this->personalFields();
    @endphp
    <div class="ticket" wire:key="order">
        <div class="body">
            <div class="t-event">{{ $this->saleEvent()?->title ?? __('access_point.sale.missing.'.($hasTicket ? 'scan' : 'event')) }}</div>
            @if ($hasTicket)
                <div class="t-when">@if ($this->owner){{ __('access_point.sale.added_to', ['reference' => $this->owner->booking_reference]) }}@endif</div>
            @else
            <div class="t-when"><bdi>{{ \Illuminate\Support\Carbon::parse($date ?: today())->format('d/m/Y') }}</bdi>
                @if ($slot && ! $this->event->dates_only) <bdi>{{ $slot->getTimeRange() }}</bdi> @endif</div>
            @endif
            @if ($lines = $this->lines())
                <ul class="lines">
                    @foreach ($lines as $line)
                        <li><span><span class="num">{{ $line['count'] }}</span> × {{ $line['name'] }}</span><span class="num" dir="ltr">{{ number_format($line['amount'], 3) }}</span></li>
                    @endforeach
                </ul>
            @else
                <p class="empty">{{ __('access_point.sale.'.($hasTicket ? 'pick_services' : 'pick_tickets')) }}</p>
            @endif
            <div class="total"><span>{{ __('access_point.sale.total') }}</span><span class="num" dir="ltr">@include('partials.currency-amount', ['amount' => $total])</span></div>
        </div>

        <form class="stub" id="stub" wire:submit="confirm">
            @unless ($hasTicket)
            <div class="two">
                <label class="f">{{ __('access_point.sale.fields.name') }}<input id="name" type="text" autocomplete="off" maxlength="255" wire:model="customer.name"></label>
                <label class="f">{{ __('access_point.sale.fields.phone') }}<input id="phone" type="tel" dir="ltr" autocomplete="off" wire:model.live.debounce.400ms="customer.phone"></label>
            </div>
            @error('customer.phone') <p class="err" role="alert">{{ $message }}</p> @enderror
            @if ($to = \App\Support\PhoneNumber::normalize($customer['phone'] ?? null))
                <p class="hint used">{!! __('access_point.sale.number_used', ['to' => '<bdi dir="ltr">+'.$to.'</bdi>']) !!}</p>
            @endif
            @if ($channels['email'] || $this->requires('email'))
                <label class="f">{{ __('access_point.sale.fields.email') }}<input id="email" type="email" dir="ltr" autocomplete="off" wire:model.live.debounce.400ms="customer.email"></label>
                @error('customer.email') <p class="err" role="alert">{{ $message }}</p> @enderror
            @endif

            @endunless

            @if ($personalFields)
                @php $names = $this->ticketTypes->flatMap(fn ($type) => array_fill(0, (int) ($quantities[$type->id] ?? 0), $type->name)); @endphp
                @foreach ($names as $i => $name)
                    <fieldset wire:key="personal-{{ $i }}">
                        <legend>{{ __('access_point.sale.details_heading', ['number' => $i + 1, 'type' => $name]) }}</legend>
                        @foreach ($personalFields as $field)
                            <label class="f">{{ __("access_point.sale.fields.{$field}") }}
                                @if (in_array($field, ['gender', 'nationality'], true))
                                    <select wire:model="personal.{{ $i }}.{{ $field }}">
                                        <option value="">{{ __('access_point.sale.choose') }}</option>
                                        @foreach (__("booking.options.{$field}") as $value => $label)
                                            <option value="{{ $value }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input type="{{ $field === 'date_of_birth' ? 'date' : 'text' }}" autocomplete="off" wire:model="personal.{{ $i }}.{{ $field }}">
                                @endif
                            </label>
                            @error("personal.{$i}.{$field}") <p class="err" role="alert">{{ $message }}</p> @enderror
                        @endforeach
                    </fieldset>
                @endforeach
            @endif

            @if ($total <= 0 && $lines)
                <p class="hint">{{ __('access_point.sale.free') }}</p>
            @else
                <div class="pay">
                    @foreach (['cash' => 'c', 'visa' => 'v', 'split' => 's'] as $option => $class)
                        <button type="button" class="{{ $class }}" wire:click="$set('method', '{{ $option }}')" aria-pressed="{{ $method === $option ? 'true' : 'false' }}">@svg(['cash' => 'heroicon-o-banknotes', 'visa' => 'heroicon-o-credit-card', 'split' => 'heroicon-o-arrows-right-left'][$option]){{ __("access_point.sale.{$option}") }}</button>
                    @endforeach
                </div>
                @if ($method === 'split')
                    <label class="f">{{ __('access_point.sale.cash_part') }}<input id="cash-part" type="text" inputmode="decimal" dir="ltr" autocomplete="off" wire:model.live.debounce.400ms="cashPart"></label>
                @endif
                @if ($method !== 'visa')
                    <div>
                        <label class="f">{{ __('access_point.sale.cash_received') }}<input id="cash-received" type="text" inputmode="decimal" dir="ltr" autocomplete="off" wire:model.live.debounce.400ms="cashReceived"></label>
                        <div class="quick">
                            <button type="button" wire:click="$set('cashReceived', '')">{{ __('access_point.sale.exact') }}</button>
                            @foreach ([10, 20, 50] as $note)
                                <button type="button" class="num" wire:click="$set('cashReceived', '{{ $note }}')">{{ $note }}</button>
                            @endforeach
                        </div>
                        <div class="change"><span>{{ __('access_point.sale.change') }}</span><span class="num" dir="ltr">{{ number_format($this->change(), 3) }}</span></div>
                    </div>
                @endif
                @if ($method !== 'cash')
                    <label class="f">{{ __(\App\Models\BookingSetting::visaReferenceRequired() ? 'access_point.sale.reference' : 'access_point.sale.reference_optional') }}<input id="reference" type="text" dir="ltr" autocomplete="off" maxlength="255" wire:model.live.debounce.150ms="reference"></label>
                    @if ($this->repeatedReference)
                        <p class="note" role="alert">{{ __('access_point.sale.repeated', ['reference' => $this->repeatedReference]) }}</p>
                    @endif
                @endif
            @endif

            @unless ($hasTicket)
            <div class="opts">
                <button type="button" wire:click="$toggle('checkIn')" aria-pressed="{{ $checkIn && $isToday ? 'true' : 'false' }}" @disabled(! $isToday)>{{ __('access_point.sale.check_in') }}<x-heroicon-o-check-badge aria-hidden="true" /></button>
                @if ($this->canPrint())
                    <button type="button" wire:click="$toggle('print')" aria-pressed="{{ $print ? 'true' : 'false' }}">{{ __('access_point.sale.print') }}<x-heroicon-o-printer aria-hidden="true" /></button>
                @endif
                @foreach ($offered as $channel)
                    <button type="button" wire:key="channel-{{ $channel }}" wire:click="$toggle('channels.{{ $channel }}')" aria-pressed="{{ $channels[$channel] ? 'true' : 'false' }}">{{ __("access_point.sale.{$channel}") }}@svg($channel === 'email' ? 'heroicon-o-envelope' : 'heroicon-o-chat-bubble-left-right')</button>
                @endforeach
            </div>
            @unless ($isToday)
                <p class="hint">{{ __('access_point.sale.check_in_later') }}</p>
            @endunless
            @endunless

            {{-- Not while a tap on + or − is still on its way: the total would be the old one. --}}
            <div class="pin" x-intersect:enter="paying = true" x-intersect:leave="paying = false" wire:loading.class="wait" wire:target="changeQuantity,changeService">
            <button type="submit" class="go" @disabled($missing) wire:loading.attr="disabled" wire:target="confirm">
                @if ($missing)
                    {{ __("access_point.sale.missing.{$missing}") }}
                @else
                    <span wire:loading.remove wire:target="confirm"><x-heroicon-o-check-circle aria-hidden="true" />{{ __('access_point.sale.confirm') }} <span dir="ltr">@include('partials.currency-amount', ['amount' => $total])</span></span>
                    <span wire:loading wire:target="confirm">{{ __('access_point.sale.working') }}</span>
                @endif
            </button>
            @if ($canSellAnyway)
                <button type="button" class="go warn" wire:click="confirm(true)" wire:confirm="{{ __('access_point.sale.sell_anyway_confirm') }}" wire:loading.attr="disabled"><x-heroicon-o-exclamation-triangle aria-hidden="true" />{{ __('access_point.sale.sell_anyway') }}</button>
            @endif
            </div>
        </form>
    </div>
@endif
