<?php

namespace App\Filament\Resources;

use Filament\Schemas\Schema;
use Filament\Schemas\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use App\Filament\Resources\PromoCodeResource\Pages\ListPromoCodes;
use App\Filament\Resources\PromoCodeResource\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodeResource\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodeResource\RelationManagers\BookingsRelationManager;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\PromoCode;
use App\Support\PhoneNumber;
use Filament\Resources\Resource;
use Filament\Tables\Table;

class PromoCodeResource extends Resource
{
    protected static ?string $model = PromoCode::class;

    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-ticket';

    protected static ?int $navigationSort = 5;

    public static function canAccess(): bool
    {
        return parent::canAccess() && (bool) BookingSetting::get('module_promo_codes_enabled', true);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('promo.navigation_group');
    }

    public static function getModelLabel(): string
    {
        return __('promo.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('promo.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('promo.navigation_label');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('promo.section_details'))
                ->columns(2)
                ->schema([
                    TextInput::make('code')
                        ->label(__('promo.field_code'))
                        ->required()
                        ->maxLength(50)
                        ->alphaNum()
                        ->dehydrateStateUsing(fn(string $state): string => strtoupper($state))
                        ->unique(ignoreRecord: true)
                        ->placeholder('SAVE10'),

                    TextInput::make('name')
                        ->label(__('promo.field_name'))
                        ->required()
                        ->maxLength(255),

                    Textarea::make('description')
                        ->label(__('promo.field_description'))
                        ->maxLength(500)
                        ->columnSpanFull(),
                ]),

            Section::make(__('promo.section_discount'))
                ->columns(2)
                ->schema([
                    Select::make('discount_type')
                        ->label(__('promo.field_discount_type'))
                        ->required()
                        ->options([
                            'percentage' => __('promo.type_percentage'),
                            'fixed'      => __('promo.type_fixed'),
                        ])
                        ->native(false)
                        ->live(),

                    TextInput::make('discount_value')
                        ->label(fn(Get $get): string => $get('discount_type') === 'percentage'
                            ? __('promo.field_discount_value_pct')
                            : __('promo.field_discount_value_fixed'))
                        ->required()
                        ->numeric()
                        ->minValue(0.001)
                        ->maxValue(fn(Get $get): ?float => $get('discount_type') === 'percentage' ? 100 : null)
                        ->step(0.001)
                        ->suffix(fn(Get $get): string => $get('discount_type') === 'percentage' ? '%' : 'OMR'),

                    TextInput::make('max_discount_amount')
                        ->label(__('promo.field_max_discount_amount'))
                        ->helperText(__('promo.field_max_discount_amount_helper'))
                        ->nullable()
                        ->numeric()
                        ->minValue(0.001)
                        ->step(0.001)
                        ->suffix(BookingSetting::currencySymbol())
                        ->visible(fn(Get $get): bool => $get('discount_type') === 'percentage'),
                ]),

            Section::make(__('promo.section_validity'))
                ->columns(2)
                ->schema([
                    DateTimePicker::make('valid_from')
                        ->label(__('promo.field_valid_from'))
                        ->nullable()
                        ->native(false),

                    DateTimePicker::make('valid_until')
                        ->label(__('promo.field_valid_until'))
                        ->nullable()
                        ->native(false)
                        ->after('valid_from'),

                    TextInput::make('max_uses')
                        ->label(__('promo.field_max_uses'))
                        ->helperText(__('promo.field_max_uses_helper'))
                        ->nullable()
                        ->integer()
                        ->minValue(1),

                    Toggle::make('is_active')
                        ->label(__('promo.field_is_active'))
                        ->default(true),
                ]),

            Section::make(__('promo.section_scope'))
                ->schema([
                    Select::make('event_id')
                        ->label(__('promo.field_event'))
                        ->helperText(__('promo.field_event_helper'))
                        ->nullable()
                        ->searchable(['title->en', 'title->ar'])
                        ->preload()
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('day_types', []))
                        ->relationship('event', 'title')
                        ->getOptionLabelFromRecordUsing(fn($record) => $record->getTranslation('title', app()->getLocale())),

                    EventResource::dayTypesSelect(__('event.day_types.promo_helper')),

                    TextInput::make('restricted_mobile')
                        ->label(__('promo.field_restricted_mobile'))
                        ->helperText(__('promo.field_restricted_mobile_helper'))
                        ->nullable()
                        ->maxLength(20)
                        ->placeholder('9XXXXXXX')
                        ->dehydrateStateUsing(fn(?string $state): ?string => PhoneNumber::normalize($state))
                        ->formatStateUsing(fn(?string $state): ?string => $state ? PhoneNumber::local($state) : null)
                        ->extraInputAttributes(['dir' => 'ltr']),
                ]),
        ])
            ->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label(__('promo.col_code'))
                    ->searchable()
                    ->description(fn (PromoCode $record) => EventResource::dayTypesLabel($record))
                    ->copyable()
                    ->badge()
                    ->color('primary'),

                TextColumn::make('name')
                    ->label(__('promo.col_name'))
                    ->searchable()
                    ->limit(30),

                TextColumn::make('discount_label')
                    ->label(__('promo.col_discount'))
                    ->getStateUsing(fn(PromoCode $record): string => $record->discount_label),

                TextColumn::make('event.title')
                    ->label(__('promo.col_event'))
                    ->getStateUsing(fn(PromoCode $record): string => $record->event
                        ? $record->event->getTranslation('title', app()->getLocale())
                        : __('promo.all_events'))
                    ->badge()
                    ->color(fn(PromoCode $record) => $record->event_id ? 'info' : 'gray'),

                TextColumn::make('used_count')
                    ->label(__('promo.col_used'))
                    ->getStateUsing(fn(PromoCode $record): string => $record->max_uses !== null
                        ? "{$record->used_count} / {$record->max_uses}"
                        : (string) $record->used_count)
                    ->alignCenter(),

                TextColumn::make('valid_until')
                    ->label(__('promo.col_valid_until'))
                    ->dateTime('d M Y')
                    ->placeholder(__('promo.no_expiry'))
                    ->color(fn(PromoCode $record): string => $record->valid_until && $record->valid_until->isPast()
                        ? 'danger'
                        : 'success'),

                IconColumn::make('is_active')
                    ->label(__('promo.col_active'))
                    ->boolean()
                    ->alignCenter(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('promo.filter_active')),

                SelectFilter::make('discount_type')
                    ->label(__('promo.filter_type'))
                    ->options([
                        'percentage' => __('promo.type_percentage'),
                        'fixed'      => __('promo.type_fixed'),
                    ]),

                SelectFilter::make('event_id')
                    ->label(__('promo.filter_event'))
                    ->options(
                        Event::all()->mapWithKeys(fn(Event $e) => [
                            $e->id => $e->getTranslation('title', app()->getLocale()),
                        ])
                    ),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            BookingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListPromoCodes::route('/'),
            'create' => CreatePromoCode::route('/create'),
            'edit'   => EditPromoCode::route('/{record}/edit'),
        ];
    }
}
