<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AccessPointResource\Pages\CreateAccessPoint;
use App\Filament\Resources\AccessPointResource\Pages\EditAccessPoint;
use App\Filament\Resources\AccessPointResource\Pages\ListAccessPoints;
use App\Models\AccessPoint;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AccessPointResource extends Resource
{
    protected static ?string $model = AccessPoint::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static ?int $navigationSort = 31;

    public static function getNavigationGroup(): ?string
    {
        return __('booking.navigation.group');
    }

    public static function getModelLabel(): string
    {
        return __('access_point.navigation.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('access_point.navigation.plural');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('access_point.navigation.label'))
                    ->description(__('access_point.section_desc'))
                    ->schema([
                        TextInput::make('name.en')
                            ->label(__('access_point.fields.name_en'))
                            ->required()
                            ->maxLength(255),

                        TextInput::make('name.ar')
                            ->label(__('access_point.fields.name_ar'))
                            ->required()
                            ->maxLength(255),

                        Select::make('event_id')
                            ->label(__('access_point.fields.event'))
                            ->relationship('event', 'title')
                            ->getOptionLabelFromRecordUsing(fn ($record) => $record->title)
                            ->searchable(['title->en', 'title->ar'])
                            ->preload()
                            ->native(false)
                            ->helperText(__('access_point.fields.event_helper'))
                            ->columnSpanFull(),

                        Toggle::make('is_active')
                            ->label(__('access_point.fields.is_active'))
                            ->helperText(__('access_point.fields.is_active_helper'))
                            ->default(true),

                        Toggle::make('has_printer')
                            ->label(__('access_point.fields.has_printer'))
                            ->helperText(__('access_point.fields.has_printer_helper'))
                            ->live(),

                        Toggle::make('browser_print')
                            ->label(__('access_point.fields.browser_print'))
                            ->helperText(__('access_point.fields.browser_print_helper'))
                            ->live()
                            ->visible(fn (Get $get) => (bool) $get('has_printer'))
                            ->columnSpanFull(),

                        TextInput::make('print_token')
                            ->label(__('access_point.fields.print_token'))
                            ->helperText(__('access_point.fields.print_token_helper'))
                            // Hidden on the model, so the form has to read it itself.
                            ->formatStateUsing(fn (?AccessPoint $record) => $record?->print_token)
                            ->password()
                            ->revealable()
                            ->copyable()
                            ->readOnly()
                            ->dehydrated(false)
                            ->visible(fn (?AccessPoint $record, Get $get) => $record?->has_printer && ! $get('browser_print'))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make(__('access_point.sale_defaults'))
                    ->description(__('access_point.sale_defaults_desc'))
                    ->schema([
                        Toggle::make('check_in_by_default')
                            ->label(__('access_point.fields.check_in_by_default'))
                            ->default(true),

                        Toggle::make('print_by_default')
                            ->label(__('access_point.fields.print_by_default'))
                            ->default(true)
                            ->visible(fn (Get $get) => (bool) $get('has_printer')),

                        Toggle::make('print_receipt')
                            ->label(__('access_point.fields.print_receipt'))
                            ->helperText(__('access_point.fields.print_receipt_helper'))
                            ->visible(fn (Get $get) => (bool) $get('has_printer')),

                        Select::make('ticket_copies')
                            ->label(__('access_point.fields.ticket_copies'))
                            ->options([1 => '1', 2 => '2', 3 => '3'])
                            ->default(1)
                            ->required()
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->visible(fn (Get $get) => (bool) $get('has_printer')),
                    ])
                    ->columns(2),
            ])
            ->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('access_point.navigation.label'))
                    ->searchable()
                    ->weight('bold'),

                TextColumn::make('event.title')
                    ->label(__('access_point.fields.event'))
                    ->placeholder(__('access_point.fields.all_events')),

                IconColumn::make('has_printer')
                    ->label(__('access_point.fields.has_printer'))
                    ->boolean(),

                IconColumn::make('is_active')
                    ->label(__('access_point.fields.is_active'))
                    ->boolean(),

                TextColumn::make('bookings_count')
                    ->counts('bookings')
                    ->label(__('access_point.fields.bookings'))
                    ->badge(),
            ])
            ->defaultSort('id')
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAccessPoints::route('/'),
            'create' => CreateAccessPoint::route('/create'),
            'edit' => EditAccessPoint::route('/{record}/edit'),
        ];
    }
}
