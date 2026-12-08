<?php

namespace App\Filament\Resources\ExpenseCategories\Api\Handlers;

use App\Filament\Resources\ExpenseCategories\Api\Requests\CreateExpenseCategoryRequest;
use App\Filament\Resources\ExpenseCategoryResource;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = ExpenseCategoryResource::class;

    protected static string $permission = 'Create:ExpenseCategory';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create ExpenseCategory
     *
     * @return JsonResponse
     */
    public function handler(CreateExpenseCategoryRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
