<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BatchBankingEventRequest extends FormRequest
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
            'year'             => 'required|integer|min:2000|max:2100',
            'category_key'     => 'required|string|exists:event_categories,key',
            'events'           => 'present|array',
            'events.*.title'   => 'required|string',
            'events.*.start'   => 'required|date',
            'events.*.end'     => 'nullable|date',
            'events.*.all_day' => 'nullable|boolean',
            'events.*.extended_props' => 'nullable|array',
            'events.*.extended_props.status' => ['nullable', 'string', 'in:Creado'],
            'events.*.extended_props.description' => ['nullable', 'string'],
        ];
    }

    public function attributes(): array
    {
        return [
            'year' => 'año',
            'category_key' => 'categoría',
            'events' => 'lunes bancarios',
            'events.*.title' => 'título del evento',
            'events.*.start' => 'fecha',
            'events.*.extended_props.status' => 'estatus del evento',
            'events.*.extended_props.description' => 'descripción del evento',
        ];
    }
}
