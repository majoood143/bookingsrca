{{-- Selling services to someone who already has a ticket: find it, then pick services. --}}
@if ($owner = $this->owner)
    <section class="panel owner" wire:key="owner-{{ $owner->id }}">
        <div class="head">
            <h2><bdi>{{ $owner->attendees->first()?->getFullName() }}</bdi></h2>
            <button type="button" class="small" wire:click="forgetTicket"><x-heroicon-o-arrow-path aria-hidden="true" />{{ __('access_point.sale.other_ticket') }}</button>
        </div>
        <p><bdi class="num">{{ $owner->booking_reference }}</bdi><br>{{ $owner->event->title }}, <bdi>{{ $owner->event_date->format('d/m/Y') }}</bdi><br>{{ __('access_point.sale.their_tickets', ['count' => $owner->quantity]) }}</p>
    </section>
    @if ($this->extraServices->isEmpty())
        <p class="panel">{{ __('access_point.sale.no_services') }}</p>
    @endif
    @include('filament.pages.access-point-sale.items', ['heading' => 'extras', 'items' => $this->extraServices, 'counts' => $services, 'action' => 'changeService'])
@elseif (! $bookingId)
    <section class="panel scan" wire:key="scan">
        <form wire:submit="search">
            <label class="f">{{ __('access_point.sale.ticket_code') }}<input id="ticket-code" type="text" dir="ltr" autocomplete="off" autocapitalize="characters" x-init="matchMedia('(pointer: fine)').matches && $el.focus()" wire:model="data.code"></label>
            <button type="submit" class="small send" wire:loading.attr="disabled" wire:target="search"><x-heroicon-o-magnifying-glass aria-hidden="true" />{{ __('access_point.sale.find') }}</button>
        </form>
        <p class="hint">{{ __('access_point.sale.ticket_code_hint') }}</p>
        @include('filament.partials.scan-camera')
    </section>
@endif
