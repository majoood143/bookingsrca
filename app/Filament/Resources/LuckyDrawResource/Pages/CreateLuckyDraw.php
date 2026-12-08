<?php

namespace App\Filament\Resources\LuckyDrawResource\Pages;

use App\Filament\Resources\LuckyDrawResource;
use Filament\Resources\Pages\CreateRecord;

class CreateLuckyDraw extends CreateRecord
{
    protected static string $resource = LuckyDrawResource::class;

    protected function getRedirectUrl(): string
    {
        return LuckyDrawResource::getUrl('run', ['record' => $this->getRecord()]);
    }
}
