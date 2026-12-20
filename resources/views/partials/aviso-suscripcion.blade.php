{{-- Aviso de prueba gratuita o de renovación cancelada (AppServiceProvider: $suscripcionActual) --}}
@if ($suscripcionActual && ! request()->routeIs('suscripcion.*'))
  @if ($suscripcionActual->enPrueba())
    @php($diasPrueba = $suscripcionActual->diasDePrueba())
    <div class="aviso-prueba {{ $diasPrueba <= 3 ? 'is-urgente' : '' }}" role="status">
      <i data-lucide="{{ $diasPrueba <= 3 ? 'alarm-clock' : 'sparkles' }}"></i>
      <span>Prueba gratuita del plan <b>{{ $suscripcionActual->plan?->nombre }}</b>: te {{ $diasPrueba === 1 ? 'queda' : 'quedan' }} <b>{{ $diasPrueba }} {{ $diasPrueba === 1 ? 'día' : 'días' }}</b> (hasta el {{ $suscripcionActual->prueba_hasta->format('d/m/Y') }}).</span>
      @can('gestionar-suscripcion')
        <a class="btn btn-primary btn-sm" href="{{ route('suscripcion.index') }}"><i data-lucide="credit-card"></i> Activar plan</a>
      @endcan
    </div>
  @elseif ($suscripcionActual->estado === App\Enums\EstadoSuscripcion::Cancelada && $suscripcionActual->periodo_fin?->isFuture())
    <div class="aviso-prueba is-urgente" role="status">
      <i data-lucide="calendar-x"></i>
      <span>La renovación está cancelada: el plan <b>{{ $suscripcionActual->plan?->nombre }}</b> termina el <b>{{ $suscripcionActual->periodo_fin->format('d/m/Y') }}</b>.</span>
      @can('gestionar-suscripcion')
        <a class="btn btn-secondary btn-sm" href="{{ route('suscripcion.index') }}">Reanudar</a>
      @endcan
    </div>
  @endif
@endif
