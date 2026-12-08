<?php

namespace App\Filament\Resources\ExtraServices\Api\Handlers;

use App\Filament\Resources\ExtraServiceResource;
use App\Filament\Resources\ExtraServices\Api\Requests\UpdateExtraServiceRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = ExtraServiceResource::class;

    protected static string $permission = 'Update:ExtraService';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update ExtraService
     *
     * @return JsonResponse
     */
    public function handler(UpdateExtraServiceRequest $request)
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
