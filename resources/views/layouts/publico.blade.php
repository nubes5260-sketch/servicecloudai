<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="theme-color" content="#ffffff" />
  <meta name="csrf-token" content="{{ csrf_token() }}" />
  <meta name="description" content="ServiceCloud AI: mesa de ayuda y gestión de servicios de TI con inteligencia artificial, SLA y multi-tenant. Precios en soles y 14 días de prueba gratis." />
  <title>@yield('titulo', 'Mesa de ayuda con IA') — ServiceCloud AI</title>
  <link rel="stylesheet" href="{{ asset('css/servicecloud.css') }}?v={{ filemtime(public_path('css/servicecloud.css')) }}" />
  <link rel="stylesheet" href="{{ asset('css/servicecloud-claro.css') }}?v={{ filemtime(public_path('css/servicecloud-claro.css')) }}" />
  <link rel="stylesheet" href="{{ asset('css/servicecloud-landing.css') }}?v={{ filemtime(public_path('css/servicecloud-landing.css')) }}" />
  <script src="https://unpkg.com/lucide@0.468.0/dist/umd/lucide.min.js"></script>
</head>
<body class="lp">
  @sectionMissing('pantalla_completa')
  <header class="lp-nav">
    <div class="lp-wrap lp-nav-in">
      <a class="lp-brand" href="{{ route('landing') }}">
        <span class="brand-mark"><i data-lucide="cloud-cog"></i></span>
        <span><b>ServiceCloud AI</b><small>IT Service Management</small></span>
      </a>
      <nav class="lp-links" aria-label="Secciones">
        <a href="{{ route('landing') }}#funciones">Funciones</a>
        <a href="{{ route('landing') }}#planes">Planes</a>
        <a href="{{ route('landing') }}#preguntas">Preguntas</a>
      </nav>
      <div class="lp-nav-cta">
        @auth
          <a class="btn btn-primary btn-sm" href="{{ route('dashboard') }}"><i data-lucide="layout-dashboard"></i> Ir al panel</a>
        @else
          <a class="btn btn-ghost btn-sm" href="{{ route('login') }}">Iniciar sesión</a>
          <a class="btn btn-primary btn-sm" href="{{ route('registro') }}">Prueba gratis</a>
        @endauth
      </div>
    </div>
  </header>
  @endif

  <main>
    @yield('content')
  </main>

  @sectionMissing('pantalla_completa')
  <footer class="lp-footer">
    <div class="lp-wrap lp-footer-in">
      <div>
        <div class="lp-brand"><span class="brand-mark"><i data-lucide="cloud-cog"></i></span><span><b>ServiceCloud AI</b><small>Proyecto académico · Universidad Nacional del Santa</small></span></div>
        <p>Precios en soles (PEN) sin IGV. Pagos simulados con fines académicos: no se realizan cargos reales.</p>
      </div>
      <div class="lp-footer-links">
        <a href="{{ route('landing') }}#planes">Planes y precios</a>
        <a href="{{ route('registro') }}">Crear cuenta</a>
        <a href="{{ route('login') }}">Iniciar sesión</a>
      </div>
    </div>
    <div class="lp-wrap lp-copy">&copy; {{ date('Y') }} ServiceCloud AI</div>
  </footer>
  @endif

  <div class="toast-stack" id="toastStack">
    @include('partials.toasts')
  </div>
  <script>
    if (window.lucide) lucide.createIcons();
    document.querySelectorAll('[data-auto-cerrar]').forEach(el => setTimeout(() => el.remove(), 3400));
  </script>
  @stack('scripts')
</body>
</html>
