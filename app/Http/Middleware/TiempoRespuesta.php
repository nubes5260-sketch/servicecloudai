<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Añade X-Tiempo-Ms (tiempo de procesamiento en el servidor, en ms) y X-Servicio a cada respuesta.
 * Los microservicios de IA y Reportes envían las mismas cabeceras: así las pruebas de rendimiento
 * separan el tiempo de cómputo del tiempo de red en cada nube.
 */
class TiempoRespuesta
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);
        $inicio = defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT', microtime(true));
        $respuesta->headers->set('X-Tiempo-Ms', number_format((microtime(true) - $inicio) * 1000, 1, '.', ''));
        $respuesta->headers->set('X-Servicio', 'core');

        return $respuesta;
    }
}
