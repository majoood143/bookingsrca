<?php

namespace App\Filament\Resources\BookingAttendees\Api\Handlers;

use App\Filament\Resources\BookingAttendeeResource;
use App\Filament\Resources\BookingAttendees\Api\Requests\CreateBookingAttendeeRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = BookingAttendeeResource::class;

    protected static string $permission = 'Create:BookingAttendee';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create BookingAttendee
     *
     * @return JsonResponse
     */
    public function handler(CreateBookingAttendeeRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
