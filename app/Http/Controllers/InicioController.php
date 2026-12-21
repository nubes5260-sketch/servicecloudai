<?php

namespace App\Http\Controllers;

use App\Models\PlanSaas;
use App\Support\CatalogoPlanes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Raíz del sitio: la landing comercial para visitantes y el dashboard para usuarios con sesión.
 * /inicio muestra la landing siempre (también con sesión iniciada).
 */
class InicioController extends Controller
{
    public function __invoke(Request $request): mixed
    {
        if ($request->user()) {
            return app()->call([app(DashboardController::class), '__invoke']);
        }

        return $this->landing();
    }

    public function landing(): View|RedirectResponse
    {
        if ($sitio = config('servicecloud.landing_url')) {
            return redirect()->away($sitio);
        }

        return view('landing', ['planes' => self::planes()]);
    }

    /**
     * Planes del catálogo con su fila de planes_saas (la que se guarda en organizaciones.plan_id).
     *
     * @return list<array<string, mixed>>
     */
    public static function planes(): array
    {
        $filas = PlanSaas::where('activo', true)->whereIn('nombre', array_keys(CatalogoPlanes::PLANES))->get()->keyBy('nombre');

        $planes = [];
        foreach (CatalogoPlanes::PLANES as $nombre => $datos) {
            if (! $filas->has($nombre)) {
                continue;
            }
            $planes[] = $datos + [
                'nombre' => $nombre,
                'clave' => strtolower($nombre),
                'id' => $filas[$nombre]->id,
                'anual' => CatalogoPlanes::precio($nombre, 'anual'),
                'anual_mes' => round(CatalogoPlanes::precio($nombre, 'anual') / 12, 2),
                'destacado' => $nombre === 'Business',
            ];
        }

        return $planes;
    }
}
