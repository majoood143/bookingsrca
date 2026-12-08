<?php

namespace App\Filament\Resources\BookingSettings\Api\Transformers;

use App\Models\BookingSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BookingSetting $resource
 */
class BookingSettingTransformer extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $data = $this->resource->toArray();

        if (BookingSetting::isSecretKey((string) $this->resource->key) && filled($data['value'] ?? null)) {
            $data['value'] = '********';
        }

        return $data;
    }
}
