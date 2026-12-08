<?php

namespace App\Filament\Resources\PromoCodes\Api\Handlers;

use App\Filament\Resources\PromoCodeResource;
use App\Filament\Resources\PromoCodes\Api\Requests\CreatePromoCodeRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = PromoCodeResource::class;

    protected static string $permission = 'Create:PromoCode';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create PromoCode
     *
     * @return JsonResponse
     */
    public function handler(CreatePromoCodeRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
