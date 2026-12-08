<?php

namespace App\Filament\Resources\LuckyDrawResource\Pages;

use App\Filament\Resources\LuckyDrawResource;
use App\Models\LuckyDraw;
use App\Models\LuckyDrawWinner;
use App\Support\PhoneNumber;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use RuntimeException;

/** The operator's remote for the TV: every button changes the draw's `screen`, which the TV polls. */
class RunLuckyDraw extends Page
{
    use InteractsWithRecord;

    protected static string $resource = LuckyDrawResource::class;

    protected string $view = 'filament.resources.lucky-draw.run';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        static::authorizeResourceAccess();
    }

    public function getTitle(): string
    {
        return __('lucky_draw.run.title', ['title' => $this->draw()->title]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('screen')
                ->label(__('lucky_draw.actions.open_screen'))
                ->icon('heroicon-o-tv')
                ->url($this->draw()->screenUrl())
                ->openUrlInNewTab(),
            Action::make('edit')
                ->label(__('filament-actions::edit.single.label'))
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->url(LuckyDrawResource::getUrl('edit', ['record' => $this->draw()])),
        ];
    }

    public function start(): void
    {
        $this->control(function (LuckyDraw $draw) {
            try {
                $draw->start();
            } catch (RuntimeException $e) {
                Notification::make()->title($e->getMessage())->warning()->send();
            }
        });
    }

    public function stop(): void
    {
        $this->control(function (LuckyDraw $draw) {
            if ($winner = $draw->stop()) {
                Notification::make()
                    ->title(__('lucky_draw.notifications.winner', ['name' => LuckyDraw::present($winner->attendee)['name'], 'prize' => $winner->prize]))
                    ->success()
                    ->send();
            }
        });
    }

    /** Space bar: one key for both, decided from the draw's current phase rather than the page's. */
    public function toggle(): void
    {
        ($this->draw()->refresh()->screen['phase'] ?? null) === LuckyDraw::PHASE_ROLLING ? $this->stop() : $this->start();
    }

    public function removeWinner(int $winnerId): void
    {
        $this->control(function (LuckyDraw $draw) use ($winnerId) {
            $winner = $draw->winners()->whereNull('removed_at')->findOrFail($winnerId);
            $draw->removeWinner($winner);

            Notification::make()
                ->title(__('lucky_draw.notifications.removed', ['name' => LuckyDraw::present($winner->attendee)['name'], 'prize' => $winner->prize]))
                ->send();
        });
    }

    public function shuffle(): void
    {
        $this->control(fn (LuckyDraw $draw) => $draw->setScreen(LuckyDraw::PHASE_SHUFFLE));
    }

    public function board(): void
    {
        $this->control(fn (LuckyDraw $draw) => $draw->setScreen(LuckyDraw::PHASE_BOARD));
    }

    public function idle(): void
    {
        $this->control(fn (LuckyDraw $draw) => $draw->setScreen(LuckyDraw::PHASE_IDLE));
    }

    protected function getViewData(): array
    {
        $draw = $this->draw()->refresh();
        $winners = $draw->winners()->with('attendee')->orderBy('id')->get();
        $onScreen = $winners->firstWhere('id', $draw->screen['winner_id'] ?? null);

        return [
            'draw' => $draw,
            'phase' => $draw->screen['phase'] ?? LuckyDraw::PHASE_IDLE,
            'prize' => $draw->currentPrize(),
            'prizeNumber' => $winners->whereNull('removed_at')->count() + 1,
            'entries' => $draw->entries()->count(),
            'onScreen' => $onScreen,
            'winners' => $winners,
            'phone' => fn (LuckyDrawWinner $w) => ($n = PhoneNumber::normalize($w->attendee->phone)) ? '+'.$n : '—',
        ];
    }

    private function control(callable $command): void
    {
        abort_unless(auth()->user()?->can('update', $this->draw()), 403);

        $command($this->draw()->refresh());
    }

    private function draw(): LuckyDraw
    {
        /** @var LuckyDraw */
        return $this->getRecord();
    }
}
