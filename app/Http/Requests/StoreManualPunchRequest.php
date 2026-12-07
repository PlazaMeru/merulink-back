<?php

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class StoreManualPunchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create-attendances');
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'punched_at' => ['required', 'date_format:Y-m-d H:i:s', 'before_or_equal:'.$this->hotelNow()],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_id.required' => 'El empleado es obligatorio.',
            'employee_id.integer' => 'El empleado no es válido.',
            'employee_id.exists' => 'El empleado seleccionado no existe.',
            'punched_at.required' => 'La fecha y hora del marcaje es obligatoria.',
            'punched_at.date_format' => 'La fecha y hora del marcaje debe tener el formato AAAA-MM-DD HH:MM:SS.',
            'punched_at.before_or_equal' => 'La fecha y hora del marcaje no puede estar en el futuro.',
            'reason.required' => 'El motivo es obligatorio.',
            'reason.string' => 'El motivo debe ser un texto.',
            'reason.min' => 'El motivo debe tener al menos 5 caracteres.',
            'reason.max' => 'El motivo no puede superar los 255 caracteres.',
        ];
    }

    // Punches are hotel local time while the app runs in UTC, so "not in the future" is checked in local time
    private function hotelNow(): string
    {
        return Carbon::now(config('attendance.timezone'))->toDateTimeString();
    }
}
