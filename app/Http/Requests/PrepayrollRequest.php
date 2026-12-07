<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PrepayrollRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación de la consulta de prenómina semanal.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'date.required' => 'La fecha es obligatoria.',
            'date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'department_id.integer' => 'El departamento no es válido.',
            'department_id.exists' => 'El departamento seleccionado no existe.',
        ];
    }
}
