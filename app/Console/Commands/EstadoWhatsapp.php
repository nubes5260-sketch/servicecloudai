<?php

namespace App\Console\Commands;

use App\Services\Notificaciones\CanalWhatsapp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Diagnóstico del canal de WhatsApp: driver activo y, con WAHA, el estado de la sesión (¿hay un número vinculado?).
 * Con --probar=NUMERO envía un mensaje de prueba.
 */
class EstadoWhatsapp extends Command
{
    protected $signature = 'whatsapp:estado {--probar= : celular al que se envía un mensaje de prueba}';

    protected $description = 'Muestra el estado del canal de WhatsApp y, opcionalmente, envía un mensaje de prueba';

    public function handle(CanalWhatsapp $whatsapp): int
    {
        $driver = $whatsapp->driver();
        $this->line("Driver de WhatsApp: <info>{$driver}</info>");

        if ($driver === 'waha') {
            $sesion = (string) config('services.waha.sesion', 'default');
            try {
                $respuesta = Http::baseUrl(rtrim((string) config('services.waha.url'), '/'))
                    ->withHeaders(['X-Api-Key' => (string) config('services.waha.clave')])->acceptJson()->timeout(10)
                    ->get("/api/sessions/{$sesion}");
            } catch (Throwable $e) {
                $this->error('No se pudo conectar con WAHA ('.config('services.waha.url')."): {$e->getMessage()}");
                $this->line('¿Está compose.whatsapp.yaml en COMPOSE_FILE y el contenedor "waha" levantado?');

                return self::FAILURE;
            }
            if ($respuesta->failed()) {
                $this->error("WAHA respondió {$respuesta->status()}: ".($respuesta->json('message') ?? $respuesta->json('error') ?? $respuesta->body()));

                return self::FAILURE;
            }

            $estado = (string) $respuesta->json('status');
            $this->line("Sesión \"{$sesion}\": <info>{$estado}</info>");
            match ($estado) {
                'WORKING' => $this->line('Número vinculado: '.($respuesta->json('me.id') ?? '—').' '.($respuesta->json('me.pushName') ?? '')),
                'SCAN_QR_CODE' => $this->warn('Falta vincular el número: ejecuta "docker compose logs -f waha" y escanea el QR desde WhatsApp > Dispositivos vinculados.'),
                'STARTING' => $this->line('La sesión está arrancando; vuelve a consultar en unos segundos.'),
                default => $this->warn('Reinicia la sesión desde el panel de WAHA o con "docker compose restart waha".'),
            };
        }

        if ($numero = $this->option('probar')) {
            $destino = CanalWhatsapp::normalizar($numero);
            if (! $destino) {
                $this->error("\"{$numero}\" no parece un celular.");

                return self::FAILURE;
            }
            try {
                $id = $whatsapp->enviar($destino, 'Mensaje de prueba', 'Si lees esto, los avisos de ServiceCloud AI ya llegan a tu WhatsApp.', (string) config('app.url'));
                $this->info("Enviado a {$destino} (id {$id}).");
            } catch (Throwable $e) {
                $this->error("No se pudo enviar a {$destino}: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
