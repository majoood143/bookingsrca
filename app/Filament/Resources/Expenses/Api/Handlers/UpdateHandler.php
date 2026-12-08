<?php

namespace App\Filament\Resources\Expenses\Api\Handlers;

use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\Expenses\Api\Requests\UpdateExpenseRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = ExpenseResource::class;

    protected static string $permission = 'Update:Expense';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update Expense
     *
     * @return JsonResponse
     */
    public function handler(UpdateExpenseRequest $request)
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
