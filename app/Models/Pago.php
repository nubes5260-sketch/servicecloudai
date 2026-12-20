<?php

namespace App\Models;

use App\Enums\CicloFacturacion;
use App\Enums\EstadoPago;
use App\Models\Concerns\PerteneceAOrganizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cobro de una suscripción (simulado: no se mueve dinero real). */
class Pago extends Model
{
    use PerteneceAOrganizacion;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = null;

    protected $table = 'pagos';

    protected $fillable = [
        'codigo', 'organizacion_id', 'suscripcion_id', 'plan_id', 'ciclo', 'subtotal', 'igv', 'total', 'moneda',
        'metodo', 'tarjeta_marca', 'tarjeta_ultimos4', 'estado', 'motivo_rechazo', 'periodo_inicio', 'periodo_fin', 'pagado_en',
    ];

    protected function casts(): array
    {
        return [
            'ciclo' => CicloFacturacion::class,
            'estado' => EstadoPago::class,
            'subtotal' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
            'periodo_inicio' => 'datetime',
            'periodo_fin' => 'datetime',
            'pagado_en' => 'datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlanSaas::class, 'plan_id');
    }
}
