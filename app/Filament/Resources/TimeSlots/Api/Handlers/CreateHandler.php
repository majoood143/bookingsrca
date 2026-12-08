<?php

namespace App\Filament\Resources\TimeSlots\Api\Handlers;

use App\Filament\Resources\TimeSlotResource;
use App\Filament\Resources\TimeSlots\Api\Requests\CreateTimeSlotRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = TimeSlotResource::class;

    protected static string $permission = 'Create:TimeSlot';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create TimeSlot
     *
     * @return JsonResponse
     */
    public function handler(CreateTimeSlotRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
