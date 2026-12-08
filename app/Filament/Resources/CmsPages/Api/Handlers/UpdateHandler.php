<?php

namespace App\Filament\Resources\CmsPages\Api\Handlers;

use App\Filament\Resources\CmsPageResource;
use App\Filament\Resources\CmsPages\Api\Requests\UpdateCmsPageRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = CmsPageResource::class;

    protected static string $permission = 'Update:CmsPage';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update CmsPage
     *
     * @return JsonResponse
     */
    public function handler(UpdateCmsPageRequest $request)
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
