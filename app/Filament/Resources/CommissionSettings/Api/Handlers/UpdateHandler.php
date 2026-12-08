<?php

namespace App\Filament\Resources\CommissionSettings\Api\Handlers;

use App\Filament\Resources\CommissionSettingResource;
use App\Filament\Resources\CommissionSettings\Api\Requests\UpdateCommissionSettingRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = CommissionSettingResource::class;

    protected static string $permission = 'Update:CommissionSetting';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update CommissionSetting
     *
     * @return JsonResponse
     */
    public function handler(UpdateCommissionSettingRequest $request)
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
