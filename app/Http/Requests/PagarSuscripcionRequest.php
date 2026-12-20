<?php

namespace App\Http\Requests;

use App\Enums\CicloFacturacion;
use App\Services\SuscripcionService;
use App\Support\CatalogoPlanes;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Checkout simulado. Se valida como una pasarela real (Luhn, vencimiento, CVV), pero el número
 * completo y el CVV nunca se guardan: solo la marca y los 4 últimos dígitos.
 */
class PagarSuscripcionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('gestionar-suscripcion');
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'numero' => preg_replace('/\D/', '', (string) $this->input('numero')),
            'plan' => CatalogoPlanes::nombreDesdeClave($this->input('plan')) ?? $this->input('plan'),
        ]);
    }

    public function rules(): array
    {
        return [
            'plan' => ['required', Rule::in(array_keys(CatalogoPlanes::PLANES))],
            'ciclo' => ['required', Rule::enum(CicloFacturacion::class)],
            'titular' => ['required', 'string', 'max:120'],
            'numero' => ['required', 'digits_between:13,19', function (string $atributo, mixed $valor, Closure $fallo) {
                if (! SuscripcionService::numeroValido((string) $valor)) {
                    $fallo('El número de tarjeta no es válido.');
                }
            }],
            'vencimiento' => ['required', 'regex:/^(0[1-9]|1[0-2])\/\d{2}$/', function (string $atributo, mixed $valor, Closure $fallo) {
                [$mes, $anio] = array_map('intval', explode('/', (string) $valor));
                if (now()->startOfMonth()->gt(now()->setDate(2000 + $anio, $mes, 1)->startOfMonth())) {
                    $fallo('La tarjeta está vencida.');
                }
            }],
            'cvv' => ['required', 'digits_between:3,4'],
        ];
    }

    public function attributes(): array
    {
        return ['titular' => 'titular de la tarjeta', 'numero' => 'número de tarjeta', 'vencimiento' => 'vencimiento', 'cvv' => 'CVV', 'ciclo' => 'ciclo de pago'];
    }

    public function messages(): array
    {
        return ['vencimiento.regex' => 'Usa el formato MM/AA.'];
    }
}
