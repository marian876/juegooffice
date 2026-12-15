<?php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
requireLogin();

$pdo = db();
ensureCapturaPoliticas($pdo);

$alumno = alumnoLogueado();
$alumnoId = (int)($alumno['id'] ?? 0);
if ($alumnoId > 0) {
    $q = $pdo->prepare("SELECT * FROM eq_alumnos WHERE id=?");
    $q->execute([$alumnoId]);
    $fresh = $q->fetch();
    if ($fresh) {
        $alumno = alumno_para_sesion($fresh);
        $_SESSION['alumno'] = $alumno;
    }
}

$estado = politicaCapturasAlumno($pdo, $alumno ?? []);
echo json_encode([
    'ok' => true,
    'politica' => $estado['politica'],
    'politica_pestanas' => $estado['politica_pestanas'],
    'bloqueado' => $estado['bloqueado'],
    'bloqueado_fecha' => $estado['bloqueado_fecha'],
    'bloqueado_motivo' => $estado['bloqueado_motivo'],
    'mensaje' => $estado['bloqueado']
        ? 'La cuenta está bloqueada por intento de captura o copia. El docente debe desbloquearla desde el panel admin.'
        : null
], JSON_UNESCAPED_UNICODE);
