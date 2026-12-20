<?php

namespace App\Services;

use App\Enums\EstadoTicket;
use App\Models\ConfiguracionOrganizacion;
use App\Models\Ticket;
use Carbon\CarbonInterface;

/**
 * Cierre automático de tickets resueltos que el solicitante no confirma (observación del docente,
 * 20/12/2026). Criterio: el usuario tiene un plazo para probar la solución; antes de que venza recibe
 * un recordatorio y, si no confirma ni reabre, el ticket se cierra solo.
 *
 * Plazo por defecto: 72 horas desde que el ticket pasó a "Resuelto", entre las 48 h de Freshservice y
 * los 4 días de Zendesk (ServiceNow usa 7 días). Cada organización lo cambia en Configuración
 * (configuracion_organizacion.configuracion.horas_cierre_automatico; 0 = desactivado).
 * El recordatorio sale 24 h antes del cierre (o a mitad del plazo si este dura menos de 48 h).
 */
class CierreAutomatico
{
    public const HORAS_POR_DEFECTO = 72;

    public const HORAS_RECORDATORIO = 24;

    /** Opciones que ofrece la pantalla de Configuración (0 = no cerrar automáticamente). */
    public const OPCIONES = [24, 48, 72, 96, 120, 168, 0];

    /** @var array<int, int> */
    private array $cache = [];

    public function horas(?int $organizacionId): int
    {
        if (! $organizacionId) {
            return self::HORAS_POR_DEFECTO;
        }

        return $this->cache[$organizacionId] ??= (int) (ConfiguracionOrganizacion::sinFiltroOrganizacion()
            ->find($organizacionId)?->configuracion['horas_cierre_automatico'] ?? self::HORAS_POR_DEFECTO);
    }

    /** Fecha en que se cerrará el ticket resuelto (null si no aplica o está desactivado). */
    public function fechaCierre(Ticket $ticket): ?CarbonInterface
    {
        $horas = $this->horas($ticket->organizacion_id);
        if ($ticket->estado !== EstadoTicket::Resuelto || ! $ticket->resuelto_en || $horas <= 0) {
            return null;
        }

        return $ticket->resuelto_en->copy()->addHours($horas);
    }

    /** Momento desde el cual se envía el recordatorio al solicitante. */
    public function fechaRecordatorio(Ticket $ticket): ?CarbonInterface
    {
        $cierre = $this->fechaCierre($ticket);
        if (! $cierre) {
            return null;
        }
        $anticipacion = min(self::HORAS_RECORDATORIO * 60, intdiv($this->horas($ticket->organizacion_id) * 60, 2));

        return $cierre->copy()->subMinutes($anticipacion);
    }

    /** "72 horas" / "3 días" para los mensajes. */
    public function textoPlazo(?int $organizacionId): string
    {
        return self::etiqueta($this->horas($organizacionId));
    }

    public static function etiqueta(int $horas): string
    {
        return match (true) {
            $horas <= 0 => 'Desactivado',
            $horas % 24 === 0 && $horas >= 96 => ($horas / 24).' días',
            default => $horas.' horas',
        };
    }
}
