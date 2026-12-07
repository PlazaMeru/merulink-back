<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AttendanceEmployeesRequest extends FormRequest
{
    /**
     * The light employee list feeds the Modificar screen, so it needs the same permission.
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
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'department_id.integer' => 'El departamento no es válido.',
            'department_id.exists' => 'El departamento seleccionado no existe.',
        ];
    }
}
