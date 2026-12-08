<?php

namespace App\Filament\Resources\Expenses\Api\Handlers;

use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\Expenses\Api\Requests\CreateExpenseRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = ExpenseResource::class;

    protected static string $permission = 'Create:Expense';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create Expense
     *
     * @return JsonResponse
     */
    public function handler(CreateExpenseRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
