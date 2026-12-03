<?php

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AttendancePunchQueryRequest extends FormRequest
{
    /** Maximum number of days (inclusive) in one query */
    public const MAX_RANGE_DAYS = 31;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Validation rules for the punches query by date range.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ];
    }

    /**
     * Limits the range length once both dates are valid.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->hasAny(['start', 'end'])) {
                    return;
                }

                $start = Carbon::createFromFormat('Y-m-d', $this->input('start'))->startOfDay();
                $end = Carbon::createFromFormat('Y-m-d', $this->input('end'))->startOfDay();

                if ($start->diffInDays($end) + 1 > self::MAX_RANGE_DAYS) {
                    $validator->errors()->add('end', 'El rango no puede ser mayor a '.self::MAX_RANGE_DAYS.' días.');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'start.required' => 'La fecha de inicio es obligatoria.',
            'start.date_format' => 'La fecha de inicio debe tener el formato AAAA-MM-DD.',
            'end.required' => 'La fecha de fin es obligatoria.',
            'end.date_format' => 'La fecha de fin debe tener el formato AAAA-MM-DD.',
            'end.after_or_equal' => 'La fecha de fin debe ser igual o posterior a la fecha de inicio.',
            'department_id.integer' => 'El departamento no es válido.',
            'department_id.exists' => 'El departamento seleccionado no existe.',
        ];
    }
}
