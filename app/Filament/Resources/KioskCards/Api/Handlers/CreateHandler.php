<?php

namespace App\Filament\Resources\KioskCards\Api\Handlers;

use App\Filament\Resources\KioskCardResource;
use App\Filament\Resources\KioskCards\Api\Requests\CreateKioskCardRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = KioskCardResource::class;

    protected static string $permission = 'Create:KioskCard';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create KioskCard
     *
     * @return JsonResponse
     */
    public function handler(CreateKioskCardRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
