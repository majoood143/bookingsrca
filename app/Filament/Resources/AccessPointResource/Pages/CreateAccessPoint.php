<?php

namespace App\Filament\Resources\AccessPointResource\Pages;

use App\Filament\Resources\AccessPointResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAccessPoint extends CreateRecord
{
    protected static string $resource = AccessPointResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('access_point.notifications.created');
    }
}
