<?php

namespace App\Filament\Resources\TicketTypeResource\Pages;

use App\Filament\Resources\EventResource;
use App\Filament\Resources\TicketTypeResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTicketType extends CreateRecord
{
    protected static string $resource = TicketTypeResource::class;

    protected function afterCreate(): void
    {
        EventResource::warnAboutDaysWithoutTickets($this->getRecord()->event);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('ticket_type.notifications.created');
    }
}
