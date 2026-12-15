<?php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('{}'); }
require_csrf(true);

$alumnoSesion = alumnoLogueado();
$data       = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) { $data = []; }
$alumno_id  = (int)($alumnoSesion['id'] ?? 0);
$leccion_id = intval($data['leccion_id'] ?? 0);
$ptsEntrada = intval($data['pts']       ?? 0);
$segundos   = intval($data['segundos']   ?? 0);
$attemptId = (string)($data['attempt_id'] ?? '');
$attemptToken = (string)($data['attempt_token'] ?? '');
$interacciones = max(0, intval($data['interacciones'] ?? 0));

if (!$leccion_id) {
    http_response_code(400);
    echo json_encode(['error'=>'Datos incompletos']); exit;
}

$pdo = db();
ensureCourseContentControls($pdo);

if (!empty($_SESSION['modo_prueba']) && !empty($alumnoSesion['is_admin'])) {
    $cursoId = (int)($alumnoSesion['curso_id'] ?? 0);
    if (!$cursoId) {
        http_response_code(403);
        echo json_encode(['error'=>'Modo prueba sin curso seleccionado']); exit;
    }
    $asigQ = $pdo->prepare("
        SELECT 1
        FROM eq_curso_lecciones
        WHERE curso_id=? AND leccion_id=? AND activa=1
        LIMIT 1
    ");
    $asigQ->execute([$cursoId, $leccion_id]);
    if (!$asigQ->fetchColumn()) {
        http_response_code(403);
        echo json_encode(['error'=>'Lección no asignada a este curso']); exit;
    }
    echo json_encode([
        'ok' => true,
        'xp_ganado' => 0,
        'xp_total' => 0,
        'nivel' => 1,
        'racha' => 0,
        'logros_nuevos' => [],
        'modo_prueba' => true,
    ]);
    exit;
}

if (!$alumno_id) {
    http_response_code(400);
    echo json_encode(['error'=>'Datos incompletos']); exit;
}

$cursoQ = $pdo->prepare("SELECT curso_id FROM eq_alumnos WHERE id=?");
$cursoQ->execute([$alumno_id]);
$cursoId = (int)($cursoQ->fetchColumn() ?? 0);
if (!$cursoId) {
    http_response_code(403);
    echo json_encode(['error'=>'Alumno sin curso asignado']); exit;
}

$asigQ = $pdo->prepare("
    SELECT 1
    FROM eq_curso_lecciones
    WHERE curso_id=? AND leccion_id=? AND activa=1
    LIMIT 1
");
$asigQ->execute([$cursoId, $leccion_id]);
if (!$asigQ->fetchColumn()) {
    http_response_code(403);
    echo json_encode(['error'=>'Lección no asignada a este curso']); exit;
}
if (!courseLessonCanWork($pdo, $cursoId, $leccion_id)) {
    http_response_code(403);
    echo json_encode(['error'=>'Esta unidad fue cerrada o desactivada por el docente. Tu progreso anterior se conserva.']); exit;
}

// El cliente puede estar desactualizado o manipulado: el máximo válido sale de la BD.
$lecRow = $pdo->prepare("SELECT xp_max, pct_aprobacion FROM eq_lecciones WHERE id=?");
$lecRow->execute([$leccion_id]);
$leccion = $lecRow->fetch();
if (!$leccion) {
    http_response_code(404);
    echo json_encode(['error'=>'Lección no encontrada']); exit;
}
$xp_max = max(0, (int)$leccion['xp_max']);

$attemptValidation = lesson_attempt_validate($alumno_id, $leccion_id, $xp_max, $attemptId, $attemptToken, $segundos, $interacciones);
if (empty($attemptValidation['ok'])) {
    http_response_code(403);
    echo json_encode(['error' => $attemptValidation['error'] ?? 'Intento inválido']);
    exit;
}

$pts = max(0, min($ptsEntrada, $xp_max));

// ── 1. LEER PROGRESO ANTERIOR ────────────────────────────────
$prevRow = $pdo->prepare("
    SELECT LEAST(p.pts, l.xp_max) AS pts,
           LEAST(p.xp_ganado, l.xp_max) AS xp_ganado,
           p.intentos
    FROM eq_progreso p
    JOIN eq_lecciones l ON l.id=p.leccion_id
    WHERE p.alumno_id=? AND p.leccion_id=?
");
$prevRow->execute([$alumno_id, $leccion_id]);
$prevProg     = $prevRow->fetch();
$ptsPrev      = (int)($prevProg['pts']       ?? -1);   // -1 = nunca intentado
$xpPrevGanado = (int)($prevProg['xp_ganado'] ?? 0);
$intentosPrev = (int)($prevProg['intentos']  ?? 0);
$esPrimero    = ($intentosPrev === 0);
$mejoro       = ($ptsPrev >= 0 && $pts > $ptsPrev);

// ── 2. CALCULAR SI COMPLETA Y XP A SUMAR ────────────────────
// Leer pct_aprobacion real de la lección (default 90 si no existe)
$pctMinimo = (int)($leccion['pct_aprobacion'] ?? 90);

$porcentaje = $xp_max > 0 ? ($pts / $xp_max) : 0;
$completado = ($porcentaje >= ($pctMinimo / 100)) ? 1 : 0;

// XP = solo la DIFERENCIA entre lo que ya ganó y lo que gana ahora
// Si ya había ganado 150 XP y ahora saca más, solo se suma la diferencia
// Si no supera el puntaje anterior, no suma nada
$xpEsteIntento = $completado ? (int) round($porcentaje * $xp_max) : 0;
$xp_ganado = max(0, $xpEsteIntento - $xpPrevGanado);

// ── 3. UPSERT PROGRESO (guarda solo el MÁXIMO puntaje) ───────
$pdo->prepare("
    INSERT INTO eq_progreso (alumno_id, leccion_id, pts, xp_ganado, completado, intentos, segundos)
    VALUES (:aid, :lid, :pts, :xp, :comp, 1, :segs)
    ON DUPLICATE KEY UPDATE
        -- MySQL evalúa estas asignaciones de izquierda a derecha: `fecha` y `segundos` tienen que ir
        -- ANTES que `pts`, para comparar contra el puntaje anterior y no contra el ya actualizado.
        fecha      = IF(VALUES(pts) > pts, NOW(), fecha),
        segundos   = IF(VALUES(pts) >= pts, VALUES(segundos), segundos),
        pts        = LEAST(GREATEST(pts, VALUES(pts)), $xp_max),
        xp_ganado  = LEAST(GREATEST(xp_ganado, VALUES(xp_ganado)), $xp_max),
        completado = GREATEST(completado, VALUES(completado)),
        intentos   = intentos + 1
")->execute([
    ':aid'  => $alumno_id,
    ':lid'  => $leccion_id,
    ':pts'  => $pts,
    ':xp'   => $xpEsteIntento,  // guardamos el XP total de esta lección, no el acumulado
    ':comp' => $completado,
    ':segs' => $segundos,
]);

// ── 4. ACTUALIZAR XP DEL ALUMNO — recalcular desde cero ──────
// XP real = suma de xp_ganado de lecciones + xp_bonus de logros
$xpLeccionesRow = $pdo->prepare("
    SELECT COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0)
    FROM eq_progreso p
    JOIN eq_lecciones l ON l.id=p.leccion_id
    WHERE p.alumno_id=?
");
$xpLeccionesRow->execute([$alumno_id]);
$xpLecciones = (int)$xpLeccionesRow->fetchColumn();

$xpLogrosRow = $pdo->prepare("SELECT COALESCE(SUM(l.xp_bonus),0) FROM eq_logros_alumno la JOIN eq_logros l ON l.id=la.logro_id WHERE la.alumno_id=?");
$xpLogrosRow->execute([$alumno_id]);
$xpLogros = (int)$xpLogrosRow->fetchColumn();

$xpAntesQ = $pdo->prepare("SELECT xp FROM eq_alumnos WHERE id=?");
$xpAntesQ->execute([$alumno_id]);
$xpAntes = (int)($xpAntesQ->fetchColumn() ?? 0);

$nuevoXp    = $xpLecciones + $xpLogros;
$nuevoNivel = nivelDesdeXp($nuevoXp);
$xp_ganado  = $nuevoXp - $xpAntes;

// ── 5. RACHA SEMANAL ─────────────────────────────────────────
$hoy            = date('Y-m-d');
$semanaActual   = semanaClave();
$semanaAnterior = semanaClave(strtotime('-1 week'));

$rachaRow = $pdo->prepare("SELECT racha, ultima_semana FROM eq_alumnos WHERE id=?");
$rachaRow->execute([$alumno_id]);
$rachaData    = $rachaRow->fetch();
$racha        = (int)($rachaData['racha']       ?? 0);
$ultimaSemana = $rachaData['ultima_semana']      ?? null;

if ($ultimaSemana !== $semanaActual) {
    if ($ultimaSemana === $semanaAnterior) $racha++;
    else                                   $racha = 1;
}

$pdo->prepare("UPDATE eq_alumnos SET xp=?, nivel=?, racha=?, ultimo_acceso=?, ultima_semana=? WHERE id=?")
    ->execute([$nuevoXp, $nuevoNivel, $racha, $hoy, $semanaActual, $alumno_id]);

$_SESSION['alumno']['xp']    = $nuevoXp;
$_SESSION['alumno']['nivel'] = $nuevoNivel;
$_SESSION['alumno']['racha'] = $racha;

// ── 6. LOGROS ─────────────────────────────────────────────────
$logrosNuevos = [];

function darLogro(PDO $pdo, int $aid, string $clave, array &$nuevos, int &$xpTotal): void {
    $q = $pdo->prepare("
        SELECT l.id, l.nombre, l.icono, l.xp_bonus
        FROM eq_logros l
        LEFT JOIN eq_logros_alumno la ON la.logro_id=l.id AND la.alumno_id=?
        WHERE l.clave=? AND la.logro_id IS NULL AND l.activo=1
    ");
    $q->execute([$aid, $clave]);
    $logro = $q->fetch();
    if ($logro) {
        $pdo->prepare("INSERT IGNORE INTO eq_logros_alumno (alumno_id,logro_id) VALUES (?,?)")
            ->execute([$aid, $logro['id']]);
        $xpTotal += $logro['xp_bonus'];
        $pdo->prepare("UPDATE eq_alumnos SET xp=? WHERE id=?")->execute([$xpTotal, $aid]);
        $nuevos[] = ['nombre'=>$logro['nombre'],'icono'=>$logro['icono'],'xp'=>$logro['xp_bonus']];
    }
}

// Métricas
$tcQ = $pdo->prepare("SELECT COUNT(*) FROM eq_progreso WHERE alumno_id=? AND completado=1");
$tcQ->execute([$alumno_id]); $nComp = (int)$tcQ->fetchColumn();

$totalLecCurso = 0;
if ($cursoId) {
    $tlQ = $pdo->prepare("SELECT COUNT(*) FROM eq_curso_lecciones WHERE curso_id=? AND activa=1");
    $tlQ->execute([$cursoId]); $totalLecCurso = (int)$tlQ->fetchColumn();
}

$intQ = $pdo->prepare("SELECT intentos FROM eq_progreso WHERE alumno_id=? AND leccion_id=?");
$intQ->execute([$alumno_id, $leccion_id]); $intentosActuales = (int)($intQ->fetchColumn() ?? 1);

$posQ = $pdo->prepare("SELECT COUNT(*)+1 FROM eq_alumnos WHERE xp > ? AND rol='alumno' AND aprobado=1");
$posQ->execute([$nuevoXp]); $miPos = (int)$posQ->fetchColumn();

// Evaluar logros desde la BD
$logrosActivos = $pdo->query("SELECT * FROM eq_logros WHERE activo=1")->fetchAll();
foreach ($logrosActivos as $lg) {
    $cond  = $lg['condicion'] ?? '';
    $valor = (int)($lg['valor'] ?? 0);
    $cumple = match($cond) {
        'lecciones_completadas'   => $nComp >= $valor,
        'todas_lecciones'         => $totalLecCurso > 0 && $nComp >= $totalLecCurso,
        'top_ranking'             => $miPos <= $valor,
        'puntaje_maximo'          => $pts >= $xp_max,
        'puntaje_maximo_primero'  => $pts >= $xp_max && $esPrimero,
        'intentos'                => $intentosActuales >= $valor,
        'mejora_puntaje'          => $mejoro,
        'tiempo_segundos'         => $completado && $segundos > 0 && $segundos <= $valor,
        'racha_semanas'           => $racha >= $valor,
        default => false,
    };
    if ($cumple) darLogro($pdo, $alumno_id, $lg['clave'], $logrosNuevos, $nuevoXp);
}

if (!empty($logrosNuevos)) {
    $nuevoNivel = nivelDesdeXp($nuevoXp);
    $pdo->prepare("UPDATE eq_alumnos SET xp=?, nivel=? WHERE id=?")->execute([$nuevoXp, $nuevoNivel, $alumno_id]);
    $_SESSION['alumno']['xp'] = $nuevoXp;
    $_SESSION['alumno']['nivel'] = $nuevoNivel;
    $xp_ganado = $nuevoXp - $xpAntes;
}

lesson_attempt_mark_used($attemptId);

echo json_encode([
    'ok'            => true,
    'xp_ganado'     => max(0, $xp_ganado),
    'xp_total'      => $nuevoXp,
    'nivel'         => $nuevoNivel,
    'racha'         => $racha,
    'logros_nuevos' => $logrosNuevos,
]);
