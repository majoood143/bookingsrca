{{-- Always-on ticket camera and its result banner. The page needs data.code, search(), $scanResult and a scan-result event. --}}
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
