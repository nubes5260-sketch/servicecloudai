<?php

namespace App\Services\Microservicios;

use App\Models\Usuario;
use Carbon\CarbonImmutable;

/** Cliente de la API de Reportes (servicios/reportes, Node.js/Express). */
class ReportesCliente extends ClienteMicroservicio
{
    protected function nombre(): string
    {
        return 'reportes';
    }

    private function periodo(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        return ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')];
    }

    /** @return array<string, int> */
    public function resumen(Usuario $usuario, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $conteos = $this->llamar(fn () => $this->peticion($usuario)->get('/api/reportes/v1/resumen', $this->periodo($desde, $hasta)))->json('conteos', []);

        return array_map('intval', $conteos);
    }

    /** CSV listo para descargar (UTF-8 con BOM). */
    public function csv(Usuario $usuario, string $reporte, CarbonImmutable $desde, CarbonImmutable $hasta): string
    {
        return $this->llamar(fn () => $this->peticion($usuario, 60)
            ->withHeaders(['Accept' => 'text/csv'])
            ->get('/api/reportes/v1/'.rawurlencode($reporte), $this->periodo($desde, $hasta)))->body();
    }
}
