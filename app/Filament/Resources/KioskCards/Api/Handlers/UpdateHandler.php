<?php

namespace App\Filament\Resources\KioskCards\Api\Handlers;

use App\Filament\Resources\KioskCardResource;
use App\Filament\Resources\KioskCards\Api\Requests\UpdateKioskCardRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = KioskCardResource::class;

    protected static string $permission = 'Update:KioskCard';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update KioskCard
     *
     * @return JsonResponse
     */
    public function handler(UpdateKioskCardRequest $request)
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
