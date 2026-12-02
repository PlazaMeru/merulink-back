<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreEventTemplateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [     
            'name'                            => ['required', 'string', 'max:100'],
            'title'                           => ['required', 'string', 'max:100'],
            'location_id'                     => ['nullable', 'integer', 'exists:locations,id'],
            'extended_props'                  => ['nullable', 'array'],
            'extended_props.status'           => ['nullable', 'string', 'in:Creado,Tentativo,Confirmado'],
            'extended_props.event_type'       => ['nullable', 'string', 'in:paid,courtesy'],
            'extended_props.description'      => ['nullable', 'string'],
            'extended_props.comments'         => ['nullable', 'string'],
            'extended_props.create_alert'     => ['nullable', 'boolean'],
            'extended_props.coloring_day'     => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'      => 'El nombre de la plantilla es obligatorio.',
            'name.max'           => 'El nombre de la plantilla debe tener máximo 100 caracteres.',
            'title.required'     => 'El título del evento es obligatorio.',
            'title.max'          => 'El título del evento debe tener máximo 100 caracteres.',
            'location_id.exists' => 'La ubicación seleccionada no existe.',
        ];

    }
}
