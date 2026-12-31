<?php

namespace App\Filament\Resources\Bookings\Api\Requests;

use App\Models\BookingSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Integrations send who and what; prices, status and stock are decided by StaffBookingService.
class CreateBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'event_id' => 'required|integer|exists:events,id',
            'time_slot_id' => 'required_without:time_slot_ids|integer',
            // Time-rental events: the back-to-back slots booked, one booker in attendees.
            'time_slot_ids' => 'nullable|array|min:1|max:48',
            'time_slot_ids.*' => 'integer',
            'event_date' => 'required|date_format:Y-m-d',
            'attendees' => 'required|array|min:1|max:100',
            'attendees.*.ticket_type_id' => 'required_without:time_slot_ids|nullable|integer',
            // A rental always needs its booker's name, as on the booking page.
            'attendees.*.first_name' => [BookingSetting::get('show_first_name', true) || $this->has('time_slot_ids') ? 'required' : 'nullable', 'string', 'max:255'],
            'attendees.*.last_name' => [BookingSetting::get('show_last_name', true) || $this->has('time_slot_ids') ? 'required' : 'nullable', 'string', 'max:255'],
            'attendees.*.email' => 'nullable|email|max:255',
            'attendees.*.phone' => 'nullable|string|max:30',
            'attendees.*.date_of_birth' => 'nullable|date_format:Y-m-d|before:today',
            'attendees.*.gender' => ['nullable', Rule::in(array_keys(__('booking.options.gender')))],
            'attendees.*.nationality' => ['nullable', Rule::in(array_keys(__('booking.options.nationality')))],
            'attendees.*.identity_number' => 'nullable|string|max:50',
            'attendees.*.passport_number' => 'nullable|string|max:50',
            'attendees.*.extra_service_ids' => 'nullable|array',
            'attendees.*.extra_service_ids.*' => 'integer',
            'payment' => 'nullable|array',
            'payment.method' => ['nullable', Rule::in(array_keys(__('booking.payments.methods')))],
            'payment.amount' => 'nullable|numeric|min:0',
            'payment.reference' => 'nullable|string|max:255',
            'payment.notes' => 'nullable|string|max:1000',
        ];
    }
}
