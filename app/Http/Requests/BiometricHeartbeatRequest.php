<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BiometricHeartbeatRequest extends FormRequest
{
    /**
     * The device was already authenticated by the biometric.device middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Whether the worker can currently reach the biometric device (informational)
            'device_connected' => ['required', 'boolean'],
            // True when a full download from the device finished since the previous heartbeat
            'sync_completed' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'device_connected.required' => 'El estado de conexión con el dispositivo es obligatorio.',
            'device_connected.boolean' => 'El estado de conexión con el dispositivo debe ser verdadero o falso.',
            'sync_completed.required' => 'El indicador de sincronización completada es obligatorio.',
            'sync_completed.boolean' => 'El indicador de sincronización completada debe ser verdadero o falso.',
        ];
    }
}
