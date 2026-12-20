<?php

namespace App\Jobs;

use App\Models\Notificacion;
use App\Services\Notificaciones\EntregaNotificaciones;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Envía por correo y WhatsApp una notificación ya creada en la campana. Se despacha con
 * dispatchAfterResponse(): corre en el mismo proceso después de responder al navegador (o al terminar
 * el comando del programador), así el usuario no espera al proveedor y no hace falta un worker de colas.
 */
class EnviarNotificacionExterna
{
    use Dispatchable;

    public function __construct(public int $notificacionId) {}

    public function handle(EntregaNotificaciones $entregas): void
    {
        $notificacion = Notificacion::sinFiltroOrganizacion()->find($this->notificacionId);
        if ($notificacion) {
            $entregas->entregar($notificacion);
        }
    }
}
