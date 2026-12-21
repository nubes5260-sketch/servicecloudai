<?php

namespace App\Console\Commands;

use App\Http\Controllers\InicioController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ViewErrorBag;

/**
 * Genera la landing comercial como sitio estático (HTML + CSS) para publicarla aparte de la aplicación,
 * por ejemplo en el VPS de Hostinger (compose.landing.yaml). Los botones "Iniciar sesión" y "Probar gratis"
 * apuntan a la aplicación (--app-url); los precios salen de la base, así que se vuelve a exportar si cambian.
 */
class ExportarLanding extends Command
{
    protected $signature = 'landing:exportar
        {--app-url= : URL pública de la aplicación (por defecto APP_URL), p. ej. https://app.servicecloud.tech}
        {--salida=landing/sitio : carpeta de destino, relativa a la raíz del proyecto}';

    protected $description = 'Exporta la landing comercial como sitio estático para publicarla fuera de la aplicación';

    private const CSS = ['servicecloud.css', 'servicecloud-claro.css', 'servicecloud-landing.css'];

    public function handle(): int
    {
        $app = rtrim((string) ($this->option('app-url') ?: config('app.url')), '/');
        if (! preg_match('#^https?://[^/]+$#', $app)) {
            $this->error("URL de la aplicación no válida: \"{$app}\" (usa solo esquema y dominio, p. ej. https://app.servicecloud.tech).");

            return self::FAILURE;
        }

        // Todas las rutas (registro, login) se generan con el dominio de la aplicación
        URL::forceRootUrl($app);
        URL::forceScheme(parse_url($app, PHP_URL_SCHEME));
        // Fuera de una petición web no existe $errors (lo usan los avisos del layout): se pasa vacío
        $html = view('landing', ['planes' => InicioController::planes(), 'errors' => new ViewErrorBag])->render();

        $html = preg_replace('#\s*<meta name="csrf-token"[^>]*>#', '', $html);
        $html = str_replace(["\"{$app}/css/", "\"{$app}/inicio#", "\"{$app}/inicio\""], ['"css/', '"#', '"/"'], $html);

        $salida = base_path((string) $this->option('salida'));
        File::ensureDirectoryExists("{$salida}/css");
        File::put("{$salida}/index.html", $html);
        foreach (self::CSS as $css) {
            File::copy(public_path("css/{$css}"), "{$salida}/css/{$css}");
        }
        File::copy(public_path('favicon.ico'), "{$salida}/favicon.ico");

        $this->info("Landing exportada en {$salida} (enlaces de la aplicación hacia {$app}).");

        return self::SUCCESS;
    }
}
