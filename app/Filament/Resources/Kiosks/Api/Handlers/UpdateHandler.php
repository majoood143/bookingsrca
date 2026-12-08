<?php

namespace App\Filament\Resources\Kiosks\Api\Handlers;

use App\Filament\Resources\KioskResource;
use App\Filament\Resources\Kiosks\Api\Requests\UpdateKioskRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = KioskResource::class;

    protected static string $permission = 'Update:Kiosk';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update Kiosk
     *
     * @return JsonResponse
     */
    public function handler(UpdateKioskRequest $request)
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
