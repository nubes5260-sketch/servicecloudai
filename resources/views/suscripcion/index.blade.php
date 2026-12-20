@extends('layouts.app', ['tituloModulo' => 'Plan y facturación'])
@use('App\Enums\EstadoSuscripcion')

@php
  $soles = fn ($monto, int $decimales = 2) => 'S/ '.number_format((float) $monto, $decimales);
  $planActual = $suscripcion?->plan?->nombre ?? $organizacion->plan?->nombre;
  $estado = $suscripcion?->estado;
@endphp

@push('estilos')
  <link rel="stylesheet" href="{{ asset('css/servicecloud-landing.css') }}?v={{ filemtime(public_path('css/servicecloud-landing.css')) }}" />
@endpush

@section('content')
  <x-page-header titulo="Plan y facturación" descripcion="Plan contratado, uso frente a los límites, cambio de plan e historial de pagos de {{ $organizacion->razon_social }}.">
    <a class="btn btn-secondary" href="{{ route('landing') }}#planes" target="_blank" rel="noopener"><i data-lucide="tags"></i> Comparar planes</a>
  </x-page-header>

  <div class="plan-actual">
    <div class="card">
      <div class="plan-resumen">
        <div class="kpi-icon"><i data-lucide="gem"></i></div>
        <div>
          <h2>Plan {{ $planActual ?? 'sin asignar' }}</h2>
          <p>
            @if ($estado)<x-badge :valor="$estado" />@endif
            @if ($suscripcion)<x-badge :valor="$suscripcion->ciclo" />@endif
            @if (! $suscripcion) Plan asignado por el administrador de la plataforma. @endif
          </p>
        </div>
      </div>

      <div class="plan-datos">
        @if ($estado === EstadoSuscripcion::Prueba)
          <div><span>Prueba gratuita</span><b>{{ $suscripcion->diasDePrueba() }} {{ $suscripcion->diasDePrueba() === 1 ? 'día' : 'días' }} restantes</b></div>
          <div><span>Termina el</span><b>{{ $suscripcion->prueba_hasta->format('d/m/Y') }}</b></div>
          <div><span>Luego pagarás</span><b>{{ $soles($suscripcion->precio) }} + IGV</b></div>
        @elseif ($suscripcion && $suscripcion->periodo_fin)
          <div><span>Precio {{ $suscripcion->ciclo->value === 'anual' ? 'anual' : 'mensual' }}</span><b>{{ $soles($suscripcion->precio) }} + IGV</b></div>
          <div>
            <span>{{ $estado === EstadoSuscripcion::Activa ? 'Próximo cobro' : ($estado === EstadoSuscripcion::Cancelada ? 'Acceso hasta' : 'Venció el') }}</span>
            <b>{{ $suscripcion->periodo_fin->format('d/m/Y') }}</b>
          </div>
          <div><span>Método de pago</span><b>{{ $suscripcion->tarjeta_ultimos4 ? $suscripcion->tarjeta_marca.' •••• '.$suscripcion->tarjeta_ultimos4 : 'Sin tarjeta' }}</b></div>
        @else
          <div><span>Precio de lista</span><b>{{ $organizacion->plan ? $soles($organizacion->plan->precio_mensual).' / mes' : '—' }}</b></div>
          <div><span>Estado de la organización</span><b>{{ $organizacion->estado->label() }}</b></div>
          <div><span>Método de pago</span><b>Sin tarjeta</b></div>
        @endif
      </div>

      <div class="plan-acciones">
        @if ($estado === EstadoSuscripcion::Prueba || $estado === EstadoSuscripcion::Vencida || ! $suscripcion)
          <a class="btn btn-primary" href="{{ route('suscripcion.checkout', ['plan' => strtolower($planActual ?? 'business'), 'ciclo' => $suscripcion?->ciclo->value ?? 'mensual']) }}"><i data-lucide="credit-card"></i> {{ $estado === EstadoSuscripcion::Vencida ? 'Reactivar plan' : 'Activar plan '.$planActual }}</a>
        @endif
        @if ($estado === EstadoSuscripcion::Activa)
          <form method="POST" action="{{ route('suscripcion.renovacion') }}" onsubmit="return confirm('¿Cancelar la renovación automática? El plan seguirá activo hasta el {{ $suscripcion->periodo_fin->format('d/m/Y') }}.')">
            @csrf @method('PATCH')
            <input type="hidden" name="accion" value="cancelar" />
            <button class="btn btn-ghost" type="submit"><i data-lucide="calendar-x"></i> Cancelar renovación</button>
          </form>
        @elseif ($estado === EstadoSuscripcion::Cancelada && $suscripcion->periodo_fin?->isFuture())
          <form method="POST" action="{{ route('suscripcion.renovacion') }}">
            @csrf @method('PATCH')
            <input type="hidden" name="accion" value="reanudar" />
            <button class="btn btn-primary" type="submit"><i data-lucide="refresh-cw"></i> Reanudar renovación</button>
          </form>
        @endif
      </div>
    </div>

    <div class="card">
      <div class="card-title"><h3>Uso del plan</h3><span>Tickets y WhatsApp: mes en curso</span></div>
      @foreach (['usuarios' => ['Usuarios activos', 'users'], 'activos' => ['Activos de TI', 'server'], 'tickets' => ['Tickets este mes', 'ticket'], 'whatsapp' => ['Avisos por WhatsApp este mes', 'message-circle']] as $clave => [$etiqueta, $icono])
        @php
          $fila = $uso[$clave];
          $porcentaje = $fila['limite'] ? min(100, round($fila['usados'] * 100 / max(1, $fila['limite']))) : 0;
        @endphp
        <div class="uso-fila">
          <div><b>{{ $etiqueta }}</b><span>{{ number_format($fila['usados']) }} / {{ $fila['limite'] ? number_format($fila['limite']) : 'ilimitado' }}</span></div>
          <div class="progress {{ $porcentaje >= 100 ? 'is-lleno' : ($porcentaje >= 80 ? 'is-alto' : '') }}"><span style="width:{{ $fila['limite'] ? $porcentaje : 4 }}%"></span></div>
        </div>
      @endforeach
    </div>
  </div>

  <div class="card con-relleno" style="margin-bottom:16px">
    <div class="card-title"><h3>Cambiar de plan</h3><span>Precios sin IGV · el tiempo no usado se descuenta</span></div>
    <div class="planes-cambio">
      @foreach ($planes as $plan)
        @php($esActual = $plan['nombre'] === $planActual)
        <article class="lp-plan {{ $esActual ? 'is-featured' : '' }}">
          @if ($esActual)<span class="lp-plan-tag">Plan actual</span>@endif
          <h3>{{ $plan['nombre'] }}</h3>
          <p class="lp-plan-for">{{ $plan['para'] }}</p>
          <div class="lp-price"><b>{{ $soles($plan['precio'], 0) }}</b><span>/ mes</span><small>o {{ $soles($plan['anual'], 0) }} al año (2 meses gratis)</small></div>
          <ul class="lp-feats" style="margin:10px 0 16px">
            @foreach (array_slice($plan['caracteristicas'], 1) as $caracteristica)<li><i data-lucide="check"></i> {{ $caracteristica }}</li>@endforeach
          </ul>
          <div class="ciclo-opciones">
            <a class="btn btn-secondary btn-sm" href="{{ route('suscripcion.checkout', ['plan' => $plan['clave'], 'ciclo' => 'mensual']) }}">Mensual</a>
            <a class="btn btn-secondary btn-sm" href="{{ route('suscripcion.checkout', ['plan' => $plan['clave'], 'ciclo' => 'anual']) }}">Anual</a>
          </div>
        </article>
      @endforeach
    </div>
  </div>

  <div class="card table-card historial-pagos">
    <div class="card-title" style="padding:16px 18px 0"><h3>Historial de pagos</h3><span>Últimos 12 movimientos · pagos simulados</span></div>
    <div class="table-scroll"><table>
      <thead><tr><th>Código</th><th>Fecha</th><th>Plan</th><th>Ciclo</th><th>Período</th><th>Tarjeta</th><th>Subtotal</th><th>IGV</th><th>Total</th><th>Estado</th></tr></thead>
      <tbody>
        @forelse ($pagos as $pago)
          <tr>
            <td>{{ $pago->codigo }}</td>
            <td>{{ App\Support\Formato::fechaHora($pago->creado_en) }}</td>
            <td>{{ $pago->plan?->nombre }}</td>
            <td><x-badge :valor="$pago->ciclo" /></td>
            <td>{{ $pago->periodo_inicio ? $pago->periodo_inicio->format('d/m/Y').' – '.$pago->periodo_fin->format('d/m/Y') : '—' }}</td>
            <td>{{ $pago->tarjeta_marca }} •••• {{ $pago->tarjeta_ultimos4 }}</td>
            <td>{{ $soles($pago->subtotal) }}</td>
            <td>{{ $soles($pago->igv) }}</td>
            <td><b>{{ $soles($pago->total) }}</b></td>
            <td><x-badge :valor="$pago->estado" :title="$pago->motivo_rechazo" /></td>
          </tr>
        @empty
          <tr><td colspan="10"><x-empty-state icono="receipt" titulo="Sin pagos" texto="Cuando actives tu plan, los comprobantes aparecerán aquí." /></td></tr>
        @endforelse
      </tbody>
    </table></div>
  </div>
@endsection
