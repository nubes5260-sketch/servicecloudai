<?php

namespace App\Services\Observabilidad;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Revisa los componentes de los que depende la aplicación y mide cuánto tarda cada uno.
 *
 * - base_datos y cache son críticos: si fallan, el estado general es "error".
 * - ia y reportes son microservicios opcionales (el Core sigue atendiendo sin ellos): si fallan,
 *   el estado general es "degradado".
 *
 * Lo usan GET /api/v1/salud (verificación de disponibilidad del monitoreo) y salud:vigilar (alertas).
 */
class EstadoSistema
{
    public const OK = 'ok';

    public const DEGRADADO = 'degradado';

    public const ERROR = 'error';

    /** @return array{estado: string, componentes: array<string, array>, revisado_en: string} */
    public function revisar(): array
    {
        $componentes = [
            'base_datos' => $this->medir(fn () => DB::selectOne('SELECT 1 AS ok')),
            'cache' => $this->medir(function () {
                // Valor de texto: Redis devuelve los números como cadena ("1"), y la comparación es estricta
                $clave = 'salud:sonda:'.Str::random(8);
                $valor = Str::random(16);
                Cache::put($clave, $valor, 30);
                $leido = Cache::get($clave);
                Cache::forget($clave);
                if ($leido !== $valor) {
                    throw new \RuntimeException('La caché no devolvió el valor escrito.');
                }
            }),
        ];
        foreach (['ia', 'reportes'] as $servicio) {
            $url = config("servicecloud.microservicios.$servicio");
            $componentes[$servicio] = blank($url)
                ? ['estado' => 'no_configurado', 'critico' => false]
                : $this->medir(fn () => Http::timeout((float) config('servicecloud.observabilidad.timeout_segundos', 3))
                    ->connectTimeout(2)->acceptJson()->get(rtrim($url, '/').'/salud')->throw());
        }

        $componentes['base_datos']['critico'] = true;
        $componentes['cache']['critico'] = true;
        foreach (['ia', 'reportes'] as $servicio) {
            $componentes[$servicio]['critico'] ??= false;
        }

        return [
            'estado' => $this->estadoGeneral($componentes),
            'componentes' => $componentes,
            'revisado_en' => now()->toIso8601String(),
        ];
    }

    /** Componentes con falla (los no configurados no cuentan). */
    public static function fallas(array $revision): array
    {
        return array_keys(array_filter($revision['componentes'], fn (array $c) => $c['estado'] === self::ERROR));
    }

    private function estadoGeneral(array $componentes): string
    {
        $estado = self::OK;
        foreach ($componentes as $componente) {
            if ($componente['estado'] !== self::ERROR) {
                continue;
            }
            if ($componente['critico']) {
                return self::ERROR;
            }
            $estado = self::DEGRADADO;
        }

        return $estado;
    }

    private function medir(callable $sonda): array
    {
        $inicio = microtime(true);
        try {
            $sonda();
            $resultado = ['estado' => self::OK];
        } catch (Throwable $error) {
            // Solo el tipo de error: el mensaje puede incluir direcciones o credenciales de conexión
            $resultado = ['estado' => self::ERROR, 'error' => class_basename($error)];
        }

        return $resultado + ['ms' => round((microtime(true) - $inicio) * 1000, 1)];
    }
}
