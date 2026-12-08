<?php

namespace App\Filament\Resources\Users\Api\Handlers;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\Users\Api\Requests\UpdateUserRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = UserResource::class;

    protected static string $permission = 'Update:User';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update User
     *
     * @return JsonResponse
     */
    public function handler(UpdateUserRequest $request)
    {
        $id = $request->route('id');

        $model = static::getModel()::find($id);

        if (! $model) {
            return static::sendNotFoundResponse();
        }

        $data = $request->validated();

        // A blank/omitted password must leave the existing hash untouched
        // rather than overwrite it with an empty (or unhashed) value.
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        $model->fill($data);

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Update Resource');
    }
}
