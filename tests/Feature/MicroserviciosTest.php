<?php

namespace Tests\Feature;

use App\Models\CategoriaTicket;
use App\Models\ConfiguracionOrganizacion;
use App\Models\Ticket;
use App\Models\TicketComentario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ActuaComo;
use Tests\TestCase;

/**
 * Integración del Core con los microservicios de IA y de Reportes. Los servicios se simulan con
 * Http::fake: aquí se prueba el contrato (cabeceras de contexto, permisos, tenant y degradación).
 */
class MicroserviciosTest extends TestCase
{
    use ActuaComo, RefreshDatabase;

    private const IA = 'http://ia.test';

    private const REPORTES = 'http://reportes.test';

    private function conIa(): void
    {
        config(['servicecloud.microservicios.ia' => self::IA, 'servicecloud.microservicios.clave' => 'clave-de-pruebas']);
    }

    private function analisis(Ticket $ticket, ?int $categoriaId = null): array
    {
        return [
            'ticket' => ['id' => $ticket->id, 'codigo' => $ticket->codigo],
            'clasificacion' => [
                'id' => 77, 'tipo' => 'Incidente de rendimiento', 'confianza' => 0.94, 'categoria_id' => $categoriaId,
                'categoria' => 'Aplicaciones', 'prioridad_sugerida' => 'critica', 'explicacion' => '...', 'terminos_clave' => [], 'aceptada' => null,
            ],
            'recomendacion' => [
                'id' => 5, 'diagnostico' => 'Encaja con un incidente de rendimiento.', 'confianza' => 0.9,
                'causas_probables' => ['Consulta SQL lenta o sin índices', 'Saturación del pool de conexiones'],
                'pasos_sugeridos' => ['Revisar el plan de ejecución', 'Medir el pool de conexiones'],
            ],
            'fuentes' => [['articulo_id' => 2, 'codigo' => 'KB-002', 'titulo' => 'Errores por agotamiento de conexiones', 'icono' => 'database', 'relevancia' => 0.91]],
        ];
    }

    // ------------------------------------------------------------------ degradación

    public function test_sin_ia_configurada_las_pantallas_avisan_y_la_api_responde_503(): void
    {
        $this->como('ana.torres@andesmarket.pe');

        $this->get(route('asistente.index'))->assertOk()->assertSee('IA no disponible');
        $this->get(route('logs.index'))->assertOk()->assertSee('IA no disponible');
        $this->postJson(route('asistente.mensaje'), ['mensaje' => 'Hola'])->assertStatus(503)->assertJsonStructure(['mensaje']);
        $this->get(route('tickets.show', 'TKT-2026-00010'))->assertOk()->assertDontSee('id="panelIa"', false);
    }

    public function test_si_la_ia_se_cae_el_core_responde_503_sin_romperse(): void
    {
        $this->conIa();
        Http::fake([self::IA.'/*' => Http::response(['detail' => 'error'], 500)]);

        $this->como('ana.torres@andesmarket.pe')->postJson(route('logs.analizar'), ['logs' => 'ERROR timeout'])->assertStatus(503);
        $this->get(route('asistente.index'))->assertOk()->assertSee('IA no disponible');
    }

    // ------------------------------------------------------------------ asistente y logs

    public function test_asistente_envia_el_contexto_del_usuario_y_la_clave_de_servicio(): void
    {
        $this->conIa();
        Http::fake([self::IA.'/api/ia/v1/asistente/mensajes' => Http::response([
            'conversacion_id' => 9, 'intencion' => 'sla', 'motor' => 'local', 'respuesta' => '**TKT-2026-00010** en riesgo', 'fuentes' => [],
        ])]);
        $ana = $this->usuario('ana.torres@andesmarket.pe');

        $this->actingAs($ana)->postJson(route('asistente.mensaje'), ['mensaje' => '¿Qué tickets están en riesgo?'])
            ->assertOk()->assertJsonPath('conversacion_id', 9)->assertJsonPath('motor', 'local');

        Http::assertSent(fn (PeticionHttp $p) => $p->hasHeader('X-Servicio-Clave', 'clave-de-pruebas')
            && $p->hasHeader('X-Usuario-Id', (string) $ana->id)
            && $p->hasHeader('X-Organizacion-Id', (string) $ana->organizacion_id)
            && $p->hasHeader('X-Rol', 'SUPERVISOR')
            && $p['mensaje'] === '¿Qué tickets están en riesgo?');
    }

    public function test_solicitante_no_accede_al_asistente_ni_a_logs(): void
    {
        $this->conIa();
        Http::fake();
        $this->como('lucia.vega@andesmarket.pe');

        $this->get(route('asistente.index'))->assertForbidden();
        $this->postJson(route('asistente.mensaje'), ['mensaje' => 'Hola'])->assertForbidden();
        $this->postJson(route('logs.analizar'), ['logs' => 'ERROR'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_analizar_logs_valida_la_entrada(): void
    {
        $this->conIa();
        Http::fake();

        $this->como('maria.pena@andesmarket.pe')->postJson(route('logs.analizar'), ['logs' => ''])
            ->assertUnprocessable()->assertJsonPath('errors.logs.0', 'Pega al menos una línea antes de analizar.');
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ ticket

    public function test_panel_ia_del_ticket_y_aplicar_recomendacion(): void
    {
        $this->conIa();
        $ticket = Ticket::where('codigo', 'TKT-2026-00010')->firstOrFail();
        Http::fake([
            self::IA.'/api/ia/v1/tickets/*/analisis' => Http::response($this->analisis($ticket)),
            self::IA.'/api/ia/v1/clasificaciones/77/retroalimentacion' => Http::response(['id' => 77, 'aceptada' => true]),
            self::IA.'/api/ia/v1/salud' => Http::response(['estado' => 'ok']),
        ]);
        $this->como('ana.torres@andesmarket.pe');

        $this->get(route('tickets.show', $ticket))->assertOk()->assertSee('id="panelIa"', false)->assertSee('AI Classification');
        $this->getJson(route('tickets.ia', $ticket))->assertOk()
            ->assertJsonPath('clasificacion.tipo', 'Incidente de rendimiento')->assertJsonPath('fuentes.0.codigo', 'KB-002');

        $this->ajax()->post(route('tickets.ia.aplicar', $ticket))->assertOk();
        $nota = TicketComentario::where('ticket_id', $ticket->id)->latest('id')->firstOrFail();
        $this->assertTrue($nota->es_interno);
        $this->assertStringContainsString('1. Revisar el plan de ejecución', $nota->contenido);
        Http::assertSent(fn (PeticionHttp $p) => str_ends_with($p->url(), '/clasificaciones/77/retroalimentacion') && $p['aceptada'] === true);
    }

    public function test_rag_deshabilitado_oculta_las_fuentes(): void
    {
        $this->conIa();
        $ticket = Ticket::where('codigo', 'TKT-2026-00010')->firstOrFail();
        ConfiguracionOrganizacion::firstOrCreate(['organizacion_id' => $ticket->organizacion_id])->update(['rag_habilitado' => false]);
        Http::fake([self::IA.'/*' => Http::response($this->analisis($ticket))]);

        $this->como('ana.torres@andesmarket.pe')->getJson(route('tickets.ia', $ticket))
            ->assertOk()->assertJsonPath('rag_deshabilitado', true)->assertJsonCount(0, 'fuentes');
    }

    public function test_solicitante_no_ve_el_analisis_ia_del_ticket(): void
    {
        $this->conIa();
        Http::fake();
        $ticket = Ticket::where('codigo', 'TKT-2026-00010')->firstOrFail();

        $this->actingAs($ticket->solicitante)->getJson(route('tickets.ia', $ticket))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_otro_tenant_no_puede_pedir_el_analisis(): void
    {
        $this->conIa();
        Http::fake();
        $ticket = Ticket::where('codigo', 'TKT-2026-00010')->firstOrFail();

        $this->como('luis.ramirez@novatech.pe')->getJson(route('tickets.ia', $ticket))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_ticket_nuevo_se_clasifica_y_recibe_la_categoria_sugerida(): void
    {
        $this->conIa();
        $orgId = $this->usuario('lucia.vega@andesmarket.pe')->organizacion_id;
        $categoria = CategoriaTicket::where('organizacion_id', $orgId)->where('nombre', 'Aplicaciones')->firstOrFail();
        Http::fake(function (PeticionHttp $p) use ($categoria) {
            $ticket = Ticket::latest('id')->first();

            return Http::response($this->analisis($ticket, $categoria->id));
        });

        $this->como('lucia.vega@andesmarket.pe')->ajax()->post('/tickets', [
            'titulo' => 'El CRM está muy lento', 'descripcion' => 'Tarda más de 30 segundos al consultar clientes.',
            'tipo' => 'incidente', 'impacto' => 'medio', 'urgencia' => 'media',
        ])->assertOk();

        $ticket = Ticket::latest('id')->firstOrFail();
        $this->assertSame($categoria->id, $ticket->categoria_id);
        $this->assertNotSame('critica', $ticket->prioridad->value, 'Sin prioridad_automatica no se cambia la prioridad');
        $this->assertTrue($ticket->historial()->where('campo', 'ia')->where('valor_nuevo', 'like', '%rendimiento con 94% de confianza%')->exists());
    }

    public function test_clasificacion_automatica_desactivada_no_llama_a_la_ia(): void
    {
        $this->conIa();
        Http::fake();
        $orgId = $this->usuario('lucia.vega@andesmarket.pe')->organizacion_id;
        ConfiguracionOrganizacion::firstOrCreate(['organizacion_id' => $orgId])->update(['clasificacion_automatica' => false]);

        $this->como('lucia.vega@andesmarket.pe')->ajax()->post('/tickets', [
            'titulo' => 'No imprime', 'descripcion' => 'La impresora no responde.', 'tipo' => 'incidente', 'impacto' => 'bajo', 'urgencia' => 'baja',
        ])->assertOk();
        Http::assertNothingSent();
    }

    public function test_configuracion_guarda_los_interruptores_de_ia(): void
    {
        $rosa = $this->usuario('rosa.villanueva@andesmarket.pe');
        $this->actingAs($rosa)->post(route('configuracion.guardar'), [
            'email_activo' => 1, 'push_activo' => 1, 'in_app_activo' => 1,
            'clasificacion_automatica' => 0, 'prioridad_automatica' => 1, 'rag_habilitado' => 0,
        ])->assertRedirect();

        $config = ConfiguracionOrganizacion::find($rosa->organizacion_id);
        $this->assertFalse($config->clasificacion_automatica);
        $this->assertTrue($config->prioridad_automatica);
        $this->assertFalse($config->rag_habilitado);
    }

    // ------------------------------------------------------------------ reportes

    public function test_reportes_usan_el_microservicio_y_vuelven_al_calculo_local_si_falla(): void
    {
        config(['servicecloud.microservicios.reportes' => self::REPORTES]);
        Http::fakeSequence(self::REPORTES.'/*')
            ->push(['conteos' => ['mesa_ayuda' => 41, 'sla' => 40, 'servicios' => 3, 'tecnicos' => 2, 'incidencias' => 1]])
            ->push("\u{FEFF}Código,Título\nTKT-2026-00010,Remoto\n", 200, ['Content-Type' => 'text/csv'])
            ->push(['mensaje' => 'caído'], 500);
        $this->como('ana.torres@andesmarket.pe');

        $this->get(route('reportes.index'))->assertOk()->assertSee('41');
        $csv = $this->get(route('reportes.descargar', ['reporte' => 'sla']));
        $csv->assertOk()->assertHeader('X-Generado-Por', 'microservicio-reportes');
        $this->assertStringContainsString('TKT-2026-00010,Remoto', $csv->getContent());

        // Tercera llamada: el microservicio responde 500 → el Core genera el CSV localmente
        $local = $this->get(route('reportes.descargar', ['reporte' => 'sla']));
        $local->assertOk();
        $this->assertNull($local->headers->get('X-Generado-Por'));
    }

    // ------------------------------------------------------------------ introspección

    public function test_yo_devuelve_id_y_organizacion_para_los_microservicios(): void
    {
        $token = $this->postJson('/api/v1/token', ['email' => 'ana.torres@andesmarket.pe', 'password' => 'password', 'dispositivo' => 'tests'])
            ->assertCreated()->json('token');
        $ana = $this->usuario('ana.torres@andesmarket.pe');

        $this->withToken($token)->getJson('/api/v1/yo')->assertOk()
            ->assertJsonPath('id', $ana->id)->assertJsonPath('organizacion_id', $ana->organizacion_id)->assertJsonPath('rol', 'SUPERVISOR');
    }
}
