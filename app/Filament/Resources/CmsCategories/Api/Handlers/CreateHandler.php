<?php

namespace App\Filament\Resources\CmsCategories\Api\Handlers;

use App\Filament\Resources\CmsCategories\Api\Requests\CreateCmsCategoryRequest;
use App\Filament\Resources\CmsCategoryResource;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = CmsCategoryResource::class;

    protected static string $permission = 'Create:CmsCategory';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create CmsCategory
     *
     * @return JsonResponse
     */
    public function handler(CreateCmsCategoryRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
