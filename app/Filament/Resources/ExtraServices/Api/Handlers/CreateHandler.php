<?php

namespace App\Filament\Resources\ExtraServices\Api\Handlers;

use App\Filament\Resources\ExtraServiceResource;
use App\Filament\Resources\ExtraServices\Api\Requests\CreateExtraServiceRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = ExtraServiceResource::class;

    protected static string $permission = 'Create:ExtraService';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create ExtraService
     *
     * @return JsonResponse
     */
    public function handler(CreateExtraServiceRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
