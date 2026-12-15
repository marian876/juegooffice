<?php
require_once __DIR__ . '/api/config.php';
requireLogin();
ensureCourseContentControls(db());
ensureLessonTypeColumn(db());

$alumno     = alumnoLogueado();
$leccion_id = intval($_GET['id'] ?? 0);
if (!$leccion_id) { header('Location: index.php'); exit; }

$lec = db()->prepare("SELECT * FROM eq_lecciones WHERE id=? AND activa=1");
$lec->execute([$leccion_id]);
$leccion = $lec->fetch();
if (!$leccion) { header('Location: index.php'); exit; }

$asig = db()->prepare("
    SELECT 1
    FROM eq_curso_lecciones
    WHERE curso_id=? AND leccion_id=? AND activa=1
    LIMIT 1
");
$asig->execute([(int)($alumno['curso_id'] ?? 0), $leccion_id]);
if (!$asig->fetchColumn()) { header('Location: index.php'); exit; }
if (empty($_SESSION['modo_prueba']) && !courseLessonCanWork(db(), (int)($alumno['curso_id'] ?? 0), $leccion_id)) {
    header('Location: index.php'); exit;
}

// Volver al tema de esta lección (el mapa clásico abre ese tema; la ciudad 3D retoma el edificio)
$temaVolver = db()->prepare("SELECT u.tema_id FROM eq_unidades u WHERE u.id=? LIMIT 1");
$temaVolver->execute([(int)($leccion['unidad_id'] ?? 0)]);
$temaVolverId = (int)$temaVolver->fetchColumn();
$urlVolver = '../index.php' . ($temaVolverId > 0 ? '?tema=' . $temaVolverId : '');

$archivo = __DIR__ . '/lecciones/' . basename($leccion['archivo']);
if (!file_exists($archivo)) {
    die('<p style="font-family:sans-serif;padding:40px;color:#e74c3c;">⚠️ Archivo de lección no encontrado: <code>' . htmlspecialchars($leccion['archivo']) . '</code></p>');
}

// Leer el HTML de la lección e inyectar el puente JS
// Se sirve el HTML tal cual. Antes los <script> se codificaban en base64 y se ejecutaban con eval():
// la CSP del sitio (sin 'unsafe-eval') lo bloqueaba y las lecciones quedaban sin lógica, y además no
// impedía ver el código (cualquiera lo decodifica). El puente de abajo lee `state` directamente,
// porque las variables globales `let/const` de distintos <script> clásicos se comparten.
$html = file_get_contents($archivo);
$protection = gameProtectionAssets();
$alumnoNombreJson = json_encode($alumno['nombre'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
$lessonAttempt = lesson_attempt_issue((int)$alumno['id'], $leccion_id, (int)$leccion['xp_max']);
$attemptIdJson = json_encode($lessonAttempt['id'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
$attemptTokenJson = json_encode($lessonAttempt['token'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
$csrfTokenJson = json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

// Script puente que conecta showCompletion() con la plataforma
$urlVolverJs   = json_encode($urlVolver, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
$urlVolverHtml = htmlspecialchars($urlVolver, ENT_QUOTES);
$bridge = <<<JS
<script>
(function(){
  const ALUMNO_ID     = {$alumno['id']};
  const LECCION_ID    = {$leccion_id};
  const XP_MAX        = {$leccion['xp_max']};
  const ALUMNO_NOMBRE = {$alumnoNombreJson};
  const ATTEMPT_ID    = {$attemptIdJson};
  const ATTEMPT_TOKEN = {$attemptTokenJson};
  const CSRF_TOKEN    = {$csrfTokenJson};

  window.EQ_ALUMNO_NOMBRE = ALUMNO_NOMBRE;
  window.EQ_LECCION_ID = LECCION_ID;
  window.EQ_XP_MAX = XP_MAX;
  window.EQ_ATTEMPT_ID = ATTEMPT_ID;

  let _eqInteracciones = 0;
  ['click','input','change','keydown','touchstart'].forEach(function(type) {
    document.addEventListener(type, function() {
      _eqInteracciones = Math.min(9999, _eqInteracciones + 1);
    }, true);
  });

  window.addEventListener('DOMContentLoaded', function() {
    if (typeof state !== 'undefined') state.name = ALUMNO_NOMBRE;
    document.querySelectorAll('input[id*="name"], input[placeholder*="nombre"], input[placeholder*="Nombre"]')
      .forEach(function(inp) { inp.value = ALUMNO_NOMBRE; });
    if (typeof startApp === 'function') startApp();
    ['screen-login','login','pantalla-login','screen_login'].forEach(function(id) {
      const el = document.getElementById(id);
      if (el) { el.style.display = 'none'; el.classList.remove('active'); }
    });
    ['screen-main','main','pantalla-main','screen_main'].forEach(function(id) {
      const el = document.getElementById(id);
      if (el) { el.style.display = 'block'; el.classList.add('active'); }
    });
    const header = document.getElementById('header');
    if (header) header.style.display = 'flex';
    ['header-name','alumno-nombre','player-name','nombre-display'].forEach(function(id) {
      const el = document.getElementById(id);
      if (el) el.textContent = '👤 ' + ALUMNO_NOMBRE;
    });
  });

  const _tiempoInicio = Date.now();

  function ensureEqStatusBanner() {
    if (document.getElementById('eq-lesson-status')) return document.getElementById('eq-lesson-status');
    const banner = document.createElement('div');
    banner.id = 'eq-lesson-status';
    banner.setAttribute('role', 'status');
    banner.setAttribute('aria-live', 'polite');
    banner.style.cssText = 'position:fixed;bottom:20px;left:50%;transform:translateX(-50%);z-index:9999;max-width:92%;padding:12px 18px;border-radius:16px;font-family:Segoe UI,sans-serif;font-size:14px;text-align:center;box-shadow:0 18px 50px rgba(0,0,0,0.35);transition:opacity .3s ease,transform .3s ease;opacity:0;pointer-events:none;';
    document.body.appendChild(banner);
    return banner;
  }

  function updateLessonStatus(message, type) {
    const banner = ensureEqStatusBanner();
    banner.textContent = message;
    banner.style.opacity = '1';
    banner.style.transform = 'translateX(-50%) translateY(0)';
    banner.style.background = type === 'error' ? 'rgba(255,64,129,0.95)' : type === 'success' ? 'rgba(0,230,118,0.95)' : 'rgba(13,13,26,0.95)';
    banner.style.color = '#ffffff';
    clearTimeout(window.__eq_status_timeout);
    window.__eq_status_timeout = setTimeout(function() {
      banner.style.opacity = '0';
      banner.style.transform = 'translateX(-50%) translateY(10px)';
    }, 5000);
  }

  document.addEventListener('click', function(e) {
    const btn = e.target.closest('button');
    if (!btn) return;
    const txt = btn.textContent.trim().toLowerCase();
    if (txt === 'verificar' || txt === 'verificar ✓' || txt === 'check' || txt === 'comprobar') {
      setTimeout(() => {
        btn.disabled = true;
        btn.style.opacity = '0.5';
        btn.style.cursor = 'not-allowed';
      }, 100);
    }
  }, true);

  let _yaGuardado = false;

  function readEqPoints() {
    const sources = [];
    if (typeof window.state === 'object' && window.state) sources.push(window.state);
    if (typeof state !== 'undefined' && typeof state === 'object' && state) sources.push(state);

    for (const src of sources) {
      for (const key of ['points', 'pts', 'score', 'puntaje', 'total']) {
        const value = Number(src[key]);
        if (Number.isFinite(value) && value > 0) return Math.round(value);
      }

      const subtotal = Object.keys(src).reduce((sum, key) => {
        if (!/^pts/i.test(key) && !/^points/i.test(key)) return sum;
        const value = Number(src[key]);
        return Number.isFinite(value) ? sum + value : sum;
      }, 0);
      if (subtotal > 0) return Math.round(subtotal);
    }

    const scoreSelectors = ['#final-score', '#final-score-val', '#reporte-pts', '#report-total-pts', '#final-pts', '#rep-score', '#score-display'];
    for (const selector of scoreSelectors) {
      const el = document.querySelector(selector);
      const match = el ? (el.textContent || '').match(/\d+/) : null;
      if (match) return parseInt(match[0], 10);
    }

    return 0;
  }

  async function doSave() {
    if (_yaGuardado) return;
    _yaGuardado = true;
    updateLessonStatus('Guardando tu progreso...', 'info');
    const pts      = readEqPoints();
    const segundos = Math.round((Date.now() - _tiempoInicio) / 1000);
    try {
      const res = await fetch('../api/guardar_resultado.php', {
        method: 'POST',
        headers: {'Content-Type':'application/json', 'X-CSRF-Token': CSRF_TOKEN},
        body: JSON.stringify({
          leccion_id: LECCION_ID,
          pts: pts,
          segundos: segundos,
          attempt_id: ATTEMPT_ID,
          attempt_token: ATTEMPT_TOKEN,
          interacciones: _eqInteracciones
        })
      });
      const data = await res.json();
      if(data.ok){
        updateLessonStatus('¡Resultado guardado! +'+data.xp_ganado+' XP, Nivel '+data.nivel+' y racha '+data.racha+' sem.', 'success');
        if(window.parent && window.parent !== window){
          window.parent.postMessage({type:'resultado', xp_total:data.xp_total, nivel:data.nivel, racha:data.racha}, location.origin);
          if(data.logros_nuevos && data.logros_nuevos.length){
            data.logros_nuevos.forEach(l => {
              setTimeout(() => window.parent.postMessage({type:'logro', icono:l.icono, nombre:l.nombre}, location.origin), 500);
            });
          }
          if(data.primer_intento_bonus){
            setTimeout(() => window.parent.postMessage({type:'bonus_primer_intento', xp:10}, location.origin), 300);
          }
        }
      } else {
        updateLessonStatus(data.error || 'No se pudo guardar el resultado. Reintentá en unos segundos.', 'error');
      }
    } catch(e){ console.warn('Error al guardar resultado:', e); }
  }

  const _originalShowCompletion = window.showCompletion;
  window.showCompletion = async function() {
    if (typeof _originalShowCompletion === 'function') await _originalShowCompletion.apply(this, arguments);
    await doSave();
    inyectarBotonesVolver();
  };

  const _originalFinishQuest = window.finishQuest;
  if (typeof _originalFinishQuest === 'function') {
    window.finishQuest = async function() {
      await _originalFinishQuest.apply(this, arguments);
      await doSave();
      inyectarBotonesVolver();
    };
  }

  window.volverAlMapa = function(){ window.location.href = {$urlVolverJs}; };

  function inyectarBotonesVolver() {
    setTimeout(function() {
      if (document.getElementById('eq-nav-botones')) return;
      const candidatos = [
        document.getElementById('tab-final'),
        document.getElementById('screen-final'),
        document.getElementById('reporte'),
        document.querySelector('.completion-card'),
        document.querySelector('.reporte-final'),
        document.getElementById('report-area')
      ].filter(Boolean);
      const contenedor = candidatos[0] || document.body;
      const div = document.createElement('div');
      div.id = 'eq-nav-botones';
      div.style.cssText = 'display:flex;gap:12px;justify-content:center;margin-top:24px;flex-wrap:wrap;';
      div.innerHTML = `
        <button onclick="location.reload()" style="
          padding:13px 28px;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.2);
          border-radius:12px;color:#e8eaf0;font-size:15px;font-weight:700;cursor:pointer;
          font-family:'Segoe UI',sans-serif;transition:all .2s;"
          onmouseover="this.style.background='rgba(255,255,255,0.15)'"
          onmouseout="this.style.background='rgba(255,255,255,0.08)'">
          🔄 Reiniciar lección
        </button>
        <button onclick="window.volverAlMapa()" style="
          padding:13px 28px;background:rgba(0,230,118,0.15);border:1px solid rgba(0,230,118,0.4);
          border-radius:12px;color:#00e676;font-size:15px;font-weight:700;cursor:pointer;
          font-family:'Segoe UI',sans-serif;transition:all .2s;"
          onmouseover="this.style.background='rgba(0,230,118,0.25)'"
          onmouseout="this.style.background='rgba(0,230,118,0.15)'">
          🗺️ Volver al mapa
        </button>`;
      contenedor.appendChild(div);
    }, 800);
  }
})();
</script>
JS;

// Barra de navegación superior
$salirModoPruebaLink = '';
if (!empty($_SESSION['modo_prueba'])) {
    $salirModoPruebaLink = '<a href="../admin/index.php?salir_modo_prueba=1" style="
      display:inline-flex;align-items:center;gap:6px;
      background:rgba(255,215,64,0.12);border:1px solid rgba(255,215,64,0.45);
      border-radius:20px;padding:7px 14px;
      color:#ffd740;font-family:\'Segoe UI\',sans-serif;font-size:13px;font-weight:700;
      text-decoration:none;">Salir modo prueba</a>';
}
$tituloLeccionHtml = htmlspecialchars((string)$leccion['titulo'], ENT_QUOTES, 'UTF-8');
$alumnoNombreHtml  = htmlspecialchars((string)$alumno['nombre'], ENT_QUOTES, 'UTF-8');
$botonVolver = <<<HTML
<div style="position:fixed;top:0;left:0;right:0;z-index:9999;
  background:rgba(13,13,26,0.95);border-bottom:1px solid rgba(255,255,255,0.1);
  backdrop-filter:blur(16px);padding:10px 20px;
  display:flex;align-items:center;justify-content:space-between;gap:12px;">
  <div style="display:flex;align-items:center;gap:12px;">
    <a href="{$urlVolverHtml}" style="
      display:inline-flex;align-items:center;gap:6px;
      background:rgba(0,230,118,0.12);border:1px solid rgba(0,230,118,0.3);
      border-radius:20px;padding:7px 16px;
      color:#00e676;font-family:'Segoe UI',sans-serif;font-size:13px;font-weight:700;
      text-decoration:none;transition:all .2s;"
      onmouseover="this.style.background='rgba(0,230,118,0.22)';"
      onmouseout="this.style.background='rgba(0,230,118,0.12)';">
      🗺️ Mapa
    </a>
    <span style="font-family:'Segoe UI',sans-serif;font-size:14px;font-weight:700;
      color:#e8eaf0;">📗 {$tituloLeccionHtml}</span>
  </div>
  <div style="display:flex;align-items:center;gap:8px;font-family:'Segoe UI',sans-serif;">
    {$salirModoPruebaLink}
    <span style="font-size:13px;color:#8888aa;font-weight:600;">{$alumnoNombreHtml}</span>
  </div>
</div>
<!-- Espaciador para que el contenido no quede debajo de la barra -->
<div style="height:52px;"></div>
HTML;

$injectPrueba = "";
if (isset($_SESSION['modo_prueba']) && $_SESSION['modo_prueba'] === true) {
    $injectPrueba = <<<JS
<script>
(function() {
    console.log("Modo Prueba activo.");

    function highlightAnswers() {
        var svgBadge = '<svg xmlns="http://www.w3.org/2000/svg" width="94" height="22"><rect width="92" height="20" x="1" y="1" rx="10" fill="#f1c40f" stroke="#000" stroke-width="1"/><text x="47" y="14" font-family="sans-serif" font-size="10" font-weight="bold" fill="#000" text-anchor="middle">CORRECTA</text></svg>';
        function markBtn(btn) {
            if (btn.classList.contains('pista-aplicada')) return;
            btn.classList.add('pista-aplicada');
            
            var badge = document.createElement('span');
            badge.className = 'pista-prueba-badge';
            badge.style.cssText = 'background:#f1c40f !important; color:#000 !important; padding:4px 8px !important; border-radius:6px !important; font-size:12px !important; font-weight:bold !important; margin-left:auto !important; border:1px solid #000 !important; display:inline-block !important; flex-shrink:0 !important; z-index:999 !important; box-shadow:0 0 5px rgba(0,0,0,0.5) !important;';
            badge.innerHTML = '✅ CORRECTA';
            
            // Si el botón tiene un div hijo que ocupa todo el espacio, añadirlo al final del botón
            if (btn.style.display !== 'block') {
                btn.style.display = 'flex';
                btn.style.alignItems = 'center';
            }
            btn.appendChild(badge);
        }

        // GLOBAL BANNER PARA VERIFICAR QUE EL SCRIPT CORRE
        if (!document.getElementById('prueba-banner')) {
            var banner = document.createElement('div');
            banner.id = 'prueba-banner';
            banner.style.cssText = 'position:fixed; top:60px; right:20px; background:red; color:white; padding:10px 20px; z-index:999999; font-weight:bold; border-radius:8px; font-size:16px; border:2px solid white; box-shadow:0 4px 10px rgba(0,0,0,0.5);';
            banner.innerHTML = '🚨 MODO PRUEBA ACTIVO - SCRIPT CORRIENDO 🚨';
            document.body.appendChild(banner);
        }

        function isVisible(el) { return el.offsetParent !== null; }

        // PASO 0: Si ya hay un botón marcado como .correct por el juego, marcar también nuestra pista
        Array.from(document.querySelectorAll('.option-btn.correct,.opcion-btn.correct,.sel-btn.correct,.n2-btn.correct,.n3-btn.correct')).forEach(function(btn) {
            markBtn(btn);
        });

        var allBtns = Array.from(document.querySelectorAll('.option-btn,.opcion-btn,.sel-btn,.n2-btn,.n3-btn')); // IGNORAMOS isVisible para asegurar que encuentra todo

        allBtns.forEach(function(btn) {
            var oc = btn.getAttribute('onclick') || '';
            if (/[cC]heck\w*\(\s*true\s*[,\)]/.test(oc)) { markBtn(btn); return; }
            if (/[cC]heck\w*\([^,]+,\s*true\s*[,\)]/.test(oc)) { markBtn(btn); return; }
            var m2 = oc.match(/[cC]heck\w*\([^,]+,\s*['"]([^'"]+)['"],\s*['"]([^'"]+)['"]\)/);
            if (m2 && m2[1] === m2[2]) { markBtn(btn); return; }
            var m3 = oc.match(/[cC]heck\w*\([^,]+,\s*(\d+),\s*(\d+)\)/);
            if (m3 && m3[1] === m3[2]) { markBtn(btn); return; }
        });

        // PASO 2: Fallback por texto para botones con closures
        var unmarked = allBtns.filter(function(b){ return !b.classList.contains('pista-aplicada') && b.offsetParent !== null; });
        if (unmarked.length > 0) {
            var allQs = [];
            try { if (typeof q1!=='undefined'&&Array.isArray(q1)) allQs.push.apply(allQs,q1); } catch(e){}
            try { if (typeof q2!=='undefined'&&Array.isArray(q2)) allQs.push.apply(allQs,q2); } catch(e){}
            try { if (typeof q3!=='undefined'&&Array.isArray(q3)) allQs.push.apply(allQs,q3); } catch(e){}
            try { if (typeof q4!=='undefined'&&Array.isArray(q4)) allQs.push.apply(allQs,q4); } catch(e){}
            try { if (typeof q5!=='undefined'&&Array.isArray(q5)) allQs.push.apply(allQs,q5); } catch(e){}

            var sec = unmarked[0].closest('.section,.content-section,div[id^="lvl-"],div[id^="n"],section[id^="n"],section[id^="lvl-"],section[id^="sec-n"]');
            var levelNum = sec ? (sec.id.match(/(\d+)/)||[])[1] : null;
            var idx;
            if (levelNum && typeof state !== 'undefined') {
                idx = state['n'+levelNum+'Index'];
                if (idx===undefined) idx = state.currentQ;
            }
            if (idx===undefined) {
                try {
                    var cv=[undefined,typeof currentN1!=='undefined'?currentN1:undefined,typeof currentN2!=='undefined'?currentN2:undefined,typeof currentN3!=='undefined'?currentN3:undefined,typeof currentN4!=='undefined'?currentN4:undefined];
                    idx=cv[parseInt(levelNum)];
                } catch(e){}
            }
            var activeQ = null;
            try {
                if (idx!==undefined) {
                    if (levelNum==='1'&&typeof q1!=='undefined') activeQ=q1[idx];
                    else if (levelNum==='2'&&typeof q2!=='undefined') activeQ=q2[idx];
                    else if (levelNum==='3'&&typeof q3!=='undefined') activeQ=q3[idx];
                    else if (levelNum==='4'&&typeof q4!=='undefined') activeQ=q4[idx];
                }
            } catch(e){}
            if (!activeQ) {
                var btnTexts = unmarked.map(function(b){ return b.textContent.trim(); });
                activeQ = allQs.find(function(q) {
                    var opts = q.options||q.opts;
                    if (!opts&&q.correct!==undefined&&q.wrong!==undefined) opts=[q.correct].concat(Array.isArray(q.wrong)?q.wrong:[q.wrong]);
                    if (!opts) return false;
                    return opts.some(function(o){
                        var s = typeof o==='object'?(o.text||o.es||o.nameES||o.en||o.nameEN||o.desc||''):String(o);
                        return btnTexts.some(function(b){ return b.indexOf(s)!==-1; });
                    });
                });
            }
            var correctText = null;
            if (activeQ) {
                if (activeQ.target&&typeof activeQ.target==='string') { correctText=activeQ.target.trim(); }
                else if (activeQ.correct&&typeof activeQ.correct==='string') { correctText=activeQ.correct.trim(); }
                else if (activeQ.correct&&typeof activeQ.correct==='object') { var co=activeQ.correct; correctText=(co.text||co.es||co.nameES||co.en||co.nameEN||co.desc||'').trim(); }
                else if (activeQ.opts&&activeQ.opts[0]&&typeof activeQ.opts[0]==='object') { var oc2=activeQ.opts.find(function(o){return o.correct===true||o.isCorrect===true;}); if(oc2) correctText=oc2.text.trim(); }
                else if (activeQ.tool) {
                    var topts=activeQ.options||activeQ.opts;
                    if(topts){var dm=topts.find(function(o){return typeof o==='string'&&o===activeQ.tool.desc;});if(dm)correctText=dm;}
                    if(!correctText&&activeQ.tool.nameES) correctText=activeQ.tool.nameES;
                } else if (typeof tools!=='undefined'&&activeQ.toolIdx!==undefined&&activeQ.askFor) {
                    var tl=tools[activeQ.toolIdx];
                    if(tl) correctText=activeQ.askFor==='tab'?(activeQ.lang==='es'?tl.tabES:tl.tabEN):(activeQ.lang==='es'?tl.groupES:tl.groupEN);
                } else {
                    var ai=activeQ.ans; var qo=activeQ.options||activeQ.opts;
                    if(qo&&qo[ai]!==undefined){var ao=qo[ai];correctText=(typeof ao==='object'?ao.text:ao).trim();}
                }
            }
            if (correctText) {
                unmarked.forEach(function(btn) {
                    var ft = btn.textContent.trim().replace(/^[A-Z][\s\n]*/,'').trim();
                    if (ft===correctText||ft.indexOf(correctText)!==-1||correctText.indexOf(ft)!==-1) markBtn(btn);
                });
            }
        }

        // PASO 3: Inputs de texto (Nivel 4)
        var inputs = Array.from(document.querySelectorAll('.formula-input,input[type="text"]')).filter(function(i){ return i.offsetParent!==null && !i.parentElement.querySelector('.pista-prueba-input'); });
        inputs.forEach(function(input, idx) {
            var mm = input.id.match(/[-_](\d+)$/);
            var qIdx = mm ? parseInt(mm[1]) : idx;
            var aq = null;
            try { if (typeof q4!=='undefined'&&Array.isArray(q4)) aq=q4[qIdx]; } catch(e){}
            if (!aq) try { if (typeof q5!=='undefined'&&Array.isArray(q5)) aq=q5[qIdx]; } catch(e){}
            var sa = null;
            if (aq) {
                sa = aq.answer||aq.ans||aq.target;
                if (!sa&&aq.tool&&aq.tool.nameES) sa=aq.tool.nameES;
                if (!sa&&aq.alts&&aq.alts.length) sa=aq.alts[aq.alts.length-1];
            }
            if (sa) {
                var sp = document.createElement('div');
                sp.className = 'pista-prueba-input';
                sp.style.cssText = 'background:#f1c40f;color:#000;padding:4px 8px;border-radius:6px;font-size:12px;font-weight:bold;margin-top:5px;display:inline-block;border:1px solid #000;';
                sp.textContent = 'Pista: ' + sa;
                input.parentNode.insertBefore(sp, input.nextSibling);
            }
        });
    }

    setInterval(highlightAnswers, 500);
})();
</script>
JS;
}

// Inyectar el bridge y el botón justo antes de </body> (o al final si la lección no lo tiene)
$inyeccion = $botonVolver . $protection . $bridge . $injectPrueba . "\n";
$posBody = strripos($html, '</body>');
$html = $posBody === false ? $html . $inyeccion : substr_replace($html, $inyeccion, $posBody, 0);

echo $html;
