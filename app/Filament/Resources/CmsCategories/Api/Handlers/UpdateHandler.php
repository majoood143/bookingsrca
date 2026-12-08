<?php

namespace App\Filament\Resources\CmsCategories\Api\Handlers;

use App\Filament\Resources\CmsCategories\Api\Requests\UpdateCmsCategoryRequest;
use App\Filament\Resources\CmsCategoryResource;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = CmsCategoryResource::class;

    protected static string $permission = 'Update:CmsCategory';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update CmsCategory
     *
     * @return JsonResponse
     */
    public function handler(UpdateCmsCategoryRequest $request)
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
