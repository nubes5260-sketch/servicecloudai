<?php

namespace App\Http\Controllers;

use App\Services\Microservicios\MicroservicioNoDisponible;
use App\Services\Microservicios\ReportesCliente;
use App\Services\ReporteService;
use App\Support\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reportes de la mesa de ayuda. Si REPORTES_URL está configurado, los genera el microservicio de
 * Reportes (Node.js); si no está configurado o no responde, se generan aquí mismo (ReporteService).
 */
class ReporteController extends Controller
{
    public function __construct(private ReporteService $reportes, private ReportesCliente $remoto) {}

    public function index(Request $request): View
    {
        [$desde, $hasta] = $this->periodo($request);
        $usuario = $request->user();

        return view('reportes.index', [
            'reportes' => ReporteService::catalogo(),
            'resumen' => $this->conRespaldo(
                fn () => $this->remoto->resumen($usuario, $desde, $hasta),
                fn () => $this->reportes->resumen($usuario, $desde, $hasta),
                'resumen'
            ),
            'desde' => $desde, 'hasta' => $hasta,
        ]);
    }

    public function descargar(Request $request): Response
    {
        $request->validate(['reporte' => ['required', Rule::in(ReporteService::catalogo()->keys()->all())]]);
        [$desde, $hasta] = $this->periodo($request);
        $reporte = (string) $request->string('reporte');
        $usuario = $request->user();

        return $this->conRespaldo(
            fn () => response($this->remoto->csv($usuario, $reporte, $desde, $hasta), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename=servicecloud_'.$reporte.'_'.now()->format('Y-m-d').'.csv',
                'X-Generado-Por' => 'microservicio-reportes',
            ]),
            function () use ($reporte, $usuario, $desde, $hasta) {
                $datos = $this->reportes->generar($reporte, $usuario, $desde, $hasta);

                return Csv::descargar($reporte, $datos['encabezados'], $datos['filas']);
            },
            $reporte
        );
    }

    /** Usa el microservicio y, si no está o falla, el cálculo local. */
    private function conRespaldo(callable $remoto, callable $local, string $que): mixed
    {
        if ($this->remoto->configurado()) {
            try {
                return $remoto();
            } catch (MicroservicioNoDisponible $error) {
                Log::warning("Reporte {$que} generado localmente: {$error->getMessage()}");
            }
        }

        return $local();
    }

    /** Período del filtro (por defecto, los últimos 30 días; máximo un año). */
    private function periodo(Request $request): array
    {
        $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
        ]);
        $hasta = $request->filled('hasta') ? CarbonImmutable::parse($request->input('hasta'))->endOfDay() : CarbonImmutable::now()->endOfDay();
        $desde = $request->filled('desde') ? CarbonImmutable::parse($request->input('desde'))->startOfDay() : $hasta->subDays(29)->startOfDay();
        if ($desde->diffInDays($hasta) > 366) {
            $desde = $hasta->subYear()->startOfDay();
        }

        return [$desde, $hasta];
    }
}
