<?php
// api/get_progreso.php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
requireLogin();

$alumno = alumnoLogueado();
$pdo    = db();

// Lecciones con progreso del alumno
$stmt = $pdo->prepare("
    SELECT l.*,
           LEAST(p.pts, l.xp_max) AS pts,
           LEAST(p.xp_ganado, l.xp_max) AS xp_ganado,
           p.completado, p.intentos
    FROM eq_lecciones l
    LEFT JOIN eq_progreso p ON p.leccion_id=l.id AND p.alumno_id=?
    WHERE l.activa=1
    ORDER BY l.orden
");
$stmt->execute([$alumno['id']]);
$lecciones = $stmt->fetchAll();

// Logros del alumno
$logros = $pdo->prepare("
    SELECT l.*, la.fecha FROM eq_logros l
    JOIN eq_logros_alumno la ON la.logro_id=l.id
    WHERE la.alumno_id=?
    ORDER BY la.fecha DESC
");
$logros->execute([$alumno['id']]);

// Solo datos públicos del propio alumno (nunca el hash de la contraseña).
$camposPublicos = ['id', 'nombre', 'nombre_pila', 'apellido', 'email', 'avatar', 'avatar_custom', 'curso_id', 'xp', 'nivel', 'racha'];
echo json_encode([
    'alumno'   => array_intersect_key($alumno, array_flip($camposPublicos)),
    'lecciones'=> $lecciones,
    'logros'   => $logros->fetchAll(),
]);
