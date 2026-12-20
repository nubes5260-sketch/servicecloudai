<?php

namespace App\Http\Middleware;

use App\Enums\Rol;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restringe el uso cuando la suscripción de la organización ya no está vigente (prueba vencida,
 * cancelada al fin de periodo o pago no renovado). El administrador de la organización solo puede
 * entrar a "Plan y facturación" para activar un plan; el resto de roles ve un aviso; la API
 * responde 402. Las organizaciones sin suscripción registrada (alta manual por el Admin SaaS)
 * y el Admin SaaS no tienen restricción.
 */
class VerificarSuscripcion
{
    /** Rutas que siguen disponibles con la suscripción vencida. */
    private const RUTAS_LIBRES = ['suscripcion.*', 'logout', 'landing', 'api.token.destroy'];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Usuario|null $usuario */
        $usuario = $request->user();
        if ($usuario === null || $usuario->organizacion_id === null || $request->routeIs(...self::RUTAS_LIBRES)) {
            return $next($request);
        }

        // Consulta fresca (no la relación en memoria) y se deja cargada para el layout
        $suscripcion = Suscripcion::sinFiltroOrganizacion()->with('plan')->where('organizacion_id', $usuario->organizacion_id)->first();
        $usuario->organizacion?->setRelation('suscripcion', $suscripcion);
        if ($suscripcion === null || $suscripcion->vigente()) {
            return $next($request);
        }

        $mensaje = $suscripcion->enPrueba() || $suscripcion->pagos()->doesntExist()
            ? 'La prueba gratuita de tu organización terminó.'
            : 'La suscripción de tu organización venció.';

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['mensaje' => "$mensaje Activa un plan para seguir usando ServiceCloud AI."], 402);
        }
        if ($usuario->tieneRol(Rol::AdminOrganizacion)) {
            return redirect()->route('suscripcion.index')->with('aviso', [$mensaje, 'Elige un plan y completa el pago para reactivar el servicio.']);
        }

        return response()->view('suscripcion.bloqueada', ['mensaje' => $mensaje, 'organizacion' => $usuario->organizacion], 402);
    }
}
