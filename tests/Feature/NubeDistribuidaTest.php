<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\TicketAdjunto;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Arquitectura en varias nubes (observación del docente, 21/12/2026): la app en Kubernetes (AWS),
 * la base en Cloud SQL (Google Cloud), los adjuntos y respaldos en Cloudflare R2 y la landing en Hostinger.
 */
class NubeDistribuidaTest extends TestCase
{
    use RefreshDatabase;

    private function adjunto(string $ruta, string $contenido): TicketAdjunto
    {
        Storage::disk('local')->put($ruta, $contenido);
        $ticket = Ticket::sinFiltroOrganizacion()->where('codigo', 'TKT-2026-00010')->firstOrFail();

        return TicketAdjunto::create([
            'ticket_id' => $ticket->id, 'subido_por_id' => Usuario::query()->value('id'),
            'nombre_original' => basename($ruta), 'ruta_storage' => $ruta, 'mime_type' => 'text/plain', 'tamano_bytes' => strlen($contenido),
        ]);
    }

    public function test_migrar_adjuntos_copia_al_destino_sin_borrar_el_origen_y_se_puede_repetir(): void
    {
        Storage::fake('local');
        Storage::fake('s3');
        $this->adjunto('tickets/1/a.txt', 'uno');
        $this->adjunto('tickets/1/b.txt', 'dos');
        TicketAdjunto::create(TicketAdjunto::first()->only(['ticket_id', 'subido_por_id', 'mime_type', 'tamano_bytes'])
            + ['nombre_original' => 'perdido.txt', 'ruta_storage' => 'tickets/1/perdido.txt']);

        $this->artisan('adjuntos:migrar', ['--simular' => true])->assertSuccessful();
        Storage::disk('s3')->assertMissing('tickets/1/a.txt');

        $this->artisan('adjuntos:migrar')->assertSuccessful();
        $this->assertSame('uno', Storage::disk('s3')->get('tickets/1/a.txt'));
        $this->assertSame('dos', Storage::disk('s3')->get('tickets/1/b.txt'));
        Storage::disk('local')->assertExists('tickets/1/a.txt');

        // Segunda corrida: no vuelve a copiar lo que ya está
        $this->artisan('adjuntos:migrar')->expectsTable(['Copiados', 'Ya estaban', 'Faltan en el origen', 'Errores'], [[0, 2, 1, 0]])->assertSuccessful();
    }

    public function test_migrar_adjuntos_rechaza_el_mismo_disco(): void
    {
        $this->artisan('adjuntos:migrar', ['--desde' => 's3', '--hacia' => 's3'])->assertFailed();
    }

    public function test_con_landing_externa_la_raiz_y_inicio_redirigen_y_el_panel_sigue_igual(): void
    {
        config(['servicecloud.landing_url' => 'https://servicecloud.tech']);

        $this->get('/')->assertRedirect('https://servicecloud.tech');
        $this->get('/inicio')->assertRedirect('https://servicecloud.tech');
        $this->get('/login')->assertOk();
        $this->actingAs(Usuario::where('email', 'ana.torres@andesmarket.pe')->firstOrFail())->get('/')->assertOk();
    }

    public function test_sin_landing_externa_la_app_muestra_su_landing(): void
    {
        config(['servicecloud.landing_url' => null]);

        $this->get('/inicio')->assertOk()->assertSee('Probar');
    }

    public function test_exportar_landing_genera_html_estatico_con_enlaces_a_la_app(): void
    {
        $salida = 'storage/framework/testing/landing';
        File::deleteDirectory(base_path($salida));

        $this->artisan('landing:exportar', ['--app-url' => 'https://app.servicecloud.tech', '--salida' => $salida])->assertSuccessful();

        $html = File::get(base_path("{$salida}/index.html"));
        $this->assertStringContainsString('href="https://app.servicecloud.tech/registro', $html);
        $this->assertStringContainsString('href="https://app.servicecloud.tech/login"', $html);
        $this->assertStringContainsString('href="css/servicecloud-landing.css', $html);
        $this->assertStringContainsString('href="#planes"', $html);
        $this->assertStringNotContainsString('csrf-token', $html);
        $this->assertStringNotContainsString('/inicio', $html);
        $this->assertFileExists(base_path("{$salida}/css/servicecloud.css"));
        File::deleteDirectory(base_path($salida));
    }

    public function test_exportar_landing_rechaza_una_url_con_ruta(): void
    {
        $this->artisan('landing:exportar', ['--app-url' => 'https://app.servicecloud.tech/panel'])->assertFailed();
    }
}
