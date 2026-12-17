<x-filament-panels::page>
    @php
        $locale = app()->getLocale();
        $statusColors = [
            'pending' => '#d97706',
            'confirmed' => '#16a34a',
            'cancelled' => '#dc2626',
            'checked_in' => '#4f46e5',
        ];
    @endphp

    <div
        x-data="{
            fullscreen: false,
            toggleFullscreen() {
                if (!document.fullscreenElement) {
                    document.documentElement.requestFullscreen?.();
                    this.fullscreen = true;
                } else {
                    document.exitFullscreen?.();
                    this.fullscreen = false;
                }
            }
        }"
        x-on:fullscreenchange.window="fullscreen = !!document.fullscreenElement"
        class="space-y-4"
    >
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-lg font-bold">{{ __('attendee_check_in.title') }}</h2>
            <button
                type="button"
                x-on:click="toggleFullscreen()"
                class="inline-flex items-center gap-1.5 px-3 py-2 rounded-md text-sm font-medium text-white shrink-0 transition-colors duration-150"
                style="background-color: #4f46e5; min-height: 44px;"
                onmouseover="this.style.backgroundColor='#4338ca'"
                onmouseout="this.style.backgroundColor='#4f46e5'"
            >
                <span x-show="!fullscreen">{{ __('attendee_check_in.actions.fullscreen_on') }}</span>
                <span x-show="fullscreen" x-cloak>{{ __('attendee_check_in.actions.fullscreen_off') }}</span>
            </button>
        </div>

        @if ($eventStats)
            @php
                $eventProgress = $eventStats['total'] > 0
                    ? (int) round(($eventStats['checked_in'] / $eventStats['total']) * 100)
                    : 0;
                $eventTitle = $eventStats['event_title'][$locale] ?? ($eventStats['event_title']['en'] ?? null);
                $eventComplete = $eventStats['total'] > 0 && $eventStats['checked_in'] >= $eventStats['total'];
            @endphp
            <div
                class="border rounded-xl p-4 shadow-sm"
                style="background-color: {{ $eventComplete ? '#f0fdf4' : '#eef2ff' }}; border-color: {{ $eventComplete ? '#bbf7d0' : '#c7d2fe' }};"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="min-w-0">
                        <p class="text-xs font-medium uppercase tracking-wide" style="color: {{ $eventComplete ? '#15803d' : '#4338ca' }};">
                            {{ __('attendee_check_in.event_progress.label') }}
                        </p>
                        <p class="text-sm font-semibold truncate" style="color: {{ $eventComplete ? '#14532d' : '#312e81' }};">
                            {{ $eventTitle }} · {{ $eventStats['event_date'] }}
                        </p>
                    </div>
                    <p class="text-lg font-bold shrink-0" style="color: {{ $eventComplete ? '#15803d' : '#4338ca' }};">
                        @if ($eventComplete)
                            {{ __('attendee_check_in.event_progress.complete') }}
                        @else
                            {{ __('attendee_check_in.event_progress.summary', ['checked_in' => $eventStats['checked_in'], 'total' => $eventStats['total']]) }}
                        @endif
                    </p>
                </div>
                <div class="mt-2 w-full rounded-full overflow-hidden" style="height: 8px; background-color: {{ $eventComplete ? '#bbf7d0' : '#c7d2fe' }};">
                    <div
                        class="h-full rounded-full transition-all duration-300"
                        style="width: {{ $eventProgress }}%; background-color: {{ $eventComplete ? '#16a34a' : '#4f46e5' }};"
                    ></div>
                </div>
            </div>
        @endif

        @if ($this->usesCamera())
            @assets
                <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
            @endassets

            <div
                wire:ignore
                x-on:scan-result.window="beep($event.detail.status)"
                x-on:pointerdown.window="audio?.resume()"
                x-on:keydown.window="audio?.resume()"
                x-data="{
                    camera: null,
                    audio: null,
                    muted: false,
                    failed: false,
                    busy: false,
                    lastCode: null,
                    lastSeen: 0,
                    init() {
                        const Context = window.AudioContext || window.webkitAudioContext;
                        this.audio = Context ? new Context() : null;
                        if (this.audio) {
                            this.muted = this.audio.state !== 'running';
                            this.audio.onstatechange = () => { this.muted = this.audio.state !== 'running' };
                        }
                        this.start();
                    },
                    destroy() {
                        this.camera?.stop().catch(() => {});
                        this.audio?.close();
                    },
                    beep(status) {
                        // Browsers keep sound blocked until the first tap; notes queued before that would all play at once.
                        if (this.audio?.state !== 'running') return;
                        const notes = { success: [880, 1320], warning: [660, 660] }[status] ?? [220, 220, 220];
                        notes.forEach((frequency, i) => {
                            const at = this.audio.currentTime + i * 0.18;
                            const tone = this.audio.createOscillator();
                            const volume = this.audio.createGain();
                            tone.type = 'square';
                            tone.frequency.value = frequency;
                            volume.gain.setValueAtTime(0.2, at);
                            volume.gain.exponentialRampToValueAtTime(0.001, at + 0.16);
                            tone.connect(volume).connect(this.audio.destination);
                            tone.start(at);
                            tone.stop(at + 0.16);
                        });
                    },
                    async start() {
                        this.failed = false;
                        try {
                            const camera = new Html5Qrcode('check-in-camera');
                            await camera.start(
                                { facingMode: 'environment' },
                                { fps: 10, qrbox: (w, h) => { const size = Math.max(50, Math.floor(Math.min(w, h) * 0.75)); return { width: size, height: size } } },
                                (code) => this.scanned(code),
                            );
                            this.camera = camera;
                        } catch (e) {
                            this.failed = true;
                        }
                    },
                    async scanned(code) {
                        // A ticket held in front of the camera decodes many times a second; it counts once until it has been away for 3 seconds.
                        const now = Date.now();
                        const repeat = code === this.lastCode && now - this.lastSeen < 3000;
                        if (repeat) this.lastSeen = now;
                        if (repeat || this.busy) return;
                        this.lastCode = code;
                        this.lastSeen = now;
                        this.busy = true;
                        try {
                            $wire.set('data.code', code, false);
                            await $wire.search();
                        } catch (e) {
                            this.lastCode = null;
                        } finally {
                            this.busy = false;
                        }
                    },
                }"
            >
                <div id="check-in-camera" class="mx-auto w-full overflow-hidden rounded-xl" style="max-width: 420px;"></div>
                <button type="button" x-show="muted" x-cloak x-on:click="audio.resume()" class="mt-3 w-full rounded-md text-sm font-medium border border-gray-300" style="min-height: 44px;">
                    {{ __('attendee_check_in.camera.enable_sound') }}
                </button>
                <div x-show="failed" x-cloak role="alert" class="border rounded-xl p-4 text-center space-y-3" style="background-color: #fef2f2; border-color: #fecaca; color: #991b1b;">
                    <p>{{ __('attendee_check_in.camera.error') }}</p>
                    <button type="button" x-on:click="start()" class="px-4 rounded-md text-sm font-medium text-white" style="background-color: #4f46e5; min-height: 44px;">
                        {{ __('attendee_check_in.camera.retry') }}
                    </button>
                </div>
            </div>

            <div role="status" aria-live="assertive">
                @if ($scanResult)
                    <div
                        class="rounded-xl p-6 text-center text-white"
                        style="background-color: {{ ['success' => '#15803d', 'warning' => '#b45309'][$scanResult['status']] ?? '#b91c1c' }};"
                    >
                        <p class="text-2xl font-bold">{{ $scanResult['title'] }}</p>
                        <p class="text-xl">{{ $scanResult['body'] }}</p>
                    </div>
                @endif
            </div>
        @endif

        <form wire:submit.prevent="search" x-on:keydown.enter.prevent="$wire.search()">
            {{ $this->form }}
        </form>

        @if ($candidateBookings && $candidateBookings->count() > 1)
            <div class="space-y-2">
                <p class="text-sm text-gray-600">{{ __('attendee_check_in.disambiguation.prompt') }}</p>
                @foreach ($candidateBookings as $candidate)
                    <button
                        type="button"
                        wire:click="selectCandidateBooking({{ $candidate->id }})"
                        class="w-full text-left border rounded-xl p-4 bg-white shadow-sm"
                        style="min-height: 56px;"
                    >
                        <span class="font-mono font-semibold">{{ $candidate->booking_reference }}</span>
                        — {{ $candidate->event?->getTranslation('title', $locale) }}
                        ({{ $candidate->event_date?->format('Y-m-d') }})
                    </button>
                @endforeach
            </div>
        @endif

        @if ($booking)
            @php $remaining = $booking->attendees->where('checked_in', false)->count(); @endphp

            <div class="border rounded-xl p-4 bg-white shadow-sm space-y-1">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-mono text-lg font-bold">{{ $booking->booking_reference }}</span>
                    <span
                        class="inline-flex px-2 py-1 rounded-full text-xs font-medium text-white"
                        style="background-color: {{ $statusColors[$booking->status] ?? '#6b7280' }};"
                    >
                        {{ __('booking.tabs.' . $booking->status) }}
                    </span>
                </div>
                <p class="text-sm text-gray-700">{{ $booking->event?->getTranslation('title', $locale) }}</p>
                <p class="text-sm text-gray-600">
                    {{ $booking->event_date?->format('Y-m-d') }} · {{ $booking->timeSlot?->getTimeRange() }}
                </p>
                <p class="text-sm text-gray-600">{{ $booking->ticketType?->getTranslation('name', $locale) }}</p>
                <p class="text-sm text-gray-600">
                    {{ __('attendee_check_in.summary', ['checked_in' => $booking->attendees->count() - $remaining, 'total' => $booking->attendees->count()]) }}
                </p>
            </div>

            @if ($remaining > 0)
                <button
                    type="button"
                    wire:click="checkInAll"
                    wire:confirm="{{ __('attendee_check_in.actions.check_in_all_confirm', ['count' => $remaining]) }}"
                    wire:loading.attr="disabled"
                    wire:target="checkInAll"
                    class="w-full inline-flex items-center justify-center gap-2 px-4 py-3 rounded-md text-white font-semibold transition-colors duration-150 disabled:opacity-50"
                    style="background-color: #16a34a; min-height: 48px;"
                    onmouseover="this.style.backgroundColor='#15803d'"
                    onmouseout="this.style.backgroundColor='#16a34a'"
                >
                    {{ __('attendee_check_in.actions.check_in_all', ['count' => $remaining]) }}
                </button>
            @endif

            <div class="space-y-3">
                @foreach ($booking->attendees as $attendee)
                    <div class="flex items-center justify-between gap-3 border rounded-xl p-4 bg-white shadow-sm">
                        <div class="min-w-0">
                            <p class="font-semibold truncate">{{ $attendee->getFullName() }}</p>
                            <p class="text-xs text-gray-500 font-mono">{{ $attendee->ticket_number }}</p>
                            @if ($attendee->ticketType)
                                <p class="text-xs text-gray-500">{{ $attendee->ticketType->getTranslation('name', $locale) }}</p>
                            @endif
                            @if ($booking->event->entries_per_ticket !== 1 && $attendee->checked_in)
                                <p class="text-xs text-gray-500">{{ __('attendee_check_in.entries', ['count' => $attendee->entries()->count()]) }}</p>
                                <button
                                    type="button"
                                    wire:click="addEntry({{ $attendee->id }})"
                                    wire:loading.attr="disabled"
                                    class="mt-2 px-3 rounded-md text-sm font-medium border border-gray-300"
                                    style="min-height: 44px;"
                                >
                                    {{ __('attendee_check_in.actions.add_entry') }}
                                </button>
                            @endif
                        </div>

                        <button
                            type="button"
                            wire:click="toggleAttendee({{ $attendee->id }})"
                            wire:loading.attr="disabled"
                            wire:target="toggleAttendee({{ $attendee->id }})"
                            role="switch"
                            aria-checked="{{ $attendee->checked_in ? 'true' : 'false' }}"
                            class="relative inline-flex shrink-0 items-center rounded-full transition-colors duration-150"
                            style="width: 64px; height: 36px; background-color: {{ $attendee->checked_in ? '#16a34a' : '#d1d5db' }};"
                        >
                            <span
                                class="inline-block rounded-full bg-white shadow transform transition-transform duration-150"
                                style="width: 28px; height: 28px; margin: 4px; transform: translateX({{ $attendee->checked_in ? (__('filament-panels::layout.direction') === 'rtl' ? '-28px' : '28px') : '0' }});"
                            ></span>
                        </button>
                    </div>
                @endforeach
            </div>

            <button
                type="button"
                wire:click="resetSearch"
                class="w-full inline-flex items-center justify-center px-4 py-2 rounded-md text-sm font-medium border border-gray-300"
                style="min-height: 44px;"
            >
                {{ __('attendee_check_in.actions.scan_another') }}
            </button>
        @endif
    </div>
</x-filament-panels::page>
