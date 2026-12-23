<?php

namespace App\Services\Microservicios;

use App\Models\Ticket;
use App\Models\Usuario;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Cliente de la API de IA (servicios/ia, Python/FastAPI). */
class IaCliente extends ClienteMicroservicio
{
    protected function nombre(): string
    {
        return 'ia';
    }

    /** Estado del motor (sidebar "AI Engine Online"). Caché de 30 s; null si no responde. */
    public function estado(): ?array
    {
        if (! $this->configurado()) {
            return null;
        }

        // También se guarda en caché la falla (['disponible' => false]): si la IA está caída, las
        // páginas no esperan el timeout en cada visita
        $estado = Cache::remember('ia:estado', 30, function () {
            try {
                $respuesta = Http::timeout(2)->connectTimeout(1)->acceptJson()
                    ->get(rtrim((string) config('servicecloud.microservicios.ia'), '/').'/salud');

                return ['disponible' => $respuesta->successful()] + ($respuesta->json() ?? []);
            } catch (Throwable) {
                return ['disponible' => false];
            }
        });

        return $estado['disponible'] ? $estado : null;
    }

    public function clasificar(Usuario $usuario, string $titulo, string $descripcion = ''): array
    {
        return $this->llamar(fn () => $this->peticion($usuario)
            ->post('/api/ia/v1/clasificar', ['titulo' => $titulo, 'descripcion' => $descripcion]))->json();
    }

    public function analizarTicket(Usuario $usuario, Ticket $ticket, float $timeout = 20): array
    {
        return $this->llamar(fn () => $this->peticion($usuario, $timeout)->post("/api/ia/v1/tickets/{$ticket->id}/analizar"))->json();
    }

    public function analisis(Usuario $usuario, Ticket $ticket): array
    {
        return $this->llamar(fn () => $this->peticion($usuario, 20)->get("/api/ia/v1/tickets/{$ticket->id}/analisis"))->json();
    }

    public function retroalimentacion(Usuario $usuario, int $clasificacionId, bool $aceptada): array
    {
        return $this->llamar(fn () => $this->peticion($usuario)
            ->post("/api/ia/v1/clasificaciones/{$clasificacionId}/retroalimentacion", ['aceptada' => $aceptada]))->json();
    }

    public function buscar(Usuario $usuario, string $consulta, int $limite = 6): array
    {
        return $this->llamar(fn () => $this->peticion($usuario)
            ->get('/api/ia/v1/rag/buscar', ['q' => $consulta, 'limite' => $limite]))->json('resultados', []);
    }

    public function reindexar(Usuario $usuario): array
    {
        return $this->llamar(fn () => $this->peticion($usuario, 30)->post('/api/ia/v1/rag/reindexar'))->json();
    }

    public function analizarLogs(Usuario $usuario, string $logs, ?int $ticketId = null, ?int $servicioId = null): array
    {
        return $this->llamar(fn () => $this->peticion($usuario, 30)->post('/api/ia/v1/logs/analizar',
            array_filter(['logs' => $logs, 'ticket_id' => $ticketId, 'servicio_id' => $servicioId])))->json();
    }

    public function mensaje(Usuario $usuario, string $mensaje, ?int $conversacionId = null): array
    {
        // El asistente puede usar el LLM: se le da más tiempo que al resto de llamadas
        return $this->llamar(fn () => $this->peticion($usuario, 60)->post('/api/ia/v1/asistente/mensajes',
            array_filter(['mensaje' => $mensaje, 'conversacion_id' => $conversacionId])))->json();
    }

    /** Métricas de IA para el dashboard (caché de 60 s por usuario); null si el servicio no responde. */
    public function metricas(Usuario $usuario): ?array
    {
        if (! $this->configurado()) {
            return null;
        }

        return Cache::remember("ia:metricas:{$usuario->id}", 60, function () use ($usuario) {
            try {
                return $this->llamar(fn () => $this->peticion($usuario, 3)->get('/api/ia/v1/metricas'))->json();
            } catch (MicroservicioNoDisponible) {
                return null;
            }
        });
    }
}
