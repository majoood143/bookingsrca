<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MessageLogResource\Pages\ListMessageLogs;
use App\Models\MessageLog;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Sms\SmsResult;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

/**
 * Settings → Message log: every WhatsApp and SMS the app tried to send a customer, to trace why a
 * code or voucher did not arrive. One-time code texts are never shown, and kept (encrypted)
 * only while they wait for the SMS laptop.
 */
class MessageLogResource extends Resource
{
    protected static ?string $model = MessageLog::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-bottom-center-text';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 90;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('games.message_log.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('games.message_log.plural');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('games.message_log.fields.created_at'))
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),

                TextColumn::make('channel')
                    ->label(__('games.message_log.fields.channel'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => strtoupper($state))
                    ->color(fn (string $state) => $state === 'whatsapp' ? 'success' : 'info'),

                TextColumn::make('type')
                    ->label(__('games.message_log.fields.type'))
                    ->badge()
                    ->color('gray'),

                TextColumn::make('recipient')
                    ->label(__('games.message_log.fields.recipient'))
                    ->searchable(),

                TextColumn::make('status')
                    ->label(__('games.message_log.fields.status'))
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        MessageLog::STATUS_SENT => 'success',
                        MessageLog::STATUS_QUEUED, MessageLog::STATUS_SENDING => 'warning',
                        MessageLog::STATUS_RETRIED => 'gray',
                        default => 'danger',
                    }),

                TextColumn::make('message')
                    ->label(__('games.message_log.fields.message'))
                    ->placeholder(__('games.message_log.hidden'))
                    ->limit(60)
                    ->tooltip(fn (MessageLog $record) => $record->message),

                TextColumn::make('error')
                    ->label(__('games.message_log.fields.error'))
                    ->limit(60)
                    ->tooltip(fn (MessageLog $record) => $record->error)
                    ->color('danger')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('channel')
                    ->label(__('games.message_log.fields.channel'))
                    ->options(['whatsapp' => 'WhatsApp', 'sms' => 'SMS']),

                SelectFilter::make('status')
                    ->label(__('games.message_log.fields.status'))
                    ->options(['queued' => 'queued', 'sending' => 'sending', 'sent' => 'sent', 'failed' => 'failed', 'expired' => 'expired', 'unknown' => 'unknown', 'retried' => 'retried']),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label(__('games.message_log.retry'))
                    ->icon('heroicon-o-arrow-path')
                    ->authorize('update')
                    ->visible(fn (MessageLog $record) => $record->canRetry())
                    ->requiresConfirmation()
                    ->modalDescription(fn (MessageLog $record) => __($record->status === MessageLog::STATUS_UNKNOWN
                        ? 'games.message_log.retry_unknown'
                        : 'games.message_log.retry_confirm', ['to' => $record->recipient]))
                    ->action(fn (MessageLog $record) => self::retry(collect([$record]))),
            ])
            ->toolbarActions([
                // shortcut: sent within the request; queue it if bulk retries go through a slow direct gateway.
                BulkAction::make('retry')
                    ->label(__('games.message_log.retry_selected'))
                    ->icon('heroicon-o-arrow-path')
                    ->authorize(fn () => (bool) auth()->user()?->can('Update:MessageLog'))
                    ->requiresConfirmation()
                    ->modalDescription(__('games.message_log.retry_bulk_confirm'))
                    ->action(fn (Collection $records) => self::retry($records))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->checkIfRecordIsSelectableUsing(fn (MessageLog $record) => $record->canRetry())
            ->poll('5s')
            ->defaultSort('created_at', 'desc');
    }

    /** @param  Collection<int, MessageLog>  $logs */
    private static function retry(Collection $logs): void
    {
        $results = $logs->map(fn (MessageLog $log) => app(CustomerMessenger::class)->retrySms($log));
        $failed = $results->reject(fn (SmsResult $result) => $result->ok);

        $notification = Notification::make()
            ->title(__('games.message_log.retry_result', ['ok' => $results->count() - $failed->count(), 'failed' => $failed->count()]))
            ->body($failed->pluck('error')->unique()->implode(' ') ?: null);

        ($failed->isEmpty() ? $notification->success() : $notification->danger())->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMessageLogs::route('/'),
        ];
    }
}
