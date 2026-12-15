<?php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); die('{}'); }
require_csrf(true);

$pdo = db();
ensureCapturaIntentosTable($pdo);
ensureCapturaPoliticas($pdo);

$alumno = alumnoLogueado();
$alumnoId = (int)($alumno['id'] ?? 0);
if ($alumnoId <= 0) {
    echo json_encode(['ok' => true, 'ignored' => true]);
    exit;
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) $data = $_POST;

$tipo = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['tipo'] ?? 'captura'));
$tipo = substr($tipo ?: 'captura', 0, 40);
$atajo = substr(trim((string)($data['atajo'] ?? '')), 0, 80);
$contexto = substr(trim((string)($data['contexto'] ?? '')), 0, 80);
$leccionId = (int)($data['leccion_id'] ?? 0);
$ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
$esCambioPestana = $tipo === 'cambio_pestana';

$aQ = $pdo->prepare("SELECT * FROM eq_alumnos WHERE id=?");
$aQ->execute([$alumnoId]);
$alumnoDb = $aQ->fetch() ?: $alumno;
$estado = politicaCapturasAlumno($pdo, $alumnoDb);
$politicaActiva = $esCambioPestana ? $estado['politica_pestanas'] : $estado['politica'];
if ((!$esCambioPestana && $politicaActiva === 'permitir') || ($esCambioPestana && in_array($politicaActiva, ['permitir','mensaje','ocultar'], true))) {
    echo json_encode([
        'ok' => true,
        'politica' => $estado['politica'],
        'politica_pestanas' => $estado['politica_pestanas'],
        'registrado' => false,
        'bloqueado' => !empty($estado['bloqueado'])
    ]);
    exit;
}

try {
    $stmt = $pdo->prepare("
        INSERT INTO eq_captura_intentos (alumno_id, leccion_id, tipo, atajo, contexto, user_agent)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $alumnoId,
        $leccionId > 0 ? $leccionId : null,
        $tipo,
        $atajo ?: null,
        $contexto ?: null,
        $ua ?: null
    ]);
    $bloqueado = !empty($estado['bloqueado']);
    if ((($esCambioPestana && $estado['politica_pestanas'] === 'bloquear') || (!$esCambioPestana && $estado['politica'] === 'bloquear')) && !$bloqueado) {
        $motivo = trim(($tipo ?: 'captura') . ($atajo ? ' · ' . $atajo : ''));
        $up = $pdo->prepare("UPDATE eq_alumnos SET captura_bloqueado=1, captura_bloqueado_fecha=NOW(), captura_bloqueado_motivo=? WHERE id=?");
        $up->execute([substr($motivo, 0, 120), $alumnoId]);
        $_SESSION['alumno']['captura_bloqueado'] = 1;
        $_SESSION['alumno']['captura_bloqueado_fecha'] = date('Y-m-d H:i:s');
        $_SESSION['alumno']['captura_bloqueado_motivo'] = substr($motivo, 0, 120);
        $bloqueado = true;
    }
    echo json_encode([
        'ok' => true,
        'politica' => $estado['politica'],
        'politica_pestanas' => $estado['politica_pestanas'],
        'registrado' => true,
        'bloqueado' => $bloqueado,
        'mensaje' => $bloqueado
            ? ($esCambioPestana ? 'La cuenta quedó bloqueada por cambiar de pestaña. El docente debe desbloquearla desde el panel admin.' : 'La cuenta quedó bloqueada por intento de captura o copia. El docente debe desbloquearla desde el panel admin.')
            : null
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}
