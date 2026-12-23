<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Añade X-Tiempo-Ms (tiempo de procesamiento en el servidor, en ms) y X-Servicio a cada respuesta.
 * Los microservicios de IA y Reportes envían las mismas cabeceras: así las pruebas de rendimiento
 * separan el tiempo de cómputo del tiempo de red en cada nube.
 *
 * Observabilidad: registra en el log (JSON en Kubernetes) las respuestas 5xx y las peticiones más
 * lentas que servicecloud.observabilidad.peticion_lenta_ms, con el X-Request-Id del gateway para
 * seguir la misma petición en los logs del gateway, la IA y Reportes.
 */
class TiempoRespuesta
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);
        $inicio = defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT', microtime(true));
        $ms = (microtime(true) - $inicio) * 1000;
        $respuesta->headers->set('X-Tiempo-Ms', number_format($ms, 1, '.', ''));
        $respuesta->headers->set('X-Servicio', 'core');

        $this->registrar($request, $respuesta, $ms);

        return $respuesta;
    }

    private function registrar(Request $request, Response $respuesta, float $ms): void
    {
        $estado = $respuesta->getStatusCode();
        $umbral = (int) config('servicecloud.observabilidad.peticion_lenta_ms', 2000);
        if ($estado < 500 && ($umbral <= 0 || $ms < $umbral)) {
            return;
        }

        $contexto = [
            'metodo' => $request->method(),
            'ruta' => '/'.ltrim($request->path(), '/'),
            'nombre_ruta' => $request->route()?->getName(),
            'estado' => $estado,
            'ms' => round($ms, 1),
            'request_id' => $request->header('X-Request-Id'),
            'usuario_id' => $request->user()?->id,
            'organizacion_id' => $request->user()?->organizacion_id,
        ];
        $estado >= 500 ? Log::error('respuesta_5xx', $contexto) : Log::warning('peticion_lenta', $contexto);
    }
}
