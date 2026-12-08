<?php

namespace App\Filament\Resources\TimeSlots\Api\Handlers;

use App\Filament\Resources\TimeSlotResource;
use App\Filament\Resources\TimeSlots\Api\Requests\UpdateTimeSlotRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = TimeSlotResource::class;

    protected static string $permission = 'Update:TimeSlot';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update TimeSlot
     *
     * @return JsonResponse
     */
    public function handler(UpdateTimeSlotRequest $request)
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
