<?php

namespace App\Filament\Resources\Bookings\Api\Handlers;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\Bookings\Api\Requests\CreateBookingRequest;
use App\Models\Event;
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

        $payment = [
            'payment_method' => $payment['method'] ?? 'cash',
            'amount' => $payment['amount'] ?? 0,
            'reference' => $payment['reference'] ?? null,
            'notes' => $payment['notes'] ?? null,
        ];

        if (Event::find($data['event_id'])?->isTimeRental()) {
            if (empty($data['time_slot_ids']) || count($data['attendees']) !== 1) {
                return response()->json(['message' => __('booking.rental.api_shape')], 422);
            }

            try {
                $booking = $bookings->createRental(
                    data: [
                        'event_id' => $data['event_id'],
                        'event_date' => $data['event_date'],
                        'time_slot_ids' => $data['time_slot_ids'],
                        'extra_service_counts' => array_count_values($data['attendees'][0]['extra_service_ids'] ?? []),
                    ],
                    booker: $data['attendees'][0],
                    payment: $payment,
                );
            } catch (Exception $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return static::sendSuccessResponse($booking->fresh(), 'Successfully Create Resource')->setStatusCode(201);
        }

        if (empty($data['time_slot_id'])) {
            return response()->json(['message' => __('validation.required', ['attribute' => 'time_slot_id'])], 422);
        }

        try {
            $booking = $bookings->create(
                data: $data,
                attendees: $data['attendees'],
                payment: $payment,
            );
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return static::sendSuccessResponse($booking->fresh(), 'Successfully Create Resource')->setStatusCode(201);
    }
}
