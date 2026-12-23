{{-- Time rental with a deposit: what is paid now and what is left to pay at the field. --}}
@php $split = $this->rentalSummary(); @endphp
@if ($split && $split['pay_at_field'] > 0)
    <div class="pt-2 space-y-1 text-sm">
        <div class="flex justify-between font-semibold text-gray-900">
            <span>{{ __('event_booking.rental.pay_now') }}</span>
            <span>@include('partials.currency-amount', ['amount' => $split['pay_now']])</span>
        </div>
        <div class="flex justify-between text-gray-600">
            <span>{{ __('event_booking.rental.pay_at_field') }}</span>
            <span>@include('partials.currency-amount', ['amount' => $split['pay_at_field']])</span>
        </div>
    </div>
@endif
