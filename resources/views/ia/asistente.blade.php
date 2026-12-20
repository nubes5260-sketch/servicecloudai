@extends('layouts.app')

@php
    $acciones = [
        ['ticket-check', 'Analizar ticket', 'Analiza el ticket TKT-2026-00010 y dame las causas más probables.'],
        ['search-check', 'Buscar solución', 'Busca una solución para errores de timeout en aplicaciones empresariales.'],
        ['scroll-text', 'Analizar logs', 'Analiza logs de conexión y detecta anomalías relevantes.'],
        ['stethoscope', 'Generar diagnóstico', 'Genera un diagnóstico técnico a partir del contexto actual.'],
        ['timer', 'Consultar SLA', '¿Qué tickets tienen mayor riesgo de incumplir SLA hoy?'],
    ];
    $nombre = \Illuminate\Support\Str::before(auth()->user()->nombre, ' ');
@endphp

@section('content')
  <x-page-header :titulo="config('servicecloud.menu.asistente.titulo')" :descripcion="config('servicecloud.menu.asistente.descripcion')">
    <button class="btn btn-secondary" type="button" id="nuevaConversacion"><i data-lucide="message-square-plus"></i> Nueva conversación</button>
  </x-page-header>

  <div class="grid chat-layout">
    <section class="card chat-card">
      <div class="chat-head"><div class="spark"><i data-lucide="bot"></i></div><div><h3>ServiceCloud AI Assistant</h3><p>Contexto de tickets + base de conocimiento + SLA</p></div></div>
      <div class="chat-messages" id="chatMessages" data-url="{{ route('asistente.mensaje') }}" data-url-articulo="{{ route('conocimiento.show', '__ID__') }}">
        <div class="message"><div class="message-avatar"><i data-lucide="bot"></i></div><div class="bubble">Hola, {{ $nombre }}. Puedo ayudarte a analizar tickets, correlacionar síntomas, buscar soluciones RAG, revisar SLA o interpretar logs. ¿Qué necesitas?</div></div>
      </div>
      <div class="chat-input"><textarea class="form-control" id="chatInput" placeholder="Escribe una pregunta para ServiceCloud AI..." maxlength="20000">{{ $prefill }}</textarea><button class="btn btn-primary" id="sendChat" type="button" aria-label="Enviar"><i data-lucide="send"></i></button></div>
    </section>
    <aside class="card quick-card">
      <div class="card-title"><h3>Acciones rápidas</h3><span>IA operativa</span></div>
      <div class="quick-actions">
        @foreach ($acciones as [$icono, $texto, $pregunta])
          <button class="quick-action" type="button" data-prompt="{{ $pregunta }}"><i data-lucide="{{ $icono }}"></i><span>{{ $texto }}</span><i data-lucide="chevron-right"></i></button>
        @endforeach
      </div>
      @if ($estado)
        <div class="status-chip"><b>RAG activo</b><span>Base de conocimiento conectada · {{ number_format($estado['rag']['fragmentos'] ?? 0) }} fragmentos indexados</span></div>
        <div class="status-chip" style="margin-top:8px"><b>Contexto ITSM conectado</b><span>Tickets, incidentes, activos, servicios y SLA disponibles</span></div>
        <div class="status-chip" style="margin-top:8px"><b>Motor de respuesta</b><span>{{ $estado['llm'] ? 'NLP + RAG local · redacción con '.$estado['llm'] : 'NLP + RAG local (sin LLM externo)' }}</span></div>
      @else
        <div class="status-chip is-off"><b>IA no disponible</b><span>El microservicio de IA no responde. El resto del sistema sigue funcionando.</span></div>
      @endif
    </aside>
  </div>
@endsection
