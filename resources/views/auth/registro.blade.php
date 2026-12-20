@extends('layouts.publico')

@section('titulo', 'Crear cuenta')
@section('pantalla_completa', '1')

@php
  $dias = App\Support\CatalogoPlanes::DIAS_PRUEBA;
  $planActual = old('plan', $planElegido);
  $cicloActual = old('ciclo', $cicloElegido);
@endphp

@section('content')
  <div class="registro-shell">
    <aside class="registro-aside">
      <a class="lp-brand" href="{{ route('landing') }}">
        <span class="brand-mark"><i data-lucide="cloud-cog"></i></span>
        <span><b>ServiceCloud AI</b><small>IT Service Management</small></span>
      </a>
      <h2>{{ $dias }} días gratis para conocer tu nueva mesa de ayuda</h2>
      <p>Al registrarte creamos tu organización con políticas SLA, categorías y un equipo de Mesa de Ayuda listos para usar.</p>
      <ul>
        <li><i data-lucide="check"></i> Todas las funciones del plan elegido durante la prueba</li>
        <li><i data-lucide="check"></i> Sin tarjeta: activas el plan solo si te convence</li>
        <li><i data-lucide="check"></i> Tus datos se conservan al pasar a la versión pagada</li>
        <li><i data-lucide="check"></i> Cambia de plan cuando quieras desde "Plan y facturación"</li>
      </ul>
    </aside>

    <main class="registro-main">
      <section class="registro-card">
        <h1>Crea tu cuenta</h1>
        <p class="auth-sub">¿Ya tienes cuenta? <a href="{{ route('login') }}">Inicia sesión</a> · <a href="{{ route('landing') }}#planes">Ver planes</a></p>

        <form method="POST" action="{{ route('registro.store') }}" class="form-grid" novalidate>
          @csrf
          @if ($errors->any())
            <div class="auth-alert form-group full" role="alert"><i data-lucide="circle-alert"></i><span>Revisa los campos marcados.</span></div>
          @endif

          <div class="registro-seccion">1. Plan</div>
          <div class="form-group full">
            <div class="registro-planes">
              @foreach ($planes as $plan)
                <label class="registro-plan">
                  <input type="radio" name="plan" value="{{ $plan['nombre'] }}" @checked($planActual === $plan['nombre']) />
                  <b>{{ $plan['nombre'] }}</b>
                  <span>S/ {{ number_format($plan['precio']) }} / mes + IGV</span>
                </label>
              @endforeach
            </div>
            @error('plan')<span class="form-error">{{ $message }}</span>@enderror
          </div>
          <div class="form-group full">
            <label>Ciclo de pago al terminar la prueba</label>
            <div class="registro-ciclos">
              <label><input type="radio" name="ciclo" value="mensual" @checked($cicloActual === 'mensual') /> Mensual</label>
              <label><input type="radio" name="ciclo" value="anual" @checked($cicloActual === 'anual') /> Anual (2 meses gratis)</label>
            </div>
            @error('ciclo')<span class="form-error">{{ $message }}</span>@enderror
          </div>

          <div class="registro-seccion">2. Empresa</div>
          <div class="form-group full">
            <label for="razon_social">Nombre de la empresa</label>
            <input class="form-control @error('razon_social') is-invalid @enderror" id="razon_social" name="razon_social" value="{{ old('razon_social') }}" maxlength="180" required autofocus />
            @error('razon_social')<span class="form-error">{{ $message }}</span>@enderror
          </div>
          <div class="form-group">
            <label for="ruc">RUC (opcional)</label>
            <input class="form-control @error('ruc') is-invalid @enderror" id="ruc" name="ruc" value="{{ old('ruc') }}" inputmode="numeric" maxlength="11" placeholder="20XXXXXXXXX" />
            @error('ruc')<span class="form-error">{{ $message }}</span>@enderror
          </div>
          <div class="form-group">
            <label for="sector">Sector</label>
            <select class="form-control" id="sector" name="sector">
              <option value="">Selecciona…</option>
              @foreach (['Retail', 'Tecnología', 'Educación', 'Salud', 'Finanzas', 'Manufactura', 'Logística', 'Gobierno', 'Servicios', 'Otro'] as $sector)
                <option value="{{ $sector }}" @selected(old('sector') === $sector)>{{ $sector }}</option>
              @endforeach
            </select>
          </div>

          <div class="registro-seccion">3. Administrador</div>
          <div class="form-group">
            <label for="nombre">Nombre completo</label>
            <input class="form-control @error('nombre') is-invalid @enderror" id="nombre" name="nombre" value="{{ old('nombre') }}" maxlength="150" autocomplete="name" required />
            @error('nombre')<span class="form-error">{{ $message }}</span>@enderror
          </div>
          <div class="form-group">
            <label for="telefono">Teléfono (opcional)</label>
            <input class="form-control" id="telefono" name="telefono" value="{{ old('telefono') }}" maxlength="30" autocomplete="tel" />
          </div>
          <div class="form-group full">
            <label for="email">Correo de trabajo</label>
            <input class="form-control @error('email') is-invalid @enderror" id="email" name="email" type="email" value="{{ old('email') }}" maxlength="180" autocomplete="username" required />
            @error('email')<span class="form-error">{{ $message }}</span>@enderror
          </div>
          <div class="form-group">
            <label for="password">Contraseña</label>
            <input class="form-control @error('password') is-invalid @enderror" id="password" name="password" type="password" autocomplete="new-password" required />
            @error('password')<span class="form-error">{{ $message }}</span>@else<span class="muted" style="font-size:11px">Mínimo 8 caracteres, con letras y números.</span>@enderror
          </div>
          <div class="form-group">
            <label for="password_confirmation">Repite la contraseña</label>
            <input class="form-control" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required />
          </div>

          <label class="registro-terminos">
            <input type="checkbox" name="terminos" value="1" @checked(old('terminos')) />
            <span>Acepto los términos del servicio y el tratamiento de mis datos para crear la cuenta (Ley N.° 29733). Proyecto académico: no se realizan cobros reales.</span>
          </label>
          @error('terminos')<span class="form-error form-group full">{{ $message }}</span>@enderror

          <div class="form-group full">
            <button type="submit" class="btn btn-primary"><i data-lucide="rocket"></i> Empezar prueba gratis de {{ $dias }} días</button>
          </div>
        </form>
      </section>
    </main>
  </div>
@endsection
