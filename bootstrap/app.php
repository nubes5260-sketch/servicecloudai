<?php

use App\Http\Middleware\TiempoRespuesta;
use App\Http\Middleware\VerificarSuscripcion;
use App\Services\Microservicios\MicroservicioNoDisponible;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(TiempoRespuesta::class);
        // Suscripción vencida: solo "Plan y facturación" (web) o 402 (API, se agrega en routes/api.php)
        $middleware->appendToGroup('web', VerificarSuscripcion::class);
        // Detrás del balanceador de cada nube: confiar en X-Forwarded-* (TRUSTED_PROXIES=* o lista de IPs/CIDR)
        $proxies = env('TRUSTED_PROXIES');
        if ($proxies) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Un microservicio (IA o Reportes) caído no rompe la app: 503 en JSON o aviso en pantalla
        $exceptions->render(function (MicroservicioNoDisponible $error, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['mensaje' => $error->getMessage()], 503);
            }

            return back()->with('error', ['Servicio no disponible', $error->getMessage()]);
        });
    })->create();
