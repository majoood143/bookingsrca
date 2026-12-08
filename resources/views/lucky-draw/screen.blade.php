@php
    /** @var \App\Models\LuckyDraw $draw */
    $locale = app()->getLocale();
    $eventName = $draw->event?->getTranslation('title', $locale);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ $locale === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $draw->title }}</title>
    <style>:root { --brand: {{ $brand['primary'] }}; --brand-hi: {{ $brand['secondary'] }}; }</style>
    @vite(['resources/css/lucky-draw.css', 'resources/js/lucky-draw/screen.js'])
</head>
<body>
<main class="ld" id="ld">
    <header class="ld-top">
        @if ($logo)
            <img class="ld-logo" src="{{ $logo }}" alt="">
        @endif
        <div class="ld-heading">
            <h1>{{ $draw->title }}</h1>
            <p>{{ collect([$eventName, $draw->draw_date->translatedFormat('l j F Y')])->filter()->join(' · ') }}</p>
        </div>
        <p class="ld-entries" id="ldEntries"></p>
    </header>

    <section class="ld-prize" aria-live="polite">
        <span id="ldPrizeOf"></span>
        <strong id="ldPrize"></strong>
    </section>

    <section class="ld-drum" id="ldDrum" aria-hidden="true">
        <div class="ld-window"><span class="ld-window-stub" id="ldStubNo"></span></div>
    </section>

    <p class="ld-status" id="ldStatus" aria-live="polite"></p>

    <footer class="ld-strip" id="ldStrip"></footer>

    <div class="ld-veil" id="ldVeil" hidden></div>

    <article class="ld-card" id="ldCard" hidden aria-live="assertive">
        <span class="ld-card-stub"></span>
        <span class="ld-card-prize" id="ldCardPrize"></span>
        <strong class="ld-card-name" id="ldCardName"></strong>
        <span class="ld-card-phone" id="ldCardPhone" dir="ltr"></span>
        <span class="ld-card-cheer" id="ldCardCheer"></span>
        <span class="ld-stamp" id="ldStamp"></span>
    </article>

    <section class="ld-board" id="ldBoard" hidden>
        <h2>{{ __('lucky_draw.screen.winners') }}</h2>
        <ol id="ldBoardList"></ol>
    </section>

    <div class="ld-confetti" id="ldConfetti" aria-hidden="true"></div>

    <button type="button" class="ld-start" id="ldStart">
        {{ __('lucky_draw.screen.start') }}
        <small>{{ __('lucky_draw.screen.start_hint') }}</small>
    </button>
</main>
<script>window.__DRAW__ = @json($config);</script>
</body>
</html>
