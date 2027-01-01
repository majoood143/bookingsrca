<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LuckyDrawResource\Pages\CreateLuckyDraw;
use App\Filament\Resources\LuckyDrawResource\Pages\EditLuckyDraw;
use App\Filament\Resources\LuckyDrawResource\Pages\ListLuckyDraws;
use App\Filament\Resources\LuckyDrawResource\Pages\RunLuckyDraw;
use App\Models\Event;
use App\Models\LuckyDraw;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Booking Management → Lucky draws: prizes drawn live on a TV among the checked-in visitors of a day or date range. */
class LuckyDrawResource extends Resource
{
    protected static ?string $model = LuckyDraw::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-gift';

    protected static ?int $navigationSort = 6;

    public static function getNavigationGroup(): ?string
    {
        return __('booking_attendee.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('lucky_draw.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('lucky_draw.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->columnSpanFull()->schema([
                TextInput::make('title')
                    ->label(__('lucky_draw.fields.title'))
                    ->helperText(__('lucky_draw.fields.title_helper'))
                    ->required()
                    ->maxLength(120),
                Select::make('event_id')
                    ->label(__('lucky_draw.fields.event'))
                    ->helperText(__('lucky_draw.fields.event_helper'))
                    ->relationship('event', 'title')
                    ->getOptionLabelFromRecordUsing(fn (Event $record) => $record->getTranslation('title', app()->getLocale()))
                    ->searchable(['title->en', 'title->ar'])
                    ->preload()
                    ->native(false),
                DatePicker::make('draw_date')
                    ->label(__('lucky_draw.fields.draw_date'))
                    ->default(today())
                    ->required()
                    ->native(false),
                DatePicker::make('draw_date_to')
                    ->label(__('lucky_draw.fields.draw_date_to'))
                    ->helperText(__('lucky_draw.fields.draw_date_to_helper'))
                    ->default(today())
                    ->required()
                    ->afterOrEqual('draw_date')
                    ->native(false),
                Toggle::make('show_entries')
                    ->label(__('lucky_draw.fields.show_entries'))
                    ->helperText(__('lucky_draw.fields.show_entries_helper'))
                    ->default(true),
                Repeater::make('prizes')
                    ->label(__('lucky_draw.fields.prizes'))
                    ->helperText(__('lucky_draw.fields.prizes_helper'))
                    ->simple(TextInput::make('prize')->required()->maxLength(120))
                    ->minItems(1)
                    ->required()
                    ->reorderable()
                    ->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('draw_date', 'desc')
            ->columns([
                TextColumn::make('title')->label(__('lucky_draw.fields.title'))->searchable()->weight('bold'),
                TextColumn::make('event.title')
                    ->label(__('lucky_draw.fields.event'))
                    ->formatStateUsing(fn (LuckyDraw $record) => $record->event?->getTranslation('title', app()->getLocale()))
                    ->placeholder(__('lucky_draw.fields.all_events')),
                TextColumn::make('draw_date')
                    ->label(__('lucky_draw.fields.dates'))
                    ->formatStateUsing(fn (LuckyDraw $record) => $record->datesLabel('d M Y'))
                    ->sortable(),
                TextColumn::make('winners_count')
                    ->label(__('lucky_draw.fields.winners'))
                    ->counts(['winners' => fn ($q) => $q->whereNull('removed_at')])
                    ->formatStateUsing(fn (int $state, LuckyDraw $record) => $state.' / '.count($record->prizes ?? [])),
            ])
            ->recordActions([
                Action::make('run')
                    ->label(__('lucky_draw.actions.run'))
                    ->icon('heroicon-o-play')
                    ->button()
                    ->url(fn (LuckyDraw $record) => static::getUrl('run', ['record' => $record])),
                Action::make('screen')
                    ->label(__('lucky_draw.actions.open_screen'))
                    ->icon('heroicon-o-tv')
                    ->color('gray')
                    ->url(fn (LuckyDraw $record) => $record->screenUrl())
                    ->openUrlInNewTab(),
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLuckyDraws::route('/'),
            'create' => CreateLuckyDraw::route('/create'),
            'edit' => EditLuckyDraw::route('/{record}/edit'),
            'run' => RunLuckyDraw::route('/{record}/run'),
        ];
    }
}
