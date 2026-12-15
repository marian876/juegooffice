<?php
// admin/exportar.php — Exportar reporte quincenal en CSV o PDF
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/helpers.php';
admin_exigir_permiso('reportes');

$pdo       = db();
$tipo       = $_GET['tipo'] ?? 'csv';
$periodoId  = intval($_GET['periodo'] ?? 0);
$cursoId    = intval($_GET['curso'] ?? 0);
$alumnosIds = array_map('intval', (array)($_GET['alumnos'] ?? []));

if (!$periodoId) { die('Período no especificado.'); }

$qp = $pdo->prepare("SELECT * FROM eq_periodos WHERE id=?");
$qp->execute([$periodoId]);
$periodo = $qp->fetch();
if (!$periodo) { die('Período no encontrado.'); }

$desde = $periodo['fecha_desde'];
$hasta = $periodo['fecha_hasta'];
$sqlWhere = $cursoId ? "AND a.curso_id = $cursoId" : "";
$sqlIds   = !empty($alumnosIds) ? "AND a.id IN (" . implode(',', $alumnosIds) . ")" : "";

$alumnos = $pdo->query("
    SELECT a.id, a.nombre, a.avatar, a.xp, a.nivel, a.racha, c.nombre AS curso
    FROM eq_alumnos a
    LEFT JOIN eq_cursos c ON c.id = a.curso_id
    WHERE 1=1 $sqlWhere $sqlIds
    ORDER BY c.nombre, a.nombre
")->fetchAll();

// Recopilar datos
$filas = [];
foreach ($alumnos as $al) {
    $aid = $al['id'];
    $lecs = $pdo->prepare("
        SELECT l.titulo, LEAST(p.pts, l.xp_max) AS pts, LEAST(p.xp_ganado, l.xp_max) AS xp_ganado, p.completado, p.intentos, p.segundos
        FROM eq_progreso p JOIN eq_lecciones l ON l.id=p.leccion_id
        WHERE p.alumno_id=? AND DATE(p.fecha) BETWEEN ? AND ?
    ");
    $lecs->execute([$aid, $desde, $hasta]);
    $lecciones = $lecs->fetchAll();

    $logrosQ = $pdo->prepare("
        SELECT l.nombre FROM eq_logros_alumno la JOIN eq_logros l ON l.id=la.logro_id
        WHERE la.alumno_id=? AND DATE(la.fecha) BETWEEN ? AND ?
    ");
    $logrosQ->execute([$aid, $desde, $hasta]);
    $logros = array_column($logrosQ->fetchAll(), 'nombre');

    $completadas   = count(array_filter($lecciones, fn($l) => $l['completado']));
    $totalPts      = array_sum(array_column($lecciones, 'pts'));
    $totalXp       = array_sum(array_column($lecciones, 'xp_ganado'));
    $totalIntentos = array_sum(array_column($lecciones, 'intentos'));
    $totalSegs     = array_sum(array_column($lecciones, 'segundos'));
    $lecsTitulos   = implode(' | ', array_column($lecciones, 'titulo'));

    // Tendencia
    $dias = (strtotime($hasta) - strtotime($desde));
    $dAnt = date('Y-m-d', strtotime($desde) - $dias - 86400);
    $hAnt = date('Y-m-d', strtotime($desde) - 86400);
    $xpAntQ = $pdo->prepare("
        SELECT COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0)
        FROM eq_progreso p
        JOIN eq_lecciones l ON l.id=p.leccion_id
        WHERE p.alumno_id=? AND DATE(p.fecha) BETWEEN ? AND ?
    ");
    $xpAntQ->execute([$aid, $dAnt, $hAnt]);
    $xpAnt = (int)$xpAntQ->fetchColumn();
    $tendencia = $totalXp > $xpAnt ? 'Mejora' : ($totalXp < $xpAnt ? 'Baja' : 'Igual');

    $estado = match(true) {
        $completadas === 0 && $totalIntentos === 0 => 'Sin actividad',
        $completadas > 0 && $totalPts >= 150        => 'Excelente',
        $completadas > 0                            => 'En proceso',
        default                                     => 'Intentando',
    };

    $filas[] = [
        'nombre'       => $al['nombre'],
        'curso'        => $al['curso'] ?? 'Sin curso',
        'estado'       => $estado,
        'completadas'  => $completadas,
        'total_pts'    => $totalPts,
        'total_xp'     => $totalXp,
        'xp_anterior'  => $xpAnt,
        'tendencia'    => $tendencia,
        'intentos'     => $totalIntentos,
        'tiempo'       => $totalSegs > 0 ? round($totalSegs/60, 1) . ' min' : '—',
        'lecciones'    => $lecsTitulos ?: '—',
        'logros'       => implode(', ', $logros) ?: '—',
        'nivel'        => $al['nivel'],
        'racha'        => $al['racha'],
    ];
}

$nombreArchivo = 'reporte_' . preg_replace('/[^a-z0-9]/i', '_', $periodo['nombre']) . '_' . date('Ymd');

// ══════════════════════════════════════════════
//  CSV
// ══════════════════════════════════════════════
if ($tipo === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8

    fputcsv($out, [
        'Alumno', 'Curso', 'Estado', 'Lecciones completadas',
        'Puntos', 'XP ganado', 'XP quincena anterior', 'Tendencia',
        'Intentos', 'Tiempo total', 'Lecciones trabajadas', 'Logros obtenidos',
        'Nivel actual', 'Racha (semanas)'
    ], ';');

    foreach ($filas as $f) {
        fputcsv($out, [
            $f['nombre'], $f['curso'], $f['estado'], $f['completadas'],
            $f['total_pts'], $f['total_xp'], $f['xp_anterior'], $f['tendencia'],
            $f['intentos'], $f['tiempo'], $f['lecciones'], $f['logros'],
            $f['nivel'], $f['racha']
        ], ';');
    }
    fclose($out);
    exit;
}

// ══════════════════════════════════════════════
//  PDF (HTML → print)
// ══════════════════════════════════════════════
$fechaDesde = date('d/m/Y', strtotime($desde));
$fechaHasta = date('d/m/Y', strtotime($hasta));

function estadoColor($e) {
    return match($e) {
        'Excelente'    => '#1a7a3e',
        'En proceso'   => '#7a6a00',
        'Intentando'   => '#7a3a00',
        'Sin actividad'=> '#7a1a1a',
        default        => '#333',
    };
}
function tendIcon($t) {
    return match($t) { 'Mejora' => '▲', 'Baja' => '▼', default => '►' };
}

?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Reporte — <?= htmlspecialchars($periodo['nombre']) ?></title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: Arial, sans-serif; font-size: 12px; color: #1a1a2e; background: #fff; }

/* ENCABEZADO */
.doc-header { border-bottom: 3px solid #217346; padding-bottom: 12px; margin-bottom: 20px; }
.doc-header h1 { font-size: 18px; color: #217346; font-weight: 900; }
.doc-header .sub { font-size: 11px; color: #555; margin-top: 4px; }
.doc-header .meta { display: flex; gap: 24px; margin-top: 10px; font-size: 11px; }
.doc-header .meta span { background: #f0f0f0; padding: 3px 10px; border-radius: 4px; }

/* RESUMEN GENERAL */
.resumen { display: flex; gap: 12px; margin-bottom: 20px; }
.resumen-item { flex: 1; border: 1px solid #ddd; border-radius: 6px; padding: 10px; text-align: center; }
.resumen-item .val { font-size: 22px; font-weight: 900; color: #217346; }
.resumen-item .lbl { font-size: 10px; color: #666; margin-top: 2px; }

/* TABLA PRINCIPAL */
table { width: 100%; border-collapse: collapse; margin-bottom: 20px; font-size: 11px; }
thead tr { background: #217346; color: #fff; }
th { padding: 8px 10px; text-align: left; font-weight: 700; }
td { padding: 7px 10px; border-bottom: 1px solid #eee; vertical-align: top; }
tr:nth-child(even) td { background: #f9f9f9; }
.estado-cell { font-weight: 700; padding: 3px 8px; border-radius: 4px; display: inline-block; font-size: 10px; }
.tend-sube { color: #1a7a3e; font-weight: 700; }
.tend-baja { color: #7a1a1a; font-weight: 700; }

/* DETALLE POR ALUMNO */
.alumno-block { border: 1px solid #ddd; border-radius: 6px; margin-bottom: 14px; page-break-inside: avoid; }
.alumno-block-header { background: #f5f5f5; padding: 10px 14px; border-bottom: 1px solid #ddd; display: flex; justify-content: space-between; align-items: center; }
.alumno-block-header .anombre { font-size: 13px; font-weight: 900; color: #1a1a2e; }
.alumno-block-header .acurso { font-size: 10px; color: #555; background: #e0e8ff; padding: 2px 8px; border-radius: 10px; margin-left: 8px; }
.alumno-block-body { padding: 12px 14px; }
.metricas-row { display: flex; gap: 10px; margin-bottom: 10px; }
.met { border: 1px solid #ddd; border-radius: 4px; padding: 6px 10px; text-align: center; flex: 1; }
.met .mv { font-size: 16px; font-weight: 900; color: #217346; }
.met .ml { font-size: 9px; color: #666; }
.anotacion-box { background: #fffbea; border: 1px solid #f0d060; border-radius: 4px; padding: 8px 12px; margin-top: 10px; font-size: 11px; line-height: 1.6; }
.anotacion-box strong { color: #555; display: block; margin-bottom: 3px; font-size: 10px; text-transform: uppercase; }
.logros-line { margin-top: 6px; font-size: 10px; color: #555; }

/* PIE */
.doc-footer { margin-top: 24px; border-top: 1px solid #ddd; padding-top: 10px; font-size: 10px; color: #888; display: flex; justify-content: space-between; }

@media print {
  body { font-size: 11px; }
  .no-print { display: none; }
  .alumno-block { page-break-inside: avoid; }
}
</style>
</head>
<body>

<!-- BOTÓN IMPRIMIR (solo en pantalla) -->
<div class="no-print" style="background:#217346;padding:10px 20px;display:flex;justify-content:space-between;align-items:center;">
  <span style="color:#fff;font-weight:700;font-size:14px;">📄 Vista previa del PDF</span>
  <button onclick="window.print()" style="background:#fff;color:#217346;border:none;padding:8px 20px;border-radius:8px;font-weight:800;cursor:pointer;font-size:14px;">🖨️ Imprimir / Guardar PDF</button>
</div>

<div style="padding: 24px 32px;">

<!-- ENCABEZADO -->
<div class="doc-header">
  <h1>📋 Reporte de Progreso — Excel Quest</h1>
  <div class="sub">Registro anecdótico digital · Plataforma educativa Excel</div>
  <div class="meta">
    <span><strong>Período:</strong> <?= htmlspecialchars($periodo['nombre']) ?></span>
    <span><strong>Desde:</strong> <?= $fechaDesde ?></span>
    <span><strong>Hasta:</strong> <?= $fechaHasta ?></span>
    <span><strong>Generado:</strong> <?= date('d/m/Y H:i') ?></span>
    <?php if($cursoId): ?>
    <span><strong>Curso:</strong> <?= htmlspecialchars($cursos[array_search($cursoId, array_column($cursos ?? [],'id'))]['nombre'] ?? '') ?></span>
    <?php endif; ?>
  </div>
</div>

<?php
// Métricas generales
$totalAlumnos  = count($filas);
$activos       = count(array_filter($filas, fn($f) => $f['estado'] !== 'Sin actividad'));
$excelentes    = count(array_filter($filas, fn($f) => $f['estado'] === 'Excelente'));
$sinActividad  = count(array_filter($filas, fn($f) => $f['estado'] === 'Sin actividad'));
$totalCompAll  = array_sum(array_column($filas, 'completadas'));
?>

<!-- RESUMEN GENERAL -->
<div class="resumen">
  <div class="resumen-item"><div class="val"><?= $totalAlumnos ?></div><div class="lbl">Total alumnos</div></div>
  <div class="resumen-item"><div class="val"><?= $activos ?></div><div class="lbl">Activos en el período</div></div>
  <div class="resumen-item"><div class="val"><?= $excelentes ?></div><div class="lbl">Rendimiento excelente</div></div>
  <div class="resumen-item"><div class="val"><?= $sinActividad ?></div><div class="lbl">Sin actividad</div></div>
  <div class="resumen-item"><div class="val"><?= $totalCompAll ?></div><div class="lbl">Lecciones completadas</div></div>
</div>

<!-- TABLA RESUMEN -->
<table>
  <thead>
    <tr>
      <th>Alumno</th>
      <th>Curso</th>
      <th>Estado</th>
      <th>Completadas</th>
      <th>Puntos</th>
      <th>XP</th>
      <th>Tendencia</th>
      <th>Intentos</th>
      <th>Tiempo</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach($filas as $f): $c = estadoColor($f['estado']); ?>
  <tr>
    <td><strong><?= htmlspecialchars($f['nombre']) ?></strong></td>
    <td><?= htmlspecialchars($f['curso']) ?></td>
    <td><span class="estado-cell" style="background:<?= $c ?>22;color:<?= $c ?>;border:1px solid <?= $c ?>44;"><?= $f['estado'] ?></span></td>
    <td style="text-align:center"><?= $f['completadas'] ?></td>
    <td style="text-align:center;font-weight:700"><?= $f['total_pts'] ?></td>
    <td style="text-align:center"><?= $f['total_xp'] ?></td>
    <td class="<?= $f['tendencia']==='Mejora'?'tend-sube':($f['tendencia']==='Baja'?'tend-baja':'') ?>">
      <?= tendIcon($f['tendencia']) ?> <?= $f['tendencia'] ?>
    </td>
    <td style="text-align:center"><?= $f['intentos'] ?></td>
    <td><?= $f['tiempo'] ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<!-- DETALLE POR ALUMNO -->
<h2 style="font-size:14px;margin-bottom:14px;color:#217346;">📝 Detalle individual y anotaciones</h2>

<?php foreach($filas as $f): $c = estadoColor($f['estado']); ?>
<div class="alumno-block">
  <div class="alumno-block-header">
    <div>
      <span class="anombre"><?= htmlspecialchars($f['nombre']) ?></span>
      <span class="acurso"><?= htmlspecialchars($f['curso']) ?></span>
    </div>
    <span class="estado-cell" style="background:<?= $c ?>22;color:<?= $c ?>;border:1px solid <?= $c ?>44;"><?= $f['estado'] ?></span>
  </div>
  <div class="alumno-block-body">
    <div class="metricas-row">
      <div class="met"><div class="mv"><?= $f['completadas'] ?></div><div class="ml">Completadas</div></div>
      <div class="met"><div class="mv"><?= $f['total_pts'] ?></div><div class="ml">Puntos</div></div>
      <div class="met"><div class="mv"><?= $f['total_xp'] ?></div><div class="ml">XP ganado</div></div>
      <div class="met"><div class="mv"><?= $f['intentos'] ?></div><div class="ml">Intentos</div></div>
      <div class="met"><div class="mv"><?= $f['tiempo'] ?></div><div class="ml">Tiempo</div></div>
      <div class="met"><div class="mv"><?= tendIcon($f['tendencia']) ?> <?= $f['tendencia'] ?></div><div class="ml">vs anterior</div></div>
    </div>

    <?php if($f['lecciones'] !== '—'): ?>
    <div style="font-size:10px;color:#555;margin-bottom:6px;"><strong>Lecciones:</strong> <?= htmlspecialchars($f['lecciones']) ?></div>
    <?php endif; ?>

    <?php if($f['logros'] !== '—'): ?>
    <div class="logros-line"><strong>🏅 Logros:</strong> <?= htmlspecialchars($f['logros']) ?></div>
    <?php endif; ?>

    <!-- ANOTACIÓN AUTOMÁTICA -->
    <div class="anotacion-box">
      <strong>📝 Anotación para registro anecdótico</strong>
      <?php
      $nom = $f['nombre'];
      if ($f['estado'] === 'Sin actividad') {
          echo "Durante el período, $nom no registró actividad en la plataforma Excel Quest.";
      } elseif ($f['estado'] === 'Excelente') {
          echo "$nom tuvo una participación destacada: completó {$f['completadas']} lección(es) con {$f['total_pts']} puntos acumulados";
          if ($f['intentos'] > $f['completadas']) echo ", realizando {$f['intentos']} intentos en total";
          if ($f['logros'] !== '—') echo " y obtuvo los siguientes logros: {$f['logros']}";
          echo ". ";
          if ($f['tendencia'] === 'Mejora') echo "Su rendimiento mejoró respecto al período anterior.";
          elseif ($f['tendencia'] === 'Igual') echo "Mantuvo un rendimiento consistente.";
      } elseif ($f['estado'] === 'En proceso') {
          echo "$nom completó {$f['completadas']} lección(es) con {$f['total_pts']} puntos";
          if ($f['intentos'] > 1) echo " en {$f['intentos']} intento(s)";
          echo ". ";
          if ($f['tendencia'] === 'Mejora') echo "Se observa una mejora respecto al período anterior.";
          elseif ($f['tendencia'] === 'Baja') echo "Su rendimiento bajó respecto al período anterior, se recomienda seguimiento.";
          else echo "Mantuvo un nivel similar al período anterior.";
      } else {
          echo "$nom accedió a la plataforma pero aún no completó ninguna lección ({$f['intentos']} intento(s) registrado(s)). Se sugiere acompañamiento.";
      }
      ?>
    </div>
  </div>
</div>
<?php endforeach; ?>

<!-- PIE -->
<div class="doc-footer">
  <span>Excel Quest — Plataforma educativa</span>
  <span>Reporte generado el <?= date('d/m/Y \a \l\a\s H:i') ?></span>
</div>

</div><!-- padding -->
</body>
</html>
<?php
// Pasar cursos al scope para la línea del nombre de curso en el header
$cursos = $pdo->query("SELECT * FROM eq_cursos WHERE activo=1 ORDER BY nombre")->fetchAll();
