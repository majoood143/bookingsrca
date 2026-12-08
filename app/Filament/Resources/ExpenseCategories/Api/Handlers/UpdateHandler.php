<?php

namespace App\Filament\Resources\ExpenseCategories\Api\Handlers;

use App\Filament\Resources\ExpenseCategories\Api\Requests\UpdateExpenseCategoryRequest;
use App\Filament\Resources\ExpenseCategoryResource;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = ExpenseCategoryResource::class;

    protected static string $permission = 'Update:ExpenseCategory';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update ExpenseCategory
     *
     * @return JsonResponse
     */
    public function handler(UpdateExpenseCategoryRequest $request)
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
