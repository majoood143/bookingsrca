<?php

namespace App\Filament\Resources\LuckyDrawResource\Pages;

use App\Filament\Resources\LuckyDrawResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditLuckyDraw extends EditRecord
{
    protected static string $resource = LuckyDrawResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('run')
                ->label(__('lucky_draw.actions.run'))
                ->icon('heroicon-o-play')
                ->url(LuckyDrawResource::getUrl('run', ['record' => $this->getRecord()])),
            DeleteAction::make(),
        ];
    }
}
