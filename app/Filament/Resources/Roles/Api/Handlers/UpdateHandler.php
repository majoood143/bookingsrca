<?php

namespace App\Filament\Resources\Roles\Api\Handlers;

use App\Filament\Resources\RoleResource;
use App\Filament\Resources\Roles\Api\Requests\UpdateRoleRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = RoleResource::class;

    protected static string $permission = 'Update:Role';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update Role
     *
     * @return JsonResponse
     */
    public function handler(UpdateRoleRequest $request)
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
