<?php

namespace App\Filament\Resources\CmsTags\Api\Handlers;

use App\Filament\Resources\CmsTagResource;
use App\Filament\Resources\CmsTags\Api\Requests\CreateCmsTagRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = CmsTagResource::class;

    protected static string $permission = 'Create:CmsTag';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create CmsTag
     *
     * @return JsonResponse
     */
    public function handler(CreateCmsTagRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
