<?php

namespace App\Services;

use App\Enums\EstadoUsuario;
use App\Models\Activo;
use App\Models\Organizacion;
use App\Models\Ticket;
use App\Models\Usuario;
use Illuminate\Validation\ValidationException;

/**
 * Límites del plan contratado (planes_saas.limite_usuarios, limite_activos y limite_tickets).
 * NULL = ilimitado. Los tickets se cuentan por mes calendario; los usuarios, solo los activos.
 */
class LimitesPlan
{
    private const ETIQUETAS = ['usuarios' => 'usuarios activos', 'activos' => 'activos', 'tickets' => 'tickets al mes'];

    /** @return array<string, array{usados: int, limite: ?int}> */
    public function uso(Organizacion $organizacion): array
    {
        $plan = $organizacion->plan;

        return [
            'usuarios' => ['usados' => $this->contar($organizacion->id, 'usuarios'), 'limite' => $plan?->limite_usuarios],
            'activos' => ['usados' => $this->contar($organizacion->id, 'activos'), 'limite' => $plan?->limite_activos],
            'tickets' => ['usados' => $this->contar($organizacion->id, 'tickets'), 'limite' => $plan?->limite_tickets],
        ];
    }

    /** Lanza un error de validación si crear uno más superaría el límite del plan. */
    public function verificar(?int $organizacionId, string $recurso): void
    {
        $organizacion = $organizacionId ? Organizacion::with('plan')->find($organizacionId) : null;
        $limite = $organizacion?->plan?->{'limite_'.$recurso};
        if ($limite === null || $this->contar($organizacion->id, $recurso) < $limite) {
            return;
        }

        throw ValidationException::withMessages([
            'limite' => "El plan {$organizacion->plan->nombre} permite hasta ".number_format($limite, 0, ',', ' ').' '.self::ETIQUETAS[$recurso]
                .'. Mejora tu plan en "Plan y facturación" para seguir creando.',
        ]);
    }

    private function contar(int $organizacionId, string $recurso): int
    {
        return match ($recurso) {
            'usuarios' => Usuario::sinFiltroOrganizacion()->where('organizacion_id', $organizacionId)->where('estado', EstadoUsuario::Activo)->count(),
            'activos' => Activo::sinFiltroOrganizacion()->where('organizacion_id', $organizacionId)->count(),
            'tickets' => Ticket::sinFiltroOrganizacion()->where('organizacion_id', $organizacionId)
                ->where('creado_en', '>=', now()->startOfMonth())->count(),
        };
    }
}
