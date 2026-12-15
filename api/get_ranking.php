<?php
// api/get_ranking.php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
requireLogin();

$tipo      = $_GET['tipo']      ?? 'curso';
if (!in_array($tipo, ['curso', 'promo'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Tipo de ranking inválido']);
    exit;
}
$alumno    = alumnoLogueado();
$alumno_id = (int)($alumno['id'] ?? 0);

$pdo = db();
ensureAvatarCustomColumn($pdo);

// Datos del alumno
$aData = null;
if ($alumno_id) {
    $aQ = $pdo->prepare("
        SELECT a.curso_id, c.nombre AS curso_nombre
        FROM eq_alumnos a
        LEFT JOIN eq_cursos c ON c.id = a.curso_id
        WHERE a.id = ?
    ");
    $aQ->execute([$alumno_id]);
    $aData = $aQ->fetch();
}

$curso_id     = $aData['curso_id']     ?? null;
$curso_nombre = $aData['curso_nombre'] ?? '';

// Extraer número del nombre del curso para promoción
// Ej: "2do Año A" → "2", "1er Año" → "1", "9no Año B" → "9"
preg_match('/\d+/', $curso_nombre, $m);
$promo_num = $m[0] ?? null; // número exacto del año
// Sin curso, el resultado depende del propio alumno: la clave de caché lo incluye.
$cacheKey = 'leaderboard_' . md5($tipo . '|' . ($curso_id ?? 0) . '|' . ($promo_num ?? '') . '|' . ($curso_id ? '' : $alumno_id));
// En caché se guarda solo la lista ordenada (igual para todo el curso). "yo" se calcula en cada
// request: antes se cacheaba también "yo" y un alumno veía la posición de otro.
$todos = cache_get($cacheKey, 20);
if ($todos === null) {

// Construir WHERE según tipo. Sin curso no se muestra a nadie más que al propio alumno.
$where = "1=0";

if ($tipo === 'curso') {
    if ($curso_id) {
        $where = "a.curso_id = " . intval($curso_id);
    }
} elseif ($tipo === 'promo') {
    if ($promo_num) {
        // Buscar IDs de todos los cursos que contengan ese número como año
        // Usamos REGEXP para que "1" no coincida con "10" o "11"
        $cursosPromo = $pdo->prepare("
            SELECT id FROM eq_cursos
            WHERE nombre REGEXP ?
        ");
        // Patrón: número rodeado de inicio/fin o no-dígitos
        $patron = '(^|[^0-9])' . $promo_num . '([^0-9]|$)';
        $cursosPromo->execute([$patron]);
        $ids = array_column($cursosPromo->fetchAll(), 'id');

        if (!empty($ids)) {
            $where = "a.curso_id IN (" . implode(',', array_map('intval', $ids)) . ")";
        } else {
            // Sin coincidencias: solo su propio curso
            $where = $curso_id ? "a.curso_id = " . intval($curso_id) : "1=0";
        }
    } else {
        // El curso no tiene número (ej: "Docente") → solo su propio curso
        $where = $curso_id ? "a.curso_id = " . intval($curso_id) : "1=0";
    }
}

// Query principal
$sql = "
    SELECT a.id, a.nombre, a.avatar, a.avatar_custom, a.xp, a.nivel, a.racha,
           COUNT(p.id) AS lecciones_completadas
    FROM eq_alumnos a
    LEFT JOIN eq_cursos c ON c.id = a.curso_id
    LEFT JOIN eq_progreso p ON p.alumno_id = a.id AND p.completado = 1
    WHERE ($where OR a.id = $alumno_id) AND a.rol = 'alumno' AND a.aprobado = 1
    GROUP BY a.id
    ORDER BY a.xp DESC
";

$todos = $pdo->query($sql)->fetchAll();

// Asignar posiciones
foreach ($todos as $i => &$r) {
    $r['posicion'] = $i + 1;
}
unset($r);
cache_set($cacheKey, $todos, 20);
}

// Top 5
$top5 = array_slice($todos, 0, 5);

// Posición del alumno actual
$yo = null;
if ($alumno_id) {
    foreach ($todos as $r) {
        if ($r['id'] == $alumno_id) { $yo = $r; break; }
    }
}

echo json_encode([
    'top5'  => $top5,
    'yo'    => $yo,
    'tipo'  => $tipo,
    'total' => count($todos),
]);
