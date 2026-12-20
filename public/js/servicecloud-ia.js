/* ServiceCloud AI — interfaz de IA (asistente, analizador de logs, panel IA del ticket y búsqueda
 * semántica en la base de conocimiento). Los datos llegan del Core, que delega en el microservicio de IA.
 * Todo texto del servidor se escapa antes de insertarlo; solo se interpretan **negritas** y listas.
 */
(() => {
  'use strict';
  const { $, $$, escapeHTML, icon, iconos, scFetch, scToast } = window.SC;
  const pct = (v) => `${Math.round((Number(v) || 0) * 100)}%`;

  /** Texto plano del asistente -> HTML seguro (escapado) con negritas, saltos y listas numeradas. */
  function enriquecer(texto) {
    return escapeHTML(texto || '')
      .replace(/\*\*(.+?)\*\*/g, '<b>$1</b>')
      .split('\n')
      .join('<br>');
  }

  const errorDe = (r) => (r.data && r.data.mensaje) || (r.data && r.data.errors && Object.values(r.data.errors)[0][0])
    || 'El servicio de IA no respondió. Intenta nuevamente.';

  // ------------------------------------------------------------------ asistente
  function iniciarAsistente() {
    const raiz = $('#chatMessages');
    if (!raiz) return;
    const input = $('#chatInput');
    const url = raiz.dataset.url;
    const urlArticulo = raiz.dataset.urlArticulo;
    let conversacion = sessionStorage.getItem('sc_conversacion_ia') || null;
    let enviando = false;

    const agregar = (html, clase = '') => {
      raiz.insertAdjacentHTML('beforeend', `<div class="message ${clase}"><div class="message-avatar">${icon(clase === 'user' ? 'user' : 'bot')}</div><div class="bubble">${html}</div></div>`);
      raiz.scrollTop = raiz.scrollHeight;
      iconos();
    };

    async function enviar(texto) {
      const pregunta = (texto ?? input.value).trim();
      if (!pregunta || enviando) return;
      enviando = true;
      input.value = '';
      agregar(escapeHTML(pregunta).replace(/\n/g, '<br>'), 'user');
      raiz.insertAdjacentHTML('beforeend', `<div class="message" id="typingMsg"><div class="message-avatar">${icon('bot')}</div><div class="bubble"><span class="typing"><i></i><i></i><i></i></span> Analizando contexto ITSM y base RAG...</div></div>`);
      raiz.scrollTop = raiz.scrollHeight;
      iconos();
      try {
        const r = await scFetch(url, { method: 'POST', body: { mensaje: pregunta, conversacion_id: conversacion ? Number(conversacion) : null } });
        $('#typingMsg')?.remove();
        if (!r.ok) { agregar(escapeHTML(errorDe(r))); return; }
        if (r.data.conversacion_id) { conversacion = String(r.data.conversacion_id); sessionStorage.setItem('sc_conversacion_ia', conversacion); }
        const fuentes = (r.data.fuentes || []).map(f => `<a href="${escapeHTML(urlArticulo.replace('__ID__', encodeURIComponent(f.codigo)))}">${escapeHTML(f.codigo)} · ${escapeHTML(f.titulo)} · ${pct(f.relevancia)}</a>`).join('');
        const motor = r.data.motor === 'local' ? 'Motor local ServiceCloud (NLP + RAG)' : `Redactado con ${escapeHTML(r.data.motor)} sobre el contexto recuperado`;
        agregar(`${enriquecer(r.data.respuesta)}${fuentes ? `<div class="fuentes-ia">${fuentes}</div>` : ''}<span class="motor-ia">${motor}</span>`);
      } catch {
        $('#typingMsg')?.remove();
        agregar('No pude conectarme con el servicio de IA. Intenta nuevamente.');
      } finally {
        enviando = false;
        input.focus();
      }
    }

    $('#sendChat').addEventListener('click', () => enviar());
    input.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); enviar(); } });
    $$('.quick-action').forEach(b => b.addEventListener('click', () => enviar(b.dataset.prompt)));
    $('#nuevaConversacion')?.addEventListener('click', () => {
      sessionStorage.removeItem('sc_conversacion_ia');
      conversacion = null;
      $$('.message', raiz).slice(1).forEach(m => m.remove());
      scToast('Nueva conversación', 'El asistente ya no usará el contexto anterior.');
    });
    if (input.value.trim()) enviar();
  }

  // ------------------------------------------------------------------ analizador de logs
  function iniciarLogs() {
    const boton = $('#analyzeLogs');
    if (!boton) return;
    const entrada = $('#logInput');
    const salida = $('#logResults');
    const vacio = (titulo, texto, ic = 'scan-search') => `<div class="empty">${icon(ic)}<b>${titulo}</b><p>${texto}</p></div>`;

    $('#clearLogs').addEventListener('click', () => { entrada.value = ''; salida.innerHTML = vacio('Sin logs', 'Pega contenido técnico para iniciar.'); iconos(); });

    boton.addEventListener('click', async () => {
      const logs = entrada.value.trim();
      if (!logs) { scToast('No hay logs', 'Pega al menos una línea antes de analizar.', 'aviso'); return; }
      salida.innerHTML = `<div class="empty"><div class="loader"><span></span><span></span><span></span></div><b style="margin-top:10px">Analizando con IA...</b><p>Correlacionando errores, latencia y pool de conexiones.</p></div>`;
      boton.disabled = true;
      try {
        const r = await scFetch(boton.dataset.url, { method: 'POST', body: { logs } });
        if (!r.ok) { salida.innerHTML = vacio('No se pudo analizar', escapeHTML(errorDe(r)), 'circle-alert'); iconos(); return; }
        const a = r.data;
        const eventos = a.eventos.map(e => `<div class="log-event"><b><span class="level ${e.nivel}">${escapeHTML(e.nivel_etiqueta)}</span> ${escapeHTML(e.titulo)}${e.ocurrencias > 1 ? ` <span class="muted">×${e.ocurrencias}</span>` : ''}</b><p>${escapeHTML(e.descripcion)}</p></div>`).join('')
          || '<div class="ia-aviso">No se detectaron patrones de error conocidos.</div>';
        const acciones = a.acciones_recomendadas.map((x, i) => `${i + 1}. ${escapeHTML(x)}`).join('<br>');
        const fuentes = (a.fuentes || []).map(f => `<div class="rag-article">${icon(f.icono || 'book-open')}<div><b>${escapeHTML(f.codigo)} · ${escapeHTML(f.titulo)}</b><span>Relevancia ${pct(f.relevancia)}</span></div></div>`).join('');
        salida.innerHTML = `
          <div class="card-title"><h3>Resultado del análisis</h3><span>Confianza ${pct(a.confianza)}</span></div>
          <p class="muted" style="font-size:11px;margin:0 0 10px">${a.lineas} líneas · severidad <b>${escapeHTML(a.severidad.toUpperCase())}</b>${a.analisis_id ? ` · análisis #${a.analisis_id} guardado` : ''}</p>
          ${eventos}
          <div class="diagnosis"><h4>Diagnóstico IA</h4><p>${escapeHTML(a.diagnostico)}</p></div>
          ${acciones ? `<div class="diagnosis"><h4>Recomendaciones</h4><p>${acciones}</p></div>` : ''}
          ${fuentes ? `<div class="card-title" style="margin-top:14px"><h3>Base de conocimiento</h3><span>RAG</span></div><div class="rag-articles">${fuentes}</div>` : ''}
          ${boton.dataset.urlTicket ? `<button class="btn btn-primary" style="width:100%;margin-top:12px" id="createFromLog">${icon('ticket-plus')} Crear ticket desde análisis</button>` : ''}`;
        $('#createFromLog')?.addEventListener('click', () => {
          const principal = a.eventos[0]?.titulo || 'Anomalía en logs';
          const params = new URLSearchParams({
            titulo: `${principal} detectado por AI Log Analyzer`.slice(0, 250),
            descripcion: `${a.diagnostico}\n\nRecomendaciones:\n${a.acciones_recomendadas.map((x, i) => `${i + 1}. ${x}`).join('\n')}`,
            impacto: ['critical', 'error'].includes(a.severidad) ? 'alto' : 'medio',
            urgencia: a.severidad === 'critical' ? 'alta' : 'media',
            origen: 'monitorizacion',
          });
          window.SC.abrirModalRemoto(`${boton.dataset.urlTicket}?${params}`, 'Nuevo ticket');
        });
        iconos();
      } catch {
        salida.innerHTML = vacio('No se pudo analizar', 'El servicio de IA no respondió. Intenta nuevamente.', 'circle-alert');
        iconos();
      } finally {
        boton.disabled = false;
      }
    });
  }

  // ------------------------------------------------------------------ panel IA del ticket
  function iniciarPanelTicket() {
    const panel = $('#panelIa');
    if (!panel) return;
    const cuerpo = $('#panelIaCuerpo');

    async function cargar(regenerar = false) {
      cuerpo.innerHTML = `<div class="ia-cargando"><span class="loader"><span></span><span></span><span></span></span> ServiceCloud AI está analizando el ticket...</div>`;
      const r = await scFetch(panel.dataset.url + (regenerar ? '?regenerar=1' : '')).catch(() => ({ ok: false, data: null }));
      if (!r.ok) { cuerpo.innerHTML = `<div class="ia-aviso">${icon('cloud-off')} ${escapeHTML(errorDe(r))}</div>`; iconos(); return; }
      const { clasificacion: c, recomendacion: rec, fuentes } = r.data;
      const prioridad = { baja: 'Baja', media: 'Media', alta: 'Alta', critica: 'Crítica' }[c.prioridad_sugerida] || '—';
      const rag = r.data.rag_deshabilitado
        ? '<div class="ia-aviso">Las sugerencias RAG están desactivadas en Configuración.</div>'
        : (fuentes.length
          ? `<div class="rag-articles">${fuentes.map(f => `<a class="rag-article" href="${escapeHTML(panel.dataset.urlArticulo.replace('__ID__', encodeURIComponent(f.codigo)))}">${icon(f.icono || 'book-open')}<div><b>${escapeHTML(f.titulo)}</b><span>${escapeHTML(f.codigo)} · Relevancia ${pct(f.relevancia)}</span></div></a>`).join('')}</div>`
          : '<div class="ia-aviso">No hay artículos relacionados en la base de conocimiento.</div>');
      cuerpo.innerHTML = `
        <div class="ai-class"><span>Clasificación</span><b>${escapeHTML(c.tipo)}</b></div>
        <div class="ai-class"><span>Categoría</span><b>${escapeHTML(c.categoria || 'Sin categoría')}</b></div>
        <div class="ai-class"><span>Prioridad sugerida</span><b class="prioridad-${escapeHTML(c.prioridad_sugerida || '')}">${prioridad}</b></div>
        <div class="ai-class"><span>Confianza</span><div class="confidence"><div class="progress"><span style="width:${pct(c.confianza)}"></span></div><b>${pct(c.confianza)}</b></div></div>
        <div class="card-title" style="margin-top:17px"><h3>Posibles causas</h3><span>NLP + contexto</span></div>
        <ul class="ai-list">${rec.causas_probables.map(x => `<li>${escapeHTML(x)}</li>`).join('')}</ul>
        <div class="card-title"><h3>Knowledge Suggestion</h3><span>RAG activo</span></div>
        ${rag}`;
      iconos();
    }

    $('#reanalizarIa')?.addEventListener('click', () => cargar(true));
    cargar();
  }

  // ------------------------------------------------------------------ búsqueda semántica (RAG)
  function iniciarBusquedaConocimiento() {
    const boton = $('#kbRag');
    if (!boton) return;
    boton.addEventListener('click', async () => {
      const consulta = ($('#kbSearch')?.value || '').trim();
      const destino = $('#kbIaResultados');
      if (consulta.length < 3) { scToast('Escribe qué buscas', 'La búsqueda con IA necesita al menos 3 letras: describe el problema con tus palabras.', 'aviso'); return; }
      destino.hidden = false;
      destino.innerHTML = `<div class="ia-cargando"><span class="loader"><span></span><span></span><span></span></span> Buscando por significado en la base de conocimiento...</div>`;
      const r = await scFetch(`${boton.dataset.url}?q=${encodeURIComponent(consulta)}`).catch(() => ({ ok: false, data: null }));
      if (!r.ok) { destino.innerHTML = `<div class="ia-aviso">${escapeHTML(errorDe(r))}</div>`; return; }
      const res = r.data.resultados;
      destino.innerHTML = `<div class="card-title"><h3>Resultados semánticos (RAG)</h3><span>${res.length} artículos</span></div>`
        + (res.length ? `<div class="rag-articles">${res.map(a => `<a class="rag-article" href="${escapeHTML(boton.dataset.urlArticulo.replace('__ID__', encodeURIComponent(a.codigo)))}">${icon(a.icono || 'book-open')}<div><b>${escapeHTML(a.codigo)} · ${escapeHTML(a.titulo)}</b><span>${escapeHTML(a.categoria || '')} · Relevancia ${pct(a.relevancia)} — ${escapeHTML((a.fragmento || '').slice(0, 160))}…</span></div></a>`).join('')}</div>`
          : '<div class="ia-aviso">No encontré artículos relacionados. Prueba describiendo el síntoma con otras palabras.</div>');
      iconos();
    });
  }

  iniciarAsistente();
  iniciarLogs();
  iniciarPanelTicket();
  iniciarBusquedaConocimiento();
})();
