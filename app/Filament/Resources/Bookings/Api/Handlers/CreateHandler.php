<?php

namespace App\Filament\Resources\Bookings\Api\Handlers;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\Bookings\Api\Requests\CreateBookingRequest;
use App\Services\StaffBookingService;
use Exception;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = BookingResource::class;

    protected static string $permission = 'Create:Booking';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    public function handler(CreateBookingRequest $request, StaffBookingService $bookings)
    {
        $data = $request->validated();
        $payment = $data['payment'] ?? [];

        try {
            $booking = $bookings->create(
                data: $data,
                attendees: $data['attendees'],
                payment: [
                    'payment_method' => $payment['method'] ?? 'cash',
                    'amount' => $payment['amount'] ?? 0,
                    'reference' => $payment['reference'] ?? null,
                    'notes' => $payment['notes'] ?? null,
                ],
            );
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return static::sendSuccessResponse($booking->fresh(), 'Successfully Create Resource')->setStatusCode(201);
    }
}
