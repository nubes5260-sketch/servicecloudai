<?php

namespace Tests\Feature;

use App\Enums\EstadoOrganizacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoSuscripcion;
use App\Models\Activo;
use App\Models\Organizacion;
use App\Models\Pago;
use App\Models\PlanSaas;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActuaComo;
use Tests\TestCase;

/** Landing, registro con prueba gratuita, pago simulado, límites y funciones por plan. */
class SuscripcionesTest extends TestCase
{
    use ActuaComo, RefreshDatabase;

    private const TARJETA_OK = '4242 4242 4242 4242';

    private function suscripcionDe(string $codigoOrg): Suscripcion
    {
        return Suscripcion::sinFiltroOrganizacion()->whereHas('organizacion', fn ($q) => $q->where('codigo', $codigoOrg))->firstOrFail();
    }

    private function datosPago(array $extra = []): array
    {
        return $extra + ['plan' => 'business', 'ciclo' => 'mensual', 'titular' => 'Valeria Núñez', 'numero' => self::TARJETA_OK, 'vencimiento' => '12/'.now()->addYears(3)->format('y'), 'cvv' => '123'];
    }

    public function test_landing_muestra_los_planes_con_precios_en_soles(): void
    {
        $this->get('/')->assertOk()
            ->assertSee(['Starter', 'Business', 'Enterprise'])
            ->assertSee(['S/ 149', 'S/ 449', 'S/ 1,190'])
            ->assertSee('Probar 14 días gratis')
            ->assertSee(route('registro', ['plan' => 'business', 'ciclo' => 'mensual']));

        // Con sesión, /inicio sigue mostrando la landing y / el dashboard
        $this->como('rosa.villanueva@andesmarket.pe')->get('/inicio')->assertOk()->assertViewIs('landing');
        $this->get('/')->assertOk()->assertViewMissing('planes');
    }

    public function test_registro_crea_organizacion_administrador_y_prueba_gratuita(): void
    {
        $this->get('/registro?plan=enterprise&ciclo=anual')->assertOk()->assertSee('Crea tu cuenta');

        $this->post('/registro', [
            'plan' => 'business', 'ciclo' => 'anual', 'razon_social' => 'Clínica San Pedro S.A.C.', 'ruc' => '20123456789',
            'sector' => 'Salud', 'nombre' => 'Carla Mendoza', 'email' => 'Carla.Mendoza@SanPedro.pe',
            'password' => 'Segura2026', 'password_confirmation' => 'Segura2026', 'terminos' => '1',
        ])->assertRedirect(route('dashboard'));

        $usuario = Usuario::sinFiltroOrganizacion()->where('email', 'carla.mendoza@sanpedro.pe')->firstOrFail();
        $this->assertAuthenticatedAs($usuario);
        $this->assertTrue($usuario->tieneRol('ADMIN_ORGANIZACION'));

        $organizacion = $usuario->organizacion;
        $this->assertSame('Business', $organizacion->plan->nombre);
        $this->assertSame(EstadoOrganizacion::Evaluacion, $organizacion->estado);
        $this->assertSame(9, $organizacion->categoriasTickets()->withoutGlobalScopes()->count());

        $suscripcion = $organizacion->suscripcion;
        $this->assertSame(EstadoSuscripcion::Prueba, $suscripcion->estado);
        $this->assertSame('anual', $suscripcion->ciclo->value);
        $this->assertEquals(4490, (float) $suscripcion->precio);
        $this->assertSame(14, $suscripcion->diasDePrueba());

        $this->get('/')->assertOk()->assertSee('Prueba gratuita del plan')->assertSee('14 días');
    }

    public function test_registro_valida_correo_existente_y_terminos(): void
    {
        $this->post('/registro', [
            'plan' => 'starter', 'ciclo' => 'mensual', 'razon_social' => 'Otra empresa', 'nombre' => 'Ana',
            'email' => 'ana.torres@andesmarket.pe', 'password' => 'Segura2026', 'password_confirmation' => 'Segura2026',
        ])->assertSessionHasErrors(['email', 'terminos']);
        $this->assertGuest();
    }

    public function test_pago_aprobado_activa_el_plan_y_la_organizacion(): void
    {
        $this->como('valeria.nunez@horizonte.edu.pe')->get('/suscripcion')->assertOk()->assertSee('Activar plan Starter');
        $this->get('/suscripcion/pagar?plan=business&ciclo=mensual')->assertOk()->assertSee('S/ 529.82');

        $this->post('/suscripcion/pagar', $this->datosPago())->assertRedirect(route('suscripcion.index'));

        $pago = Pago::sinFiltroOrganizacion()->latest('id')->firstOrFail();
        $this->assertSame(EstadoPago::Aprobado, $pago->estado);
        $this->assertEquals([449.0, 80.82, 529.82], [(float) $pago->subtotal, (float) $pago->igv, (float) $pago->total]);
        $this->assertSame(['Visa', '4242'], [$pago->tarjeta_marca, $pago->tarjeta_ultimos4]);

        $suscripcion = $this->suscripcionDe('ORG-003');
        $this->assertSame(EstadoSuscripcion::Activa, $suscripcion->estado);
        $this->assertSame('Business', $suscripcion->plan->nombre);
        $this->assertTrue($suscripcion->periodo_fin->isSameDay(now()->addMonth()));
        $organizacion = Organizacion::where('codigo', 'ORG-003')->first();
        $this->assertSame(EstadoOrganizacion::Activa, $organizacion->estado);
        $this->assertSame('Business', $organizacion->plan->nombre);

        $this->get('/suscripcion')->assertSee($pago->codigo)->assertSee('Visa •••• 4242');
    }

    public function test_pago_rechazado_y_tarjeta_invalida_no_activan_el_plan(): void
    {
        $this->como('valeria.nunez@horizonte.edu.pe')->from('/suscripcion/pagar')
            ->post('/suscripcion/pagar', $this->datosPago(['numero' => '4000 0000 0000 0002']))
            ->assertRedirect('/suscripcion/pagar')->assertSessionHasErrors('numero');
        $this->assertSame(EstadoPago::Rechazado, Pago::sinFiltroOrganizacion()->latest('id')->first()->estado);
        $this->assertSame(EstadoSuscripcion::Prueba, $this->suscripcionDe('ORG-003')->estado);

        // Número que no pasa Luhn y tarjeta vencida: ni siquiera se intenta el cobro
        $pagos = Pago::sinFiltroOrganizacion()->count();
        $this->post('/suscripcion/pagar', $this->datosPago(['numero' => '4242 4242 4242 4241', 'vencimiento' => '01/20']))
            ->assertSessionHasErrors(['numero', 'vencimiento']);
        $this->assertSame($pagos, Pago::sinFiltroOrganizacion()->count());
    }

    public function test_cambio_de_plan_descuenta_el_tiempo_no_usado(): void
    {
        // Andes pagó Enterprise anual hace 4 meses: al pasar a Business anual recibe crédito
        $this->como('rosa.villanueva@andesmarket.pe')->get('/suscripcion/pagar?plan=business&ciclo=anual')
            ->assertOk()->assertSee('Crédito por el tiempo no usado')
            ->assertViewHas('cotizacion', fn ($c) => $c['credito'] == 4490.0 && $c['total'] == 0.0 && $c['dias_extra'] > 200)
            ->assertSee('días adicionales');
    }

    public function test_cancelar_y_reanudar_la_renovacion(): void
    {
        $this->como('rosa.villanueva@andesmarket.pe')->patch('/suscripcion/renovacion', ['accion' => 'cancelar'])->assertRedirect();
        $suscripcion = $this->suscripcionDe('ORG-001');
        $this->assertSame(EstadoSuscripcion::Cancelada, $suscripcion->estado);
        $this->assertFalse($suscripcion->renovacion_automatica);
        $this->assertTrue($suscripcion->vigente(), 'Sigue vigente hasta el fin del período pagado');
        $this->get('/tickets')->assertOk()->assertSee('La renovación está cancelada');

        $this->patch('/suscripcion/renovacion', ['accion' => 'reanudar'])->assertRedirect();
        $this->assertSame(EstadoSuscripcion::Activa, $this->suscripcionDe('ORG-001')->estado);
    }

    public function test_prueba_vencida_restringe_el_acceso(): void
    {
        $this->suscripcionDe('ORG-003')->update(['prueba_hasta' => now()->subDay()]);
        $this->artisan('suscripciones:revisar')->assertSuccessful();
        $this->assertSame(EstadoSuscripcion::Vencida, $this->suscripcionDe('ORG-003')->estado);

        // El administrador solo puede ir a "Plan y facturación" para activar un plan
        $this->como('valeria.nunez@horizonte.edu.pe')->get('/tickets')->assertRedirect(route('suscripcion.index'));
        $this->get('/suscripcion')->assertOk()->assertSee('Reactivar plan');

        // Al pagar se recupera el acceso
        $this->post('/suscripcion/pagar', $this->datosPago(['plan' => 'starter']))->assertRedirect(route('suscripcion.index'));
        $this->get('/tickets')->assertOk();
    }

    public function test_suscripcion_vencida_bloquea_a_los_demas_roles_y_a_la_api(): void
    {
        $this->suscripcionDe('ORG-002')->update(['estado' => EstadoSuscripcion::Vencida]);

        $this->como('marco.rios@novatech.pe')->get('/')->assertStatus(402)->assertSee('La suscripción de tu organización venció');
        $token = $this->usuario('luis.ramirez@novatech.pe')->createToken('prueba')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/tickets')->assertStatus(402)->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'Activa un plan'));
    }

    public function test_renovacion_automatica_cobra_el_siguiente_periodo(): void
    {
        $suscripcion = $this->suscripcionDe('ORG-002');
        $suscripcion->update(['periodo_inicio' => now()->subMonth()->subDay(), 'periodo_fin' => now()->subDay()]);
        $pagos = Pago::sinFiltroOrganizacion()->where('organizacion_id', $suscripcion->organizacion_id)->count();

        $this->artisan('suscripciones:revisar')->expectsOutputToContain('renovadas: 1')->assertSuccessful();

        $suscripcion->refresh();
        $this->assertSame(EstadoSuscripcion::Activa, $suscripcion->estado);
        $this->assertTrue($suscripcion->periodo_fin->isFuture());
        $this->assertSame($pagos + 1, Pago::sinFiltroOrganizacion()->where('organizacion_id', $suscripcion->organizacion_id)->count());
    }

    public function test_starter_no_incluye_ia_avanzada_reportes_ni_api(): void
    {
        $this->como('valeria.nunez@horizonte.edu.pe')->get('/')->assertOk()
            ->assertDontSee(route('reportes.index'), false)->assertDontSee(route('asistente.index'), false);
        $this->get('/reportes')->assertForbidden();
        $this->get('/asistente')->assertForbidden();
        $this->getJson('/conocimiento-ia/buscar?q=vpn')->assertForbidden();

        $this->postJson('/api/v1/token', ['email' => 'valeria.nunez@horizonte.edu.pe', 'password' => 'password'])
            ->assertForbidden()->assertJsonPath('mensaje', fn ($m) => str_contains($m, 'API REST'));

        // Business sí incluye reportes y la API
        $this->como('patricia.gomez@novatech.pe')->get('/reportes')->assertOk();
    }

    public function test_limites_del_plan_impiden_crear_mas_registros(): void
    {
        $horizonte = Organizacion::where('codigo', 'ORG-003')->first();
        PlanSaas::where('nombre', 'Starter')->update([
            'limite_activos' => Activo::sinFiltroOrganizacion()->where('organizacion_id', $horizonte->id)->count(),
            'limite_usuarios' => Usuario::sinFiltroOrganizacion()->where('organizacion_id', $horizonte->id)->where('estado', 'activo')->count(),
        ]);

        $this->como('valeria.nunez@horizonte.edu.pe')->ajax()
            ->post('/activos', ['nombre' => 'PC-AULA-01', 'tipo' => 'laptop', 'estado' => 'operativo'])
            ->assertUnprocessable()->assertJsonValidationErrors('limite')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'El plan Starter permite hasta'));

        $this->ajax()->post('/usuarios', [
            'nombre' => 'Nuevo Técnico', 'email' => 'nuevo@horizonte.edu.pe', 'rol' => 'TECNICO', 'estado' => 'activo',
            'password' => 'secreta123', 'password_confirmation' => 'secreta123',
        ])->assertUnprocessable()->assertJsonValidationErrors('limite');

        $this->get('/suscripcion')->assertOk()->assertSee('Uso del plan');
    }

    public function test_solo_el_administrador_de_la_organizacion_gestiona_la_suscripcion(): void
    {
        $this->como('ana.torres@andesmarket.pe')->get('/suscripcion')->assertForbidden();
        $this->como('admin@servicecloud.ai')->get('/suscripcion')->assertForbidden();
        $this->como('rosa.villanueva@andesmarket.pe')->get('/')->assertSee(route('suscripcion.index'), false);
    }
}
