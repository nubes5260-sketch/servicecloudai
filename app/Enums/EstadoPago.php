<?php

namespace App\Enums;

/** pagos.estado */
enum EstadoPago: string
{
    use ConEtiqueta;

    case Aprobado = 'aprobado';
    case Rechazado = 'rechazado';

    public function label(): string
    {
        return match ($this) {
            self::Aprobado => 'Aprobado',
            self::Rechazado => 'Rechazado',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Aprobado => 'green',
            self::Rechazado => 'red',
        };
    }
}
