<?php

namespace App\Http\Controllers\Auth;

use App\Enums\CicloFacturacion;
use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Controllers\InicioController;
use App\Http\Requests\RegistroRequest;
use App\Models\PlanSaas;
use App\Services\OrganizacionService;
use App\Services\SuscripcionService;
use App\Services\UsuarioService;
use App\Support\CatalogoPlanes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * "Prueba gratis": la empresa se registra desde la landing con el plan elegido. Se crea la
 * organización (En evaluación), su administrador y una prueba de 14 días sin tarjeta.
 */
class RegistroController extends Controller
{
    public function create(Request $request): View
    {
        return view('auth.registro', [
            'planes' => InicioController::planes(),
            'planElegido' => CatalogoPlanes::nombreDesdeClave($request->query('plan')) ?? 'Business',
            'cicloElegido' => $request->query('ciclo') === 'anual' ? 'anual' : 'mensual',
        ]);
    }

    public function store(RegistroRequest $request, OrganizacionService $organizaciones, UsuarioService $usuarios, SuscripcionService $suscripciones): RedirectResponse
    {
        $datos = $request->validated();
        $plan = PlanSaas::where('nombre', $datos['plan'])->firstOrFail();

        $usuario = DB::transaction(function () use ($datos, $plan, $organizaciones, $usuarios, $suscripciones) {
            $organizacion = $organizaciones->crear([
                'razon_social' => $datos['razon_social'],
                'ruc' => $datos['ruc'] ?? null,
                'sector' => $datos['sector'] ?? null,
                'email' => $datos['email'],
                'telefono' => $datos['telefono'] ?? null,
                'plan_id' => $plan->id,
                'estado' => EstadoOrganizacion::Evaluacion,
            ]);
            $suscripciones->iniciarPrueba($organizacion, $plan, CicloFacturacion::from($datos['ciclo']));

            return $usuarios->guardar(null, [
                'organizacion_id' => $organizacion->id,
                'nombre' => $datos['nombre'],
                'email' => $datos['email'],
                'telefono' => $datos['telefono'] ?? null,
                'cargo' => 'Administrador',
                'password' => $datos['password'],
                'rol' => Rol::AdminOrganizacion->value,
            ]);
        });

        Auth::login($usuario);
        $request->session()->regenerate();
        $usuario->forceFill(['ultimo_acceso' => now()])->saveQuietly();

        return redirect()->route('dashboard')->with('ok', [
            '¡Bienvenido a ServiceCloud AI!',
            'Tu prueba gratuita del plan '.$plan->nombre.' dura '.CatalogoPlanes::DIAS_PRUEBA.' días. Empieza invitando a tu equipo en Usuarios.',
        ]);
    }
}
