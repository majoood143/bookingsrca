<?php

namespace App\Filament\Resources\CommissionSettings\Api\Handlers;

use App\Filament\Resources\CommissionSettingResource;
use App\Filament\Resources\CommissionSettings\Api\Requests\CreateCommissionSettingRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = CommissionSettingResource::class;

    protected static string $permission = 'Create:CommissionSetting';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create CommissionSetting
     *
     * @return JsonResponse
     */
    public function handler(CreateCommissionSettingRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
