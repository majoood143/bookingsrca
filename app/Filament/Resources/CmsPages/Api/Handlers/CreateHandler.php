<?php

namespace App\Filament\Resources\CmsPages\Api\Handlers;

use App\Filament\Resources\CmsPageResource;
use App\Filament\Resources\CmsPages\Api\Requests\CreateCmsPageRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = CmsPageResource::class;

    protected static string $permission = 'Create:CmsPage';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create CmsPage
     *
     * @return JsonResponse
     */
    public function handler(CreateCmsPageRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
