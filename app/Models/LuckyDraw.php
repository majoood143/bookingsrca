<?php

namespace App\Models;

use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A prize draw among the visitors checked in from draw_date to draw_date_to (optionally one event),
 * one chance per ticket, run from the admin and shown on a TV at /draw/{public_token}. The server picks every winner; the TV only
 * animates towards it. `screen` is the TV's current scene: {phase, seq, winner_id}.
 */
class LuckyDraw extends Model
{
    public const PHASE_IDLE = 'idle';

    public const PHASE_ROLLING = 'rolling';

    public const PHASE_WINNER = 'winner';

    public const PHASE_REMOVED = 'removed';

    public const PHASE_SHUFFLE = 'shuffle';

    public const PHASE_BOARD = 'board';

    protected $fillable = ['title', 'event_id', 'draw_date', 'draw_date_to', 'prizes', 'show_entries'];

    protected $casts = [
        'draw_date' => 'date',
        'draw_date_to' => 'date',
        'prizes' => 'array',
        'show_entries' => 'boolean',
        'screen' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (LuckyDraw $draw) {
            $draw->draw_date_to ??= $draw->draw_date;
            $draw->public_token ??= Str::random(32);
            $draw->screen ??= ['phase' => self::PHASE_IDLE, 'seq' => 0, 'winner_id' => null];
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function winners(): HasMany
    {
        return $this->hasMany(LuckyDrawWinner::class);
    }

    public function activeWinners(): HasMany
    {
        return $this->winners()->whereNull('removed_at')->orderBy('id');
    }

    /**
     * Checked-in tickets of the dates (and event) still in the draw. A drawn ticket, removed or not,
     * leaves with every other ticket on its mobile number, so a repeat visitor wins once.
     */
    public function entries(): Builder
    {
        $drawn = $this->winners()->select('booking_attendee_id');

        return BookingAttendee::query()
            ->where('checked_in', true)
            ->whereHas('booking', fn (Builder $q) => $q
                ->whereDate('event_date', '>=', $this->draw_date)
                ->whereDate('event_date', '<=', $this->draw_date_to)
                ->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_CHECKED_IN])
                ->when($this->event_id, fn (Builder $q) => $q->where('event_id', $this->event_id)))
            ->whereNotIn('booking_attendees.id', $drawn)
            ->where(fn (Builder $q) => $q
                ->whereNull('phone')
                ->orWhere('phone', '')
                ->orWhereNotIn('phone', BookingAttendee::query()->select('phone')->whereNotNull('phone')->whereIn('id', $drawn)));
    }

    /** The prize the next Stop gives away, or null when every prize has a winner. */
    public function currentPrize(): ?string
    {
        return array_values($this->prizes ?? [])[$this->activeWinners()->count()] ?? null;
    }

    public function start(): void
    {
        if ($this->currentPrize() === null) {
            throw new RuntimeException(__('lucky_draw.errors.no_prizes_left'));
        }
        if (! $this->entries()->exists()) {
            throw new RuntimeException(__('lucky_draw.errors.no_entries'));
        }

        $this->setScreen(self::PHASE_ROLLING);
    }

    /** Picks the winner of the current prize. Null when the draw was not rolling (double click, second operator). */
    public function stop(): ?LuckyDrawWinner
    {
        $winner = DB::transaction(function () {
            $draw = static::query()->lockForUpdate()->findOrFail($this->id);
            $prize = $draw->currentPrize();
            $count = $draw->entries()->count();

            if (($draw->screen['phase'] ?? null) !== self::PHASE_ROLLING || $prize === null || $count === 0) {
                return null;
            }

            $attendee = $draw->entries()->orderBy('booking_attendees.id')->skip(random_int(0, $count - 1))->firstOrFail();
            $winner = $draw->winners()->create(['booking_attendee_id' => $attendee->id, 'prize' => $prize]);
            $draw->setScreen(self::PHASE_WINNER, $winner->id);

            return $winner;
        });

        $this->refresh();

        return $winner;
    }

    /** The winner was not there: they leave the draw and their prize is drawn again. */
    public function removeWinner(LuckyDrawWinner $winner): void
    {
        abort_unless($winner->lucky_draw_id === $this->id, 404);

        $winner->update(['removed_at' => now()]);
        $this->setScreen(self::PHASE_REMOVED, $winner->id);
    }

    public function setScreen(string $phase, ?int $winnerId = null): void
    {
        // Milliseconds always grow, so the TV sees every command, even two of the same phase.
        $this->forceFill(['screen' => ['phase' => $phase, 'seq' => now()->getTimestampMs(), 'winner_id' => $winnerId]])->save();
    }

    /** "5 Dec 2026", or "1 Dec 2026 – 31 Dec 2026" for a range. */
    public function datesLabel(string $format): string
    {
        return collect([$this->draw_date, $this->draw_date_to])
            ->map(fn ($date) => $date->translatedFormat($format))
            ->unique()
            ->join(' – ');
    }

    public function screenUrl(): string
    {
        return route('lucky-draw.screen', $this->public_token);
    }

    /** What the TV gets: masked phones only. */
    public function screenPayload(): array
    {
        $winner = $this->winners()->with('attendee')->find($this->screen['winner_id'] ?? 0);
        $active = $this->activeWinners()->with('attendee')->get();

        return [
            'seq' => $this->screen['seq'] ?? 0,
            'phase' => $this->screen['phase'] ?? self::PHASE_IDLE,
            'entries' => $this->entries()->count(),
            'show_entries' => (bool) ($this->show_entries ?? true),
            'prize' => $this->currentPrize(),
            'prize_number' => $active->count() + 1,
            'prize_total' => count($this->prizes ?? []),
            'winner' => $winner ? self::present($winner->attendee) + ['prize' => $winner->prize] : null,
            'winners' => $active->map(fn (LuckyDrawWinner $w) => self::present($w->attendee) + ['prize' => $w->prize])->all(),
        ];
    }

    /** A random sample of entries for the rolling reel (the reel is decoration; the winner comes from stop()). */
    public function reelNames(int $limit = 120): array
    {
        return $this->entries()->inRandomOrder()->limit($limit)->get()->map(fn ($a) => self::present($a))->all();
    }

    public static function present(BookingAttendee $attendee): array
    {
        return [
            'name' => $attendee->getFullName(),
            'phone' => PhoneNumber::mask(PhoneNumber::normalize($attendee->phone)),
        ];
    }
}
