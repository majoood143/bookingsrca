{{-- The event's public booking page, for a customer who will book on their own phone. --}}
@if (! $sharing)
    <button type="button" class="small share-open" wire:click="openShare">{{ __('access_point.sale.share') }}</button>
@else
    <div class="panel share" data-share wire:key="share-{{ $eventId }}">
        <img src="{{ \App\Support\QrCode::dataUri($this->shareUrl, 400) }}" alt="{{ __('access_point.sale.share_scan') }}">
        <div>
            <div class="head">
                <h2>{{ __('access_point.sale.share_title', ['event' => $this->event->title]) }}</h2>
                <button type="button" class="small" wire:click="closeShare">{{ __('access_point.sale.close') }}</button>
            </div>
            <p>{{ __('access_point.sale.share_scan') }}</p>
            @if ($this->canSendLink())
                <form wire:submit="sendLink">
                    <label class="f">{{ __('access_point.sale.fields.phone') }}<input id="share-phone" type="tel" dir="ltr" autocomplete="off" wire:model="sharePhone"></label>
                    <button type="submit" class="small send" wire:loading.attr="disabled" wire:target="sendLink">{{ __('access_point.sale.share_send') }}</button>
                </form>
                @error('sharePhone') <p class="err" role="alert">{{ $message }}</p> @enderror
                @if ($linkResult)
                    <p @class(['note', 'bad' => $linkResult['status'] === 'link_failed', 'good' => $linkResult['status'] === 'sent']) role="status">{{ __("access_point.sale.{$linkResult['status']}", ['to' => $linkResult['to']]) }}</p>
                @endif
            @endif
            {{-- Browsers without a clipboard (a page not on https) copy from the selected field. --}}
            <div class="link" x-data="{ copied: false, async copy() {
                try { await navigator.clipboard.writeText($refs.link.value); this.copied = true }
                catch (e) { $refs.link.select(); this.copied = document.execCommand('copy') }
                setTimeout(() => this.copied = false, 2000)
            } }">
                <input type="text" dir="ltr" readonly x-ref="link" value="{{ $this->shareUrl }}" aria-label="{{ __('access_point.sale.share_link') }}">
                <button type="button" class="small" x-on:click="copy" x-text="copied ? @js(__('access_point.sale.copied')) : @js(__('access_point.sale.copy'))">{{ __('access_point.sale.copy') }}</button>
            </div>
            <p class="hint">{{ __('access_point.sale.share_hint') }}</p>
        </div>
    </div>
@endif
