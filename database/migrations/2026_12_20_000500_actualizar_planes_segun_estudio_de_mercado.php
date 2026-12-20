<?php

use App\Support\CatalogoPlanes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Estudio de mercado (20/12/2026, docs/estudio-mercado/): Enterprise pasa de S/ 1,190 a S/ 1,390 y los
 * planes describen los avisos por WhatsApp. Copia a planes_saas el catálogo vigente para que los
 * servidores ya desplegados tengan los mismos precios que una instalación nueva. Las suscripciones
 * en curso conservan su precio hasta la próxima renovación.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->copiar(CatalogoPlanes::PLANES);
    }

    public function down(): void
    {
        DB::table('planes_saas')->where('nombre', 'Enterprise')->update(['precio_mensual' => 1190]);
    }

    private function copiar(array $planes): void
    {
        foreach ($planes as $nombre => $plan) {
            DB::table('planes_saas')->where('nombre', $nombre)->update([
                'precio_mensual' => $plan['precio'],
                'caracteristicas' => json_encode($plan['caracteristicas'], JSON_UNESCAPED_UNICODE),
            ]);
        }
    }
};
