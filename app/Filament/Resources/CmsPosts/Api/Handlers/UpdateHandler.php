<?php

namespace App\Filament\Resources\CmsPosts\Api\Handlers;

use App\Filament\Resources\CmsPostResource;
use App\Filament\Resources\CmsPosts\Api\Requests\UpdateCmsPostRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = CmsPostResource::class;

    protected static string $permission = 'Update:CmsPost';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update CmsPost
     *
     * @return JsonResponse
     */
    public function handler(UpdateCmsPostRequest $request)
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
