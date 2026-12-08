<?php

namespace App\Filament\Resources\PromoCodes\Api\Handlers;

use App\Filament\Resources\PromoCodeResource;
use App\Filament\Resources\PromoCodes\Api\Requests\UpdatePromoCodeRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = PromoCodeResource::class;

    protected static string $permission = 'Update:PromoCode';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update PromoCode
     *
     * @return JsonResponse
     */
    public function handler(UpdatePromoCodeRequest $request)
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
