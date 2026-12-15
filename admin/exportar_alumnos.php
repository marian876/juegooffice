<?php
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/controllers/AuthController.php';

admin_require_login();

// El CSV incluye los hashes de contraseña (para migrar cuentas a otro juego compatible):
// por eso lo puede descargar solo un administrador, no cualquier docente.
if (!admin_es_administrador()) {
    http_response_code(403);
    exit('Solo un administrador puede exportar alumnos.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_token_valid()) {
    http_response_code(403);
    exit('Solicitud invalida. Recarga el panel e intenta nuevamente.');
}

$cursoIds = array_values(array_unique(array_filter(
    array_map('intval', (array)($_POST['curso_ids'] ?? [])),
    static fn(int $id): bool => $id > 0
)));

if (!$cursoIds) {
    http_response_code(422);
    exit('Selecciona al menos un curso.');
}

$placeholders = implode(',', array_fill(0, count($cursoIds), '?'));
$q = db()->prepare("
    SELECT a.nombre_pila, a.apellido, a.nombre, a.email, a.password_hash, c.nombre AS curso
    FROM eq_alumnos a
    INNER JOIN eq_cursos c ON c.id = a.curso_id
    WHERE a.rol = 'alumno' AND a.curso_id IN ($placeholders)
    ORDER BY c.nombre, a.apellido, a.nombre_pila, a.nombre
");
$q->execute($cursoIds);
$alumnos = $q->fetchAll();

$safeCsvValue = static function ($value): string {
    $text = trim((string)$value);
    if ($text !== '' && preg_match('/^[=+\-@]/', $text)) {
        return "'" . $text;
    }
    return $text;
};

$filename = 'alumnos_' . date('Y-m-d_His') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');

$out = fopen('php://output', 'wb');
if ($out === false) {
    http_response_code(500);
    exit('No se pudo generar el archivo.');
}

fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Nombre', 'Apellido', 'Nombre completo', 'Correo', 'Password hash', 'Curso'], ';', '"', '');

foreach ($alumnos as $alumno) {
    $nombre = $safeCsvValue($alumno['nombre_pila'] ?? '');
    $apellido = $safeCsvValue($alumno['apellido'] ?? '');
    $nombreCompleto = $safeCsvValue($alumno['nombre'] ?? trim($nombre . ' ' . $apellido));
    fputcsv($out, [
        $nombre,
        $apellido,
        $nombreCompleto,
        $safeCsvValue($alumno['email'] ?? ''),
        (string)($alumno['password_hash'] ?? ''),
        $safeCsvValue($alumno['curso'] ?? ''),
    ], ';', '"', '');
}

fclose($out);
exit;
