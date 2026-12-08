<?php

namespace App\Filament\Resources\Bookings\Api\Handlers;

use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class DeleteHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = BookingResource::class;

    protected static string $permission = 'Delete:Booking';

    public static function getMethod()
    {
        return Handlers::DELETE;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    public function handler(Request $request)
    {
        $booking = Booking::find($request->route('id'));

        if (! $booking) {
            return static::sendNotFoundResponse();
        }

        if (! $booking->canBeDeleted()) {
            return response()->json(['message' => __('booking.notifications.cannot_delete_body')], 422);
        }

        $booking->delete();

        return static::sendSuccessResponse($booking, 'Successfully Delete Resource');
    }
}
