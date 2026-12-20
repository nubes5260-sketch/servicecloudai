@extends('layouts.app', ['tituloModulo' => 'Plan y facturación'])

@php
  $soles = fn ($monto) => 'S/ '.number_format((float) $monto, 2);
  $plan = $cotizacion['plan'];
  $ciclo = $cotizacion['ciclo'];
  $clave = strtolower($plan->nombre);
@endphp

@push('estilos')
  <link rel="stylesheet" href="{{ asset('css/servicecloud-landing.css') }}?v={{ filemtime(public_path('css/servicecloud-landing.css')) }}" />
@endpush

@section('content')
  <x-page-header titulo="Activar plan {{ $plan->nombre }}" descripcion="Revisa el resumen y completa el pago. Checkout simulado: no se realizan cargos reales.">
    <a class="btn btn-secondary" href="{{ route('suscripcion.index') }}"><i data-lucide="arrow-left"></i> Volver</a>
  </x-page-header>

  <div class="checkout">
    <div class="card">
      <div class="card-title"><h3>Datos de la tarjeta</h3><span><i data-lucide="lock" style="width:12px;height:12px;vertical-align:-2px"></i> Conexión segura</span></div>
      <form method="POST" action="{{ route('suscripcion.pagar') }}" class="form-grid" novalidate autocomplete="off">
        @csrf
        <input type="hidden" name="plan" value="{{ $plan->nombre }}" />
        <input type="hidden" name="ciclo" value="{{ $ciclo->value }}" />

        <div class="form-group full">
          <label for="titular">Titular de la tarjeta</label>
          <input class="form-control @error('titular') is-invalid @enderror" id="titular" name="titular" value="{{ old('titular', auth()->user()->nombre) }}" maxlength="120" autocomplete="cc-name" required />
          @error('titular')<span class="form-error">{{ $message }}</span>@enderror
        </div>
        <div class="form-group full">
          <label for="numero">Número de tarjeta</label>
          <input class="form-control @error('numero') is-invalid @enderror" id="numero" name="numero" inputmode="numeric" maxlength="23" placeholder="4242 4242 4242 4242" autocomplete="cc-number" data-tarjeta required />
          @error('numero')<span class="form-error">{{ $message }}</span>@enderror
        </div>
        <div class="form-group">
          <label for="vencimiento">Vencimiento</label>
          <input class="form-control @error('vencimiento') is-invalid @enderror" id="vencimiento" name="vencimiento" value="{{ old('vencimiento') }}" inputmode="numeric" maxlength="5" placeholder="MM/AA" autocomplete="cc-exp" data-vencimiento required />
          @error('vencimiento')<span class="form-error">{{ $message }}</span>@enderror
        </div>
        <div class="form-group">
          <label for="cvv">CVV</label>
          <input class="form-control @error('cvv') is-invalid @enderror" id="cvv" name="cvv" inputmode="numeric" maxlength="4" placeholder="123" autocomplete="cc-csc" required />
          @error('cvv')<span class="form-error">{{ $message }}</span>@enderror
        </div>
        <div class="form-group full">
          <button type="submit" class="btn btn-primary"><i data-lucide="credit-card"></i> Pagar {{ $soles($cotizacion['total']) }}</button>
        </div>
      </form>
      <div class="checkout-nota"><i data-lucide="info"></i><span>Simulación con fines académicos. Usa cualquier número de tarjeta válido (por ejemplo 4242 4242 4242 4242) con una fecha futura. La tarjeta 4000 0000 0000 0002 se rechaza siempre. Solo se guardan la marca y los 4 últimos dígitos.</span></div>
    </div>

    <div class="card">
      <div class="card-title"><h3>Resumen</h3><x-badge :valor="$ciclo" /></div>
      <div class="ciclo-opciones">
        <a class="{{ $ciclo->value === 'mensual' ? 'is-on' : '' }}" href="{{ route('suscripcion.checkout', ['plan' => $clave, 'ciclo' => 'mensual']) }}"><b>Mensual</b><span>S/ {{ number_format($datosPlan['precio']) }} / mes</span></a>
        <a class="{{ $ciclo->value === 'anual' ? 'is-on' : '' }}" href="{{ route('suscripcion.checkout', ['plan' => $clave, 'ciclo' => 'anual']) }}"><b>Anual</b><span>S/ {{ number_format($datosPlan['precio'] * App\Support\CatalogoPlanes::MESES_COBRADOS_ANUAL) }} / año · 2 meses gratis</span></a>
      </div>
      <div class="checkout-linea"><span>Plan {{ $plan->nombre }} ({{ strtolower($ciclo->label()) }})</span><b>{{ $soles($cotizacion['precio']) }}</b></div>
      @if ($cotizacion['credito'] > 0)
        <div class="checkout-linea"><span>Crédito por el tiempo no usado de tu plan actual</span><b style="color:var(--success)">− {{ $soles($cotizacion['credito']) }}</b></div>
      @endif
      <div class="checkout-linea"><span>Subtotal</span><b>{{ $soles($cotizacion['subtotal']) }}</b></div>
      <div class="checkout-linea"><span>IGV (18 %)</span><b>{{ $soles($cotizacion['igv']) }}</b></div>
      <div class="checkout-linea checkout-total"><span>Total a pagar</span><span>{{ $soles($cotizacion['total']) }}</span></div>
      <div class="checkout-linea"><span>Período</span><b>{{ $cotizacion['inicio']->format('d/m/Y') }} – {{ $cotizacion['fin']->format('d/m/Y') }}</b></div>
      @if ($cotizacion['dias_extra'] > 0)
        <div class="checkout-nota"><i data-lucide="calendar-plus"></i><span>Tu crédito supera el precio del nuevo plan: el saldo se convierte en {{ $cotizacion['dias_extra'] }} días adicionales.</span></div>
      @endif
      @if ($cotizacion['extension'])
        <div class="checkout-nota"><i data-lucide="calendar-plus"></i><span>Ya tienes este plan pagado: el nuevo período empieza cuando termine el actual.</span></div>
      @endif
      <div class="checkout-nota"><i data-lucide="refresh-cw"></i><span>La suscripción se renueva automáticamente al final del período. Puedes cancelar la renovación cuando quieras.</span></div>
    </div>
  </div>

  @push('scripts')
    <script>
      // Formato mientras se escribe: 4242 4242 4242 4242 y MM/AA
      document.querySelector('[data-tarjeta]')?.addEventListener('input', e => {
        e.target.value = e.target.value.replace(/\D/g, '').slice(0, 19).replace(/(\d{4})(?=\d)/g, '$1 ');
      });
      document.querySelector('[data-vencimiento]')?.addEventListener('input', e => {
        const d = e.target.value.replace(/\D/g, '').slice(0, 4);
        e.target.value = d.length > 2 ? d.slice(0, 2) + '/' + d.slice(2) : d;
      });
    </script>
  @endpush
@endsection
