<?php
/**
 * Lectura de puntajes para GAPI (servidor a servidor). Solo lectura; se autentica con la clave
 * del panel → Configuración → Conexión con GAPI, en el encabezado «X-Gapi-Key».
 *   ?action=courses            → cursos
 *   ?action=grades&course=ID   → actividades con puntaje y puntos de cada alumno (por correo)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../admin/models/gapi.php';
header('Content-Type: application/json; charset=utf-8');

$responder = function (array $datos, int $estado = 200): never {
    http_response_code($estado);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') $responder(['ok' => false, 'error' => 'Método no permitido.'], 405);
$pdo = db();
if (!gapi_clave_valida($pdo, (string)($_SERVER['HTTP_X_GAPI_KEY'] ?? ''))) {
    $responder(['ok' => false, 'error' => 'Clave incorrecta.'], 401);
}
try {
    $action = (string)($_GET['action'] ?? '');
    if ($action === 'courses') $responder(['ok' => true, 'courses' => gapi_cursos($pdo)]);
    if ($action === 'grades') {
        $datos = gapi_puntajes($pdo, (int)($_GET['course'] ?? 0));
        if ($datos === null) $responder(['ok' => false, 'error' => 'El curso no existe o está desactivado.'], 404);
        $responder(['ok' => true] + $datos);
    }
    $responder(['ok' => false, 'error' => 'Acción desconocida.'], 400);
} catch (Throwable $e) {
    error_log('[ExcelQuest][gapi] ' . $e->getMessage());
    $responder(['ok' => false, 'error' => 'No se pudieron leer los puntajes.'], 500);
}
