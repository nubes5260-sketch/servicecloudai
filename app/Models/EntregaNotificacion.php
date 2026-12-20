<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Envío externo (correo o WhatsApp) de una notificación de la campana. */
class EntregaNotificacion extends Model
{
    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $table = 'entregas_notificaciones';

    protected $fillable = ['organizacion_id', 'notificacion_id', 'canal', 'destino', 'estado', 'proveedor_id', 'detalle'];

    public function notificacion(): BelongsTo
    {
        return $this->belongsTo(Notificacion::class, 'notificacion_id');
    }
}
