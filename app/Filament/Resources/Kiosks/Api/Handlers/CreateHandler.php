<?php

namespace App\Filament\Resources\Kiosks\Api\Handlers;

use App\Filament\Resources\KioskResource;
use App\Filament\Resources\Kiosks\Api\Requests\CreateKioskRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = KioskResource::class;

    protected static string $permission = 'Create:Kiosk';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create Kiosk
     *
     * @return JsonResponse
     */
    public function handler(CreateKioskRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
