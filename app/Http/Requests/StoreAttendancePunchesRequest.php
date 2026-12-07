<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAttendancePunchesRequest extends FormRequest
{
    /**
     * El dispositivo ya fue autenticado por el middleware biometric.device.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El servicio de sincronización puede enviar el ID de usuario del dispositivo
     * como número; se normaliza a texto para validar, deduplicar y vincular igual.
     */
    protected function prepareForValidation(): void
    {
        $punches = $this->input('punches');

        if (! is_array($punches)) {
            return;
        }

        $this->merge([
            'punches' => array_map(function ($punch) {
                if (is_array($punch) && is_int($punch['device_user_id'] ?? null)) {
                    $punch['device_user_id'] = (string) $punch['device_user_id'];
                }

                return $punch;
            }, $punches),
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'punches' => ['required', 'array', 'min:1', 'max:1000'],
            'punches.*.device_user_id' => ['required', 'string', 'max:50'],
            // ISO 8601 sin zona horaria (hora local del dispositivo); se acepta también el separador espacio
            'punches.*.punched_at' => ['required', 'date_format:Y-m-d\TH:i:s,Y-m-d H:i:s'],
            'punches.*.verify_method' => ['nullable', 'string', 'max:30'],
            'punches.*.record_type' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ];
    }

    public function messages(): array
    {
        return [
            'punches.required' => 'El lote de marcaciones es obligatorio.',
            'punches.array' => 'El lote de marcaciones no es válido.',
            'punches.min' => 'El lote debe contener al menos una marcación.',
            'punches.max' => 'El lote no puede contener más de :max marcaciones.',
            'punches.*.device_user_id.required' => 'El ID de usuario del dispositivo es obligatorio.',
            'punches.*.device_user_id.string' => 'El ID de usuario del dispositivo no es válido.',
            'punches.*.device_user_id.max' => 'El ID de usuario del dispositivo no puede superar :max caracteres.',
            'punches.*.punched_at.required' => 'La fecha y hora de la marcación es obligatoria.',
            'punches.*.punched_at.date_format' => 'La fecha y hora de la marcación debe tener el formato ISO 8601 AAAA-MM-DDTHH:MM:SS.',
            'punches.*.verify_method.string' => 'El método de verificación no es válido.',
            'punches.*.verify_method.max' => 'El método de verificación no puede superar :max caracteres.',
            'punches.*.record_type.integer' => 'El tipo de registro debe ser un número entero.',
            'punches.*.record_type.min' => 'El tipo de registro no es válido.',
            'punches.*.record_type.max' => 'El tipo de registro no es válido.',
        ];
    }
}
