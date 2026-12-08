<?php

namespace App\Filament\Resources\PaymentGatewayLogs\Api\Handlers;

use App\Filament\Resources\PaymentGatewayLogResource;
use App\Filament\Resources\PaymentGatewayLogs\Api\Requests\CreatePaymentGatewayLogRequest;
use Illuminate\Http\JsonResponse;
use Rupadana\ApiService\Http\Handlers;

class CreateHandler extends Handlers
{
    public static ?string $uri = '/';

    public static ?string $resource = PaymentGatewayLogResource::class;

    protected static string $permission = 'Create:PaymentGatewayLog';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Create PaymentGatewayLog
     *
     * @return JsonResponse
     */
    public function handler(CreatePaymentGatewayLogRequest $request)
    {
        $model = new (static::getModel());

        $model->fill($request->validated());

        $model->save();

        return static::sendSuccessResponse($model, 'Successfully Create Resource');
    }
}
