<?php

namespace App\Services;

use App\Enums\Prioridad;
use App\Models\CategoriaTicket;
use App\Models\ConfiguracionOrganizacion;
use App\Models\Ticket;
use App\Models\Usuario;
use App\Services\Microservicios\IaCliente;
use App\Services\Microservicios\MicroservicioNoDisponible;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Integración de la IA con el ciclo del ticket (lado Core). La IA vive en su propio microservicio;
 * aquí solo se decide qué hacer con su respuesta según configuracion_organizacion:
 *  - clasificacion_automatica: al crear un ticket se clasifica antes de asignarlo y, si no tiene categoría,
 *    se le asigna la sugerida (la asignación automática la usa para elegir un técnico de esa especialidad).
 *  - prioridad_automatica: además se aplica la prioridad sugerida (recalcula el SLA).
 *  - rag_habilitado: muestra sugerencias de la base de conocimiento en el detalle del ticket.
 */
class AsistenciaIa
{
    public function __construct(private IaCliente $ia) {}

    /** @return array{clasificacion_automatica: bool, prioridad_automatica: bool, rag_habilitado: bool} */
    public function configuracion(int $organizacionId): array
    {
        $config = ConfiguracionOrganizacion::sinFiltroOrganizacion()->find($organizacionId);

        return [
            'clasificacion_automatica' => $config?->clasificacion_automatica ?? true,
            'prioridad_automatica' => $config?->prioridad_automatica ?? false,
            'rag_habilitado' => $config?->rag_habilitado ?? true,
        ];
    }

    public function programarClasificacion(Ticket $ticket, Usuario $autor): void
    {
        if (! $this->ia->configurado() || ! $this->configuracion($ticket->organizacion_id)['clasificacion_automatica']) {
            return;
        }
        $ticketId = $ticket->id;
        $autorId = $autor->id;
        dispatch(fn () => app(self::class)->clasificarNuevo($ticketId, $autorId))->afterResponse();
    }

    /**
     * Tras crear, editar o eliminar un artículo, pide al microservicio que reindexe la base RAG.
     * Si no responde no pasa nada: el propio servicio revisa cambios cada pocos minutos.
     */
    public function programarReindexacion(Usuario $usuario): void
    {
        if (! $this->ia->configurado()) {
            return;
        }
        $usuarioId = $usuario->id;
        dispatch(function () use ($usuarioId) {
            $usuario = Usuario::sinFiltroOrganizacion()->find($usuarioId);
            try {
                $usuario && app(IaCliente::class)->reindexar($usuario);
            } catch (MicroservicioNoDisponible $error) {
                Log::info("RAG sin reindexar: {$error->getMessage()}");
            }
        })->afterResponse();
    }

    public function clasificarNuevo(int $ticketId, int $autorId): void
    {
        $ticket = Ticket::sinFiltroOrganizacion()->find($ticketId);
        $autor = Usuario::sinFiltroOrganizacion()->find($autorId);
        if ($ticket && $autor) {
            $this->clasificar($ticket, $autor);
        }
    }

    /**
     * Clasifica el ticket recién creado en la misma petición, antes de asignarlo, para que la asignación
     * automática pueda elegir un técnico de la especialidad. Devuelve la clasificación, o null si la
     * clasificación automática está apagada o la IA no respondió (el ticket se asigna solo por carga).
     *
     * @return array{tipo: string, confianza: float, categoria_id: ?int}|null
     */
    public function clasificarAlCrear(Ticket $ticket, Usuario $autor): ?array
    {
        if (! $this->ia->configurado() || ! $this->configuracion($ticket->organizacion_id)['clasificacion_automatica']) {
            return null;
        }

        return $this->clasificar($ticket, $autor);
    }

    private function clasificar(Ticket $ticket, Usuario $autor): ?array
    {
        try {
            $analisis = $this->ia->analizarTicket($autor, $ticket, (float) config('servicecloud.microservicios.timeout', 8));
        } catch (MicroservicioNoDisponible|HttpException $error) {
            Log::info("Ticket {$ticket->codigo} sin clasificación IA: {$error->getMessage()}");

            return null;
        }

        $tickets = app(TicketService::class);
        $clasificacion = $analisis['clasificacion'];
        $tickets->historial($ticket, null, 'ia', null, sprintf('Clasificó automáticamente el ticket como %s con %d%% de confianza.',
            mb_strtolower($clasificacion['tipo']), round($clasificacion['confianza'] * 100)));

        if (! $ticket->categoria_id && $clasificacion['categoria_id']) {
            $this->asignarCategoria($ticket, (int) $clasificacion['categoria_id']);
        }
        $sugerida = Prioridad::tryFrom((string) $clasificacion['prioridad_sugerida']);
        if ($sugerida && $sugerida !== $ticket->prioridad && $this->configuracion($ticket->organizacion_id)['prioridad_automatica']) {
            $tickets->cambiarPrioridad($ticket, $sugerida, null, 'sugerida por ServiceCloud AI');
        }

        return [
            'tipo' => (string) $clasificacion['tipo'],
            'confianza' => (float) $clasificacion['confianza'],
            'categoria_id' => ($clasificacion['categoria_id'] ?? null) ? (int) $clasificacion['categoria_id'] : null,
        ];
    }

    /**
     * "Aplicar recomendación": agrega el plan sugerido como nota interna, completa la categoría si falta
     * y registra la aceptación (retroalimentación para medir la precisión del modelo).
     */
    public function aplicarRecomendacion(Ticket $ticket, Usuario $usuario): array
    {
        $analisis = $this->ia->analisis($usuario, $ticket);
        $recomendacion = $analisis['recomendacion'];
        $pasos = collect($recomendacion['pasos_sugeridos'])->values()->map(fn ($p, $i) => ($i + 1).'. '.$p)->implode("\n");
        $fuentes = collect($analisis['fuentes'])->map(fn ($f) => $f['codigo'].' · '.$f['titulo'])->implode(', ');
        $nota = "Plan de resolución sugerido por ServiceCloud AI ({$analisis['clasificacion']['tipo']}):\n{$pasos}"
            .($fuentes ? "\nArtículos de apoyo: {$fuentes}" : '');

        app(TicketService::class)->comentar($ticket, $usuario, $nota, true);
        if (! $ticket->categoria_id && $analisis['clasificacion']['categoria_id']) {
            $this->asignarCategoria($ticket, (int) $analisis['clasificacion']['categoria_id']);
        }
        if ($analisis['clasificacion']['id'] ?? null) {
            $this->ia->retroalimentacion($usuario, (int) $analisis['clasificacion']['id'], true);
        }

        return $analisis;
    }

    private function asignarCategoria(Ticket $ticket, int $categoriaId): void
    {
        $nombre = CategoriaTicket::sinFiltroOrganizacion()->where('organizacion_id', $ticket->organizacion_id)->whereKey($categoriaId)->value('nombre');
        if (! $nombre) {
            return; // la categoría debe ser de la misma organización (FK compuesta)
        }
        $ticket->forceFill(['categoria_id' => $categoriaId])->save();
        app(TicketService::class)->historial($ticket, null, 'categoria', null, $nombre.' (sugerida por ServiceCloud AI)');
    }
}
