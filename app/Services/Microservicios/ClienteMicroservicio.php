<?php

namespace App\Services\Microservicios;

use App\Models\Usuario;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente HTTP hacia otro microservicio. Envía la clave compartida (X-Servicio-Clave) y el
 * contexto del usuario (id, organización y rol) para que el servicio aplique el mismo alcance
 * multi-tenant que el Core. Los errores de red se convierten en MicroservicioNoDisponible.
 */
abstract class ClienteMicroservicio
{
    abstract protected function nombre(): string;

    public function configurado(): bool
    {
        return filled(config('servicecloud.microservicios.'.$this->nombre()));
    }

    protected function peticion(?Usuario $usuario, ?float $timeout = null): PendingRequest
    {
        if (! $this->configurado()) {
            throw new MicroservicioNoDisponible("El microservicio de {$this->nombre()} no está configurado.");
        }

        return Http::baseUrl(rtrim((string) config('servicecloud.microservicios.'.$this->nombre()), '/'))
            ->acceptJson()
            ->timeout($timeout ?? (float) config('servicecloud.microservicios.timeout', 8))
            ->connectTimeout(3)
            ->withHeaders(array_filter([
                'X-Servicio-Clave' => (string) config('servicecloud.microservicios.clave'),
                'X-Usuario-Id' => $usuario?->id,
                'X-Organizacion-Id' => $usuario?->organizacion_id,
                'X-Rol' => $usuario?->rolPrincipal()?->value,
                'X-Usuario-Nombre' => $usuario ? rawurlencode($usuario->nombre) : null,
                'X-Request-Id' => request()?->header('X-Request-Id'),
            ], fn ($v) => $v !== null && $v !== ''));
    }

    /** Ejecuta la llamada y devuelve la respuesta exitosa o lanza MicroservicioNoDisponible. */
    protected function llamar(callable $llamada): Response
    {
        try {
            $respuesta = $llamada();
            if ($respuesta->status() === 404) {
                abort(404);
            }

            return $respuesta->throw();
        } catch (ConnectionException|RequestException $error) {
            Log::warning("Microservicio {$this->nombre()} no disponible", ['error' => $error->getMessage()]);
            throw new MicroservicioNoDisponible("El servicio de {$this->nombre()} no respondió. Intenta nuevamente en unos segundos.", previous: $error);
        }
    }
}
