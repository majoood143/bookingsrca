{{-- Time rental: the booked hours and their price, in place of the ticket lines. --}}
<div class="pt-3 border-t border-gray-100">
    <p class="mb-2 text-xs font-bold tracking-wider text-gray-400 uppercase">{{ __('event_booking.rental.rental') }}</p>
    <div class="flex justify-between mb-1 text-xs text-gray-600">
        <span class="truncate pe-2" dir="ltr">{{ $rentalSummary['range'] }}</span>
        <span class="shrink-0">@include('partials.currency-amount', ['amount' => $rentalSummary['rental']])</span>
    </div>
</div>
