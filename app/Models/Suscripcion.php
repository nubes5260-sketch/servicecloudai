<?php

namespace App\Models;

use App\Enums\CicloFacturacion;
use App\Enums\EstadoSuscripcion;
use App\Models\Concerns\PerteneceAOrganizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Suscripción vigente de una organización (una por organización). */
class Suscripcion extends Model
{
    use PerteneceAOrganizacion;

    const CREATED_AT = 'creado_en';

    const UPDATED_AT = 'actualizado_en';

    protected $table = 'suscripciones';

    protected $fillable = [
        'organizacion_id', 'plan_id', 'estado', 'ciclo', 'precio', 'prueba_hasta', 'periodo_inicio', 'periodo_fin',
        'renovacion_automatica', 'tarjeta_marca', 'tarjeta_ultimos4', 'cancelada_en',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoSuscripcion::class,
            'ciclo' => CicloFacturacion::class,
            'precio' => 'decimal:2',
            'prueba_hasta' => 'datetime',
            'periodo_inicio' => 'datetime',
            'periodo_fin' => 'datetime',
            'cancelada_en' => 'datetime',
            'renovacion_automatica' => 'boolean',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlanSaas::class, 'plan_id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class, 'suscripcion_id');
    }

    public function enPrueba(): bool
    {
        return $this->estado === EstadoSuscripcion::Prueba;
    }

    /** Días que quedan de prueba (0 si ya terminó). */
    public function diasDePrueba(): int
    {
        if (! $this->enPrueba() || ! $this->prueba_hasta) {
            return 0;
        }

        return max(0, (int) ceil(now()->diffInHours($this->prueba_hasta, false) / 24));
    }

    /**
     * ¿Permite usar el sistema ahora? En prueba, hasta prueba_hasta. Activa con renovación automática,
     * siempre (la tarea diaria la renueva); cancelada, hasta el fin del período pagado. Vencida, nunca.
     */
    public function vigente(): bool
    {
        return match ($this->estado) {
            EstadoSuscripcion::Prueba => $this->prueba_hasta?->isFuture() ?? false,
            EstadoSuscripcion::Activa => $this->renovacion_automatica || ($this->periodo_fin?->isFuture() ?? false),
            EstadoSuscripcion::Cancelada => $this->periodo_fin?->isFuture() ?? false,
            EstadoSuscripcion::Vencida => false,
        };
    }
}
