<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeDayPunchesRequest extends FormRequest
{
    /**
     * Only users who can edit attendances see the day detail with its history.
     */
    public function authorize(): bool
    {
        return $this->user()->can('edit-attendances');
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return [
            'date.required' => 'La fecha es obligatoria.',
            'date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
        ];
    }
}
