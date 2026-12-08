<?php

namespace App\Filament\Resources\LuckyDrawResource\Pages;

use App\Filament\Resources\LuckyDrawResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListLuckyDraws extends ListRecords
{
    protected static string $resource = LuckyDrawResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
