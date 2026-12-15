<?php
// Latido de la Ciudad 3D: guarda dónde está el alumno y devuelve a sus
// compañeros de curso que están en la misma zona (ciudad o edificio).
// No se devuelven nombres: solo avatar, posición y logros (ejercicios y XP).
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('{}'); }
require_csrf(true);

$yo = alumnoLogueado();
// La sesión no se usa más: liberarla para no frenar otras pestañas del alumno.
session_write_close();

$alumnoId = (int)($yo['id'] ?? 0);
$cursoId  = (int)($yo['curso_id'] ?? 0);
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) $data = [];

$zona = (string)($data['zona'] ?? '');
if (!preg_match('/^(ciudad|t\d{1,9})$/', $zona) || !$alumnoId || !$cursoId) {
    echo json_encode(['otros' => [], 'zonas' => new stdClass()]);
    exit;
}
$num = fn($v, $lim) => max(-$lim, min($lim, is_numeric($v) ? (float)$v : 0.0));
$x   = $num($data['x'] ?? 0, 500);
$z   = $num($data['z'] ?? 0, 500);
$yaw = $num($data['yaw'] ?? 0, 100);

$pdo = db();
ensurePresenciaTable($pdo);
$esDocente = !empty($yo['is_admin']) || !empty($_SESSION['modo_prueba']);

try {
    if (!$esDocente) {
        $pdo->prepare("
            INSERT INTO eq_presencia (alumno_id, curso_id, zona, x, z, yaw, actualizado)
            VALUES (?,?,?,?,?,?,NOW())
            ON DUPLICATE KEY UPDATE curso_id=VALUES(curso_id), zona=VALUES(zona), x=VALUES(x), z=VALUES(z), yaw=VALUES(yaw), actualizado=NOW()
        ")->execute([$alumnoId, $cursoId, $zona, $x, $z, $yaw]);
    }

    $avatares = ['','🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];
    $q = $pdo->prepare("
        SELECT a.id, a.avatar, a.avatar_custom, a.xp, pr.x, pr.z, pr.yaw,
               (SELECT COUNT(*) FROM eq_progreso p WHERE p.alumno_id=a.id AND p.completado=1) AS hechas
        FROM eq_presencia pr
        JOIN eq_alumnos a ON a.id=pr.alumno_id
        WHERE pr.curso_id=? AND pr.zona=? AND pr.alumno_id<>?
          AND pr.actualizado >= NOW() - INTERVAL 12 SECOND
        ORDER BY pr.actualizado DESC
        LIMIT 40
    ");
    $q->execute([$cursoId, $zona, $alumnoId]);
    $otros = [];
    foreach ($q->fetchAll() as $r) {
        $otros[] = [
            // Clave opaca: identifica al avatar entre latidos sin revelar el id del alumno.
            'k' => substr(hash_hmac('sha256', 'presencia|' . $r['id'], APP_SECRET), 0, 12),
            'avatar' => avatarEmoji($r, $avatares),
            'x' => round((float)$r['x'], 2),
            'z' => round((float)$r['z'], 2),
            'yaw' => round((float)$r['yaw'], 2),
            'hechas' => (int)$r['hechas'],
            'xp' => (int)$r['xp'],
        ];
    }

    // Cuántos compañeros hay en cada zona (para los carteles de los edificios)
    $zq = $pdo->prepare("
        SELECT zona, COUNT(*) AS n FROM eq_presencia
        WHERE curso_id=? AND alumno_id<>? AND actualizado >= NOW() - INTERVAL 12 SECOND
        GROUP BY zona
    ");
    $zq->execute([$cursoId, $alumnoId]);
    $zonas = [];
    foreach ($zq->fetchAll() as $r) $zonas[$r['zona']] = (int)$r['n'];

    $mq = $pdo->prepare("SELECT a.xp, (SELECT COUNT(*) FROM eq_progreso p WHERE p.alumno_id=a.id AND p.completado=1) AS hechas FROM eq_alumnos a WHERE a.id=?");
    $mq->execute([$alumnoId]);
    $mio = $mq->fetch() ?: ['xp' => 0, 'hechas' => 0];

    echo json_encode([
        'otros' => $otros,
        'zonas' => $zonas ?: new stdClass(),
        'yo' => ['hechas' => (int)$mio['hechas'], 'xp' => (int)$mio['xp']],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[ExcelQuest][presencia] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo actualizar la presencia']);
}
