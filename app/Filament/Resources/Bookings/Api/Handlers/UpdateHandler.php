<?php

namespace App\Filament\Resources\Bookings\Api\Handlers;

use App\Exceptions\SaleException;
use App\Filament\Resources\BookingResource;
use App\Filament\Resources\Bookings\Api\Requests\UpdateBookingRequest;
use App\Models\Booking;
use Exception;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = BookingResource::class;

    protected static string $permission = 'Update:Booking';

    // target status => statuses it may be reached from
    private const MOVES = [
        Booking::STATUS_CONFIRMED => [Booking::STATUS_PENDING],
        Booking::STATUS_CANCELLED => [Booking::STATUS_PENDING, Booking::STATUS_CONFIRMED],
        Booking::STATUS_REFUNDED => [Booking::STATUS_CONFIRMED],
    ];

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    public function handler(UpdateBookingRequest $request)
    {
        $booking = Booking::find($request->route('id'));

        if (! $booking) {
            return static::sendNotFoundResponse();
        }

        $data = $request->validated();

        if (isset($data['time_slot_id'])) {
            try {
                $booking->reschedule((int) $data['time_slot_id']);
            } catch (Exception $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            // Same default as the admin action: a confirmed customer gets the new tickets.
            if ($booking->status === Booking::STATUS_CONFIRMED && ($data['notify'] ?? true)) {
                $booking->sendConfirmationNotifications();
            }

            return static::sendSuccessResponse($booking->fresh(), 'Successfully Rescheduled');
        }

        $to = $data['status'];

        if (! in_array($booking->status, self::MOVES[$to], true)) {
            return response()->json(['message' => "A {$booking->status} booking cannot become {$to}."], 422);
        }

        if ($to === Booking::STATUS_REFUNDED && ! $request->user()->can('refund', $booking)) {
            return response()->json(['message' => 'This action is unauthorized.'], 403);
        }

        $payment = $data['payment'] ?? [];

        try {
            match ($to) {
                Booking::STATUS_CONFIRMED => $booking->recordPaymentAndConfirm([
                    'payment_method' => $payment['method'] ?? 'cash',
                    'amount' => $payment['amount'] ?? 0,
                    'reference' => $payment['reference'] ?? null,
                    'notes' => $payment['notes'] ?? null,
                ]),
                Booking::STATUS_CANCELLED => $booking->cancel('admin'),
                Booking::STATUS_REFUNDED => $booking->refund($data['refund_reason'] ?? null),
            };
        } catch (SaleException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return static::sendSuccessResponse($booking->fresh(), 'Successfully Update Resource');
    }
}
