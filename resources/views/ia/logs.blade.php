@extends('layouts.app')

@php
    $ejemplo = "2026-10-03 21:14:12 ERROR [api] Database connection timeout to crm-db.company.com\n"
        ."2026-10-03 21:14:13 WARN  [service] Response time detected (5230ms)\n"
        ."2026-10-03 21:14:14 INFO  [pool] Active connections: 92 / 100\n"
        ."2026-10-03 21:14:15 WARN  [pool] Wait queue length: 18\n"
        ."2026-10-03 21:14:16 INFO  [cache] Cache hit ratio: 61%\n"
        ."2026-10-03 21:14:18 ERROR [api] Retry limit exceeded for customer-query";
@endphp

@section('content')
  <x-page-header :titulo="config('servicecloud.menu.logs.titulo')" :descripcion="config('servicecloud.menu.logs.descripcion')" />

  <div class="grid log-layout">
    <section class="card log-editor">
      <div class="card-title"><h3>Logs de entrada</h3><span>Texto plano</span></div>
      <textarea id="logInput" spellcheck="false" maxlength="200000" aria-label="Logs de entrada">{{ $ejemplo }}</textarea>
      <div class="page-actions" style="margin-top:12px">
        <button class="btn btn-secondary" type="button" id="clearLogs"><i data-lucide="eraser"></i> Limpiar</button>
        <button class="btn btn-primary" type="button" id="analyzeLogs" data-url="{{ route('logs.analizar') }}"
          @can('create', App\Models\Ticket::class) data-url-ticket="{{ route('tickets.create') }}" @endcan><i data-lucide="sparkles"></i> Analizar Logs</button>
      </div>
    </section>
    <aside class="card log-results" id="logResults">
      @if ($estado)
        <div class="empty"><i data-lucide="scan-search"></i><b>Listo para analizar</b><p>ServiceCloud AI detectará severidad, patrones y causas probables.</p></div>
      @else
        <div class="empty"><i data-lucide="cloud-off"></i><b>IA no disponible</b><p>El microservicio de IA no responde en este momento.</p></div>
      @endif
    </aside>
  </div>
@endsection
