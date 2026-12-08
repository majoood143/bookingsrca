<?php

namespace App\Filament\Resources\TicketTypes\Api\Handlers;

use App\Filament\Resources\TicketTypeResource;
use App\Filament\Resources\TicketTypes\Api\Requests\CreateTicketTypeRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = TicketTypeResource::class;

    protected static string $permission = 'Create:TicketType';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create TicketType
     *
     * @return JsonResponse
     */
    public function handler(CreateTicketTypeRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
