<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;
use App\Models\User;

class StoreEmployeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normaliza el username antes de validar (mismo criterio que el login):
     * sin espacios en los extremos y siempre en minúsculas.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('username'))) {
            $this->merge([
                'username' => mb_strtolower(trim($this->input('username'))),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ci' => [
                'required',
                'numeric',   
                Rule::unique('employees', 'ci')->ignore($this->route('employee')),
            ],
            'num_employee' => [
                'required',
                'numeric',   
                Rule::unique('employees', 'num_employee')->ignore($this->route('employee')),
            ],
           'first_name' => [
                'required',
                'string',
            ],
            'second_name' => [
                'nullable',
                'string',
            ],
            'last_name' => [
                'string',
            ],
            'second_last_name' => [
                'nullable',
                'string',
            ],
            'birthdate' => [
                'nullable',
                'date',
                'string',
            ],
            'place_of_birth' => [
                'nullable',
                'string',
            ],
            'nationality' => [
                'required',
                'string',
            ],
            'sex' => [
                'required',
                'string',
            ],
            'marital_status' => [
                'string',
            ],
            'blood_type' => [
                'nullable',
                'string',
            ],
            'email' => [
                'email',
                'nullable',
                'string',
                Rule::unique('employees', 'email')->ignore($this->route('employee')),
            ],
            
            'mobile_phone' => [
                'required',
                'string',
                'size:11',
                'regex:/^\d+$/' // Solo números (0-9)
            ],

            'home_phone' => [
                'nullable',
                'string',
                'size:11',
                'regex:/^\d+$/'
            ],

            'address' => [
                'nullable',
                'string',
            ],

            'city_address' => [
                'nullable',
                'string',
            ],

            'hire_date' => [
                'required',
                'date',
            ],

            'department_id' => [
                'required',
                'integer',
                'exists:departments,id',
            ],

            'sub_department.id' => [
                'nullable',
                'integer',
                'exists:sub_departments,id',
            ],

            'position_id' => [
                'required',
                'integer',
                'exists:positions,id',
            ],


            'username' => [
                'nullable',
                'string',
                'max:20',
                // Solo letras (incluye acentos/ñ), números, punto, guion y guion bajo.
                'regex:/^[\p{L}\p{N}._-]+$/u',
                'required_if:use_meru_link,true',
                // Unicidad sin distinguir mayúsculas/minúsculas: quien registra
                // "admin" es dueño de "Admin", "ADMIN", "aDmin", etc.
                function (string $attribute, mixed $value, \Closure $fail) {
                    $username = mb_strtolower(trim((string) $value));

                    if ($username === '') {
                        return;
                    }

                    $query = User::whereRaw('LOWER(username) = ?', [$username]);

                    // Al editar, excluir el usuario actual (no choca consigo mismo)
                    $currentUserId = $this->route('employee')?->user_id;

                    if ($currentUserId) {
                        $query->where('id', '!=', $currentUserId);
                    }

                    if ($query->exists()) {
                        $fail('El nombre de usuario ya está en uso.');
                    }
                },
            ],

            'password' => [
                'nullable',
                'string',
                // Solo es requerido al crear; al editar es opcional
                $this->route('employee') ? 'nullable' : 'required_if:use_meru_link,true',
                'min:7',
                'max:20',
            ],

            'change_pass_next_login' => [
                'nullable',
                'boolean',
            ],

            'status' => [
                'required',
                'boolean'
            ],

            'use_meru_link' => [
                'boolean'
            ],

            'use_hid_card' => [
                'boolean'
            ],

            'use_locker' => [
                'boolean'
            ],

            'use_transport' => [
                'boolean'
            ],

            'contacts' => [
                'nullable',
                'array',
                'max:5',
            ],
            'contacts.*.name' => [
                'required_with:contacts',
                'string',
                'max:20',
            ],
            'contacts.*.last_name' => [
                'required_with:contacts',
                'string',
                'max:20',
            ],
            'contacts.*.relationship' => [
                'required_with:contacts',
                'string',
            ],
            'contacts.*.phone' => [
                'required_with:contacts',
                'string',
                'regex:/^\d{11}$/',
            ],
            'contacts.*.address' => [
                'required_with:contacts',
                'string',
            ],

            'bank_information' => [
                'nullable',
                'array',
                'max:2',
            ],
            'bank_information.*.bank_name' => [
                'required_with:bank_information',
                'string',
                'max:50',
            ],
            'bank_information.*.account_number' => [
                'required_with:bank_information',
                'string',
                'regex:/^\d+$/',
                'max:20',
            ],
            'bank_information.*.mobile_pay_number' => [
                'nullable',
                'string',
                'regex:/^\d{11}$/',
            ],

            'assign_id' => [
                'nullable',
                'integer',
                'exists:assigns,id',
            ],
            'role_id' => [
                'required_if:use_meru_link,true',
                'nullable',
                'integer',
                'exists:roles,id',
            ],
            'permissions' => [
                'required_if:use_meru_link,true',
                'array',
            ],
            'permissions.*' => [
                'string',
            ],
            'departments' => [
                'required_if:use_meru_link,true',
                'array',
            ],
            'departments.*' => [
                'integer',
                'exists:departments,id',
            ],
            'retire_date' => [
                'nullable',
                'date',
            ],
        ];
    }

    public function attributes(): array
    {
        return [
            'ci' => 'cédula de identidad',
            'num_employee' => 'número de empleado',
            'first_name' => 'primer nombre',
            'second_name' => 'segundo nombre',
            'last_name' => 'primer apellido',
            'second_last_name' => 'segundo apellido',
            'birthdate' => 'fecha de cumpleaños',
            'place_of_birth' => 'lugar de nacimiento',
            'nationality' => 'nacionalidad',
            'sex' => 'sexo',
            'marital_status' => 'estado civil',
            'blood_type' => 'tipo de sangre',
            'email' => 'correo electrónico',
            'mobile_phone' => 'teléfono móvil',
            'home_phone' => 'teléfono fijo',
            'address' => 'dirección',
            'city_address' => 'ciudad de residencia',
            'hire_date' => 'fecha de ingreso',
            'department_id' => 'departamento',
            'sub_department.id' => 'subdepartamento',
            'position_id' => 'cargo',
            'username' => 'nombre de usuario',
            'password' => 'contraseña',
            'change_pass_next_login' => 'cambiar contraseña en el próximo inicio de sesión',
            'status' => 'estado del empleado',
            'use_meru_link' => 'usa Merulink',
            'use_hid_card' => 'usa tarjeta HID',
            'use_locker' => 'usa locker',
            'use_transport' => 'usa transporte',
            'contacts' => 'contactos de emergencia',
            'contacts.*.name' => 'nombre del contacto',
            'contacts.*.last_name' => 'apellido del contacto',
            'contacts.*.relationship' => 'parentesco del contacto',
            'contacts.*.phone' => 'teléfono del contacto',
            'contacts.*.address' => 'dirección del contacto',
            'bank_information' => 'información bancaria',
            'bank_information.*.bank_name' => 'banco',
            'bank_information.*.account_number' => 'número de cuenta',
            'bank_information.*.mobile_pay_number' => 'número de pago móvil',
            'assign_id' => 'id de asignación de locker',
            'role_id' => 'rol de usuario',
            'permissions' => 'permisos de usuario',
            'departments' => 'departamentos',
            'retire_date' => 'fecha de retiro',
        ];
    }

    public function messages(): array
    {
        return [
            'ci.required'         => 'La cédula es obligatoria.',    
            'ci.numeric' => 'La cédula debe contener solo números, sin puntos ni guiones.',
            'ci.unique'           => 'La cédula ingresada ya está en uso.',
            'num_employee.required'       => 'El número de empleado es obligatorio.',
            'num_employee.numeric'           => 'El número de trabajador debe ser un valor numérico.',
            'num_employee.unique'       => 'El número de empleado ya está en uso.',
            'first_name.required' => 'El primer nombre es obligatorio.',
            'first_name.string'   => 'El nombre debe ser una cadena de caracteres válida.',
            'last_name.required' => 'El segundo nombre es obligatorio.',
            'last_name.string'   => 'El segundo nombre debe ser una cadena de caracteres válida.',
            
            'hire_date.required' => 'La fecha de ingreso es requerida',
            'email'           => 'El email ingresado ya está en uso.',
            'blood_type.string'   => 'El tipo de sangre debe ser una cadena de caracteres válida.',

            'department_id.required' => 'El departamento es requerido',

            'position_id.required' => 'El cargo es requerido',
            'mobile_phone.required' => 'El número de teléfono móvil es obligatorio.',
            'mobile_phone.regex' => 'El formato del teléfono móvil debe ser 04XX-XXXXXXX (incluyendo el guion).',
            'home_phone.regex' => 'El teléfono de habitación debe tener el formato 0286-XXXXXXX.',
            'assign_id.exists' => 'El locker seleccionado no tiene registro de emparejamiento',
            'username.required_if' => 'El nombre de usuario es requerido cuando se activa la opción Usa MeruLink.',
            'username.unique' => 'El nombre de usuario ya está en uso.',
            'username.max' => 'El nombre de usuario debe tener máximo 20 caracteres.',
            'username.regex' => 'El nombre de usuario solo admite letras, números, punto, guion y guion bajo.',
            'password.required_if' => 'La contraseña es requerida cuando se activa la opción Usa MeruLink.',
            'password.min' => 'La contraseña debe tener al menos 7 caracteres.',
            'password.max' => 'La contraseña debe tener máximo 20 caracteres.',
        ];
    }
}
