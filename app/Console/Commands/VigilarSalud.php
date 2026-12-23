<?php

namespace App\Console\Commands;

use App\Services\Observabilidad\EstadoSistema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Alerta interna (cada 5 min desde el programador). Registra el estado de base, caché, IA y Reportes
 * en el log y avisa por correo cuando un componente falla en `fallas_para_alertar` revisiones
 * seguidas (evita falsas alarmas por un corte de segundos) y cuando se recupera.
 * El monitoreo externo (Google Cloud Monitoring) cubre el caso en que todo el clúster está caído.
 */
class VigilarSalud extends Command
{
    protected $signature = 'salud:vigilar';

    protected $description = 'Revisa base, caché, IA y Reportes; alerta por correo si fallan y avisa al recuperarse';

    private const CLAVE_FALLAS = 'salud:vigilar:fallas_seguidas';

    private const CLAVE_ALERTA = 'salud:vigilar:alerta_activa';

    public function handle(EstadoSistema $estado): int
    {
        $revision = $estado->revisar();
        $fallas = EstadoSistema::fallas($revision);
        $resumen = collect($revision['componentes'])->map(fn ($c, $nombre) => "$nombre={$c['estado']}".(isset($c['ms']) ? " ({$c['ms']} ms)" : ''))->implode(', ');
        $this->line("Estado: {$revision['estado']} · $resumen");

        if ($fallas === []) {
            Log::info('salud', $revision);
            Cache::forget(self::CLAVE_FALLAS);
            if (Cache::pull(self::CLAVE_ALERTA)) {
                $this->avisar('[ServiceCloud AI] Servicio recuperado', "Todos los componentes responden otra vez.\n\n$resumen");
            }

            return self::SUCCESS;
        }

        Log::error('salud_con_fallas', $revision + ['fallas' => $fallas]);
        $seguidas = (int) Cache::get(self::CLAVE_FALLAS, 0) + 1;
        Cache::put(self::CLAVE_FALLAS, $seguidas, now()->addHour());

        if ($seguidas >= max(1, (int) config('servicecloud.observabilidad.fallas_para_alertar', 2)) && ! Cache::has(self::CLAVE_ALERTA)) {
            Cache::put(self::CLAVE_ALERTA, $fallas, now()->addDay());
            $this->avisar(
                '[ServiceCloud AI] Alerta: '.implode(', ', $fallas).' sin responder',
                "Estado general: {$revision['estado']}.\nComponentes con falla: ".implode(', ', $fallas)
                ." ($seguidas revisiones seguidas, cada 5 minutos).\n\n$resumen\n\n"
                ."Revisar: kubectl -n servicecloud get pods · kubectl -n servicecloud logs deploy/<servicio> --tail=100\n"
                .'Revisión: '.$revision['revisado_en'],
            );
        }

        return self::SUCCESS;
    }

    private function avisar(string $asunto, string $texto): void
    {
        $destinos = array_values(array_filter(array_map('trim', explode(',', (string) config('servicecloud.observabilidad.alerta_correo')))));
        Log::warning('alerta_salud', ['asunto' => $asunto, 'destinos' => count($destinos)]);
        if ($destinos === []) {
            return;
        }
        try {
            Mail::raw($texto, fn ($mensaje) => $mensaje->to($destinos)->subject($asunto));
            $this->info('Alerta enviada a '.count($destinos).' destino(s).');
        } catch (Throwable $error) {
            Log::error('alerta_salud_no_enviada', ['error' => $error->getMessage()]);
        }
    }
}
