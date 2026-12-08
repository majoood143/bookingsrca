<?php

namespace App\Filament\Resources\CmsRedirects\Api\Handlers;

use App\Filament\Resources\CmsRedirectResource;
use App\Filament\Resources\CmsRedirects\Api\Requests\CreateCmsRedirectRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = CmsRedirectResource::class;

    protected static string $permission = 'Create:CmsRedirect';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create CmsRedirect
     *
     * @return JsonResponse
     */
    public function handler(CreateCmsRedirectRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
