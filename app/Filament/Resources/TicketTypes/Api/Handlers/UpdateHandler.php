<?php

namespace App\Filament\Resources\TicketTypes\Api\Handlers;

use App\Filament\Resources\TicketTypeResource;
use App\Filament\Resources\TicketTypes\Api\Requests\UpdateTicketTypeRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = TicketTypeResource::class;

    protected static string $permission = 'Update:TicketType';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update TicketType
     *
     * @return JsonResponse
     */
    public function handler(UpdateTicketTypeRequest $request)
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
