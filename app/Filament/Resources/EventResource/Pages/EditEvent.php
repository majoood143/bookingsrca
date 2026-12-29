<?php

namespace App\Filament\Resources\EventResource\Pages;

use App\Filament\Resources\EventResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditEvent extends EditRecord
{
    protected static string $resource = EventResource::class;

    public function getSubNavigation(): array
    {
        return $this->generateNavigationItems([
            ViewEvent::class,
            self::class,
            ListEventActivities::class,
        ]);
    }

    public function getSubNavigationParameters(): array
    {
        return ['record' => $this->getRecord()];
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    // $hidden keeps the token out of the API, and out of the form's default fill too.
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'gate_token' => $this->getRecord()->gate_token];
    }

    protected function afterSave(): void
    {
        EventResource::warnAboutDaysWithoutTickets($this->getRecord());
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return __('event.notifications.updated');
    }
}
