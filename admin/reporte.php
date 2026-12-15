<?php
// admin/reporte.php — Reporte quincenal por período
require_once __DIR__ . '/../api/config.php';

require_once __DIR__ . '/helpers.php';

if (!isset($_SESSION['admin'])) { header('Location: index.php'); exit; }
admin_exigir_permiso('reportes');

$pdo = db();
$msg = ''; $msgTipo = 'ok';

// ── Acciones ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_valid()) {
        $msg = 'Token CSRF inválido. Recargá la página e intentá de nuevo.';
        $msgTipo = 'warn';
    } else {
        $accion = $_POST['accion'] ?? '';

        if ($accion === 'nuevo_periodo') {
            $nombre  = trim($_POST['nombre'] ?? '');
            $desde   = $_POST['fecha_desde'] ?? '';
            $hasta   = $_POST['fecha_hasta'] ?? '';
            if ($nombre && $desde && $hasta) {
                $pdo->prepare("INSERT INTO eq_periodos (nombre,fecha_desde,fecha_hasta) VALUES (?,?,?)")
                    ->execute([$nombre, $desde, $hasta]);
                $msg = '✅ Período creado correctamente.';
            } else {
                $msg = '⚠️ Completá todos los campos.';
                $msgTipo = 'warn';
            }
        }

        if ($accion === 'editar_periodo') {
            $id     = intval($_POST['id']);
            $nombre = trim($_POST['nombre'] ?? '');
            $desde  = $_POST['fecha_desde'] ?? '';
            $hasta  = $_POST['fecha_hasta'] ?? '';
            if ($nombre && $desde && $hasta) {
                $pdo->prepare("UPDATE eq_periodos SET nombre=?,fecha_desde=?,fecha_hasta=? WHERE id=?")
                    ->execute([$nombre,$desde,$hasta,$id]);
                $msg = '✅ Período actualizado.';
            }
        }
        if ($accion === 'eliminar_periodo') {
            $pdo->prepare("DELETE FROM eq_periodos WHERE id=?")->execute([intval($_POST['id'])]);
            $msg = '🗑️ Período eliminado.';
        }
    }
}

// Períodos disponibles
$periodos = $pdo->query("SELECT * FROM eq_periodos ORDER BY fecha_desde DESC")->fetchAll();

// Período seleccionado
$periodoId   = intval($_GET['periodo'] ?? 0);
$cursoId     = intval($_GET['curso'] ?? 0);
$alumnosIds  = $_GET['alumnos'] ?? []; // array de IDs seleccionados
$alumnosIds  = array_map('intval', (array)$alumnosIds);
$periodo     = null;
$datosAlumnos = [];

if ($periodoId) {
    $q = $pdo->prepare("SELECT * FROM eq_periodos WHERE id=?");
    $q->execute([$periodoId]);
    $periodo = $q->fetch();
}

if ($periodo) {
    $desde = $periodo['fecha_desde'];
    $hasta = $periodo['fecha_hasta'];

    // Query principal: progreso de alumnos en el período
    $sqlWhere = $cursoId ? "AND a.curso_id = $cursoId" : "";

    $sqlAlumnosIds = '';
    if (!empty($alumnosIds)) {
        $ids = implode(',', $alumnosIds);
        $sqlAlumnosIds = "AND a.id IN ($ids)";
    }

    $alumnos = $pdo->query("
        SELECT a.id, a.nombre, a.avatar, a.xp, a.nivel, a.racha, c.nombre AS curso
        FROM eq_alumnos a
        LEFT JOIN eq_cursos c ON c.id = a.curso_id
        WHERE 1=1 $sqlWhere $sqlAlumnosIds
        ORDER BY c.nombre, a.nombre
    ")->fetchAll();

    foreach ($alumnos as $al) {
        $aid = $al['id'];

        // Lecciones trabajadas en el período
        $lecsPeriodo = $pdo->prepare("
            SELECT l.titulo, LEAST(p.pts, l.xp_max) AS pts, LEAST(p.xp_ganado, l.xp_max) AS xp_ganado, p.completado, p.intentos, p.segundos, p.fecha
            FROM eq_progreso p
            JOIN eq_lecciones l ON l.id = p.leccion_id
            WHERE p.alumno_id = ?
              AND DATE(p.fecha) BETWEEN ? AND ?
            ORDER BY p.fecha
        ");
        $lecsPeriodo->execute([$aid, $desde, $hasta]);
        $lecciones = $lecsPeriodo->fetchAll();

        // Logros obtenidos en el período
        $logrosPeriodo = $pdo->prepare("
            SELECT l.nombre, l.icono, l.xp_bonus, la.fecha
            FROM eq_logros_alumno la
            JOIN eq_logros l ON l.id = la.logro_id
            WHERE la.alumno_id = ?
              AND DATE(la.fecha) BETWEEN ? AND ?
            ORDER BY la.fecha
        ");
        $logrosPeriodo->execute([$aid, $desde, $hasta]);
        $logros = $logrosPeriodo->fetchAll();

        // Calcular métricas
        $totalPts      = array_sum(array_column($lecciones, 'pts'));
        $totalXp       = array_sum(array_column($lecciones, 'xp_ganado'));
        $completadas   = count(array_filter($lecciones, fn($l) => $l['completado']));
        $totalIntentos = array_sum(array_column($lecciones, 'intentos'));
        $totalSegs     = array_sum(array_column($lecciones, 'segundos'));

        // Período anterior para comparar
        $diasPeriodo = (strtotime($hasta) - strtotime($desde));
        $desdeAnt = date('Y-m-d', strtotime($desde) - $diasPeriodo - 86400);
        $hastaAnt = date('Y-m-d', strtotime($desde) - 86400);

        $xpAnt = $pdo->prepare("
            SELECT COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0)
            FROM eq_progreso p
            JOIN eq_lecciones l ON l.id=p.leccion_id
            WHERE p.alumno_id=? AND DATE(p.fecha) BETWEEN ? AND ?
        ");
        $xpAnt->execute([$aid, $desdeAnt, $hastaAnt]);
        $xpAnterior = (int)$xpAnt->fetchColumn();

        $tendencia = $totalXp > $xpAnterior ? 'sube' : ($totalXp < $xpAnterior ? 'baja' : 'igual');

        // Evaluación automática
        if ($completadas === 0 && $totalIntentos === 0) {
            $estado = 'sin_actividad';
        } elseif ($completadas > 0 && $totalPts >= 150) {
            $estado = 'excelente';
        } elseif ($completadas > 0) {
            $estado = 'regular';
        } else {
            $estado = 'intentando';
        }

        $datosAlumnos[] = [
            'alumno'         => $al,
            'lecciones'      => $lecciones,
            'logros'         => $logros,
            'completadas'    => $completadas,
            'total_pts'      => $totalPts,
            'total_xp'       => $totalXp,
            'xp_anterior'    => $xpAnterior,
            'tendencia'      => $tendencia,
            'total_intentos' => $totalIntentos,
            'total_segs'     => $totalSegs,
            'estado'         => $estado,
        ];
    }
}

$cursos  = $pdo->query("SELECT * FROM eq_cursos WHERE activo=1 ORDER BY nombre")->fetchAll();
$avatares = ['','🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];

function fmtTiempo($segs) {
    if ($segs <= 0) return '—';
    if ($segs < 60) return $segs . 's';
    $m = floor($segs/60); $s = $segs % 60;
    return $s > 0 ? "{$m}m {$s}s" : "{$m}m";
}
function estadoLabel($e) {
    return match($e) {
        'excelente'    => ['🟢','Excelente','#2ecc71'],
        'regular'      => ['🟡','En proceso','#f1c40f'],
        'intentando'   => ['🟠','Intentando','#e67e00'],
        'sin_actividad'=> ['🔴','Sin actividad','#e74c3c'],
        default        => ['⚪','—','#8892a4'],
    };
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Reporte Quincenal — Excel Quest</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800;900&display=swap" rel="stylesheet">
<style>
:root{--bg:#0d0d1a;--card:rgba(255,255,255,0.06);--border:rgba(255,255,255,0.1);
  --green:#00e676;--blue:#448aff;--yellow:#ffd740;--pink:#ff4081;--orange:#ff6d00;
  --text:#f0f0ff;--muted:#8888aa;}
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Nunito',sans-serif;background:var(--bg);color:var(--text);padding:0;}

/* HEADER */
.header{background:rgba(13,13,26,0.97);border-bottom:1px solid var(--border);
  padding:14px 24px;display:flex;align-items:center;justify-content:space-between;
  position:sticky;top:0;z-index:50;gap:12px;flex-wrap:wrap;}
.header h1{font-size:17px;font-weight:900;color:var(--green);}
.header-links{display:flex;gap:10px;align-items:center;}
.header-links a{font-size:13px;color:var(--muted);text-decoration:none;padding:6px 12px;
  border-radius:8px;border:1px solid var(--border);}
.header-links a:hover{color:var(--text);border-color:rgba(255,255,255,0.25);}

.content{padding:24px;max-width:1100px;margin:0 auto;}

/* FILTROS */
.filtros{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:24px;
  background:var(--card);border:1px solid var(--border);border-radius:16px;padding:20px;}
.filtros .field{display:flex;flex-direction:column;gap:6px;min-width:180px;}
.filtros label{font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;}
.filtros select,.filtros input[type=date]{padding:10px 12px;background:rgba(255,255,255,0.06);
  border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:13px;
  font-family:'Nunito',sans-serif;outline:none;}
.filtros select:focus,.filtros input:focus{border-color:var(--green);}

/* NUEVO PERÍODO */
.form-card{background:var(--card);border:1px solid var(--border);border-radius:16px;
  padding:20px;margin-bottom:20px;}
.form-card h3{font-size:15px;font-weight:900;margin-bottom:16px;}
.form-row{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;}
.form-row .field{flex:1;min-width:150px;display:flex;flex-direction:column;gap:6px;}
.form-row label{font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;}
.form-row input{padding:10px 12px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);
  border-radius:10px;color:var(--text);font-size:13px;font-family:'Nunito',sans-serif;outline:none;}
.form-row input:focus{border-color:var(--green);}

.btn{padding:9px 18px;border:none;border-radius:10px;font-size:13px;font-weight:800;
  cursor:pointer;font-family:'Nunito',sans-serif;transition:all .2s;display:inline-flex;align-items:center;gap:5px;}
.btn.primary{background:var(--green);color:#000;}
.btn.danger{background:rgba(255,64,129,0.12);color:var(--pink);border:1px solid rgba(255,64,129,0.25);}
.btn.export{background:rgba(68,138,255,0.15);color:var(--blue);border:1px solid rgba(68,138,255,0.3);}
.btn.pdf-btn{background:rgba(255,109,0,0.15);color:var(--orange);border:1px solid rgba(255,109,0,0.3);}

.msg{padding:12px 16px;border-radius:10px;font-size:14px;font-weight:700;margin-bottom:20px;}
.msg.ok{background:rgba(0,230,118,0.1);border:1px solid rgba(0,230,118,0.3);color:var(--green);}
.msg.warn{background:rgba(255,215,64,0.1);border:1px solid rgba(255,215,64,0.3);color:var(--yellow);}

/* REPORTE */
.reporte-header{display:flex;align-items:center;justify-content:space-between;
  flex-wrap:wrap;gap:12px;margin-bottom:20px;}
.reporte-titulo{font-size:18px;font-weight:900;}
.reporte-sub{font-size:13px;color:var(--muted);margin-top:3px;}
.export-btns{display:flex;gap:8px;flex-wrap:wrap;}

/* TARJETA ALUMNO */
.alumno-card{background:var(--card);border:1px solid var(--border);border-radius:16px;
  margin-bottom:16px;overflow:hidden;}
.alumno-header{display:flex;align-items:center;gap:14px;padding:16px 20px;
  border-bottom:1px solid var(--border);cursor:pointer;transition:background .2s;}
.alumno-header:hover{background:rgba(255,255,255,0.03);}
.alumno-av{font-size:28px;flex-shrink:0;}
.alumno-info{flex:1;}
.alumno-info .nombre{font-size:15px;font-weight:800;}
.alumno-info .curso-tag{font-size:11px;font-weight:700;padding:2px 8px;border-radius:10px;
  background:rgba(68,138,255,0.15);color:var(--blue);margin-left:8px;}
.alumno-info .sub{font-size:12px;color:var(--muted);margin-top:3px;}
.alumno-estado{display:flex;align-items:center;gap:8px;flex-shrink:0;}
.estado-badge{font-size:13px;font-weight:800;padding:5px 12px;border-radius:20px;}
.tendencia{font-size:18px;}

.alumno-body{padding:16px 20px;display:none;}
.alumno-body.open{display:block;}

/* MÉTRICAS */
.metricas{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px;}
.metrica{background:rgba(255,255,255,0.04);border:1px solid var(--border);
  border-radius:12px;padding:12px 16px;min-width:120px;text-align:center;}
.metrica .val{font-size:22px;font-weight:900;}
.metrica .lbl{font-size:11px;color:var(--muted);margin-top:3px;}
.metrica.g .val{color:var(--green);} .metrica.b .val{color:var(--blue);}
.metrica.y .val{color:var(--yellow);} .metrica.o .val{color:var(--orange);}

/* TABLA LECCIONES */
.mini-title{font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;
  letter-spacing:.5px;margin-bottom:10px;}
table.lecs{width:100%;border-collapse:collapse;font-size:13px;margin-bottom:16px;}
table.lecs th{padding:8px 12px;text-align:left;font-size:11px;color:var(--muted);
  text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid var(--border);}
table.lecs td{padding:8px 12px;border-bottom:1px solid rgba(255,255,255,0.04);}
.comp-si{color:var(--green);font-weight:800;}
.comp-no{color:var(--muted);}

/* LOGROS */
.logros-mini{display:flex;gap:8px;flex-wrap:wrap;}
.logro-chip{background:rgba(255,215,64,0.1);border:1px solid rgba(255,215,64,0.25);
  border-radius:20px;padding:4px 12px;font-size:12px;font-weight:700;color:var(--yellow);}

/* ANOTACIÓN */
.anotacion{background:rgba(255,255,255,0.03);border:1px solid var(--border);
  border-radius:10px;padding:12px;margin-top:12px;}
.anotacion p{font-size:12px;color:var(--muted);margin-bottom:6px;font-weight:700;}
.anotacion-texto{font-size:13px;line-height:1.6;color:var(--text);}

/* SIN DATOS */
.empty{text-align:center;padding:48px;color:var(--muted);font-size:14px;}

/* PERÍODOS LIST */
.periodo-item{display:flex;align-items:center;justify-content:space-between;
  padding:10px 14px;background:rgba(255,255,255,0.03);border-radius:10px;margin-bottom:6px;}
.periodo-item .pnombre{font-weight:800;font-size:13px;}
.periodo-item .pfechas{font-size:12px;color:var(--muted);}

@media print {
  .header,.filtros,.form-card,.export-btns,.alumno-header,.btn{display:none!important;}
  .alumno-body{display:block!important;}
  .alumno-card{break-inside:avoid;border:1px solid #ccc;border-radius:8px;margin-bottom:12px;}
  body{background:#fff;color:#000;}
  .alumno-info .nombre,.reporte-titulo{color:#000;}
  .metrica .val{color:#000;}
}
</style>
</head>
<body>

<script>
// Si está dentro de un iframe, ocultar el header propio
if (window.self !== window.top) {
  document.addEventListener('DOMContentLoaded', function() {
    const h = document.querySelector('.header');
    if (h) h.style.display = 'none';
  });
}
</script>
<div class="header">
  <h1>📋 Reporte Quincenal — Excel Quest</h1>
  <div class="header-links">
    <a href="index.php">← Panel admin</a>
  </div>
</div>

<div class="content">

<?php if($msg): ?>
<div class="msg <?= $msgTipo ?>"><?= htmlspecialchars($msg) ?></div>
<?php endif; ?>

<!-- GESTIÓN DE PERÍODOS -->
<div class="form-card">
  <h3>📅 Períodos de evaluación</h3>
  <form method="POST">
    <?= csrf_field() ?>
    <input type="hidden" name="accion" value="nuevo_periodo">
    <div class="form-row">
      <div class="field">
        <label>Nombre del período</label>
        <input name="nombre" placeholder="Ej: 1ra Quincena Abril 2025" required>
      </div>
      <div class="field">
        <label>Desde</label>
        <input type="date" name="fecha_desde" required>
      </div>
      <div class="field">
        <label>Hasta</label>
        <input type="date" name="fecha_hasta" required>
      </div>
      <button class="btn primary" type="submit">➕ Crear período</button>
    </div>
  </form>

  <?php if(!empty($periodos)): ?>
  <div style="margin-top:16px;">
    <?php foreach($periodos as $p): ?>
    <div class="periodo-item">
      <!-- Vista normal -->
      <div id="pv-<?= $p['id'] ?>">
        <div class="pnombre"><?= htmlspecialchars($p['nombre']) ?></div>
        <div class="pfechas"><?= date('d/m/Y', strtotime($p['fecha_desde'])) ?> → <?= date('d/m/Y', strtotime($p['fecha_hasta'])) ?></div>
      </div>
      <!-- Formulario edición (oculto) -->
      <form method="POST" id="pf-<?= $p['id'] ?>" style="display:none;flex:1;">
        <?= csrf_field() ?>
        <input type="hidden" name="accion" value="editar_periodo">
        <input type="hidden" name="id" value="<?= $p['id'] ?>">
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
          <input name="nombre" value="<?= htmlspecialchars($p['nombre']) ?>"
            style="padding:7px 10px;background:rgba(255,255,255,0.08);border:1px solid var(--border);border-radius:8px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;flex:1;min-width:160px;">
          <input type="date" name="fecha_desde" value="<?= $p['fecha_desde'] ?>"
            style="padding:7px 10px;background:rgba(255,255,255,0.08);border:1px solid var(--border);border-radius:8px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
          <input type="date" name="fecha_hasta" value="<?= $p['fecha_hasta'] ?>"
            style="padding:7px 10px;background:rgba(255,255,255,0.08);border:1px solid var(--border);border-radius:8px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
          <button class="btn primary" type="submit" style="padding:7px 14px;font-size:12px;">💾 Guardar</button>
          <button type="button" class="btn secondary" onclick="cancelEdit(<?= $p['id'] ?>)" style="padding:7px 12px;font-size:12px;">✕</button>
        </div>
      </form>
      <!-- Acciones -->
      <div style="display:flex;gap:8px;align-items:center;flex-shrink:0;" id="pa-<?= $p['id'] ?>">
        <a href="?periodo=<?= $p['id'] ?>" class="btn export" style="padding:6px 14px;font-size:12px;">📊 Ver</a>
        <button class="btn edit" onclick="editPeriodo(<?= $p['id'] ?>)" style="padding:6px 12px;font-size:12px;">✏️ Editar</button>
        <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar este período?')">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="eliminar_periodo">
          <input type="hidden" name="id" value="<?= $p['id'] ?>">
          <button class="btn danger" style="padding:6px 10px;font-size:12px;">🗑️</button>
        </form>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</div>

<?php if($periodo): ?>

<!-- FILTROS DE VISUALIZACIÓN -->
<div class="filtros">
  <div class="field">
    <label>Período</label>
    <select onchange="window.location='?periodo='+this.value+'&curso=<?= $cursoId ?>'">
      <?php foreach($periodos as $p): ?>
      <option value="<?= $p['id'] ?>" <?= $p['id']==$periodoId?'selected':'' ?>>
        <?= htmlspecialchars($p['nombre']) ?>
      </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="field">
    <label>Curso</label>
    <select onchange="window.location='?periodo=<?= $periodoId ?>&curso='+this.value">
      <option value="0" <?= !$cursoId?'selected':'' ?>>Todos los cursos</option>
      <?php foreach($cursos as $c): ?>
      <option value="<?= $c['id'] ?>" <?= $c['id']==$cursoId?'selected':'' ?>>
        <?= htmlspecialchars($c['nombre']) ?>
      </option>
      <?php endforeach; ?>
    </select>
  </div>
</div>

<!-- ENCABEZADO DEL REPORTE -->
<div class="reporte-header">
  <div style="display:flex;align-items:center;gap:14px;">
    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;" title="Seleccionar todos">
      <input type="checkbox" id="check-all" style="width:18px;height:18px;accent-color:var(--green);"
        onclick="selAll(this.checked)">
      <span style="font-size:12px;color:var(--muted);font-weight:700;">Todos</span>
    </label>
    <div>
      <div class="reporte-titulo">📋 <?= htmlspecialchars($periodo['nombre']) ?></div>
      <div class="reporte-sub" id="sel-info">
      <?= date('d/m/Y', strtotime($periodo['fecha_desde'])) ?> al
      <?= date('d/m/Y', strtotime($periodo['fecha_hasta'])) ?>
      · <span id="sel-count"><?= count($datosAlumnos) ?></span> alumno(s) seleccionado(s)
      <?= $cursoId ? '· ' . htmlspecialchars($cursos[array_search($cursoId, array_column($cursos,'id'))]['nombre'] ?? '') : '' ?>
    </div>
  </div>
  <div class="export-btns">
    <button onclick="exportar('csv')" class="btn export">⬇ CSV</button>
    <button onclick="exportar('pdf')" class="btn pdf-btn">📄 PDF</button>
  </div>
</div>

<!-- TARJETAS POR ALUMNO -->
<?php if(empty($datosAlumnos)): ?>
<div class="empty">No hay alumnos para mostrar.</div>
<?php else: ?>
<?php foreach($datosAlumnos as $idx => $d):
  [$icon, $label, $color] = estadoLabel($d['estado']);
  $av = $avatares[$d['alumno']['avatar']] ?? '🦊';
  $tend = match($d['tendencia']) { 'sube'=>'📈', 'baja'=>'📉', default=>'➡️' };
?>
<div class="alumno-card">
  <div class="alumno-header" style="cursor:default;">
    <input type="checkbox" class="al-check" data-id="<?= $d['alumno']['id'] ?>"
      style="width:18px;height:18px;accent-color:var(--green);cursor:pointer;flex-shrink:0;"
      onclick="updateSeleccion()" title="Seleccionar alumno">
    <div class="alumno-av" onclick="toggleAlumno(<?= $idx ?>)" style="cursor:pointer;"><?= $av ?></div>
    <div class="alumno-info" onclick="toggleAlumno(<?= $idx ?>)" style="cursor:pointer;">
      <div class="nombre">
        <?= htmlspecialchars($d['alumno']['nombre']) ?>
        <span class="curso-tag"><?= htmlspecialchars($d['alumno']['curso'] ?? 'Sin curso') ?></span>
      </div>
      <div class="sub">
        <?= $d['completadas'] ?> lección(es) completada(s) ·
        <?= $d['total_pts'] ?> pts ·
        <?= $d['total_intentos'] ?> intento(s)
      </div>
    </div>
    <div class="alumno-estado">
      <span class="tendencia"><?= $tend ?></span>
      <span class="estado-badge" style="background:<?= $color ?>22;color:<?= $color ?>;border:1px solid <?= $color ?>44;">
        <?= $icon ?> <?= $label ?>
      </span>
      <span id="arrow-<?= $idx ?>" style="color:var(--muted);font-size:18px;transition:transform .2s;">▼</span>
    </div>
  </div>

  <div class="alumno-body" id="ab-<?= $idx ?>">
    <!-- MÉTRICAS -->
    <div class="metricas">
      <div class="metrica g"><div class="val"><?= $d['completadas'] ?></div><div class="lbl">Completadas</div></div>
      <div class="metrica y"><div class="val"><?= $d['total_pts'] ?></div><div class="lbl">Puntos</div></div>
      <div class="metrica b"><div class="val"><?= $d['total_xp'] ?></div><div class="lbl">XP ganado</div></div>
      <div class="metrica o"><div class="val"><?= $d['total_intentos'] ?></div><div class="lbl">Intentos</div></div>
      <div class="metrica"><div class="val"><?= fmtTiempo($d['total_segs']) ?></div><div class="lbl">Tiempo total</div></div>
      <div class="metrica"><div class="val"><?= $tend ?> <?= $d['xp_anterior'] > 0 ? round(($d['total_xp'] - $d['xp_anterior']) / max($d['xp_anterior'],1) * 100) . '%' : '—' ?></div><div class="lbl">vs quincena ant.</div></div>
    </div>

    <!-- LECCIONES -->
    <?php if(!empty($d['lecciones'])): ?>
    <div class="mini-title">📚 Actividad en lecciones</div>
    <table class="lecs">
      <thead><tr><th>Lección</th><th>Estado</th><th>Puntos</th><th>Intentos</th><th>Tiempo</th><th>Fecha</th></tr></thead>
      <tbody>
      <?php foreach($d['lecciones'] as $lec): ?>
      <tr>
        <td><?= htmlspecialchars($lec['titulo']) ?></td>
        <td><?= $lec['completado'] ? '<span class="comp-si">✅ Completa</span>' : '<span class="comp-no">⏳ En proceso</span>' ?></td>
        <td style="font-weight:700;color:var(--yellow)"><?= $lec['pts'] ?></td>
        <td><?= $lec['intentos'] ?></td>
        <td><?= fmtTiempo($lec['segundos']) ?></td>
        <td style="color:var(--muted);font-size:12px"><?= date('d/m/Y', strtotime($lec['fecha'])) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?>
    <p style="color:var(--muted);font-size:13px;margin-bottom:16px;">Sin actividad en lecciones durante este período.</p>
    <?php endif; ?>

    <!-- LOGROS -->
    <?php if(!empty($d['logros'])): ?>
    <div class="mini-title">🏅 Logros obtenidos</div>
    <div class="logros-mini" style="margin-bottom:16px;">
      <?php foreach($d['logros'] as $lg): ?>
      <div class="logro-chip"><?= $lg['icono'] ?> <?= htmlspecialchars($lg['nombre']) ?> +<?= $lg['xp_bonus'] ?> XP</div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- ANOTACIÓN AUTOMÁTICA -->
    <div class="anotacion">
      <p>📝 Anotación para el registro anecdótico</p>
      <div class="anotacion-texto">
        <?php
        $nom = $d['alumno']['nombre'];
        $comp = $d['completadas'];
        $pts = $d['total_pts'];
        $int = $d['total_intentos'];
        $nlogros = count($d['logros']);
        $tend2 = $d['tendencia'];

        if ($d['estado'] === 'sin_actividad') {
            echo "Durante el período, $nom no registró actividad en la plataforma Excel Quest.";
        } elseif ($d['estado'] === 'excelente') {
            echo "$nom tuvo una participación destacada: completó $comp lección(es) con $pts puntos acumulados";
            if ($int > $comp) echo ", demostrando perseverancia con $int intento(s)";
            if ($nlogros > 0) echo " y obtuvo $nlogros logro(s)";
            echo ". ";
            if ($tend2 === 'sube') echo "Su rendimiento mejoró respecto al período anterior.";
            elseif ($tend2 === 'igual') echo "Mantuvo un rendimiento consistente.";
        } elseif ($d['estado'] === 'regular') {
            echo "$nom completó $comp lección(es) con $pts puntos";
            if ($int > 1) echo " en $int intento(s)";
            echo ". ";
            if ($tend2 === 'sube') echo "Se observa una mejora respecto al período anterior.";
            elseif ($tend2 === 'baja') echo "Su rendimiento bajó respecto al período anterior.";
            else echo "Mantuvo un nivel similar al período anterior.";
        } else {
            echo "$nom accedió a la plataforma pero aún no completó ninguna lección en este período ($int intento(s) registrado(s)).";
        }
        ?>
      </div>
    </div>
  </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php endif; ?>

</div><!-- .content -->

<script>
function toggleAlumno(idx) {
  const body = document.getElementById('ab-' + idx);
  const arrow = document.getElementById('arrow-' + idx);
  body.classList.toggle('open');
  if (arrow) arrow.style.transform = body.classList.contains('open') ? 'rotate(180deg)' : '';
}

function selAll(state) {
  document.querySelectorAll('.al-check').forEach(cb => cb.checked = state);
  updateSeleccion();
}

function updateSeleccion() {
  const total = document.querySelectorAll('.al-check:checked').length;
  const el = document.getElementById('sel-count');
  if (el) el.textContent = total;
  // Sync check-all
  const all = document.querySelectorAll('.al-check').length;
  const chkAll = document.getElementById('check-all');
  if (chkAll) chkAll.checked = total === all;
}

function getSeleccionados() {
  const ids = [];
  document.querySelectorAll('.al-check:checked').forEach(cb => ids.push(cb.dataset.id));
  return ids;
}

function exportar(tipo) {
  const ids = getSeleccionados();
  if (ids.length === 0) { alert('Seleccioná al menos un alumno.'); return; }
  const base = 'exportar.php?tipo=' + tipo +
    '&periodo=<?= $periodoId ?>&curso=<?= $cursoId ?>';
  const params = ids.map(id => 'alumnos[]=' + id).join('&');
  const url = base + '&' + params;
  if (tipo === 'pdf') window.open(url, '_blank');
  else window.location.href = url;
}

// Inicializar contador
updateSeleccion();

function editPeriodo(id) {
  document.getElementById('pv-'+id).style.display = 'none';
  document.getElementById('pa-'+id).style.display = 'none';
  document.getElementById('pf-'+id).style.display = 'flex';
}
function cancelEdit(id) {
  document.getElementById('pv-'+id).style.display = '';
  document.getElementById('pa-'+id).style.display = 'flex';
  document.getElementById('pf-'+id).style.display = 'none';
}
</script>
<?= csrf_inject_script() ?>
</body>
</html>
