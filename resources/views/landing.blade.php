@extends('layouts.publico')

@php
  $soles = fn (float $monto, int $decimales = 0) => 'S/ '.number_format($monto, $decimales);
  $dias = App\Support\CatalogoPlanes::DIAS_PRUEBA;
@endphp

@section('content')
  {{-- Hero --}}
  <section class="lp-hero">
    <div class="lp-wrap lp-hero-in">
      <div class="lp-hero-copy">
        <span class="lp-eyebrow"><i data-lucide="sparkles"></i> Mesa de ayuda con inteligencia artificial</span>
        <h1>Resuelve los tickets de TI más rápido, con IA y SLA bajo control.</h1>
        <p>ServiceCloud AI clasifica cada ticket, sugiere la solución desde tu base de conocimiento y vigila los tiempos de respuesta. Hecho para equipos de TI de empresas peruanas, con precios en soles.</p>
        <div class="lp-hero-cta">
          <a class="btn btn-primary" href="{{ route('registro') }}"><i data-lucide="rocket"></i> Probar {{ $dias }} días gratis</a>
          <a class="btn btn-ghost" href="#planes"><i data-lucide="tags"></i> Ver planes y precios</a>
        </div>
        <ul class="lp-checks">
          <li><i data-lucide="check"></i> Sin tarjeta para la prueba</li>
          <li><i data-lucide="check"></i> Listo en 2 minutos</li>
          <li><i data-lucide="check"></i> Cancela cuando quieras</li>
        </ul>
      </div>

      {{-- Vista previa del producto (HTML, sin imágenes) --}}
      <div class="lp-preview" aria-hidden="true">
        <div class="lp-preview-bar"><span></span><span></span><span></span><b>TKT-2026-00010 · VPN corporativa no conecta</b></div>
        <div class="lp-preview-body">
          <div class="lp-preview-row">
            <span class="badge badge-red">Alta</span><span class="badge badge-blue">En progreso</span><span class="badge badge-cyan">Redes</span>
            <span class="lp-sla"><i data-lucide="timer"></i> SLA: 2 h 14 min</span>
          </div>
          <div class="lp-ai">
            <div class="lp-ai-head"><i data-lucide="bot"></i> Sugerencia de la IA <span>Confianza 87 %</span></div>
            <p>Error de autenticación del túnel tras el cambio de certificado. Renueva el perfil VPN del usuario y verifica la hora del equipo.</p>
            <div class="lp-ai-src"><i data-lucide="book-open-check"></i> KB-0004 · Restablecer acceso VPN</div>
          </div>
          <div class="lp-kpis">
            <div><b>NLP</b><span>clasificación automática</span></div>
            <div><b>RAG</b><span>fuentes citadas</span></div>
            <div><b>1 clic</b><span>aplicar sugerencia</span></div>
          </div>
        </div>
      </div>
    </div>
  </section>

  {{-- Funciones --}}
  <section class="lp-section" id="funciones">
    <div class="lp-wrap">
      <div class="lp-head">
        <span class="lp-eyebrow">Funciones</span>
        <h2>Todo lo que tu mesa de ayuda necesita, en un solo lugar</h2>
        <p>Gestión de servicios de TI al estilo ITIL, potenciada por microservicios de IA.</p>
      </div>
      <div class="lp-features">
        @foreach ([
          ['ticket', 'Tickets con SLA', 'Prioridad por impacto y urgencia, cronómetro de respuesta y resolución, alertas antes del vencimiento.'],
          ['brain-circuit', 'Clasificación automática', 'La IA lee cada ticket nuevo y propone categoría y prioridad. Tu equipo deja de clasificar a mano.'],
          ['book-open-check', 'Soluciones con RAG', 'Sugiere la respuesta citando los artículos de tu base de conocimiento que la respaldan.'],
          ['bot', 'Asistente IA y logs', 'Pregunta por un ticket o pega un log: detecta errores, patrones y recomienda los siguientes pasos.'],
          ['shield-check', 'Multi-empresa y seguro', 'Cada organización ve solo sus datos. Roles, auditoría y contraseñas cifradas.'],
          ['cloud', 'Multinube', 'Corre en Google Cloud, AWS, Railway o un VPS. Microservicios independientes que escalan por separado.'],
        ] as [$icono, $titulo, $texto])
          <div class="lp-feature">
            <div class="lp-feature-icon"><i data-lucide="{{ $icono }}"></i></div>
            <h3>{{ $titulo }}</h3>
            <p>{{ $texto }}</p>
          </div>
        @endforeach
      </div>
    </div>
  </section>

  {{-- Cómo empezar --}}
  <section class="lp-section lp-soft">
    <div class="lp-wrap">
      <div class="lp-head">
        <span class="lp-eyebrow">Cómo empezar</span>
        <h2>De la prueba a producción en tres pasos</h2>
      </div>
      <div class="lp-steps">
        <div class="lp-step"><span>1</span><h3>Elige un plan y crea tu cuenta</h3><p>Registras tu empresa y tu usuario administrador. {{ $dias }} días con todas las funciones del plan, sin tarjeta.</p></div>
        <div class="lp-step"><span>2</span><h3>Invita a tu equipo</h3><p>Agrega técnicos, supervisores y usuarios. Las políticas SLA y las categorías ya vienen configuradas.</p></div>
        <div class="lp-step"><span>3</span><h3>Activa tu plan</h3><p>Antes de que termine la prueba, paga mensual o anual desde "Plan y facturación". Tus datos se conservan.</p></div>
      </div>
    </div>
  </section>

  {{-- Planes --}}
  <section class="lp-section" id="planes">
    <div class="lp-wrap">
      <div class="lp-head">
        <span class="lp-eyebrow">Planes y precios</span>
        <h2>Una tarifa plana por empresa, sin cobro por agente</h2>
        <p>Precios en soles, sin IGV. Paga anual y llévate 2 meses gratis.</p>
        <div class="lp-toggle" role="group" aria-label="Ciclo de pago">
          <button type="button" class="is-on" data-ciclo="mensual">Mensual</button>
          <button type="button" data-ciclo="anual">Anual <span>2 meses gratis</span></button>
        </div>
      </div>

      <div class="lp-plans">
        @foreach ($planes as $plan)
          <article class="lp-plan {{ $plan['destacado'] ? 'is-featured' : '' }}">
            @if ($plan['destacado'])<span class="lp-plan-tag">Más elegido</span>@endif
            <h3>{{ $plan['nombre'] }}</h3>
            <p class="lp-plan-for">{{ $plan['para'] }}</p>
            <div class="lp-price" data-precio-mensual>
              <b>{{ $soles($plan['precio']) }}</b><span>/ mes + IGV</span>
            </div>
            <div class="lp-price" data-precio-anual hidden>
              <b>{{ $soles($plan['anual_mes'], 2) }}</b><span>/ mes + IGV</span>
              <small>{{ $soles($plan['anual']) }} al año · ahorras {{ $soles($plan['precio'] * 12 - $plan['anual']) }}</small>
            </div>
            <a class="btn {{ $plan['destacado'] ? 'btn-primary' : 'btn-secondary' }} lp-plan-cta"
               href="{{ route('registro', ['plan' => $plan['clave'], 'ciclo' => 'mensual']) }}"
               data-base="{{ route('registro', ['plan' => $plan['clave']]) }}">Probar {{ $dias }} días gratis</a>
            <ul class="lp-limits">
              <li><i data-lucide="users"></i> {{ $plan['usuarios'] ? number_format($plan['usuarios']).' usuarios' : 'Usuarios ilimitados' }}</li>
              <li><i data-lucide="server"></i> {{ $plan['activos'] ? number_format($plan['activos']).' activos de TI' : 'Activos ilimitados' }}</li>
              <li><i data-lucide="ticket"></i> {{ $plan['tickets'] ? number_format($plan['tickets']).' tickets al mes' : 'Tickets ilimitados' }}</li>
            </ul>
            <ul class="lp-feats">
              @foreach ($plan['caracteristicas'] as $caracteristica)
                <li><i data-lucide="check"></i> {{ $caracteristica }}</li>
              @endforeach
            </ul>
          </article>
        @endforeach
      </div>

      {{-- Comparativa --}}
      <div class="card table-card lp-compare">
        <div class="table-scroll"><table>
          <thead><tr><th>Comparar planes</th>@foreach ($planes as $plan)<th>{{ $plan['nombre'] }}</th>@endforeach</tr></thead>
          <tbody>
            @php
              $filas = [
                ['Usuarios', fn ($p) => $p['usuarios'] ? number_format($p['usuarios']) : 'Ilimitados'],
                ['Activos de TI', fn ($p) => $p['activos'] ? number_format($p['activos']) : 'Ilimitados'],
                ['Tickets al mes', fn ($p) => $p['tickets'] ? number_format($p['tickets']) : 'Ilimitados'],
                ['Política SLA por defecto', fn ($p) => $p['sla']],
                ['Clasificación automática con IA', fn ($p) => true],
                ['Base de conocimiento y portal', fn ($p) => true],
                ['Sugerencias con RAG en tickets', fn ($p) => in_array('ia_avanzada', $p['funciones'], true)],
                ['Asistente IA y análisis de logs', fn ($p) => in_array('ia_avanzada', $p['funciones'], true)],
                ['Reportes y exportación CSV', fn ($p) => in_array('reportes', $p['funciones'], true)],
                ['API REST', fn ($p) => in_array('api', $p['funciones'], true)],
                ['Avisos por correo', fn ($p) => true],
                ['Avisos por WhatsApp (mensajes al mes)', fn ($p) => $p['whatsapp_mes'] === null ? 'Ilimitados' : ($p['whatsapp_mes'] ? number_format($p['whatsapp_mes']) : false)],
                ['IA generativa (respuestas al mes)', fn ($p) => $p['respuestas_llm'] ? number_format($p['respuestas_llm']) : false],
                ['Soporte', fn ($p) => $p['soporte']],
              ];
            @endphp
            @foreach ($filas as [$etiqueta, $valor])
              <tr>
                <td>{{ $etiqueta }}</td>
                @foreach ($planes as $plan)
                  @php($v = $valor($plan))
                  <td>
                    @if ($v === true)<i data-lucide="check" class="lp-yes"></i>@elseif ($v === false)<span class="lp-no">—</span>@else{{ $v }}@endif
                  </td>
                @endforeach
              </tr>
            @endforeach
          </tbody>
        </table></div>
      </div>
    </div>
  </section>

  {{-- Preguntas frecuentes --}}
  <section class="lp-section lp-soft" id="preguntas">
    <div class="lp-wrap lp-faq-wrap">
      <div class="lp-head">
        <span class="lp-eyebrow">Preguntas frecuentes</span>
        <h2>Lo que suelen preguntarnos</h2>
      </div>
      <div class="lp-faq">
        @foreach ([
          ['¿Necesito tarjeta para la prueba gratuita?', "No. La prueba dura {$dias} días e incluye todas las funciones del plan elegido. Al terminar, el administrador activa el plan con un pago; si no lo hace, el acceso queda en pausa y tus datos se conservan."],
          ['¿Por qué una tarifa plana y no por agente?', 'Porque en una empresa mediana el costo por agente crece rápido. Con una tarifa por organización sabes cuánto pagas cada mes y puedes sumar técnicos sin pedir más presupuesto, hasta el límite de usuarios del plan.'],
          ['¿Los precios incluyen IGV?', 'No. Los precios se muestran sin IGV; al pagar se agrega el 18 %. Por ejemplo, Business cuesta S/ 449 + S/ 80.82 de IGV = S/ 529.82 al mes.'],
          ['¿Puedo cambiar de plan?', 'Sí, cuando quieras, desde "Plan y facturación". Si ya pagaste el período, el tiempo que no usaste se descuenta del nuevo cobro (prorrateo).'],
          ['¿Qué pasa si supero un límite?', 'No se borra nada. Solo no podrás crear más usuarios, activos o tickets ese mes hasta que mejores el plan o se reinicie el contador mensual.'],
          ['¿Mis datos están separados de otras empresas?', 'Sí. Cada organización ve únicamente su información; lo controla la aplicación en cada consulta y lo verifican pruebas automáticas de aislamiento.'],
          ['¿Los pagos son reales?', 'No. ServiceCloud AI es un proyecto académico: el checkout simula una pasarela de pagos y no realiza cargos. Para probar un rechazo usa la tarjeta 4000 0000 0000 0002.'],
        ] as [$pregunta, $respuesta])
          <details class="lp-q">
            <summary>{{ $pregunta }}<i data-lucide="chevron-down"></i></summary>
            <p>{{ $respuesta }}</p>
          </details>
        @endforeach
      </div>
    </div>
  </section>

  {{-- Llamado final --}}
  <section class="lp-section">
    <div class="lp-wrap">
      <div class="lp-final">
        <div>
          <h2>Empieza hoy tu prueba de {{ $dias }} días</h2>
          <p>Crea tu cuenta, invita a tu equipo y mide cuánto mejora tu mesa de ayuda antes de pagar.</p>
        </div>
        <a class="btn btn-primary" href="{{ route('registro') }}"><i data-lucide="rocket"></i> Crear cuenta gratis</a>
      </div>
    </div>
  </section>

  @push('scripts')
    <script>
      // Selector mensual / anual: cambia precios y el ciclo que se envía al registro
      document.querySelectorAll('.lp-toggle button').forEach(boton => boton.addEventListener('click', () => {
        const ciclo = boton.dataset.ciclo;
        document.querySelectorAll('.lp-toggle button').forEach(b => b.classList.toggle('is-on', b === boton));
        document.querySelectorAll('[data-precio-mensual]').forEach(el => { el.hidden = ciclo !== 'mensual'; });
        document.querySelectorAll('[data-precio-anual]').forEach(el => { el.hidden = ciclo !== 'anual'; });
        document.querySelectorAll('.lp-plan-cta').forEach(a => { a.href = a.dataset.base + '&ciclo=' + ciclo; });
      }));
    </script>
  @endpush
@endsection
