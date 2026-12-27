@php
    $sales = $this->recentSales();
    $hasMore = $sales->count() > $salesShown;
@endphp
<main class="sheet">
    <h2>{{ __('access_point.sale.recent') }}</h2>
    @if ($sales->isEmpty())
        <p class="panel">{{ __('access_point.sale.no_sales') }}</p>
    @else
        <div class="rows">
            @foreach ($sales->take($salesShown) as $sale)
                @php
                    $contact = ($sale->parentBooking ?? $sale)->attendees->first();
                    $open = $sale->status === \App\Models\Booking::STATUS_CONFIRMED;
                    $id = $sale->id;
                @endphp
                <div class="row sale" wire:key="sale-{{ $id }}" x-data="{ fix: false, form: @js(['name' => trim($contact?->getFullName() ?? ''), 'phone' => (string) $contact?->phone, 'email' => (string) $contact?->email]) }">
                    <p><bdi class="num">{{ $sale->created_at->format('H:i') }}</bdi> <bdi>{{ $sale->booking_reference }}</bdi>
                        <small>{{ $sale->event->title }}, {{ $sale->attendees->countBy(fn ($ticket) => $ticket->ticketType?->name)->map(fn ($count, $name) => "{$count} × {$name}")->implode(', ') ?: $sale->extraServices->map(fn ($service) => "{$service->pivot->quantity} × {$service->name}")->implode(', ') }}</small>
                        @if ($sale->parentBooking)<small>{{ __('access_point.sale.added_to', ['reference' => $sale->parentBooking->booking_reference]) }}</small>@endif
                        <small><bdi>{{ $contact?->getFullName() }}</bdi> <bdi dir="ltr">{{ $contact?->phone }}</bdi>@if ($sale->created_by !== auth()->id()) ({{ $sale->createdBy?->name }})@endif</small>
                    </p>
                    <div class="sum"><b dir="ltr">@include('partials.currency-amount', ['amount' => $sale->total_price])</b>
                        <small>{{ $open ? $sale->payments->map(fn ($payment) => __('access_point.sale.'.($payment->payment_method === 'cash' ? 'cash' : 'visa')))->implode(' + ') : __("booking.options.status.{$sale->status}") }}</small></div>
                    @if ($open)
                        <div class="act">
                            @unless ($sale->parentBooking)
                            @if ($this->canPrint())
                                <button type="button" wire:click="reprint({{ $id }})" wire:loading.attr="disabled"><x-heroicon-o-printer aria-hidden="true" />{{ __('access_point.sale.reprint') }}</button>
                            @endif
                            @foreach ($this->offeredChannels() as $channel)
                                @if (filled($contact?->{$this::CONTACT[$channel]}))
                                    <button type="button" wire:click="resend({{ $id }}, ['{{ $channel }}'])" wire:loading.attr="disabled">@if ($channel === 'email')<x-heroicon-o-envelope aria-hidden="true" />@else<x-heroicon-o-chat-bubble-left-right aria-hidden="true" />@endif{{ __('access_point.sale.resend', ['channel' => __("access_point.sale.{$channel}")]) }}</button>
                                @endif
                            @endforeach
                            @if ($chat = $sale->whatsappUrl())
                                <a class="small" href="{{ $chat }}" target="_blank" rel="noopener"><x-heroicon-o-chat-bubble-left-right aria-hidden="true" />{{ __('booking.actions.whatsapp_chat') }}</a>
                            @endif
                            <button type="button" x-on:click="fix = ! fix" x-bind:aria-expanded="fix"><x-heroicon-o-pencil-square aria-hidden="true" />{{ __('access_point.sale.correct') }}</button>
                            @endunless
                            @if ($this->mayRefund())
                                <button type="button" class="bad" wire:click="mountAction('refund', { booking: {{ $id }} })"><x-heroicon-o-arrow-uturn-left aria-hidden="true" />{{ __('access_point.sale.refund') }}</button>
                            @endif
                        </div>
                        @php $outside = $sale->event_date->isToday() ? $sale->attendees->where('checked_in', false) : collect(); @endphp
                        @if ($outside->isNotEmpty())
                            <details class="act">
                                <summary>{{ __('access_point.sale.waiting', ['count' => $outside->count()]) }}</summary>
                                @foreach ($outside as $ticket)
                                    <button type="button" wire:key="admit-{{ $ticket->id }}" wire:click="admit({{ $id }}, {{ $ticket->id }})" wire:loading.attr="disabled">{{ __('access_point.sale.check_in_one') }}, {{ $ticket->ticketType?->name }}</button>
                                @endforeach
                            </details>
                        @endif
                        <div class="sends">@include('filament.pages.access-point-sale.sends')</div>
                        <form class="fix" x-show="fix" x-cloak x-on:submit.prevent="$wire.updateCustomer({{ $id }}, form).then(saved => { if (saved) fix = false })">
                            @foreach (['name' => 'text', 'phone' => 'tel', 'email' => 'email'] as $field => $type)
                                <label class="f">{{ __("access_point.sale.fields.{$field}") }}<input type="{{ $type }}" autocomplete="off" maxlength="255" @if ($field !== 'name') dir="ltr" @endif x-model="form.{{ $field }}">
                                    @error("fix.{$id}.{$field}") <span class="err" role="alert">{{ $message }}</span> @enderror</label>
                            @endforeach
                            <button type="submit" class="small save" wire:loading.attr="disabled"><x-heroicon-o-check aria-hidden="true" />{{ __('access_point.sale.save') }}</button>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
        @if ($hasMore)
            <button type="button" class="small more" wire:click="showMoreSales" wire:loading.attr="disabled"><x-heroicon-o-chevron-down aria-hidden="true" />{{ __('access_point.sale.more_sales') }}</button>
        @endif
    @endif
</main>
