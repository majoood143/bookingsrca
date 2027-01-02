<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="UTF-8">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'DejaVu Sans', 'Tahoma', 'Segoe UI', sans-serif;
            font-size: 22px;
            color: #000;
            background: #fff;
            direction: {{ $isRtl ? 'rtl' : 'ltr' }};
        }

        .ticket {
            width: {{ $paperWidth }}px;
            padding: 20px 24px;
        }

        /* Printed by a browser. The design is in printer dots (203 per inch), CSS has 96 px per inch. */
        @media print {
            @page {
                margin: 0;
            }

            .ticket {
                zoom: 0.472;
                margin: 0 auto;
            }

            .ticket:not(:last-child) {
                break-after: page;
            }
        }

        .center {
            text-align: center;
        }

        .logo {
            height: 70px;
            width: auto;
            max-width: 100%;
            object-fit: contain;
            margin-bottom: 8px;
        }

        .badge {
            display: inline-block;
            border: 2px solid #000;
            padding: 6px 18px;
            border-radius: 30px;
            font-size: 22px;
            font-weight: bold;
            letter-spacing: 1px;
            margin-top: 6px;
        }

        .event-name {
            text-align: center;
            font-size: 30px;
            font-weight: bold;
            margin-top: 14px;
        }

        .divider {
            border-top: 3px dashed #000;
            margin: 18px 0;
        }

        .section-label {
            font-size: 18px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
            border-bottom: 2px solid #000;
            padding-bottom: 6px;
            margin-bottom: 10px;
        }

        .info-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 5px 0;
            font-size: 22px;
        }

        .info-key {
            font-weight: 600;
        }

        .info-val {
            text-align: {{ $isRtl ? 'left' : 'right' }};
            word-break: break-word;
        }

        .barcode-strip {
            text-align: center;
            padding-top: 6px;
        }

        .barcode-strip img {
            max-width: 100%;
            image-rendering: pixelated;
        }

        .barcode-ref {
            font-family: 'Courier New', monospace;
            font-size: 24px;
            font-weight: bold;
            letter-spacing: 2px;
            margin-top: 8px;
        }

        .barcode-note {
            font-size: 16px;
            margin-top: 6px;
        }

        .footer {
            text-align: center;
            font-size: 16px;
            margin-top: 18px;
        }

        .footer-note {
            white-space: pre-line;
            font-size: 20px;
            margin-bottom: 10px;
        }
    </style>
</head>
<body>
@foreach ($attendees as $attendee)
<div class="ticket">
    <div class="center">
        @if ($logo)
            <img class="logo" src="{{ $logo }}" alt="{{ $siteName }}">
        @endif
        <div><span class="badge" dir="ltr">{{ $attendee->ticket_number }}</span></div>
        @if($booking->status === 'refunded')
            <div><span class="badge" style="background:#000;color:#fff;margin-top:10px;">{{ strtoupper($t('refunded')) }}</span></div>
        @endif
    </div>

    <div class="event-name">{{ $booking->event->getTranslation('title', $locale) }}</div>

    <div class="divider"></div>

    <div class="section-label">{{ $t('attendee') }}</div>
    @if ($settings['ticket_show_name'])
        <div class="info-row">
            <span class="info-key">{{ $t('name') }}</span>
            <span class="info-val">{{ $attendee->getFullName() }}</span>
        </div>
    @endif
    @if($settings['ticket_show_contact'] && $attendee->email)
        <div class="info-row">
            <span class="info-key">{{ $t('email') }}</span>
            <span class="info-val">{{ $attendee->email }}</span>
        </div>
    @endif
    @if($settings['ticket_show_contact'] && $attendee->phone)
        <div class="info-row">
            <span class="info-key">{{ $t('phone') }}</span>
            <span class="info-val" dir="ltr">{{ $attendee->phone }}</span>
        </div>
    @endif
    <div class="info-row">
        <span class="info-key">{{ $t('ticket_type') }}</span>
        <span class="info-val">{{ $attendee->ticketType?->getTranslation('name', $locale) }}</span>
    </div>
    @if ($settings['ticket_show_price'] && $attendee->ticket_price !== null)
        <div class="info-row">
            <span class="info-key">{{ $t('price') }}</span>
            <span class="info-val" dir="ltr">@include('partials.currency-amount', ['amount' => $attendee->ticket_price, 'free' => true])</span>
        </div>
    @endif

    <div class="divider"></div>

    <div class="section-label">{{ $t('event_details') }}</div>
    <div class="info-row">
        <span class="info-key">{{ $t('date') }}</span>
        <span class="info-val">{{ $dateFormatted }}</span>
    </div>
    <div class="info-row">
        <span class="info-key">{{ $t('time') }}</span>
        <span class="info-val">{{ $booking->timeRangeLabel($locale) }}</span>
    </div>
    <div class="info-row">
        <span class="info-key">{{ $t('location') }}</span>
        <span class="info-val">{{ $booking->event->getTranslation('location', $locale) }}</span>
    </div>
    <div class="info-row">
        <span class="info-key">{{ $t('booking_reference') }}</span>
        <span class="info-val" dir="ltr">{{ $booking->booking_reference }}</span>
    </div>

    <div class="divider"></div>

    {{-- Both hold the ticket number: the QR for phone cameras, the barcode for laser readers. --}}
    <div class="center">
        <img src="{{ \App\Support\QrCode::dataUri($attendee->ticket_number, 260) }}" alt="{{ $attendee->ticket_number }}">
    </div>

    <div class="barcode-strip">
        {{-- The barcode does not fit 58 mm paper, and a squeezed one does not scan. --}}
        @if ($paperWidth > 384)
        <img src="{{ $attendee->getBarcodeBase64() }}" alt="{{ $attendee->ticket_number }}">
        <div class="barcode-ref" dir="ltr">{{ $attendee->ticket_number }}</div>
        @endif
        <div class="barcode-note">{{ $t($paperWidth > 384 ? 'present_barcode' : 'present_qr') }}</div>
    </div>

    <div class="footer">
        @if ($footerNote)
            <div class="footer-note">{{ $footerNote }}</div>
        @endif
        <div>{{ $siteName }}</div>
        <div>&copy; {{ date('Y') }}</div>
    </div>
</div>
@endforeach
</body>
</html>
