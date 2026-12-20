<?php

namespace App\Http\Controllers;

use App\Enums\CicloFacturacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoSuscripcion;
use App\Http\Requests\PagarSuscripcionRequest;
use App\Models\Organizacion;
use App\Models\Pago;
use App\Models\PlanSaas;
use App\Services\LimitesPlan;
use App\Services\Notificaciones\EntregaNotificaciones;
use App\Services\SuscripcionService;
use App\Support\CatalogoPlanes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** "Plan y facturación": plan actual, uso frente a los límites, cambio de plan, pago e historial. */
class SuscripcionController extends Controller
{
    public function __construct(private SuscripcionService $suscripciones) {}

    public function index(Request $request, LimitesPlan $limites, EntregaNotificaciones $entregas): View
    {
        $organizacion = $this->organizacion($request);

        return view('suscripcion.index', [
            'organizacion' => $organizacion,
            'suscripcion' => $organizacion->suscripcion,
            'uso' => $limites->uso($organizacion) + ['whatsapp' => $entregas->usoWhatsapp($organizacion)],
            'planes' => InicioController::planes(),
            'pagos' => Pago::where('organizacion_id', $organizacion->id)->with('plan')->latest('creado_en')->latest('id')->limit(12)->get(),
        ]);
    }

    /** Resumen del cobro y formulario de tarjeta. */
    public function checkout(Request $request): View|RedirectResponse
    {
        $organizacion = $this->organizacion($request);
        $nombre = CatalogoPlanes::nombreDesdeClave($request->query('plan')) ?? $organizacion->plan?->nombre;
        $plan = PlanSaas::where('nombre', $nombre)->where('activo', true)->first();
        if ($plan === null || ! CatalogoPlanes::existe($plan->nombre)) {
            return redirect()->route('suscripcion.index')->with('error', ['Plan no disponible', 'Elige uno de los planes publicados.']);
        }
        $ciclo = CicloFacturacion::tryFrom((string) $request->query('ciclo')) ?? $organizacion->suscripcion?->ciclo ?? CicloFacturacion::Mensual;

        return view('suscripcion.pagar', [
            'organizacion' => $organizacion,
            'suscripcion' => $organizacion->suscripcion,
            'cotizacion' => $this->suscripciones->cotizar($organizacion->suscripcion, $plan, $ciclo),
            'datosPlan' => CatalogoPlanes::datos($plan->nombre),
        ]);
    }

    public function pagar(PagarSuscripcionRequest $request): RedirectResponse
    {
        $organizacion = $this->organizacion($request);
        $plan = PlanSaas::where('nombre', $request->validated('plan'))->firstOrFail();
        $pago = $this->suscripciones->pagar($organizacion, $plan, CicloFacturacion::from($request->validated('ciclo')), $request->validated('numero'));

        if ($pago->estado === EstadoPago::Rechazado) {
            return back()->withInput($request->except(['numero', 'cvv']))
                ->withErrors(['numero' => 'Pago rechazado: '.$pago->motivo_rechazo])
                ->with('error', ['Pago rechazado', 'El banco no aprobó el cargo. Prueba con otra tarjeta.']);
        }

        return redirect()->route('suscripcion.index')->with('ok', [
            'Pago aprobado · '.$pago->codigo,
            "Plan {$plan->nombre} activo hasta el ".$pago->periodo_fin->format('d/m/Y').'. Total cobrado: S/ '.number_format((float) $pago->total, 2).'.',
        ]);
    }

    /** Cancelar o reanudar la renovación automática. */
    public function renovacion(Request $request): RedirectResponse
    {
        $organizacion = $this->organizacion($request);
        $suscripcion = $organizacion->suscripcion;
        $accion = $request->validate(['accion' => ['required', 'in:cancelar,reanudar']])['accion'];
        abort_if($suscripcion === null || ! in_array($suscripcion->estado, [EstadoSuscripcion::Activa, EstadoSuscripcion::Cancelada], true), 422, 'No hay un plan pagado que renovar.');

        if ($accion === 'cancelar') {
            $this->suscripciones->cancelarRenovacion($suscripcion);

            return back()->with('aviso', ['Renovación cancelada', 'Tu plan sigue activo hasta el '.$suscripcion->periodo_fin->format('d/m/Y').'.']);
        }
        abort_unless($suscripcion->periodo_fin?->isFuture(), 422, 'El período ya terminó: activa el plan con un nuevo pago.');
        $this->suscripciones->reanudarRenovacion($suscripcion);

        return back()->with('ok', ['Renovación reactivada', 'Se cobrará automáticamente el '.$suscripcion->periodo_fin->format('d/m/Y').'.']);
    }

    private function organizacion(Request $request): Organizacion
    {
        $this->authorize('gestionar-suscripcion');

        return $request->user()->organizacion->load(['plan', 'suscripcion.plan']);
    }
}
