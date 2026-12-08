<?php

namespace App\Filament\Resources\PaymentGatewayLogs\Api\Handlers;

use App\Filament\Resources\PaymentGatewayLogResource;
use App\Filament\Resources\PaymentGatewayLogs\Api\Requests\UpdatePaymentGatewayLogRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class UpdateHandler extends Handlers
{
    public static ?string $uri = '/{id}';

    public static ?string $resource = PaymentGatewayLogResource::class;

    protected static string $permission = 'Update:PaymentGatewayLog';

    public static function getMethod()
    {
        return Handlers::PUT;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Update PaymentGatewayLog
     *
     * @return JsonResponse
     */
    public function handler(UpdatePaymentGatewayLogRequest $request)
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
