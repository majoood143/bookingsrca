<?php

namespace App\Filament\Resources\BookingAttendees\Api\Handlers;

use App\Filament\Resources\BookingAttendeeResource;
use App\Filament\Resources\BookingAttendees\Api\Requests\UpdateBookingAttendeeRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = BookingAttendeeResource::class;

    protected static string $permission = 'Update:BookingAttendee';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update BookingAttendee
     *
     * @return JsonResponse
     */
    public function handler(UpdateBookingAttendeeRequest $request)
    {
        $id = $request->route('id');

        $model = static::getModel()::find($id);

        if (! $model) {
            return static::sendNotFoundResponse();
        }

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Update Resource');
    }
}
