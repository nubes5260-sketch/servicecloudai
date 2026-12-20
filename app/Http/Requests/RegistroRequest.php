<?php

namespace App\Http\Requests;

use App\Enums\CicloFacturacion;
use App\Support\CatalogoPlanes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Alta pública: organización + administrador + prueba gratuita del plan elegido. */
class RegistroRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => Str::lower(trim((string) $this->input('email'))),
            'ruc' => preg_replace('/\D/', '', (string) $this->input('ruc')) ?: null,
            'plan' => CatalogoPlanes::nombreDesdeClave($this->input('plan')) ?? $this->input('plan'),
        ]);
    }

    public function rules(): array
    {
        return [
            'plan' => ['required', Rule::in(array_keys(CatalogoPlanes::PLANES))],
            'ciclo' => ['required', Rule::enum(CicloFacturacion::class)],
            'razon_social' => ['required', 'string', 'max:180'],
            'ruc' => ['nullable', 'digits:11', Rule::unique('organizaciones', 'ruc')],
            'sector' => ['nullable', 'string', 'max:100'],
            'nombre' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:180', Rule::unique('usuarios', 'email')],
            'telefono' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'terminos' => ['accepted'],
        ];
    }

    public function attributes(): array
    {
        return [
            'razon_social' => 'empresa', 'ruc' => 'RUC', 'nombre' => 'nombre completo', 'email' => 'correo',
            'telefono' => 'teléfono', 'password' => 'contraseña', 'terminos' => 'términos y condiciones', 'ciclo' => 'ciclo de pago',
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'Ya existe una cuenta con este correo. Inicia sesión.',
            'ruc.unique' => 'Esta empresa ya está registrada en ServiceCloud AI.',
            'terminos.accepted' => 'Debes aceptar los términos y condiciones.',
        ];
    }
}
