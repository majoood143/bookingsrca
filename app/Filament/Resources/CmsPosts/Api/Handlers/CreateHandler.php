<?php

namespace App\Filament\Resources\CmsPosts\Api\Handlers;

use App\Filament\Resources\CmsPostResource;
use App\Filament\Resources\CmsPosts\Api\Requests\CreateCmsPostRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = CmsPostResource::class;

    protected static string $permission = 'Create:CmsPost';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create CmsPost
     *
     * @return JsonResponse
     */
    public function handler(CreateCmsPostRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
