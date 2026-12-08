<?php

namespace App\Filament\Resources\BookingSettings\Api\Handlers;

use App\Filament\Resources\BookingSettingResource;
use App\Filament\Resources\BookingSettings\Api\Requests\UpdateBookingSettingRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = BookingSettingResource::class;

    protected static string $permission = 'Update:BookingSetting';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update BookingSetting
     *
     * @return JsonResponse
     */
    public function handler(UpdateBookingSettingRequest $request)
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
