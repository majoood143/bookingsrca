<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ActivityResource\Pages\ListActivities;
use App\Models\User;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Spatie\Activitylog\Models\Activity;

/**
 * System → Audit log: who changed what and when (settings, events, bookings, users…), read-only.
 * Rows come from spatie/laravel-activitylog; secret settings are already masked when logged.
 */
class ActivityResource extends Resource
{
    protected static ?string $model = Activity::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static string|\UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 98;

    protected static ?string $slug = 'audit-log';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getModelLabel(): string
    {
        return __('audit_log.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('audit_log.plural');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['causer', 'subject']))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('audit_log.fields.when'))
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),

                TextColumn::make('causer.name')
                    ->label(__('audit_log.fields.who'))
                    ->placeholder(__('audit_log.system'))
                    ->searchable(),

                TextColumn::make('event')
                    ->label(__('audit_log.fields.event'))
                    ->badge()
                    ->color(fn (?string $state) => match ($state) {
                        'created' => 'success',
                        'deleted' => 'danger',
                        default => 'warning',
                    }),

                TextColumn::make('subject_type')
                    ->label(__('audit_log.fields.subject'))
                    ->formatStateUsing(fn (?string $state, Activity $record) => self::subjectLabel($record)),

                TextColumn::make('changes_summary')
                    ->label(__('audit_log.fields.changes'))
                    ->state(fn (Activity $record) => self::changesSummary($record))
                    ->limit(80)
                    ->tooltip(fn (Activity $record) => self::changesSummary($record)),
            ])
            ->filters([
                SelectFilter::make('subject_type')
                    ->label(__('audit_log.fields.subject'))
                    ->options(fn () => Activity::query()->distinct()->whereNotNull('subject_type')->pluck('subject_type')
                        ->mapWithKeys(fn (string $type) => [$type => class_basename($type)])
                        ->sort()
                        ->all()),

                SelectFilter::make('causer_id')
                    ->label(__('audit_log.fields.who'))
                    ->options(fn () => User::query()->whereIn('id', Activity::query()->where('causer_type', (new User)->getMorphClass())->distinct()->pluck('causer_id'))->pluck('name', 'id')->all())
                    ->searchable(),

                SelectFilter::make('event')
                    ->label(__('audit_log.fields.event'))
                    ->options(['created' => 'created', 'updated' => 'updated', 'deleted' => 'deleted']),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(2)->schema([
                TextEntry::make('created_at')->label(__('audit_log.fields.when'))->dateTime('d M Y H:i:s'),
                TextEntry::make('causer.name')->label(__('audit_log.fields.who'))->placeholder(__('audit_log.system')),
                TextEntry::make('event')->label(__('audit_log.fields.event'))->badge(),
                TextEntry::make('subject_type')->label(__('audit_log.fields.subject'))
                    ->formatStateUsing(fn (?string $state, Activity $record) => self::subjectLabel($record)),
            ]),
            KeyValueEntry::make('properties.old')
                ->label(__('audit_log.fields.old'))
                ->state(fn (Activity $record) => self::flatten($record->properties['old'] ?? []))
                ->columnSpanFull(),
            KeyValueEntry::make('properties.attributes')
                ->label(__('audit_log.fields.new'))
                ->state(fn (Activity $record) => self::flatten($record->properties['attributes'] ?? []))
                ->columnSpanFull(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActivities::route('/'),
        ];
    }

    // "BookingSetting: bookings_open" reads better than "BookingSetting #42" for settings rows.
    private static function subjectLabel(Activity $record): string
    {
        $name = class_basename((string) $record->subject_type);
        $key = $record->properties['attributes']['key'] ?? $record->subject?->getAttribute('key');

        return $key ? "{$name}: {$key}" : "{$name} #{$record->subject_id}";
    }

    private static function changesSummary(Activity $record): string
    {
        $old = self::flatten($record->properties['old'] ?? []);

        return collect(self::flatten($record->properties['attributes'] ?? []))
            ->map(fn ($new, $field) => array_key_exists($field, $old) ? "{$field}: {$old[$field]} → {$new}" : "{$field}: {$new}")
            ->implode(' · ');
    }

    /** @return array<string, string> */
    private static function flatten(mixed $values): array
    {
        return collect(Arr::dot((array) $values))
            ->map(fn ($value) => is_scalar($value) || $value === null ? (string) json_encode($value, JSON_UNESCAPED_UNICODE) : '')
            ->map(fn (string $value) => trim($value, '"'))
            ->all();
    }
}
