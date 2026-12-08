<?php

namespace App\Filament\Resources\Roles\Api\Handlers;

use App\Filament\Resources\RoleResource;
use App\Filament\Resources\Roles\Api\Requests\CreateRoleRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = RoleResource::class;

    protected static string $permission = 'Create:Role';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create Role
     *
     * @return JsonResponse
     */
    public function handler(CreateRoleRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
