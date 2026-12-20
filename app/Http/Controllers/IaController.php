<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use App\Services\AsistenciaIa;
use App\Services\Microservicios\IaCliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Pantallas y endpoints de IA del Core. No contienen lógica de IA: delegan en el microservicio
 * de IA (IaCliente) y aplican autorización, tenant y configuración de la organización.
 */
class IaController extends Controller
{
    public function __construct(private IaCliente $ia, private AsistenciaIa $asistencia) {}

    // ------------------------------------------------------------------ asistente

    public function asistente(Request $request): View
    {
        return view('ia.asistente', ['estado' => $this->ia->estado(), 'prefill' => (string) $request->string('pregunta')]);
    }

    public function mensaje(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'mensaje' => ['required', 'string', 'max:20000'],
            'conversacion_id' => ['nullable', 'integer'],
        ]);

        return response()->json($this->ia->mensaje($request->user(), $datos['mensaje'], $datos['conversacion_id'] ?? null));
    }

    // ------------------------------------------------------------------ análisis de logs

    public function logs(): View
    {
        return view('ia.logs', ['estado' => $this->ia->estado()]);
    }

    public function analizarLogs(Request $request): JsonResponse
    {
        $datos = $request->validate(['logs' => ['required', 'string', 'max:200000']], ['logs.required' => 'Pega al menos una línea antes de analizar.']);

        return response()->json($this->ia->analizarLogs($request->user(), $datos['logs']));
    }

    // ------------------------------------------------------------------ ticket

    /** Panel "AI Classification" del detalle (se carga por fetch para no frenar la página). */
    public function analisisTicket(Request $request, Ticket $ticket): JsonResponse
    {
        $this->authorize('verInternos', $ticket);
        $this->authorize('view', $ticket);
        $analisis = $request->boolean('regenerar')
            ? $this->ia->analizarTicket($request->user(), $ticket)
            : $this->ia->analisis($request->user(), $ticket);
        if (! $this->asistencia->configuracion($ticket->organizacion_id)['rag_habilitado']) {
            $analisis['fuentes'] = [];
            $analisis['rag_deshabilitado'] = true;
        }

        return response()->json($analisis);
    }

    public function aplicarRecomendacion(Request $request, Ticket $ticket): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $ticket);
        $this->asistencia->aplicarRecomendacion($ticket, $request->user());

        return $this->guardado(route('tickets.show', $ticket), ['Recomendación aplicada', 'Se añadieron los pasos sugeridos por IA al plan de resolución.']);
    }

    // ------------------------------------------------------------------ base de conocimiento

    public function buscarConocimiento(Request $request): JsonResponse
    {
        $datos = $request->validate(['q' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['resultados' => $this->ia->buscar($request->user(), $datos['q'])]);
    }
}
