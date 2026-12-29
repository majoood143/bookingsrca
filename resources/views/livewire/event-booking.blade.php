@php
    use App\Models\BookingSetting;
    use Illuminate\Support\Str;

    $siteName = BookingSetting::get('site_name_' . app()->getLocale(), config('app.name', 'Bookings'));
    $siteLogo = BookingSetting::get('site_logo');
    $siteLogoUrl = $siteLogo ? asset('storage/' . $siteLogo) : asset('storage/images/horizontalLogo-03.svg');
    $primaryColor = BookingSetting::get('primary_color', '#05602b');
    $secondaryColor = BookingSetting::get('secondary_color', '#0da74c');

    $eventTitle = $event->getTranslation('title', app()->getLocale());
    $eventDescription = (string) Str::of(strip_tags((string) $event->getTranslation('description', app()->getLocale())))->squish()->limit(160);
    $canonicalUrl = route('event.booking', $event->slug);
    $ogImage = $event->image ? asset('storage/' . $event->image) : $siteLogoUrl;
    $ogLocale = app()->getLocale() === 'ar' ? 'ar_OM' : 'en_US';
@endphp
<div dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}"
    style="--color-brand: {{ $primaryColor }}; --color-brand-hover: {{ $secondaryColor }};">
@if (in_array($event->status, ['draft', 'cancelled']))
    @push('meta')
        <meta name="robots" content="noindex, nofollow">
    @endpush
    {{-- ── Maintenance / Unavailable View ── --}}
    <div class="flex items-center justify-center min-h-screen px-4 bg-gray-50">
        <div class="w-full max-w-lg py-12 text-center">
            <div class="flex justify-end mb-6">
                @if (app()->getLocale() === 'ar')
                    <a href="{{ route('lang.switch', 'en') }}"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-full transition-colors">
                        🌐 {{ __('event_booking.switch_to_english') }}
                    </a>
                @else
                    <a href="{{ route('lang.switch', 'ar') }}"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-full transition-colors">
                        🌐 {{ __('event_booking.switch_to_arabic') }}
                    </a>
                @endif
            </div>

            <img src="{{ $siteLogoUrl }}" alt="{{ $siteName }}"
                class="w-auto h-20 mx-auto mb-8">

            <div class="mb-4 text-6xl">🛠️</div>
            <h1 class="mb-3 text-2xl font-bold text-gray-900 sm:text-3xl">
                {{ __('event_booking.unavailable.heading') }}
            </h1>
            <p class="text-base leading-relaxed text-gray-500">
                {{ $event->status === 'cancelled'
                    ? __('event_booking.unavailable.cancelled_message')
                    : __('event_booking.unavailable.draft_message') }}
            </p>

            <a href="{{ url('/') }}"
                class="mt-8 inline-flex items-center gap-1.5 px-6 py-2.5 bg-brand text-white font-semibold rounded-xl hover:bg-brand-hover transition-colors shadow-sm">
                {{ __('event_booking.unavailable.back_home') }}
            </a>
        </div>
    </div>
@elseif ($passwordRequired)
    @push('meta')
        <meta name="robots" content="noindex, nofollow">
    @endpush
    {{-- ── Private Event / Password Prompt ── --}}
    <div class="flex items-center justify-center min-h-screen px-4 bg-gray-50">
        <div class="w-full max-w-md py-12 text-center">
            <div class="flex justify-end mb-6">
                @if (app()->getLocale() === 'ar')
                    <a href="{{ route('lang.switch', 'en') }}"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-full transition-colors">
                        🌐 {{ __('event_booking.switch_to_english') }}
                    </a>
                @else
                    <a href="{{ route('lang.switch', 'ar') }}"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-full transition-colors">
                        🌐 {{ __('event_booking.switch_to_arabic') }}
                    </a>
                @endif
            </div>

            <img src="{{ $siteLogoUrl }}" alt="{{ $siteName }}"
                class="w-auto h-20 mx-auto mb-8">

            <div class="mb-4 text-6xl">🔒</div>
            <h1 class="mb-3 text-2xl font-bold text-gray-900 sm:text-3xl">
                {{ __('event_booking.private.heading') }}
            </h1>
            <p class="mb-6 text-base leading-relaxed text-gray-500">
                {{ __('event_booking.private.message') }}
            </p>

            <form wire:submit.prevent="submitEventPassword" class="text-start">
                <label for="eventPasswordInput" class="sr-only">
                    {{ __('event_booking.private.password_label') }}
                </label>
                <input
                    type="password"
                    id="eventPasswordInput"
                    wire:model="eventPasswordInput"
                    placeholder="{{ __('event_booking.private.password_placeholder') }}"
                    autofocus
                    class="w-full px-4 py-3 border-gray-300 shadow-sm rounded-xl focus:border-brand focus:ring-brand"
                >
                @error('eventPasswordInput')
                    <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                @enderror
                @if ($eventPasswordError)
                    <p class="mt-2 text-sm text-red-600">{{ $eventPasswordError }}</p>
                @endif

                <button type="submit"
                    class="touch-manipulation mt-4 w-full inline-flex items-center justify-center gap-1.5 px-6 py-3 bg-brand text-white font-semibold rounded-xl hover:bg-brand-hover transition-colors shadow-sm">
                    {{ __('event_booking.private.submit') }}
                </button>
            </form>

            <a href="{{ url('/') }}"
                class="inline-block mt-6 text-sm text-gray-400 transition-colors hover:text-gray-600">
                {{ __('event_booking.unavailable.back_home') }}
            </a>
        </div>
    </div>
@else
    @push('meta')
        <meta name="description" content="{{ $eventDescription }}">
        <meta name="robots" content="index, follow">
        <link rel="canonical" href="{{ $canonicalUrl }}">

        <meta property="og:type" content="website">
        <meta property="og:title" content="{{ $eventTitle }} | {{ $siteName }}">
        <meta property="og:description" content="{{ $eventDescription }}">
        <meta property="og:url" content="{{ $canonicalUrl }}">
        <meta property="og:site_name" content="{{ $siteName }}">
        <meta property="og:image" content="{{ $ogImage }}">
        <meta property="og:locale" content="{{ $ogLocale }}">

        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $eventTitle }} | {{ $siteName }}">
        <meta name="twitter:description" content="{{ $eventDescription }}">
        <meta name="twitter:image" content="{{ $ogImage }}">

        @php
            $eventJsonLd = array_filter([
                '@context' => 'https://schema.org',
                '@type' => 'Event',
                'name' => $eventTitle,
                'description' => $eventDescription,
                'startDate' => $event->start_date?->format('Y-m-d'),
                'endDate' => $event->end_date?->format('Y-m-d'),
                'eventStatus' => 'https://schema.org/EventScheduled',
                'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
                'url' => $canonicalUrl,
                'image' => [$ogImage],
                'location' => array_filter([
                    '@type' => 'Place',
                    'name' => $event->getTranslation('location', app()->getLocale()),
                    'url' => $event->location_link ?: null,
                ]),
                'organizer' => $event->organizer ? array_filter([
                    '@type' => 'Organization',
                    'name' => $event->organizer,
                    'telephone' => $event->organizer_phone ?: null,
                ]) : null,
                'offers' => $ticketTypes->map(fn ($ticketType) => [
                    '@type' => 'Offer',
                    'name' => $ticketType->getTranslation('name', app()->getLocale()),
                    'price' => (string) $ticketType->price,
                    'priceCurrency' => BookingSetting::get('currency_code', 'OMR'),
                    'availability' => 'https://schema.org/InStock',
                    'url' => $canonicalUrl,
                ])->all(),
            ]);
        @endphp
        <script type="application/ld+json">{!! json_encode($eventJsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!}</script>
    @endpush

    <div class="min-h-screen bg-gray-50">

    {{-- ── Event Hero ── --}}
    <div class="text-white bg-gradient-to-r from-brand to-brand-hover">
        <div class="max-w-5xl px-4 py-8 mx-auto sm:px-6 sm:py-10">
            {{-- Language Switcher --}}
            <div class="flex justify-end mb-4">
                @if (app()->getLocale() === 'ar')
                    <a href="{{ route('lang.switch', 'en') }}"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold bg-white/20 hover:bg-white/30 text-white rounded-full transition-colors">
                        🌐 {{ __('event_booking.switch_to_english') }}
                    </a>
                @else
                    <a href="{{ route('lang.switch', 'ar') }}"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold bg-white/20 hover:bg-white/30 text-white rounded-full transition-colors">
                        🌐 {{ __('event_booking.switch_to_arabic') }}
                    </a>
                @endif
            </div>

            <div class="flex items-center justify-between gap-4">
                <h1 class="text-2xl font-bold leading-tight sm:text-3xl">
                    {{ $event->getTranslation('title', app()->getLocale()) }}
                </h1>
                <img src="{{ $siteLogoUrl }}" alt="{{ $siteName }}"
                    class="w-auto h-20 shrink-0">
            </div>
            <p class="mt-2 text-base text-blue-100 sm:text-lg line-clamp-4">
                {{ $event->getTranslation('description', app()->getLocale()) }}
            </p>
            <div class="flex flex-wrap mt-3 text-sm text-blue-200 gap-x-5 gap-y-1">
                @if ($event->location_link)
                    <a href="{{ $event->location_link }}" target="_blank" rel="noopener noreferrer"
                        class="hover:text-white underline-offset-2 hover:underline">
                        📍 {{ $event->getTranslation('location', app()->getLocale()) }}
                    </a>
                @else
                    <span>📍 {{ $event->getTranslation('location', app()->getLocale()) }}</span>
                @endif
                {{-- <span>📅 {{ $event->start_date->locale(app()->getLocale())->translatedFormat('M d') }} –
                    {{ $event->end_date->locale(app()->getLocale())->translatedFormat('M d, Y') }}</span> --}}
                @if ($event->organizer)
                    <span>👤 {{ $event->organizer }}</span>
                @endif
                @if ($event->organizer_phone)
                    <a href="tel:{{ $event->organizer_phone }}" class="hover:text-white">
                        📞 <span dir="ltr">{{ $event->organizer_phone }}</span>
                    </a>
                @endif
            </div>

            {{-- Social sharing --}}
            <div
                x-data="{
                    shareUrl: '{{ $canonicalUrl }}',
                    shareTitle: @js($eventTitle),
                    copied: false,
                    hasNativeShare: typeof navigator !== 'undefined' && !!navigator.share,
                    async share() {
                        const nav = window.navigator;
                        if (nav.share) {
                            try {
                                await nav.share({ title: this.shareTitle, url: this.shareUrl });
                            } catch (e) {}
                        } else {
                            this.copyLink();
                        }
                    },
                    copyLink() {
                        const nav = window.navigator;
                        nav.clipboard.writeText(this.shareUrl).then(() => {
                            this.copied = true;
                            setTimeout(() => this.copied = false, 2000);
                        });
                    },
                }"
                class="flex flex-wrap items-center gap-2 mt-5">
                <span class="text-sm font-medium text-blue-100">{{ __('event_booking.share.label') }}</span>

                {{-- <button type="button" @click="share()" x-show="hasNativeShare"
                    x-cloak
                    class="inline-flex items-center justify-center text-white transition-colors rounded-full touch-manipulation w-9 h-9 bg-white/15 hover:bg-white/25"
                    aria-label="{{ __('event_booking.share.share') }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M8.684 13.342a3 3 0 100-2.684m0 2.684a3 3 0 100 2.684m0-2.684l6.632 3.316m0-6l-6.632 3.316m6.632-3.316a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 6.632a3 3 0 105.367 2.684 3 3 0 00-5.367-2.684z" />
                    </svg>
                </button> --}}

                <a href="https://wa.me/?text={{ urlencode($eventTitle . ' - ' . $canonicalUrl) }}" target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center justify-center text-white transition-colors rounded-full touch-manipulation w-9 h-9 bg-white/15 hover:bg-white/25"
                    aria-label="{{ __('event_booking.share.whatsapp') }}">
                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38a9.9 9.9 0 004.74 1.21h.005c5.46 0 9.9-4.45 9.9-9.91C21.93 6.45 17.5 2 12.04 2zm5.8 14.07c-.24.68-1.4 1.3-1.93 1.38-.5.08-1.12.11-1.8-.11-.42-.13-.95-.31-1.65-.6-2.9-1.25-4.79-4.17-4.94-4.36-.15-.2-1.18-1.57-1.18-3 0-1.42.75-2.12 1.02-2.41.26-.28.57-.35.76-.35.19 0 .38 0 .55.01.18.01.42-.07.65.5.24.58.82 2 .89 2.14.07.15.11.32.02.51-.09.2-.14.32-.27.49-.14.17-.29.38-.41.51-.14.14-.28.3-.12.58.15.28.68 1.13 1.47 1.83 1.01.9 1.87 1.18 2.15 1.31.28.14.44.12.6-.07.17-.19.71-.83.9-1.11.19-.29.38-.24.63-.14.26.09 1.63.77 1.91.91.28.14.47.21.53.33.07.13.07.7-.17 1.38z" />
                    </svg>
                </a>

                <a href="https://www.facebook.com/sharer/sharer.php?u={{ urlencode($canonicalUrl) }}"
                    target="_blank" rel="noopener noreferrer"
                    class="inline-flex items-center justify-center text-white transition-colors rounded-full touch-manipulation w-9 h-9 bg-white/15 hover:bg-white/25"
                    aria-label="{{ __('event_booking.share.facebook') }}">
                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M22 12.06C22 6.5 17.52 2 12 2S2 6.5 2 12.06c0 5 3.66 9.15 8.44 9.94v-7.03H7.9v-2.91h2.54V9.85c0-2.5 1.49-3.89 3.77-3.89 1.09 0 2.23.2 2.23.2v2.45h-1.26c-1.24 0-1.63.77-1.63 1.56v1.87h2.78l-.44 2.91h-2.34V22c4.78-.79 8.44-4.94 8.44-9.94z" />
                    </svg>
                </a>

                <a href="https://twitter.com/intent/tweet?text={{ urlencode($eventTitle) }}&url={{ urlencode($canonicalUrl) }}"
                    target="_blank" rel="noopener noreferrer"
                    class="inline-flex items-center justify-center text-white transition-colors rounded-full touch-manipulation w-9 h-9 bg-white/15 hover:bg-white/25"
                    aria-label="{{ __('event_booking.share.twitter') }}">
                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24">
                        <path d="M18.9 2H22l-7.6 8.68L23.3 22h-7.2l-5.63-6.94L3.9 22H.8l8.1-9.27L.9 2h7.37l5.09 6.35L18.9 2zm-1.26 18h1.98L7.5 3.9H5.38L17.64 20z" />
                    </svg>
                </a>

                <button type="button" @click="copyLink()"
                    class="relative inline-flex items-center justify-center text-white transition-colors rounded-full touch-manipulation w-9 h-9 bg-white/15 hover:bg-white/25"
                    aria-label="{{ __('event_booking.share.copy_link') }}">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M13.828 10.172a4 4 0 010 5.656l-3 3a4 4 0 01-5.656-5.656l1.5-1.5m5.656-5.656l1.5-1.5a4 4 0 115.656 5.656l-3 3a4 4 0 01-5.656 0" />
                    </svg>
                    <span x-show="copied" x-cloak x-transition
                        class="absolute px-2 py-1 text-xs text-white -translate-x-1/2 bg-gray-900 rounded-md -top-9 start-1/2 rtl:translate-x-1/2 whitespace-nowrap">
                        {{ __('event_booking.share.copied') }}
                    </span>
                </button>
            </div>
        </div>
    </div>

    {{-- ── Sticky Progress Stepper ── --}}
    <div class="sticky top-0 z-20 bg-white border-b border-gray-200 shadow-sm">
        <div class="max-w-5xl px-4 py-4 mx-auto sm:px-6">
            <div class="flex items-center">
                @php
                    $steps = [
                        1 => __('event_booking.steps.date'),
                        2 => __('event_booking.steps.time'),
                        3 => __('event_booking.steps.tickets'),
                    ];
                    if ($event->dates_only) {
                        unset($steps[2]);
                    }
                    if ($extraServices->isNotEmpty()) {
                        $steps[4] = __('event_booking.steps.extras');
                    }
                    $steps[5] = __('event_booking.steps.details');
                    $steps[6] = __('event_booking.steps.payment');
                @endphp
                @foreach ($steps as $num => $label)
                    <div class="flex items-center {{ $num < 6 ? 'flex-1' : '' }}">
                        <div class="flex items-center gap-2 shrink-0">
                            <div
                                class="w-8 h-8 rounded-full flex items-center justify-center text-sm font-bold transition-colors
                                {{ $step > $num
                                    ? 'bg-green-500 text-white'
                                    : ($step === $num
                                        ? 'bg-blue-600 text-white ring-4 ring-blue-100'
                                        : 'bg-gray-200 text-gray-500') }}">
                                @if ($step > $num)
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3"
                                            d="M5 13l4 4L19 7" />
                                    </svg>
                                @else
                                    {{ $loop->iteration }}
                                @endif
                            </div>
                            <span
                                class="hidden sm:block text-sm font-medium
                                {{ $step >= $num ? 'text-gray-800' : 'text-gray-400' }}">
                                {{ $label }}
                            </span>
                        </div>
                        @if ($num < 6)
                            <div
                                class="flex-1 h-0.5 mx-2 sm:mx-3 transition-colors
                                {{ $step > $num ? 'bg-green-400' : 'bg-gray-200' }}">
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- ── Main Content ── --}}
    <div class="max-w-5xl px-4 py-8 mx-auto sm:px-6">

        @if ($step === 1)
            @php
                $eventTimeline = $event->getTranslation('timeline', app()->getLocale());
                $eventFaq      = $event->faq ?? [];
                $videoEmbedId  = $event->getPromotionalVideoEmbedId();
                $hasTimeline   = filled(trim(strip_tags($eventTimeline ?? '')));
            @endphp

            @if ($videoEmbedId || $hasTimeline || !empty($eventFaq))
                <div class="mb-8 space-y-6">
                    @if ($videoEmbedId)
                        <div class="overflow-hidden bg-white border border-gray-200 shadow-sm rounded-2xl">
                            <div class="aspect-video">
                                <iframe class="w-full h-full"
                                    src="https://www.youtube.com/embed/{{ $videoEmbedId }}"
                                    title="{{ __('event_booking.details.promo_video') }}"
                                    frameborder="0"
                                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                                    allowfullscreen></iframe>
                            </div>
                        </div>
                    @endif

                    @if ($hasTimeline)
                        <div class="overflow-hidden bg-white border border-gray-200 shadow-sm rounded-2xl">
                            <div class="flex flex-wrap items-start justify-between gap-3 p-5 pb-4 sm:p-6">
                                <div class="flex items-center gap-2.5">
                                    <span class="flex items-center justify-center rounded-full w-9 h-9 bg-brand/10 text-brand shrink-0">
                                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                        </svg>
                                    </span>
                                    <h2 class="text-lg font-bold text-gray-900">{{ __('event_booking.details.timeline') }}</h2>
                                </div>
                                @if ($event->start_date)
                                    <div class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-brand/10 text-brand text-xs font-semibold whitespace-nowrap">
                                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                        </svg>
                                        <span>
                                            {{ $event->start_date->locale(app()->getLocale())->translatedFormat('M d, Y') }}
                                            @if ($event->end_date && !$event->end_date->isSameDay($event->start_date))
                                                &ndash; {{ $event->end_date->locale(app()->getLocale())->translatedFormat('M d, Y') }}
                                            @endif
                                        </span>
                                    </div>
                                @endif
                            </div>
                            <div class="px-5 pb-5 sm:px-6 sm:pb-6">
                                <div class="leading-relaxed prose-sm prose text-gray-600 event-timeline-content max-w-none">
                                    {!! $eventTimeline !!}
                                </div>
                            </div>
                        </div>

                        <style>
                            .event-timeline-content ul,
                            .event-timeline-content ol {
                                list-style: none;
                                margin: 0;
                                padding: 0;
                            }
                            .event-timeline-content li {
                                position: relative;
                                padding-inline-start: 1.75rem;
                                padding-bottom: 1.25rem;
                            }
                            .event-timeline-content li:last-child {
                                padding-bottom: 0;
                            }
                            .event-timeline-content li::before {
                                content: '';
                                position: absolute;
                                inset-inline-start: 0.25rem;
                                top: 0.45rem;
                                width: 0.5rem;
                                height: 0.5rem;
                                border-radius: 9999px;
                                background: var(--color-brand);
                                box-shadow: 0 0 0 4px color-mix(in srgb, var(--color-brand) 15%, transparent);
                            }
                            .event-timeline-content li::after {
                                content: '';
                                position: absolute;
                                inset-inline-start: 0.5rem;
                                top: 1.05rem;
                                bottom: -0.25rem;
                                width: 1px;
                                background: #e5e7eb;
                            }
                            .event-timeline-content li:last-child::after {
                                display: none;
                            }
                            .event-timeline-content li > strong:first-child,
                            .event-timeline-content li > p:first-child > strong:first-child {
                                display: block;
                                color: #111827;
                            }
                        </style>
                    @endif

                    @if (!empty($eventFaq))
                        <div class="p-5 bg-white border border-gray-200 shadow-sm rounded-2xl sm:p-6">
                            <h2 class="mb-3 text-lg font-bold text-gray-900">{{ __('event_booking.details.faq') }}</h2>
                            <div class="divide-y divide-gray-100">
                                @foreach ($eventFaq as $item)
                                    @php
                                        $question = $item['question'][app()->getLocale()] ?? $item['question']['en'] ?? '';
                                        $answer   = $item['answer'][app()->getLocale()] ?? $item['answer']['en'] ?? '';
                                    @endphp
                                    @if ($question)
                                        <details class="py-3 group">
                                            <summary
                                                class="flex items-center justify-between text-sm font-semibold text-gray-800 list-none cursor-pointer">
                                                {{ $question }}
                                                <svg class="w-4 h-4 text-gray-400 transition-transform duration-200 group-open:rotate-180 shrink-0 ms-3"
                                                    xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"
                                                    fill="currentColor">
                                                    <path fill-rule="evenodd"
                                                        d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06z"
                                                        clip-rule="evenodd" />
                                                </svg>
                                            </summary>
                                            <p class="mt-2 text-sm leading-relaxed text-gray-500">{{ $answer }}</p>
                                        </details>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endif
        @endif

        @includeWhen($step > 1, 'livewire.partials.special-day-banner')

        @include('livewire.partials.booking-wizard-steps')

        {{-- ════════════════════════════
             STEP 6 — Payment
        ════════════════════════════ --}}
        @if ($step === 6)
            <div class="grid grid-cols-1 gap-8 lg:grid-cols-3">

                {{-- Payment options (2/3 width) --}}
                <div class="lg:col-span-2">
                    <h2 class="mb-1 text-2xl font-bold text-gray-900">{{ __('event_booking.step6.heading') }}</h2>
                    <p class="mb-6 text-gray-500">{{ __('event_booking.step6.subheading') }}</p>

                    {{-- Gateway picker (only shown when more than one gateway is enabled) --}}
                    @if (count($enabledGateways) > 1)
                        @php
                            $gatewayLabels = [
                                'free'     => __('event_booking.step6.free_title'),
                                'cash'     => __('event_booking.step6.pay_at_door_title'),
                                'thawani'  => __('event_booking.step6.thawani_title'),
                                'nbo'      => __('event_booking.step6.nbo_title'),
                                'ccavenue' => __('event_booking.step6.ccavenue_title'),
                            ];
                        @endphp
                        <div class="mb-6">
                            <p class="mb-2 text-sm font-semibold text-gray-700">
                                {{ __('event_booking.step6.choose_method') }}</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($enabledGateways as $gateway)
                                    <button type="button" wire:click="selectGateway('{{ $gateway }}')"
                                        wire:loading.attr="disabled" wire:target="submitBooking"
                                        class="touch-manipulation px-4 py-2 rounded-xl text-sm font-semibold border-2 transition-colors
                                            {{ $selectedPaymentMethod === $gateway
                                                ? 'border-brand-hover bg-brand-hover/10 text-brand-hover'
                                                : 'border-gray-200 text-gray-600 hover:border-brand-hover/45 hover:bg-gray-50' }}">
                                        {{ $gatewayLabels[$gateway] ?? $gateway }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Gateway card --}}
                    @if ($selectedPaymentMethod === 'thawani')
                        <div
                            class="p-6 mb-6 border-2 shadow-md border-brand-hover bg-brand-hover/10 rounded-2xl shadow-brand-hover/20">
                            <div class="flex items-center gap-4">
                                <div
                                    class="flex items-center justify-center w-12 h-12 bg-white border shadow-sm rounded-xl border-brand-hover/30 shrink-0">
                                    {{-- Thawani icon placeholder --}}
                                    <svg class="w-7 h-7 text-brand-hover" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-lg font-bold text-gray-900">
                                        {{ __('event_booking.step6.thawani_title') }}</p>
                                    <p class="text-sm text-gray-500">{{ __('event_booking.step6.thawani_subtitle') }}
                                    </p>
                                </div>
                                <div class="ms-auto">
                                    <span
                                        class="inline-block w-3 h-3 rounded-full bg-brand-hover ring-4 ring-brand-hover/20"></span>
                                </div>
                            </div>
                            <p class="px-3 py-2 mt-4 text-sm rounded-lg text-brand-hover bg-brand-hover/10">
                                {{ __('event_booking.step6.thawani_redirect_note') }}
                            </p>
                        </div>
                    @elseif ($selectedPaymentMethod === 'nbo')
                        <div
                            class="p-6 mb-6 border-2 shadow-md border-brand-hover bg-brand-hover/10 rounded-2xl shadow-brand-hover/20">
                            <div class="flex items-center gap-4">
                                <div
                                    class="flex items-center justify-center w-12 h-12 bg-white border shadow-sm rounded-xl border-brand-hover/30 shrink-0">
                                    <svg class="w-7 h-7 text-brand-hover" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-lg font-bold text-gray-900">
                                        {{ __('event_booking.step6.nbo_title') }}</p>
                                    <p class="text-sm text-gray-500">{{ __('event_booking.step6.nbo_subtitle') }}</p>
                                </div>
                                <div class="ms-auto">
                                    <span
                                        class="inline-block w-3 h-3 rounded-full bg-brand-hover ring-4 ring-brand-hover/20"></span>
                                </div>
                            </div>
                            <p class="px-3 py-2 mt-4 text-sm rounded-lg text-brand-hover bg-brand-hover/10">
                                {{ __('event_booking.step6.nbo_redirect_note') }}
                            </p>
                        </div>
                    @elseif ($selectedPaymentMethod === 'ccavenue')
                        <div
                            class="p-6 mb-6 border-2 shadow-md border-brand-hover bg-brand-hover/10 rounded-2xl shadow-brand-hover/20">
                            <div class="flex items-center gap-4">
                                <div
                                    class="flex items-center justify-center w-12 h-12 bg-white border shadow-sm rounded-xl border-brand-hover/30 shrink-0">
                                    <svg class="w-7 h-7 text-brand-hover" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-lg font-bold text-gray-900">
                                        {{ __('event_booking.step6.ccavenue_title') }}</p>
                                    <p class="text-sm text-gray-500">{{ __('event_booking.step6.ccavenue_subtitle') }}
                                    </p>
                                </div>
                                <div class="ms-auto">
                                    <span
                                        class="inline-block w-3 h-3 rounded-full bg-brand-hover ring-4 ring-brand-hover/20"></span>
                                </div>
                            </div>
                            <p class="px-3 py-2 mt-4 text-sm rounded-lg text-brand-hover bg-brand-hover/10">
                                {{ __('event_booking.step6.ccavenue_redirect_note') }}
                            </p>
                        </div>
                    @elseif ($selectedPaymentMethod === 'cash')
                        <div class="p-6 mb-6 border-2 shadow-md border-brand-hover bg-brand-hover/10 rounded-2xl shadow-brand-hover/20">
                            <div class="flex items-center gap-4">
                                <div
                                    class="flex items-center justify-center w-12 h-12 bg-white border shadow-sm rounded-xl border-brand-hover/30 shrink-0">
                                    <svg class="w-7 h-7 text-brand-hover" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-lg font-bold text-gray-900">
                                        {{ __('event_booking.step6.pay_at_door_title') }}</p>
                                    <p class="text-sm text-gray-500">
                                        {{ __('event_booking.step6.pay_at_door_subtitle') }}</p>
                                </div>
                            </div>
                        </div>
                    @else
                        {{-- Free / no payment required --}}
                        <div class="p-6 mb-6 border-2 shadow-md border-brand-hover bg-brand-hover/10 rounded-2xl shadow-brand-hover/20">
                            <div class="flex items-center gap-4">
                                <div
                                    class="flex items-center justify-center w-12 h-12 bg-white border shadow-sm rounded-xl border-brand-hover/30 shrink-0">
                                    <svg class="w-7 h-7 text-brand-hover" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-lg font-bold text-gray-900">
                                        {{ __('event_booking.step6.free_title') }}</p>
                                    <p class="text-sm text-gray-500">{{ __('event_booking.step6.free_subtitle') }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    @endif
                    <div class="flex items-start gap-3">
                        <input type="checkbox" wire:model="agreedToTerms" id="agreedToTerms1"
                            class="mt-0.5 h-4 w-4 rounded border-gray-300 text-brand-hover focus:ring-brand-hover cursor-pointer shrink-0
                                        {{ $errors->has('agreedToTerms') ? 'border-red-400 ring-1 ring-red-300' : '' }}">
                        <label for="agreedToTerms" class="text-sm leading-snug text-gray-700 cursor-pointer">
                            {{ __('event_booking.step5.terms_agree') }}
                            <span
                                class="font-semibold text-gray-900">{{ __('event_booking.step5.terms_heading') }}</span>
                            <span class="text-red-500 ms-0.5">*</span>
                        </label>
                    </div>
                    @error('agreedToTerms1')
                        <p class="-mt-3 text-sm text-red-500">{{ __('event_booking.step5.terms_required') }}</p>
                    @enderror
                    {{-- Nav + Confirm --}}
                    <div class="flex flex-col items-stretch gap-3 sm:flex-row sm:items-center">
                        <button type="button" wire:click="previousStep"
                            class="touch-manipulation inline-flex items-center justify-center gap-1.5 px-4 py-2.5 text-gray-600 hover:text-gray-900 font-medium text-sm transition-colors border border-gray-200 rounded-xl hover:bg-gray-50 sm:w-auto">
                            ← {{ __('event_booking.back') }}
                        </button>

                        @if ($selectedPaymentMethod === 'thawani')
                            <button type="button" wire:click="submitBooking"
                                class="flex-1 px-8 py-3 text-base font-bold text-white transition-colors shadow-md touch-manipulation sm:flex-none bg-brand rounded-xl hover:bg-brand-hover shadow-brand/30 disabled:opacity-60 disabled:cursor-not-allowed"
                                wire:loading.attr="disabled" wire:target="submitBooking">
                                <span wire:loading.remove wire:target="submitBooking">
                                    🔒 {{ __('event_booking.step6.pay_thawani_btn') }}
                                </span>
                                <span wire:loading wire:target="submitBooking" class="inline-flex items-center gap-2">
                                    <svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10"
                                            stroke="currentColor" stroke-width="4" />
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                    </svg>
                                    {{ __('event_booking.step6.redirecting_thawani') }}
                                </span>
                            </button>
                        @elseif ($selectedPaymentMethod === 'nbo')
                            <button type="button" wire:click="submitBooking"
                                class="flex-1 px-8 py-3 text-base font-bold text-white transition-colors shadow-md touch-manipulation sm:flex-none bg-brand rounded-xl hover:bg-brand-hover shadow-brand/30 disabled:opacity-60 disabled:cursor-not-allowed"
                                wire:loading.attr="disabled" wire:target="submitBooking">
                                <span wire:loading.remove wire:target="submitBooking">
                                    🔒 {{ __('event_booking.step6.pay_nbo_btn') }}
                                </span>
                                <span wire:loading wire:target="submitBooking" class="inline-flex items-center gap-2">
                                    <svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10"
                                            stroke="currentColor" stroke-width="4" />
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                    </svg>
                                    {{ __('event_booking.step6.redirecting_nbo') }}
                                </span>
                            </button>
                        @elseif ($selectedPaymentMethod === 'ccavenue')
                            <button type="button" wire:click="submitBooking"
                                class="flex-1 px-8 py-3 text-base font-bold text-white transition-colors shadow-md touch-manipulation sm:flex-none bg-brand rounded-xl hover:bg-brand-hover shadow-brand/30 disabled:opacity-60 disabled:cursor-not-allowed"
                                wire:loading.attr="disabled" wire:target="submitBooking">
                                <span wire:loading.remove wire:target="submitBooking">
                                    🔒 {{ __('event_booking.step6.pay_ccavenue_btn') }}
                                </span>
                                <span wire:loading wire:target="submitBooking" class="inline-flex items-center gap-2">
                                    <svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10"
                                            stroke="currentColor" stroke-width="4" />
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                    </svg>
                                    {{ __('event_booking.step6.redirecting_ccavenue') }}
                                </span>
                            </button>
                        @else
                            <button type="button" wire:click="submitBooking"
                                class="flex-1 px-8 py-3 text-base font-bold text-white transition-colors shadow-md touch-manipulation sm:flex-none bg-brand rounded-xl hover:bg-brand-hover shadow-brand/30 disabled:opacity-60 disabled:cursor-not-allowed"
                                wire:loading.attr="disabled" wire:target="submitBooking">
                                <span wire:loading.remove wire:target="submitBooking">
                                    ✓ {{ __('event_booking.step6.confirm_booking') }}
                                </span>
                                <span wire:loading wire:target="submitBooking" class="inline-flex items-center gap-2">
                                    <svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10"
                                            stroke="currentColor" stroke-width="4" />
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                    </svg>
                                    {{ __('event_booking.step6.processing') }}
                                </span>
                            </button>
                        @endif
                    </div>
                </div>

                {{-- Sticky Summary Sidebar (1/3 width) --}}
                <div class="lg:col-span-1">
                    <div
                        class="overflow-hidden bg-white border border-gray-200 shadow-sm rounded-2xl lg:sticky lg:top-24">
                        <div class="px-5 py-4 text-white bg-gradient-to-r from-brand to-brand-hover">
                            <h3 class="text-base font-bold">{{ __('event_booking.step6.order_summary') }}</h3>
                        </div>
                        <div class="p-5 space-y-4 text-sm">

                            <div>
                                <p class="text-xs text-gray-400 uppercase tracking-wider font-bold mb-0.5">
                                    {{ __('event_booking.summary.event') }}</p>
                                <p class="font-semibold leading-tight text-gray-900">
                                    {{ $event->getTranslation('title', app()->getLocale()) }}</p>
                            </div>

                            <div class="grid grid-cols-2 gap-3 pt-3 border-t border-gray-100">
                                <div>
                                    <p class="text-xs text-gray-400 uppercase tracking-wider font-bold mb-0.5">
                                        {{ __('event_booking.summary.date') }}</p>
                                    <p class="font-medium text-gray-800">
                                        {{ \Carbon\Carbon::parse($selectedDate)->locale(app()->getLocale())->translatedFormat('M d, Y') }}
                                    </p>
                                </div>
                                <div>
                                    <p class="text-xs text-gray-400 uppercase tracking-wider font-bold mb-0.5">
                                        {{ __('event_booking.summary.time') }}</p>
                                    <p class="font-medium text-gray-800">
                                        <span dir="ltr">{{ $this->rentalSummary()['range'] ?? ($showSlotEndTime ? $timeSlots->find($selectedSlot)?->getTimeRange() : $timeSlots->find($selectedSlot)?->getStartTimeLabel()) }}</span></p>
                                </div>
                            </div>

@if ($rentalSummary = $this->rentalSummary())
    @include('livewire.partials.rental-summary-lines')
@else
                            {{-- Tickets breakdown --}}
                            <div class="pt-3 border-t border-gray-100">
                                <p class="mb-2 text-xs font-bold tracking-wider text-gray-400 uppercase">
                                    {{ __('event_booking.summary.tickets') }}</p>
                                @foreach ($ticketTypes as $ticketType)
                                    @php $qty = $ticketQuantities[$ticketType->id] ?? 0; @endphp
                                    @if ($qty > 0)
                                        <div class="flex justify-between mb-1 text-xs text-gray-600">
                                            <span
                                                class="truncate pe-2">{{ $ticketType->getTranslation('name', app()->getLocale()) }}
                                                × {{ $qty }}</span>
                                            <span
                                                class="shrink-0">@include('partials.currency-amount', ['amount' => $ticketType->price * $qty, 'free' => true])</span>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
@endif

                            {{-- Attendees breakdown --}}
                            @if (count($attendees))
                                <div class="pt-3 border-t border-gray-100">
                                    <p class="mb-2 text-xs font-bold tracking-wider text-gray-400 uppercase">
                                        {{ __('event_booking.summary.attendees') }}</p>
                                    @foreach ($attendees as $attendee)
                                        @php $attendeeTicketType = $ticketTypes->find($attendee['ticket_type_id'] ?? null); @endphp
                                        <div class="flex items-center justify-between mb-1 text-gray-700">
                                            <span
                                                class="truncate pe-2">{{ trim(($attendee['first_name'] ?? '') . ' ' . ($attendee['last_name'] ?? '')) ?: '—' }}</span>
                                            <span
                                                class="shrink-0 text-gray-400 text-xs truncate max-w-[40%]">{{ $attendeeTicketType?->getTranslation('name', app()->getLocale()) }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif

                            @php
                                $hasServices = collect($ticketTypeServices)->flatten()->sum() > 0;
                            @endphp
                            @if ($hasServices)
                                <div class="pt-3 border-t border-gray-100">
                                    <p class="mb-2 text-xs font-bold tracking-wider text-gray-400 uppercase">
                                        {{ __('event_booking.summary.extra_services') }}</p>
                                    @foreach ($ticketTypes as $ticketType)
                                        @php
                                            $qty = $ticketQuantities[$ticketType->id] ?? 0;
                                            $serviceCounts = $ticketTypeServices[$ticketType->id] ?? [];
                                        @endphp
                                        @if ($qty > 0 && !empty($serviceCounts))
                                            <p class="mb-1 text-xs text-gray-400">
                                                {{ $ticketType->getTranslation('name', app()->getLocale()) }}</p>
                                            @foreach ($serviceCounts as $serviceId => $count)
                                                @php $svc = $count > 0 ? $extraServices->find($serviceId) : null; @endphp
                                                @if ($svc)
                                                    <div class="flex justify-between mb-1 text-xs text-gray-600">
                                                        <span
                                                            class="truncate pe-2">{{ $svc->getTranslation('name', app()->getLocale()) }}
                                                            × {{ $count }}</span>
                                                        <span
                                                            class="shrink-0">@include('partials.currency-amount', ['amount' => $svc->price * $count])</span>
                                                    </div>
                                                @endif
                                            @endforeach
                                        @endif
                                    @endforeach
                                </div>
                            @endif

                            {{-- Promo code --}}
                            <div class="pt-3 border-t border-gray-100">
                                @if ($promoApplied)
                                    <div class="flex items-center justify-between px-3 py-2 border border-green-200 rounded-lg bg-green-50">
                                        <div class="text-xs">
                                            <p class="font-semibold text-green-700">{{ __('promo.applied') }} — {{ strtoupper($promoCode) }}</p>
                                        </div>
                                        <button type="button" wire:click="removePromoCode"
                                            class="text-xs font-medium text-gray-400 hover:text-red-500">
                                            {{ __('promo.remove') }}
                                        </button>
                                    </div>
                                @else
                                    <div class="flex gap-2">
                                        <input type="text" wire:model="promoCode"
                                            wire:keydown.enter.prevent="applyPromoCode"
                                            placeholder="{{ __('promo.placeholder') }}"
                                            class="flex-1 min-w-0 text-sm uppercase border-gray-300 rounded-lg focus:border-brand focus:ring-brand">
                                        <button type="button" wire:click="applyPromoCode" wire:loading.attr="disabled"
                                            wire:target="applyPromoCode"
                                            class="shrink-0 px-3 py-1.5 rounded-lg bg-gray-900 text-white text-xs font-semibold hover:bg-gray-700 disabled:opacity-50">
                                            <span wire:loading.remove wire:target="applyPromoCode">{{ __('promo.apply') }}</span>
                                            <span wire:loading wire:target="applyPromoCode">{{ __('promo.checking') }}</span>
                                        </button>
                                    </div>
                                @endif
                                @if ($promoMessage)
                                    <p class="text-xs mt-1.5 {{ $promoApplied ? 'text-green-600' : 'text-red-500' }}">
                                        {{ $promoMessage }}</p>
                                @endif
                            </div>

                            @if ($promoApplied && $discountAmount > 0)
                                <div class="pt-3 space-y-1 border-t border-gray-100">
                                    <div class="flex justify-between text-sm text-gray-600">
                                        <span>{{ __('promo.subtotal_label') }}</span>
                                        <span>@include('partials.currency-amount', ['amount' => $totalPrice])</span>
                                    </div>
                                    <div class="flex justify-between text-sm font-medium text-green-600">
                                        <span>{{ __('promo.discount_label') }}</span>
                                        <span>-@include('partials.currency-amount', ['amount' => $discountAmount])</span>
                                    </div>
                                </div>
                            @endif

                            <div class="flex items-baseline justify-between pt-3 border-t-2 border-gray-200">
                                <span
                                    class="text-base font-bold text-gray-900">{{ __('event_booking.summary.total') }}</span>
                                <span
                                    class="text-2xl font-black text-brand-hover">@include('partials.currency-amount', ['amount' => $this->finalTotal(), 'free' => true])</span>
                            </div>

                            @include('livewire.partials.rental-pay-split')

                            @if ($selectedPaymentMethod === 'thawani')
                                <div class="pt-2 text-xs text-center text-gray-400">
                                    <svg class="inline w-4 h-4 text-green-500 me-1" fill="currentColor"
                                        viewBox="0 0 20 20">
                                        <path fill-rule="evenodd"
                                            d="M5 9V7a5 5 0 0110 0v2a2 2 0 012 2v5a2 2 0 01-2 2H5a2 2 0 01-2-2v-5a2 2 0 012-2zm8-2v2H7V7a3 3 0 016 0z"
                                            clip-rule="evenodd" />
                                    </svg>
                                    {{ __('event_booking.step6.secured_by_thawani') }}
                                </div>
                            @elseif ($selectedPaymentMethod === 'nbo')
                                <div class="pt-2 text-xs text-center text-gray-400">
                                    <svg class="inline w-4 h-4 text-green-500 me-1" fill="currentColor"
                                        viewBox="0 0 20 20">
                                        <path fill-rule="evenodd"
                                            d="M5 9V7a5 5 0 0110 0v2a2 2 0 012 2v5a2 2 0 01-2 2H5a2 2 0 01-2-2v-5a2 2 0 012-2zm8-2v2H7V7a3 3 0 016 0z"
                                            clip-rule="evenodd" />
                                    </svg>
                                    {{ __('event_booking.step6.secured_by_nbo') }}
                                </div>
                            @elseif ($selectedPaymentMethod === 'ccavenue')
                                <div class="pt-2 text-xs text-center text-gray-400">
                                    <svg class="inline w-4 h-4 text-green-500 me-1" fill="currentColor"
                                        viewBox="0 0 20 20">
                                        <path fill-rule="evenodd"
                                            d="M5 9V7a5 5 0 0110 0v2a2 2 0 012 2v5a2 2 0 01-2 2H5a2 2 0 01-2-2v-5a2 2 0 012-2zm8-2v2H7V7a3 3 0 016 0z"
                                            clip-rule="evenodd" />
                                    </svg>
                                    {{ __('event_booking.step6.secured_by_ccavenue') }}
                                </div>
                            @endif

                        </div>
                    </div>
                </div>

            </div>
        @endif

    </div>
    </div>
@endif
</div>
