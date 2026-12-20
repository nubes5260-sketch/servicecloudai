<?php

namespace App\Console\Commands;

use App\Services\SuscripcionService;
use Illuminate\Console\Command;

/** Vence las pruebas terminadas y renueva (cobro simulado) o vence los períodos pagados. */
class RevisarSuscripciones extends Command
{
    protected $signature = 'suscripciones:revisar';

    protected $description = 'Vence pruebas gratuitas y renueva o vence las suscripciones cuyo período terminó';

    public function handle(SuscripcionService $suscripciones): int
    {
        $resultado = $suscripciones->revisarVencimientos();
        $this->info("Pruebas vencidas: {$resultado['pruebas_vencidas']} · renovadas: {$resultado['renovadas']} · vencidas: {$resultado['vencidas']}");

        return self::SUCCESS;
    }
}
