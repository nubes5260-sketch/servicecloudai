<?php

namespace App\Console\Commands;

use App\Enums\EstadoTicket;
use App\Enums\TipoNotificacion;
use App\Models\Notificacion;
use App\Models\Ticket;
use App\Services\CierreAutomatico;
use App\Services\NotificacionService;
use App\Services\TicketService;
use App\Support\Formato;
use Illuminate\Console\Command;

/**
 * Cada 15 minutos: recuerda al solicitante que confirme la solución (24 h antes del plazo) y cierra
 * los tickets resueltos que no confirmó ni reabrió dentro del plazo de su organización (72 h por defecto).
 */
class CerrarTicketsResueltos extends Command
{
    public const TITULO_RECORDATORIO = 'Confirma la solución de tu ticket';

    protected $signature = 'tickets:cerrar-resueltos';

    protected $description = 'Recuerda confirmar la solución y cierra los tickets resueltos sin confirmación';

    public function handle(CierreAutomatico $cierre, TicketService $tickets, NotificacionService $notificaciones): int
    {
        $ahora = now();
        $cerrados = 0;
        $recordatorios = 0;

        Ticket::sinFiltroOrganizacion()
            ->where('estado', EstadoTicket::Resuelto)
            ->whereNotNull('resuelto_en')
            ->orderBy('id')
            ->each(function (Ticket $ticket) use ($cierre, $tickets, $notificaciones, $ahora, &$cerrados, &$recordatorios) {
                $fechaCierre = $cierre->fechaCierre($ticket);
                if (! $fechaCierre) {
                    return; // la organización desactivó el cierre automático
                }

                if ($ahora->greaterThanOrEqualTo($fechaCierre)) {
                    $cerrados += (int) $tickets->cerrarAutomaticamente($ticket, $cierre->textoPlazo($ticket->organizacion_id));

                    return;
                }

                if ($ahora->greaterThanOrEqualTo($cierre->fechaRecordatorio($ticket)) && ! $this->yaRecordado($ticket)) {
                    $notificaciones->notificar($ticket->solicitante_id, self::TITULO_RECORDATORIO,
                        "¿Funcionó la solución de {$ticket->codigo}? Confírmala o indícanos si el problema sigue. Si no respondes, se cerrará automáticamente el ".Formato::fechaHora($fechaCierre).'.',
                        TipoNotificacion::Ticket, $ticket);
                    $recordatorios++;
                }
            });

        $this->info("Recordatorios: {$recordatorios} · cerrados automáticamente: {$cerrados}");

        return self::SUCCESS;
    }

    /** Un solo recordatorio por cada vez que el ticket pasa a "Resuelto". */
    private function yaRecordado(Ticket $ticket): bool
    {
        return Notificacion::sinFiltroOrganizacion()
            ->where('ticket_id', $ticket->id)
            ->where('usuario_id', $ticket->solicitante_id)
            ->where('titulo', self::TITULO_RECORDATORIO)
            ->where('creado_en', '>=', $ticket->resuelto_en)
            ->exists();
    }
}
