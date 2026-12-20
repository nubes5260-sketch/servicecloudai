<?php

namespace App\Services;

use App\Enums\CicloFacturacion;
use App\Enums\EstadoOrganizacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoSuscripcion;
use App\Models\Organizacion;
use App\Models\Pago;
use App\Models\PlanSaas;
use App\Models\Suscripcion;
use App\Support\CatalogoPlanes;
use App\Support\Codigos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de vida de la suscripción: prueba gratuita, pago (simulado), cambio de plan con
 * prorrateo, renovación automática y vencimiento.
 *
 * El cobro es una SIMULACIÓN para el proyecto del curso: no se conecta a ninguna pasarela ni se
 * guarda el número de tarjeta (solo la marca y los 4 últimos dígitos). La tarjeta 4000 0000 0000 0002
 * se rechaza siempre para poder demostrar un pago fallido.
 */
class SuscripcionService
{
    public const TARJETA_RECHAZADA = '4000000000000002';

    public function iniciarPrueba(Organizacion $organizacion, PlanSaas $plan, CicloFacturacion $ciclo): Suscripcion
    {
        return Suscripcion::create([
            'organizacion_id' => $organizacion->id,
            'plan_id' => $plan->id,
            'estado' => EstadoSuscripcion::Prueba,
            'ciclo' => $ciclo,
            'precio' => CatalogoPlanes::precio($plan->nombre, $ciclo->value),
            'prueba_hasta' => now()->addDays(CatalogoPlanes::DIAS_PRUEBA),
        ]);
    }

    /**
     * Resumen del cobro antes de pagar: precio del ciclo, crédito por el tiempo no usado del
     * período pagado vigente (si cambia de plan o ciclo) e IGV.
     *
     * @return array{plan: PlanSaas, ciclo: CicloFacturacion, precio: float, credito: float, dias_extra: int, subtotal: float, igv: float, total: float, inicio: CarbonImmutable, fin: CarbonImmutable, extension: bool}
     */
    public function cotizar(?Suscripcion $actual, PlanSaas $plan, CicloFacturacion $ciclo): array
    {
        $ahora = CarbonImmutable::now();
        $precio = CatalogoPlanes::precio($plan->nombre, $ciclo->value);
        $vigentePagada = $actual && in_array($actual->estado, [EstadoSuscripcion::Activa, EstadoSuscripcion::Cancelada], true)
            && $actual->periodo_fin?->isFuture() && $actual->periodo_inicio;

        // Mismo plan y ciclo con período vigente: el nuevo período se suma al final (renovación anticipada)
        $extension = $vigentePagada && $actual->plan_id === $plan->id && $actual->ciclo === $ciclo;
        $credito = 0.0;
        if ($vigentePagada && ! $extension) {
            $total = $actual->periodo_inicio->diffInSeconds($actual->periodo_fin);
            $restante = $ahora->diffInSeconds($actual->periodo_fin);
            $credito = round((float) $actual->precio * ($total > 0 ? $restante / $total : 0), 2);
        }

        $inicio = $extension ? CarbonImmutable::parse($actual->periodo_fin) : $ahora;
        $fin = $inicio->addMonths($ciclo->meses());
        $subtotal = max(0, $precio - $credito);

        // Si el crédito supera el precio (bajar de Enterprise anual a un plan menor), el saldo no
        // se pierde: se convierte en días adicionales del nuevo período.
        $diasExtra = 0;
        if ($credito > $precio && $precio > 0) {
            $diasExtra = (int) floor(($credito - $precio) / ($precio / max(1, $inicio->diffInDays($fin))));
            $fin = $fin->addDays($diasExtra);
        }

        return ['plan' => $plan, 'ciclo' => $ciclo, 'precio' => $precio, 'credito' => min($credito, $precio), 'dias_extra' => $diasExtra,
            'extension' => $extension, 'inicio' => $inicio, 'fin' => $fin] + CatalogoPlanes::importes($subtotal);
    }

    /**
     * Cobra el plan elegido. Devuelve el pago (aprobado o rechazado). Si se aprueba, la suscripción
     * queda activa con el nuevo período y la organización pasa de "En evaluación" a "Activa".
     */
    public function pagar(Organizacion $organizacion, PlanSaas $plan, CicloFacturacion $ciclo, string $numeroTarjeta): Pago
    {
        $numero = preg_replace('/\D/', '', $numeroTarjeta);

        return DB::transaction(function () use ($organizacion, $plan, $ciclo, $numero) {
            $suscripcion = Suscripcion::sinFiltroOrganizacion()->where('organizacion_id', $organizacion->id)->lockForUpdate()->first()
                ?? $this->iniciarPrueba($organizacion, $plan, $ciclo);
            $cotizacion = $this->cotizar($suscripcion, $plan, $ciclo);
            $aprobado = $numero !== self::TARJETA_RECHAZADA;

            $pago = Pago::create([
                'codigo' => Codigos::siguiente(Pago::class, 'PAG', 6),
                'organizacion_id' => $organizacion->id,
                'suscripcion_id' => $suscripcion->id,
                'plan_id' => $plan->id,
                'ciclo' => $ciclo,
                'subtotal' => $cotizacion['subtotal'],
                'igv' => $cotizacion['igv'],
                'total' => $cotizacion['total'],
                'tarjeta_marca' => self::marca($numero),
                'tarjeta_ultimos4' => substr($numero, -4),
                'estado' => $aprobado ? EstadoPago::Aprobado : EstadoPago::Rechazado,
                'motivo_rechazo' => $aprobado ? null : 'Fondos insuficientes (tarjeta de prueba para pagos rechazados).',
                'periodo_inicio' => $aprobado ? $cotizacion['inicio'] : null,
                'periodo_fin' => $aprobado ? $cotizacion['fin'] : null,
                'pagado_en' => $aprobado ? now() : null,
            ]);

            if ($aprobado) {
                $suscripcion->update([
                    'plan_id' => $plan->id,
                    'estado' => EstadoSuscripcion::Activa,
                    'ciclo' => $ciclo,
                    'precio' => $cotizacion['precio'],
                    'periodo_inicio' => $cotizacion['extension'] ? $suscripcion->periodo_inicio : $cotizacion['inicio'],
                    'periodo_fin' => $cotizacion['fin'],
                    'renovacion_automatica' => true,
                    'tarjeta_marca' => $pago->tarjeta_marca,
                    'tarjeta_ultimos4' => $pago->tarjeta_ultimos4,
                    'cancelada_en' => null,
                ]);
                $organizacion->forceFill([
                    'plan_id' => $plan->id,
                    'estado' => $organizacion->estado === EstadoOrganizacion::Evaluacion ? EstadoOrganizacion::Activa : $organizacion->estado,
                ])->save();
            }

            return $pago;
        });
    }

    /** Cancela la renovación: el plan sigue activo hasta el fin del período pagado. */
    public function cancelarRenovacion(Suscripcion $suscripcion): void
    {
        $suscripcion->update(['estado' => EstadoSuscripcion::Cancelada, 'renovacion_automatica' => false, 'cancelada_en' => now()]);
    }

    public function reanudarRenovacion(Suscripcion $suscripcion): void
    {
        $suscripcion->update(['estado' => EstadoSuscripcion::Activa, 'renovacion_automatica' => true, 'cancelada_en' => null]);
    }

    /**
     * Tarea diaria (suscripciones:revisar): vence las pruebas terminadas y los períodos sin
     * renovación; renueva (cobro simulado con la tarjeta guardada) los que tienen renovación automática.
     *
     * @return array{pruebas_vencidas: int, renovadas: int, vencidas: int}
     */
    public function revisarVencimientos(): array
    {
        $resultado = ['pruebas_vencidas' => 0, 'renovadas' => 0, 'vencidas' => 0];

        $resultado['pruebas_vencidas'] = Suscripcion::sinFiltroOrganizacion()
            ->where('estado', EstadoSuscripcion::Prueba)->where('prueba_hasta', '<=', now())
            ->update(['estado' => EstadoSuscripcion::Vencida, 'actualizado_en' => now()]);

        $porVencer = Suscripcion::sinFiltroOrganizacion()->with(['plan', 'organizacion'])
            ->whereIn('estado', [EstadoSuscripcion::Activa, EstadoSuscripcion::Cancelada])
            ->where('periodo_fin', '<=', now())->get();
        foreach ($porVencer as $suscripcion) {
            if ($suscripcion->renovacion_automatica && $suscripcion->estado === EstadoSuscripcion::Activa && $suscripcion->tarjeta_ultimos4) {
                // Tarjeta guardada simulada: solo se conocen los últimos 4 dígitos
                $this->pagar($suscripcion->organizacion, $suscripcion->plan, $suscripcion->ciclo, '424242424242'.$suscripcion->tarjeta_ultimos4);
                $resultado['renovadas']++;
            } else {
                $suscripcion->update(['estado' => EstadoSuscripcion::Vencida]);
                $resultado['vencidas']++;
            }
        }

        return $resultado;
    }

    /** Validación de Luhn (la que usan todas las tarjetas). */
    public static function numeroValido(string $numero): bool
    {
        $numero = preg_replace('/\D/', '', $numero);
        if (strlen($numero) < 13 || strlen($numero) > 19) {
            return false;
        }
        $suma = 0;
        foreach (array_reverse(str_split($numero)) as $i => $digito) {
            $d = (int) $digito * ($i % 2 ? 2 : 1);
            $suma += $d > 9 ? $d - 9 : $d;
        }

        return $suma % 10 === 0;
    }

    public static function marca(string $numero): string
    {
        return match (true) {
            str_starts_with($numero, '4') => 'Visa',
            (bool) preg_match('/^(5[1-5]|2[2-7])/', $numero) => 'Mastercard',
            (bool) preg_match('/^3[47]/', $numero) => 'American Express',
            (bool) preg_match('/^3(0[0-5]|[68])/', $numero) => 'Diners Club',
            default => 'Tarjeta',
        };
    }
}
