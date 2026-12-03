<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreDecreedHolidayRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return $this->user()->can('edit-attendances');
    }

    /**
     * Reglas de validación del día no laborable decretado.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'unique:decreed_holidays,date'],
            'title' => ['required', 'string', 'max:150'],
        ];
    }

    public function messages(): array
    {
        return [
            'date.required' => 'La fecha es obligatoria.',
            'date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'date.unique' => 'Ya existe un día decretado en esa fecha.',
            'title.required' => 'El motivo es obligatorio.',
            'title.string' => 'El motivo no es válido.',
            'title.max' => 'El motivo no puede superar los 150 caracteres.',
        ];
    }
}
