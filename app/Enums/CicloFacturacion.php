<?php

namespace App\Enums;

/** suscripciones.ciclo y pagos.ciclo */
enum CicloFacturacion: string
{
    use ConEtiqueta;

    case Mensual = 'mensual';
    case Anual = 'anual';

    public function label(): string
    {
        return match ($this) {
            self::Mensual => 'Mensual',
            self::Anual => 'Anual',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Mensual => 'blue',
            self::Anual => 'purple',
        };
    }

    public function meses(): int
    {
        return $this === self::Anual ? 12 : 1;
    }
}
