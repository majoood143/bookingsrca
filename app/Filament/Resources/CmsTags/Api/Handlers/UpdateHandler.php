<?php

namespace App\Filament\Resources\CmsTags\Api\Handlers;

use App\Filament\Resources\CmsTagResource;
use App\Filament\Resources\CmsTags\Api\Requests\UpdateCmsTagRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = CmsTagResource::class;

    protected static string $permission = 'Update:CmsTag';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update CmsTag
     *
     * @return JsonResponse
     */
    public function handler(UpdateCmsTagRequest $request)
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
