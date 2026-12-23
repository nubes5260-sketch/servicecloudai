<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Observabilidad (Unidad III): salud agregada, logs de peticiones lentas/5xx y alerta salud:vigilar. */
class ObservabilidadTest extends TestCase
{
    use RefreshDatabase;

    private const IA = 'http://ia.prueba';

    private const REPORTES = 'http://reportes.prueba';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'servicecloud.microservicios.ia' => self::IA,
            'servicecloud.microservicios.reportes' => self::REPORTES,
            'servicecloud.observabilidad.alerta_correo' => 'equipo@ejemplo.test, guardia@ejemplo.test',
            'servicecloud.observabilidad.fallas_para_alertar' => 2,
        ]);
    }

    /** Código HTTP que devuelve cada /salud simulado (se puede cambiar entre corridas). */
    private array $codigos = [];

    private function microservicios(int $ia = 200, int $reportes = 200): void
    {
        $this->codigos = [self::IA => $ia, self::REPORTES => $reportes];
        Http::fake(function ($peticion) {
            foreach ($this->codigos as $base => $codigo) {
                if (str_starts_with($peticion->url(), $base.'/salud')) {
                    return Http::response(['estado' => 'ok'], $codigo);
                }
            }

            return Http::response([], 404);
        });
    }

    public function test_salud_agregada_responde_200_con_todos_los_componentes(): void
    {
        $this->microservicios();

        $this->getJson('/api/v1/salud')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('estado', 'ok')
            ->assertJsonPath('componentes.base_datos.estado', 'ok')
            ->assertJsonPath('componentes.base_datos.critico', true)
            ->assertJsonPath('componentes.cache.estado', 'ok')
            ->assertJsonPath('componentes.ia.estado', 'ok')
            ->assertJsonPath('componentes.reportes.estado', 'ok')
            ->assertJsonStructure(['componentes' => ['base_datos' => ['ms']], 'revisado_en']);
    }

    public function test_un_microservicio_caido_deja_el_sistema_degradado_con_503_sin_detalles_internos(): void
    {
        $this->microservicios(ia: 503);

        $respuesta = $this->getJson('/api/v1/salud')
            ->assertStatus(503)
            ->assertJsonPath('estado', 'degradado')
            ->assertJsonPath('componentes.ia.estado', 'error')
            ->assertJsonPath('componentes.ia.error', 'RequestException')
            ->assertJsonPath('componentes.reportes.estado', 'ok');

        $this->assertStringNotContainsString(self::IA, $respuesta->getContent());
    }

    public function test_sin_url_de_microservicio_no_cuenta_como_falla(): void
    {
        config(['servicecloud.microservicios.ia' => null, 'servicecloud.microservicios.reportes' => null]);

        $this->getJson('/api/v1/salud')->assertOk()->assertJsonPath('componentes.ia.estado', 'no_configurado');
    }

    public function test_registra_las_peticiones_lentas_y_las_respuestas_5xx(): void
    {
        Route::get('/prueba-observabilidad/falla', fn () => abort(500));
        Route::get('/prueba-observabilidad/ok', fn () => 'ok');
        Route::get('/prueba-observabilidad/lenta', function () {
            usleep(5000);

            return 'ok';
        });
        Log::spy();

        config(['servicecloud.observabilidad.peticion_lenta_ms' => 600000]);
        $this->get('/prueba-observabilidad/ok')->assertOk();
        Log::shouldNotHaveReceived('warning');

        $this->get('/prueba-observabilidad/falla', ['X-Request-Id' => 'req-123'])->assertStatus(500);
        Log::shouldHaveReceived('error')->withArgs(fn ($mensaje, $contexto) => $mensaje === 'respuesta_5xx'
            && $contexto['estado'] === 500 && $contexto['request_id'] === 'req-123' && $contexto['ruta'] === '/prueba-observabilidad/falla');

        config(['servicecloud.observabilidad.peticion_lenta_ms' => 1]);
        $this->get('/prueba-observabilidad/lenta')->assertOk();
        Log::shouldHaveReceived('warning')->withArgs(fn ($mensaje, $contexto = []) => $mensaje === 'peticion_lenta' && $contexto['estado'] === 200);
    }

    public function test_vigilar_alerta_tras_dos_fallas_seguidas_una_sola_vez_y_avisa_al_recuperarse(): void
    {
        $correos = [];
        Event::listen(MessageSent::class, function (MessageSent $evento) use (&$correos) {
            $correos[] = $evento->message->getSubject();
        });

        $this->microservicios(reportes: 500);
        $this->artisan('salud:vigilar')->assertSuccessful();
        $this->assertSame([], $correos, 'Una sola falla no debe alertar');

        $this->artisan('salud:vigilar')->assertSuccessful();
        $this->assertSame(['[ServiceCloud AI] Alerta: reportes sin responder'], $correos);

        $this->artisan('salud:vigilar')->assertSuccessful();
        $this->assertCount(1, $correos, 'La alerta no se repite mientras siga activa');

        $this->codigos[self::REPORTES] = 200;
        $this->artisan('salud:vigilar')->assertSuccessful();
        $this->assertSame('[ServiceCloud AI] Servicio recuperado', end($correos));
        $this->assertCount(2, $correos);
    }

    public function test_vigilar_sin_destinatarios_solo_registra_en_el_log(): void
    {
        config(['servicecloud.observabilidad.alerta_correo' => null, 'servicecloud.observabilidad.fallas_para_alertar' => 1]);
        $this->microservicios(ia: 500);
        Event::fake([MessageSent::class]);
        Log::spy();

        $this->artisan('salud:vigilar')->assertSuccessful();

        Event::assertNotDispatched(MessageSent::class);
        Log::shouldHaveReceived('error')->withArgs(fn ($mensaje, $contexto = []) => $mensaje === 'salud_con_fallas' && $contexto['fallas'] === ['ia']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($mensaje) => $mensaje === 'alerta_salud');
    }
}
