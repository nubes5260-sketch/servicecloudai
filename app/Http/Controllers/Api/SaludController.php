<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Observabilidad\EstadoSistema;
use Illuminate\Http\JsonResponse;

/**
 * Salud agregada para el monitoreo externo (Google Cloud Monitoring): 200 si todo está bien y 503
 * si algún componente falla. No requiere token y no expone datos internos (solo estado y ms).
 * Las sondas de Kubernetes siguen usando /up, que no depende de los otros servicios.
 */
class SaludController extends Controller
{
    public function __invoke(EstadoSistema $estado): JsonResponse
    {
        $revision = $estado->revisar();

        return response()->json($revision, $revision['estado'] === EstadoSistema::OK ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
