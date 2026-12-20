<?php

namespace App\Enums;

/** suscripciones.estado */
enum EstadoSuscripcion: string
{
    use ConEtiqueta;

    case Prueba = 'prueba';
    case Activa = 'activa';
    case Vencida = 'vencida';
    case Cancelada = 'cancelada';

    public function label(): string
    {
        return match ($this) {
            self::Prueba => 'Prueba gratuita',
            self::Activa => 'Activa',
            self::Vencida => 'Vencida',
            self::Cancelada => 'Cancelada',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Prueba => 'cyan',
            self::Activa => 'green',
            self::Vencida => 'red',
            self::Cancelada => 'gray',
        };
    }
}
