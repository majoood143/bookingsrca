<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditBooking extends EditRecord
{
    protected static string $resource = BookingResource::class;

    public function getSubNavigation(): array
    {
        return $this->generateNavigationItems([
            ViewBooking::class,
            self::class,
            ListBookingActivities::class,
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
            DeleteAction::make()
                ->visible(fn () => $this->record->canBeDeleted())
                ->requiresConfirmation()
                ->modalHeading(__('booking.modals.delete_heading'))
                ->modalDescription(__('booking.modals.delete_description')),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return __('booking.notifications.booking_updated');
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Shown read-only: what was sold changes only through booking actions.
        $data['extra_services'] = $this->record->extraServices->pluck('id')->toArray();

        return $data;
    }
}
