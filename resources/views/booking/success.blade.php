@php
    $favicon = \App\Models\BookingSetting::get('favicon');

    $successBackUrl = \App\Models\BookingSetting::get('success_page_back_url') ?: url('/');

    $successMessage = \App\Models\BookingSetting::get('success_page_message_' . app()->getLocale())
        ?: \App\Models\BookingSetting::get('success_page_message_en');

    $successMessageColorClasses = [
        'gray' => 'bg-gray-50 border-gray-100 text-gray-700',
        'blue' => 'bg-blue-50 border-blue-100 text-blue-700',
        'green' => 'bg-green-50 border-green-100 text-green-700',
        'red' => 'bg-red-50 border-red-100 text-red-700',
        'yellow' => 'bg-yellow-50 border-yellow-100 text-yellow-700',
        'purple' => 'bg-purple-50 border-purple-100 text-purple-700',
    ][\App\Models\BookingSetting::get('success_page_message_color', 'blue')] ?? 'bg-blue-50 border-blue-100 text-blue-700';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">

<head>
    <meta charset="utf-8">
    @include('partials.gtm-head')
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="{{ $favicon ? asset('storage/' . $favicon) : asset('favicon.ico') }}" sizes="any">
    <title>{{ __('event_booking.success.title') }} — {{ config('app.name') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body class="bg-gray-50 min-h-screen flex items-center justify-center p-4">
    @include('partials.gtm-body')
    <div class="w-full max-w-lg">
        <!-- Success Card -->
        <div class="bg-white rounded-2xl shadow-lg overflow-hidden">
            <!-- Header -->
            <div class="bg-gradient-to-r from-green-500 to-emerald-600 px-8 py-10 text-center text-white">
                <div class="w-20 h-20 bg-white/20 rounded-full flex items-center justify-center mx-auto mb-4">
                    <svg class="w-10 h-10 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                    </svg>
                </div>
                <h1 class="text-3xl font-bold">{{ __('event_booking.success.heading') }}</h1>
                <p class="mt-2 text-green-100">{{ __('event_booking.success.subheading') }}</p>
            </div>

            <!-- Reference -->
            <div class="bg-gray-50 border-b border-gray-100 px-8 py-4 text-center">
                <p class="text-sm text-gray-500 uppercase tracking-wide font-semibold">
                    {{ __('event_booking.success.booking_reference') }}</p>
                <p class="text-2xl font-bold font-mono text-gray-900 mt-1">{{ $booking->booking_reference }}</p>
            </div>

            <!-- Details -->
            <div class="px-8 py-6 space-y-4">
                <div class="flex justify-between items-start">
                    <span class="text-sm text-gray-500">{{ __('event_booking.success.event') }}</span>
                    <span class="text-sm font-semibold text-gray-900 text-right max-w-xs">
                        {{ $booking->event->getTranslation('title', app()->getLocale()) }}
                    </span>
                </div>
                <div class="flex justify-between items-center">
                    <span class="text-sm text-gray-500">{{ __('event_booking.success.date') }}</span>
                    <span class="text-sm font-semibold text-gray-900">
                        {{ $booking->event_date->locale(app()->getLocale())->translatedFormat('l, F j, Y') }}{{ $booking->specialDaySuffix() }}
                    </span>
                </div>
                <div class="flex justify-between items-center">
                    <span class="text-sm text-gray-500">{{ __('event_booking.success.time') }}</span>
                    <span class="text-sm font-semibold text-gray-900">
                        {{ $booking->timeRangeLabel() }}
                    </span>
                </div>
                <div class="flex justify-between items-center">
                    <span class="text-sm text-gray-500">{{ __('event_booking.success.ticket_type') }}</span>
                    <span class="text-sm font-semibold text-gray-900">
                        {{ $booking->ticketType->getTranslation('name', app()->getLocale()) }}
                    </span>
                </div>
                <div class="flex justify-between items-center">
                    <span class="text-sm text-gray-500">{{ __('event_booking.success.quantity') }}</span>
                    <span class="text-sm font-semibold text-gray-900">{{ $booking->quantity }}
                        {{ __('event_booking.success.ticket_unit') }}</span>
                </div>
                <div class="flex justify-between items-center pt-3 border-t border-gray-100">
                    <span class="text-base font-bold text-gray-900">{{ __('event_booking.success.total_paid') }}</span>
                    <span class="text-xl font-bold text-green-600">@include('partials.currency-amount', ['amount' => $booking->total_price, 'free' => true])</span>
                </div>
                @if ($booking->isRental() && $booking->balance_due > 0)
                    <div class="flex justify-between items-center">
                        <span class="text-sm text-gray-500">{{ __('event_booking.rental.paid_online') }}</span>
                        <span class="text-sm font-semibold text-gray-900">@include('partials.currency-amount', ['amount' => $booking->total_paid])</span>
                    </div>
                    <div class="flex justify-between items-center">
                        <span class="text-sm font-bold text-gray-900">{{ __('event_booking.rental.pay_at_field') }}</span>
                        <span class="text-base font-bold text-amber-600">@include('partials.currency-amount', ['amount' => $booking->balance_due])</span>
                    </div>
                @endif
            </div>

            @php $firstAttendee = $booking->attendees->first(); @endphp
            @if ($firstAttendee && $firstAttendee->email)
                <div class="px-8 pb-6">
                    <div class="bg-blue-50 border border-blue-100 rounded-xl p-4 text-center">
                        <p class="text-sm text-blue-700">
                            {{ __('event_booking.success.confirmation_email') }}
                            <strong>{{ $firstAttendee->email }}</strong>
                        </p>
                    </div>
                </div>
            @endif

            <!-- Extra services: sold per booking, any of its tickets can use them -->
            @php $services = $booking->boughtServiceLabels(); @endphp
            @if ($services->isNotEmpty())
                <div class="px-8 pb-6">
                    <div class="border border-gray-200 rounded-xl p-4">
                        <p class="text-sm font-semibold text-gray-900 mb-2">{{ __('event_booking.email.extra_services') }}</p>
                        <ul class="space-y-1">
                            @foreach ($services as $service)
                                <li class="text-sm text-gray-700">{{ $service }}</li>
                            @endforeach
                        </ul>
                        @if ($booking->attendees->count() > 1)
                            <p class="text-xs text-gray-500 mt-3">{{ __('event_booking.success.services_shared') }}</p>
                        @endif
                    </div>
                </div>
            @endif

            <!-- Tickets: QR, QR download and PDF per attendee -->
            @php $ticketsPending = $booking->attendees->contains(fn ($a) => ! $a->pdf_path); @endphp
            <div id="tickets" class="px-8 pb-6 space-y-4" @if ($ticketsPending) data-pending @endif
                data-delayed-text="{{ __('event_booking.success.ticket_delayed') }}">
                @foreach ($booking->attendees as $attendee)
                    <div class="border border-gray-200 rounded-xl p-4 text-center">
                        @if ($booking->attendees->count() > 1)
                            <p class="text-sm font-semibold text-gray-900 mb-2">{{ $attendee->getFullName() }}</p>
                        @endif
                        @if ($attendee->getQrCodeUrl())
                            @if ($loop->first)
                                <p class="text-sm text-gray-500 mb-3">{{ __('event_booking.success.present_qr') }}</p>
                            @endif
                            <img src="{{ $attendee->getQrCodeUrl() }}" alt="{{ __('event_booking.success.qr_alt', ['ticket' => $attendee->ticket_number]) }}"
                                class="w-40 h-40 mx-auto border border-gray-200 rounded-xl p-2">
                            <p class="text-xs font-mono text-gray-400 mt-2">{{ $attendee->ticket_number }}</p>
                        @endif
                        <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-2">
                            @if ($attendee->getQrCodeUrl())
                                <a href="{{ $attendee->getQrCodeUrl() }}" download="{{ $attendee->ticket_number }}.png"
                                    class="flex items-center justify-center gap-2 px-4 py-2.5 border-2 border-gray-200 text-gray-700 font-semibold rounded-xl hover:border-gray-300 hover:bg-gray-50 transition-colors">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3" />
                                    </svg>
                                    {{ __('event_booking.success.download_qr') }}
                                </a>
                            @endif
                            @if ($attendee->getPdfUrl())
                                <a href="{{ $attendee->getPdfUrl() }}" target="_blank" rel="noopener"
                                    class="flex items-center justify-center gap-2 px-4 py-2.5 border-2 border-gray-200 text-gray-700 font-semibold rounded-xl hover:border-gray-300 hover:bg-gray-50 transition-colors">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v8H6v-8z" />
                                    </svg>
                                    {{ __('event_booking.success.print_ticket') }}
                                </a>
                            @else
                                <span data-preparing role="status"
                                    class="flex items-center justify-center gap-2 px-4 py-2.5 border-2 border-dashed border-gray-200 text-gray-500 font-semibold rounded-xl">
                                    <svg class="w-5 h-5 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                        <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25" />
                                        <path d="M22 12a10 10 0 00-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                                    </svg>
                                    <span>{{ __('event_booking.success.preparing_ticket') }}</span>
                                </span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            @if ($ticketsPending)
                <script>
                    // PDFs are built by the queue worker: re-fetch this page quietly and swap the tickets in
                    // once they are ready (a full reload would re-fire analytics page views).
                    (function () {
                        var tries = 0;
                        var timer = setInterval(function () {
                            var box = document.getElementById('tickets');
                            if (++tries > 20) {
                                clearInterval(timer);
                                box.querySelectorAll('[data-preparing] span').forEach(function (el) {
                                    el.textContent = box.dataset.delayedText;
                                });
                                box.querySelectorAll('[data-preparing] svg').forEach(function (el) { el.remove(); });
                                return;
                            }
                            fetch(location.href, { headers: { 'Accept': 'text/html' }, cache: 'no-store' })
                                .then(function (r) { return r.ok ? r.text() : null; })
                                .then(function (html) {
                                    if (!html) return;
                                    var fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('tickets');
                                    if (fresh && !fresh.hasAttribute('data-pending')) {
                                        box.replaceWith(fresh);
                                        clearInterval(timer);
                                    }
                                })
                                .catch(function () {});
                        }, 3000);
                    })();
                </script>
            @endif

            <!-- Message -->
            @if ($successMessage)
                <div class="px-8 pb-6">
                    <div class="border rounded-xl p-4 text-center text-sm {{ $successMessageColorClasses }}">
                        {{ $successMessage }}
                    </div>
                </div>
            @endif

            <!-- Actions -->
            <div class="px-8 pb-8 flex flex-col sm:flex-row gap-3">
                <a href="{{ route('event.booking', $booking->event->slug) }}"
                    class="flex-1 flex items-center justify-center gap-2 text-center px-4 py-2.5 border-2 border-gray-200 text-gray-700 font-semibold rounded-xl hover:border-gray-300 hover:bg-gray-50 transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 4v5h5M20 20v-5h-5M4.5 9a8 8 0 0113.4-3.4L20 8M19.5 15a8 8 0 01-13.4 3.4L4 16" />
                    </svg>
                    {{ __('event_booking.success.book_again') }}
                </a>
                <a href="{{ $successBackUrl }}"
                    class="flex-1 flex items-center justify-center gap-2 text-center px-4 py-2.5 bg-blue-600 text-white font-semibold rounded-xl hover:bg-blue-700 transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M3 12l9-9 9 9M5 10v10a1 1 0 001 1h3a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1h3a1 1 0 001-1V10" />
                    </svg>
                    {{ __('event_booking.success.back_to_events') }}
                </a>

            </div>
        </div>

        <p class="text-center text-xs text-gray-400 mt-6">{{ config('app.name') }}</p>
    </div>
</body>

</html>
