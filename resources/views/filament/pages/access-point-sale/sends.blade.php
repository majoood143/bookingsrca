{{-- How each send that staff asked for went, with a retry. $sale = the booking. --}}
@foreach (\App\Filament\Pages\AccessPointSale::CONTACT as $channel => $field)
    @php
        $status = $sale->{"ticket_{$channel}_status"};
        $to = $sale->attendees->first()?->{$field};
    @endphp
    @if ($status === \App\Models\Booking::SEND_FAILED)
        <p class="note bad who" role="alert"><span>{{ __('access_point.sale.send_failed', ['to' => $to]) }}</span>
            @if (in_array($channel, $this->offeredChannels(), true))
                <button type="button" class="small" wire:click="resend({{ $sale->id }}, ['{{ $channel }}'])" wire:loading.attr="disabled"><x-heroicon-o-arrow-path aria-hidden="true" />{{ __('access_point.sale.send_again') }}</button>
            @endif
        </p>
    @elseif ($status)
        <p class="hint" role="status">{{ __("access_point.sale.{$status}", ['to' => $to]) }}
            @if ($status === \App\Models\Booking::SEND_SENDING)<span wire:key="wait-{{ $sale->id }}-{{ $channel }}" wire:poll.4s></span>@endif</p>
    @endif
@endforeach
