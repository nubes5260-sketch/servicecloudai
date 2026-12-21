<?php

namespace Tests\Feature;

use App\Enums\EstadoTicket;
use App\Mail\NotificacionPorCorreo;
use App\Models\ConfiguracionOrganizacion;
use App\Models\EntregaNotificacion;
use App\Models\Notificacion;
use App\Models\Organizacion;
use App\Models\PreferenciaNotificacion;
use App\Models\Ticket;
use App\Models\TicketHistorial;
use App\Services\Notificaciones\CanalWhatsapp;
use App\Services\Notificaciones\EntregaNotificaciones;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\ActuaComo;
use Tests\TestCase;

/**
 * Observaciones del docente (20/12/2026): los avisos de la campana también llegan por correo y
 * WhatsApp, y los tickets resueltos sin confirmación se cierran solos (72 h por defecto).
 */
class NotificacionesExternasYCierreTest extends TestCase
{
    use ActuaComo, RefreshDatabase;

    /**
     * Respuesta simulada del proveedor de WhatsApp; cada test puede cambiarla.
     * [cuerpo, código] o una función que recibe la petición (WAHA hace dos llamadas distintas).
     *
     * @var array|\Closure
     */
    private $twilio = [['sid' => 'SMprueba123'], 201];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'servicecloud.notificaciones.whatsapp' => 'twilio',
            'services.twilio.sid' => 'ACprueba',
            'services.twilio.token' => 'secreto',
            'services.twilio.whatsapp_desde' => '+14155238886',
        ]);
        Mail::fake();
        Http::fake(fn (PeticionHttp $peticion) => is_callable($this->twilio) ? ($this->twilio)($peticion) : Http::response(...$this->twilio));
    }

    private function ticket(string $codigo): Ticket
    {
        return Ticket::sinFiltroOrganizacion()->where('codigo', $codigo)->firstOrFail();
    }

    /** TKT-2026-00010 (Lucía la solicitó, María la atiende) pasa a "Resuelto" ahora. */
    private function resolver(): Ticket
    {
        $ticket = $this->ticket('TKT-2026-00010');
        app(TicketService::class)->cambiarEstado($ticket, EstadoTicket::Resuelto, $this->usuario('maria.pena@andesmarket.pe'), 'Se reinició el servicio.');

        return $ticket->refresh();
    }

    // ------------------------------------------------------------------ correo y WhatsApp

    public function test_el_aviso_de_la_campana_tambien_sale_por_correo_y_whatsapp(): void
    {
        $lucia = $this->usuario('lucia.vega@andesmarket.pe');
        $lucia->update(['telefono' => '987 654 321']);

        $this->como('maria.pena@andesmarket.pe')
            ->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Ya reinicié el servicio, ¿puedes probar?'])
            ->assertRedirect();

        $notificacion = Notificacion::sinFiltroOrganizacion()->where('usuario_id', $lucia->id)->latest('id')->first();
        $this->assertSame('Nuevo mensaje en tu ticket', $notificacion->titulo);

        Mail::assertSent(NotificacionPorCorreo::class, fn ($correo) => $correo->hasTo('lucia.vega@andesmarket.pe')
            && $correo->notificacion->is($notificacion)
            && str_contains($correo->envelope()->subject, 'TKT-2026-00010'));
        Http::assertSent(fn (PeticionHttp $peticion) => $peticion['To'] === 'whatsapp:+51987654321'
            && $peticion['From'] === 'whatsapp:+14155238886'
            && str_contains($peticion['Body'], 'Nuevo mensaje en tu ticket'));

        $this->assertEqualsCanonicalizing(['email', 'whatsapp'], EntregaNotificacion::where('notificacion_id', $notificacion->id)->where('estado', 'enviada')->pluck('canal')->all());
        $this->assertSame('SMprueba123', EntregaNotificacion::where('notificacion_id', $notificacion->id)->where('canal', 'whatsapp')->value('proveedor_id'));
    }

    public function test_cada_canal_respeta_la_preferencia_del_usuario(): void
    {
        $lucia = $this->usuario('lucia.vega@andesmarket.pe');
        $lucia->update(['telefono' => '987654321']);
        PreferenciaNotificacion::updateOrCreate(['usuario_id' => $lucia->id], ['email_activo' => false, 'push_activo' => false, 'in_app_activo' => true]);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola']);

        Mail::assertNothingSent();
        Http::assertNothingSent();
        $this->assertSame(0, EntregaNotificacion::count());
    }

    public function test_sin_celular_registrado_solo_sale_el_correo(): void
    {
        $this->usuario('lucia.vega@andesmarket.pe')->update(['telefono' => null]);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola']);

        Mail::assertSent(NotificacionPorCorreo::class);
        Http::assertNothingSent();
    }

    public function test_con_plantilla_se_envian_solo_las_variables_configuradas(): void
    {
        config([
            'services.twilio.plantilla' => 'HXplantilla123',
            'services.twilio.plantilla_variables' => 'asunto, fecha',
        ]);
        $this->usuario('lucia.vega@andesmarket.pe')->update(['telefono' => '987654321']);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => "Hola\ncon salto"])->assertRedirect();

        Http::assertSent(function (PeticionHttp $peticion) {
            $variables = json_decode($peticion['ContentVariables'], true);

            return $peticion['ContentSid'] === 'HXplantilla123'
                && ! isset($peticion['Body'])
                && array_keys($variables) === [1, 2]   // json_decode convierte "1" y "2" en enteros
                && $variables['1'] === 'TKT-2026-00010 · Nuevo mensaje en tu ticket'
                && preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#', $variables['2']) === 1;
        });
    }

    public function test_con_meta_sale_el_texto_completo_o_la_plantilla(): void
    {
        config([
            'servicecloud.notificaciones.whatsapp' => 'meta',
            'services.whatsapp_meta.token' => 'EAAprueba',
            'services.whatsapp_meta.telefono_id' => '1234567890',
        ]);
        $this->twilio = [['messages' => [['id' => 'wamid.prueba']]], 200];
        $this->usuario('lucia.vega@andesmarket.pe')->update(['telefono' => '987654321']);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola'])->assertRedirect();

        Http::assertSent(fn (PeticionHttp $peticion) => $peticion->url() === 'https://graph.facebook.com/v25.0/1234567890/messages'
            && $peticion->hasHeader('Authorization', 'Bearer EAAprueba')
            && $peticion['to'] === '51987654321'
            && $peticion['type'] === 'text'
            && str_contains($peticion['text']['body'], 'Nuevo mensaje en tu ticket'));
        $this->assertSame('wamid.prueba', EntregaNotificacion::where('canal', 'whatsapp')->latest('id')->value('proveedor_id'));

        // Con plantilla aprobada: nombre, idioma y las variables en orden
        config(['services.whatsapp_meta.plantilla' => 'aviso_ticket', 'services.whatsapp_meta.plantilla_variables' => 'asunto,mensaje']);
        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Otra vez'])->assertRedirect();

        Http::assertSent(fn (PeticionHttp $peticion) => ($peticion['type'] ?? null) === 'template'
            && $peticion['template']['name'] === 'aviso_ticket'
            && $peticion['template']['language']['code'] === 'es'
            && $peticion['template']['components'][0]['parameters'][0]['text'] === 'TKT-2026-00010 · Nuevo mensaje en tu ticket'
            && count($peticion['template']['components'][0]['parameters']) === 2);
    }

    public function test_con_waha_se_confirma_el_numero_y_se_envia_el_texto(): void
    {
        config([
            'servicecloud.notificaciones.whatsapp' => 'waha',
            'services.waha.url' => 'http://waha:3000',
            'services.waha.clave' => 'clave-waha',
        ]);
        $this->twilio = fn (PeticionHttp $peticion) => str_contains($peticion->url(), 'check-exists')
            ? Http::response(['numberExists' => true, 'chatId' => '123456789@lid'])
            : Http::response(['id' => ['_serialized' => 'true_123456789@lid_3EB0ABC']], 201);
        $this->usuario('lucia.vega@andesmarket.pe')->update(['telefono' => '987654321']);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola'])->assertRedirect();

        Http::assertSent(fn (PeticionHttp $peticion) => str_starts_with($peticion->url(), 'http://waha:3000/api/contacts/check-exists?')
            && str_contains($peticion->url(), 'phone=51987654321')
            && $peticion->hasHeader('X-Api-Key', 'clave-waha'));
        Http::assertSent(fn (PeticionHttp $peticion) => $peticion->url() === 'http://waha:3000/api/sendText'
            && $peticion['session'] === 'default'
            && $peticion['chatId'] === '123456789@lid'
            && str_contains($peticion['text'], 'Nuevo mensaje en tu ticket'));
        $this->assertSame('true_123456789@lid_3EB0ABC', EntregaNotificacion::where('canal', 'whatsapp')->latest('id')->value('proveedor_id'));
    }

    public function test_con_waha_sin_numero_vinculado_queda_el_motivo(): void
    {
        config(['servicecloud.notificaciones.whatsapp' => 'waha', 'services.waha.clave' => 'clave-waha']);
        $this->twilio = [['error' => 'Session status is not as expected. Try again later or restart the session', 'status' => 'SCAN_QR_CODE'], 422];
        $this->usuario('lucia.vega@andesmarket.pe')->update(['telefono' => '987654321']);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola'])->assertRedirect();

        $fallida = EntregaNotificacion::where('canal', 'whatsapp')->latest('id')->first();
        $this->assertSame('fallida', $fallida->estado);
        $this->assertStringContainsString('WAHA 422: Session status is not as expected', $fallida->detalle);
        $this->assertStringContainsString('(sesión SCAN_QR_CODE)', $fallida->detalle);
    }

    public function test_si_meta_rechaza_el_envio_queda_el_motivo(): void
    {
        config([
            'servicecloud.notificaciones.whatsapp' => 'meta',
            'services.whatsapp_meta.token' => 'EAAprueba',
            'services.whatsapp_meta.telefono_id' => '1234567890',
        ]);
        $this->twilio = [['error' => ['message' => '(#131030) Recipient phone number not in allowed list', 'code' => 131030]], 400];
        $this->usuario('lucia.vega@andesmarket.pe')->update(['telefono' => '987654321']);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola'])->assertRedirect();

        $fallida = EntregaNotificacion::where('canal', 'whatsapp')->latest('id')->first();
        $this->assertSame('fallida', $fallida->estado);
        $this->assertStringContainsString('Meta 400: (#131030) Recipient phone number not in allowed list', $fallida->detalle);
    }

    public function test_variables_de_plantilla_sin_saltos_de_linea_y_campo_invalido(): void
    {
        $this->assertSame(['1' => 'Uno dos', '2' => 'ServiceCloud AI'], CanalWhatsapp::variablesPlantilla('mensaje,codigo', 'T', "Uno\n\n dos", 'http://x'));
        $this->assertSame([], CanalWhatsapp::variablesPlantilla('', 'T', 'M', 'http://x'));

        $this->expectException(\RuntimeException::class);
        CanalWhatsapp::variablesPlantilla('titulo,otro', 'T', 'M', 'http://x');
    }

    public function test_si_el_proveedor_falla_queda_registrado_y_el_sistema_sigue(): void
    {
        $this->twilio = [['message' => 'The To number is not a valid WhatsApp user'], 400];
        $this->usuario('lucia.vega@andesmarket.pe')->update(['telefono' => '+51 900 000 999']);

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola'])->assertRedirect();

        $fallida = EntregaNotificacion::where('canal', 'whatsapp')->latest('id')->first();
        $this->assertSame('fallida', $fallida->estado);
        $this->assertStringContainsString('not a valid WhatsApp user', $fallida->detalle);
    }

    public function test_la_cuota_mensual_de_whatsapp_del_plan_se_respeta(): void
    {
        $lucia = $this->usuario('lucia.vega@andesmarket.pe');
        $lucia->update(['telefono' => '987654321']);
        $organizacion = Organizacion::with('plan')->find($lucia->organizacion_id);
        $entregas = app(EntregaNotificaciones::class);
        $limite = $entregas->usoWhatsapp($organizacion)['limite'];
        $this->assertNotNull($limite);

        $base = Notificacion::sinFiltroOrganizacion()->where('organizacion_id', $organizacion->id)->value('id');
        EntregaNotificacion::insert(array_fill(0, $limite, [
            'organizacion_id' => $organizacion->id, 'notificacion_id' => $base, 'canal' => 'whatsapp',
            'destino' => '+51987654321', 'estado' => 'enviada', 'creado_en' => now(),
        ]));

        $this->como('maria.pena@andesmarket.pe')->post('/tickets/TKT-2026-00010/comentarios', ['contenido' => 'Hola']);

        Http::assertNothingSent();
        $this->assertSame('omitida', EntregaNotificacion::where('canal', 'whatsapp')->latest('id')->value('estado'));
        Mail::assertSent(NotificacionPorCorreo::class); // el correo no tiene cuota

        $this->como('rosa.villanueva@andesmarket.pe')->get('/suscripcion')->assertOk()->assertSee('Avisos por WhatsApp este mes');
    }

    public function test_normaliza_celulares_peruanos_e_internacionales(): void
    {
        $this->assertSame('+51987654321', CanalWhatsapp::normalizar('987 654 321'));
        $this->assertSame('+51987654321', CanalWhatsapp::normalizar('+51 987-654-321'));
        $this->assertSame('+14155238886', CanalWhatsapp::normalizar('+1 (415) 523-8886'));
        $this->assertNull(CanalWhatsapp::normalizar('12345'));
        $this->assertNull(CanalWhatsapp::normalizar(null));
    }

    public function test_el_usuario_registra_su_celular_en_configuracion(): void
    {
        $preferencias = ['email_activo' => '1', 'push_activo' => '1', 'in_app_activo' => '1'];

        $this->como('lucia.vega@andesmarket.pe')->post('/configuracion', $preferencias + ['telefono' => 'abc'])->assertSessionHasErrors('telefono');
        $this->post('/configuracion', $preferencias + ['telefono' => '987 654 321'])->assertSessionHas('ok');

        $this->assertSame('987 654 321', $this->usuario('lucia.vega@andesmarket.pe')->telefono);
        $this->get('/configuracion')->assertOk()->assertSee('WhatsApp al celular')->assertSee('987 654 321');
    }

    // ------------------------------------------------------------------ cierre automático

    public function test_recuerda_24_horas_antes_y_cierra_a_las_72_horas_sin_confirmacion(): void
    {
        $ticket = $this->resolver();
        $lucia = $this->usuario('lucia.vega@andesmarket.pe');
        $recordatorios = fn () => Notificacion::sinFiltroOrganizacion()->where('ticket_id', $ticket->id)
            ->where('usuario_id', $lucia->id)->where('titulo', 'Confirma la solución de tu ticket')->count();

        $this->travel(47)->hours();
        $this->artisan('tickets:cerrar-resueltos')->assertSuccessful();
        $this->assertSame(0, $recordatorios());

        $this->travel(2)->hours(); // 49 h: faltan menos de 24 h
        $this->artisan('tickets:cerrar-resueltos')->assertSuccessful();
        $this->artisan('tickets:cerrar-resueltos')->assertSuccessful();
        $this->assertSame(1, $recordatorios(), 'un solo recordatorio por resolución');
        $this->assertSame(EstadoTicket::Resuelto, $ticket->refresh()->estado);

        $this->travel(24)->hours(); // 73 h
        $this->artisan('tickets:cerrar-resueltos')->assertSuccessful();

        $ticket->refresh();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->estado);
        $this->assertNotNull($ticket->cerrado_en);
        $this->assertTrue(TicketHistorial::where('ticket_id', $ticket->id)->where('campo', 'cierre')->whereNull('usuario_id')->exists());
        $this->assertTrue(Notificacion::sinFiltroOrganizacion()->where('ticket_id', $ticket->id)->where('usuario_id', $lucia->id)->where('titulo', 'Tu ticket fue cerrado')->exists());
        $this->assertTrue(Notificacion::sinFiltroOrganizacion()->where('ticket_id', $ticket->id)->where('titulo', 'Ticket cerrado automáticamente')->exists());

        $this->como('maria.pena@andesmarket.pe')->get('/tickets/TKT-2026-00010')->assertOk()->assertSee('Cierre automático: el solicitante no confirmó la solución en 72 horas.');
    }

    public function test_un_ticket_reabierto_no_se_cierra(): void
    {
        $ticket = $this->resolver();
        app(TicketService::class)->cambiarEstado($ticket, EstadoTicket::EnProgreso, $this->usuario('lucia.vega@andesmarket.pe'));

        $this->travel(80)->hours();
        $this->artisan('tickets:cerrar-resueltos')->assertSuccessful();

        $this->assertSame(EstadoTicket::EnProgreso, $ticket->refresh()->estado);
    }

    public function test_la_organizacion_define_o_desactiva_el_plazo(): void
    {
        $ticket = $this->resolver();
        $config = ConfiguracionOrganizacion::sinFiltroOrganizacion()->firstOrCreate(['organizacion_id' => $ticket->organizacion_id]);

        $config->update(['configuracion' => array_merge($config->configuracion ?? [], ['horas_cierre_automatico' => 0])]);
        $this->travel(200)->hours();
        $this->artisan('tickets:cerrar-resueltos')->assertSuccessful();
        $this->assertSame(EstadoTicket::Resuelto, $ticket->refresh()->estado);

        $config->update(['configuracion' => array_merge($config->configuracion ?? [], ['horas_cierre_automatico' => 168])]);
        $this->artisan('tickets:cerrar-resueltos')->assertSuccessful();
        $this->assertSame(EstadoTicket::Cerrado, $ticket->refresh()->estado);
    }

    public function test_el_plazo_se_configura_y_el_solicitante_ve_la_fecha_de_cierre(): void
    {
        $preferencias = ['email_activo' => '1', 'push_activo' => '1', 'in_app_activo' => '1'];
        $this->como('rosa.villanueva@andesmarket.pe')->post('/configuracion', $preferencias + ['horas_cierre_automatico' => '50'])
            ->assertSessionHasErrors('horas_cierre_automatico');
        $this->post('/configuracion', $preferencias + ['horas_cierre_automatico' => '48'])->assertSessionHas('ok');

        $ticket = $this->resolver();
        $this->assertSame(48, ConfiguracionOrganizacion::sinFiltroOrganizacion()->find($ticket->organizacion_id)->configuracion['horas_cierre_automatico']);

        $this->como('lucia.vega@andesmarket.pe')->get('/tickets/TKT-2026-00010')->assertOk()
            ->assertSee('Si no respondes, se cerrará automáticamente el');
    }
}
