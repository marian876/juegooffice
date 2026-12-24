<?php
/**
 * Vínculo con GAPI (planilla de notas). GAPI consulta los puntajes de un curso con una clave
 * compartida; JuegoOffice solo los entrega y nunca escribe en GAPI.
 */

/** Clave vigente, o '' si todavía no se creó. */
function gapi_clave(PDO $pdo): string
{
    try {
        return (string)($pdo->query("SELECT valor FROM eq_ajustes WHERE clave='gapi_clave'")->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return ''; // La tabla se crea al generar la primera clave.
    }
}

/** Crea una clave nueva; la anterior deja de funcionar de inmediato. */
function gapi_generar_clave(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS eq_ajustes (
            clave VARCHAR(60) NOT NULL,
            valor TEXT NOT NULL,
            PRIMARY KEY (clave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->prepare("INSERT INTO eq_ajustes (clave, valor) VALUES ('gapi_clave', ?) ON DUPLICATE KEY UPDATE valor=VALUES(valor)")
        ->execute([bin2hex(random_bytes(24))]);
}

function gapi_clave_valida(PDO $pdo, string $recibida): bool
{
    $clave = gapi_clave($pdo);
    return $clave !== '' && hash_equals($clave, $recibida);
}

function gapi_cursos(PDO $pdo): array
{
    return array_map(
        fn($c) => ['id' => (int)$c['id'], 'name' => (string)$c['nombre']],
        $pdo->query("SELECT id, nombre FROM eq_cursos WHERE activo=1 ORDER BY nombre")->fetchAll()
    );
}

/**
 * Actividades con puntaje del curso (cada lección, y cada unidad completa) y el mejor puntaje
 * de cada alumno. Sin ningún intento va null, para no confundirlo con un cero.
 */
function gapi_puntajes(PDO $pdo, int $cursoId): ?array
{
    $q = $pdo->prepare("SELECT nombre FROM eq_cursos WHERE id=? AND activo=1");
    $q->execute([$cursoId]);
    $nombre = $q->fetchColumn();
    if ($nombre === false) return null;

    $q = $pdo->prepare("
        SELECT l.id, l.titulo, l.xp_max, l.unidad_id
        FROM eq_curso_lecciones cl
        JOIN eq_lecciones l ON l.id=cl.leccion_id AND l.activa=1 AND l.xp_max>0
        WHERE cl.curso_id=? AND cl.activa=1
        ORDER BY l.orden, l.titulo
    ");
    $q->execute([$cursoId]);
    $lecciones = array_column($q->fetchAll(), null, 'id');

    // Una lección puede estar en varias unidades; si no hay vínculos, vale la unidad propia.
    $unidadesDe = [];
    foreach ($pdo->query("SELECT leccion_id, unidad_id FROM eq_leccion_unidades")->fetchAll() as $v) {
        $unidadesDe[$v['leccion_id']][] = (int)$v['unidad_id'];
    }
    $grupos = [];
    foreach ($lecciones as $id => $l) {
        foreach ($unidadesDe[$id] ?? [(int)$l['unidad_id']] as $u) $grupos[$u][] = $id;
    }

    $indicadores = []; $partes = [];
    $agregar = function (string $clave, string $titulo, string $modulo, array $ids, string $detalle = '') use (&$indicadores, &$partes, $lecciones): void {
        if (isset($partes[$clave])) return;
        $partes[$clave] = $ids;
        $indicadores[] = ['id' => $clave, 'name' => $titulo, 'module' => $modulo, 'detail' => $detalle,
            'maximum' => array_sum(array_map(fn($i) => (int)$lecciones[$i]['xp_max'], $ids))];
    };
    foreach ($pdo->query("SELECT id, titulo FROM eq_unidades ORDER BY orden, id")->fetchAll() as $u) {
        $ids = $grupos[(int)$u['id']] ?? [];
        if (!$ids) continue;
        unset($grupos[(int)$u['id']]);
        if (count($ids) > 1) {
            $agregar('unidad-' . $u['id'], $u['titulo'], $u['titulo'], $ids, 'Unidad completa: suma sus ' . count($ids) . ' lecciones');
        }
        foreach ($ids as $id) $agregar('leccion-' . $id, $lecciones[$id]['titulo'], $u['titulo'], [$id]);
    }
    foreach ($grupos as $ids) {
        foreach ($ids as $id) $agregar('leccion-' . $id, $lecciones[$id]['titulo'], '', [$id]);
    }

    $puntos = [];
    $q = $pdo->prepare("
        SELECT p.alumno_id, p.leccion_id, LEAST(p.pts, l.xp_max) AS pts
        FROM eq_progreso p
        JOIN eq_alumnos a ON a.id=p.alumno_id AND a.curso_id=?
        JOIN eq_lecciones l ON l.id=p.leccion_id
        WHERE p.intentos>0
    ");
    $q->execute([$cursoId]);
    foreach ($q->fetchAll() as $p) $puntos[$p['alumno_id']][$p['leccion_id']] = (int)$p['pts'];

    $alumnos = [];
    $q = $pdo->prepare("SELECT id, nombre, email FROM eq_alumnos WHERE curso_id=? AND rol='alumno' AND aprobado=1 ORDER BY nombre");
    $q->execute([$cursoId]);
    foreach ($q->fetchAll() as $a) {
        $hechos = $puntos[$a['id']] ?? [];
        $scores = [];
        foreach ($partes as $clave => $ids) {
            $propios = array_intersect_key($hechos, array_flip($ids));
            $scores[$clave] = $propios ? array_sum($propios) : null;
        }
        $alumnos[] = ['email' => strtolower(trim((string)$a['email'])), 'name' => (string)$a['nombre'], 'scores' => $scores];
    }
    return ['course' => ['id' => $cursoId, 'name' => (string)$nombre], 'indicators' => $indicadores, 'students' => $alumnos];
}
