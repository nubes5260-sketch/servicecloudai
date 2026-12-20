@extends('layouts.guest')

@section('titulo', 'Suscripción vencida')

@section('content')
  <section class="card bloqueo">
    <div class="kpi-icon"><i data-lucide="lock"></i></div>
    <h1>{{ $mensaje }}</h1>
    <p>El acceso de <b>{{ $organizacion?->razon_social }}</b> a ServiceCloud AI está en pausa. Tus datos se conservan. Pide al administrador de tu organización que active un plan en "Plan y facturación".</p>
    <form method="POST" action="{{ route('logout') }}">
      @csrf
      <button type="submit" class="btn btn-secondary"><i data-lucide="log-out"></i> Cerrar sesión</button>
    </form>
  </section>
@endsection

@push('estilos')
  <link rel="stylesheet" href="{{ asset('css/servicecloud-landing.css') }}?v={{ filemtime(public_path('css/servicecloud-landing.css')) }}" />
@endpush
