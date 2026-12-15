<?php
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/helpers.php';
admin_exigir_permiso('alumnos');
header('Content-Type: application/json; charset=utf-8');

$id  = intval($_GET['id'] ?? 0);
$pdo = db();

$aQ = $pdo->prepare("SELECT a.*, c.nombre AS curso_nombre FROM eq_alumnos a LEFT JOIN eq_cursos c ON c.id=a.curso_id WHERE a.id=?");
$aQ->execute([$id]);
$alumno = $aQ->fetch();
if (!$alumno) { echo json_encode(['error'=>'No encontrado']); exit; }
unset($alumno['password_hash'], $alumno['admin_permisos']);

$progQ = $pdo->prepare("
    SELECT l.titulo, l.icono, l.xp_max, LEAST(p.pts, l.xp_max) AS pts, LEAST(p.xp_ganado, l.xp_max) AS xp_ganado, p.completado, p.intentos, p.segundos, p.fecha, u.titulo AS unidad
    FROM eq_progreso p
    JOIN eq_lecciones l ON l.id=p.leccion_id
    LEFT JOIN eq_unidades u ON u.id=l.unidad_id
    WHERE p.alumno_id=? ORDER BY p.fecha DESC
");
$progQ->execute([$id]);
$progreso = $progQ->fetchAll();

$logrosQ = $pdo->prepare("
    SELECT l.nombre, l.icono, l.descripcion, l.xp_bonus, la.fecha
    FROM eq_logros_alumno la JOIN eq_logros l ON l.id=la.logro_id
    WHERE la.alumno_id=? ORDER BY la.fecha DESC
");
$logrosQ->execute([$id]);
$logros = $logrosQ->fetchAll();

$actQ = $pdo->prepare("
    SELECT DATE(p.fecha) AS dia, COUNT(*) AS acciones, SUM(LEAST(p.pts, l.xp_max)) AS pts_dia, SUM(LEAST(p.xp_ganado, l.xp_max)) AS xp_dia
    FROM eq_progreso p
    JOIN eq_lecciones l ON l.id=p.leccion_id
    WHERE p.alumno_id=?
    GROUP BY DATE(p.fecha) ORDER BY dia DESC LIMIT 30
");
$actQ->execute([$id]);
$actividad = $actQ->fetchAll();

$noIntQ = $pdo->prepare("
    SELECT l.titulo, l.icono, COALESCE(u.titulo,'Sin unidad') AS unidad
    FROM eq_curso_lecciones cl
    JOIN eq_lecciones l ON l.id=cl.leccion_id AND l.activa=1
    LEFT JOIN eq_unidades u ON u.id=l.unidad_id
    LEFT JOIN eq_progreso p ON p.leccion_id=l.id AND p.alumno_id=?
    WHERE cl.curso_id=? AND p.id IS NULL
    ORDER BY u.orden, l.orden
");
$noIntQ->execute([$id, $alumno['curso_id'] ?? 0]);
$noIntentadas = $noIntQ->fetchAll();

echo json_encode([
    'alumno'        => $alumno,
    'progreso'      => $progreso,
    'logros'        => $logros,
    'actividad'     => $actividad,
    'no_intentadas' => $noIntentadas,
    'stats' => [
        'completadas'      => count(array_filter($progreso, fn($p) => $p['completado'])),
        'total_intentos'   => array_sum(array_column($progreso, 'intentos')),
        'dias_activo'      => count($actividad),
        'lecciones_vistas' => count($progreso),
        'no_intentadas'    => count($noIntentadas),
    ],
], JSON_UNESCAPED_UNICODE);
