<?php

namespace App\Filament\Resources\BookingSettings\Api\Handlers;

use App\Filament\Resources\BookingSettingResource;
use App\Filament\Resources\BookingSettings\Api\Requests\CreateBookingSettingRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = BookingSettingResource::class;

    protected static string $permission = 'Create:BookingSetting';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create BookingSetting
     *
     * @return JsonResponse
     */
    public function handler(CreateBookingSettingRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
