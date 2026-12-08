<?php

namespace App\Filament\Resources\Bookings\Api\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// One change per request: a status move or a reschedule, each through its Booking method.
class UpdateBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'required_without:time_slot_id|prohibits:time_slot_id|in:confirmed,cancelled,refunded',
            'time_slot_id' => 'required_without:status|integer',
            'notify' => 'nullable|boolean',
            'refund_reason' => 'nullable|string|max:1000',
            'payment' => 'nullable|array',
            'payment.method' => ['nullable', Rule::in(array_keys(__('booking.payments.methods')))],
            'payment.amount' => 'nullable|numeric|min:0',
            'payment.reference' => 'nullable|string|max:255',
            'payment.notes' => 'nullable|string|max:1000',
        ];
    }
}
