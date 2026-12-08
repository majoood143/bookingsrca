<?php

namespace App\Filament\Resources\Events\Api\Handlers;

use App\Filament\Resources\EventResource;
use App\Filament\Resources\Events\Api\Requests\UpdateEventRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = EventResource::class;

    protected static string $permission = 'Update:Event';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update Event
     *
     * @return JsonResponse
     */
    public function handler(UpdateEventRequest $request)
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
