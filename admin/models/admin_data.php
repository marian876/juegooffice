<?php

function admin_unidades(PDO $pdo): array
{
    try {
        return $pdo->query("SELECT * FROM eq_unidades ORDER BY orden")->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

function admin_unidad_por_id(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM eq_unidades WHERE id=?");
    $q->execute([$id]);
    $row = $q->fetch();
    return $row ?: null;
}

function admin_temas_activos(PDO $pdo): array
{
    try {
        return $pdo->query("SELECT * FROM eq_temas WHERE activo=1 ORDER BY orden")->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

function admin_periodos(PDO $pdo): array
{
    try {
        return $pdo->query("SELECT * FROM eq_periodos ORDER BY fecha_desde DESC")->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

function admin_usuarios_panel(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM eq_alumnos WHERE rol IN ('profesor','administrador') ORDER BY FIELD(rol,'administrador','profesor'), nombre")->fetchAll();
}

function admin_usuario_panel_por_id(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM eq_alumnos WHERE id=? AND rol IN ('profesor','administrador')");
    $q->execute([$id]);
    $row = $q->fetch();
    return $row ?: null;
}

function admin_logros(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM eq_logros ORDER BY activo DESC, condicion, valor")->fetchAll();
}

function admin_logro_por_id(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM eq_logros WHERE id=?");
    $q->execute([$id]);
    $row = $q->fetch();
    return $row ?: null;
}

function admin_alumnos_pendientes(PDO $pdo): array
{
    return $pdo->query("
        SELECT a.*, c.nombre AS curso_nombre,
               (a.verificacion_token IS NOT NULL) AS espera_correo,
               (a.verificacion_token IS NOT NULL AND a.verificacion_expira < NOW()) AS correo_vencido
        FROM eq_alumnos a
        LEFT JOIN eq_cursos c ON c.id=a.curso_id
        WHERE a.aprobado=0
        ORDER BY a.creado DESC
    ")->fetchAll();
}

function admin_alumno_por_id(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM eq_alumnos WHERE id=?");
    $q->execute([$id]);
    $row = $q->fetch();
    return $row ?: null;
}

function admin_lecciones(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM eq_lecciones ORDER BY orden")->fetchAll();
}

function admin_leccion_unidades(PDO $pdo): array
{
    $items = [];
    try {
        $rows = $pdo->query("
            SELECT lu.leccion_id, u.id, u.titulo, u.icono, t.titulo AS tema_titulo, t.icono AS tema_icono, t.color AS tema_color
            FROM eq_leccion_unidades lu
            JOIN eq_unidades u ON u.id = lu.unidad_id
            LEFT JOIN eq_temas t ON t.id = u.tema_id
            ORDER BY u.orden
        ")->fetchAll();
        foreach ($rows as $row) {
            $items[$row['leccion_id']][] = $row;
        }
    } catch (Exception $e) {
        return [];
    }
    return $items;
}

function admin_cursos_con_total_alumnos(PDO $pdo): array
{
    return $pdo->query("SELECT c.*, COUNT(a.id) AS total_alumnos FROM eq_cursos c LEFT JOIN eq_alumnos a ON a.curso_id=c.id GROUP BY c.id ORDER BY c.nombre")->fetchAll();
}

function admin_cursos_para_exportar_alumnos(PDO $pdo): array
{
    return $pdo->query("
        SELECT c.id, c.nombre, COUNT(a.id) AS total_alumnos
        FROM eq_cursos c
        LEFT JOIN eq_alumnos a ON a.curso_id = c.id AND a.rol = 'alumno'
        GROUP BY c.id, c.nombre
        ORDER BY c.nombre
    ")->fetchAll();
}

function admin_totales_dashboard(PDO $pdo): array
{
    return [
        'total_alumnos' => (int)$pdo->query("SELECT COUNT(*) FROM eq_alumnos")->fetchColumn(),
        'total_completaciones' => (int)$pdo->query("SELECT COUNT(*) FROM eq_progreso WHERE completado=1")->fetchColumn(),
        'promedio_xp' => (int)($pdo->query("SELECT ROUND(AVG(xp),0) FROM eq_alumnos")->fetchColumn() ?? 0),
    ];
}

function admin_alumnos_filtrados(PDO $pdo, int $cursoId, string $rol): array
{
    $sql = "SELECT a.*,c.nombre AS curso_nombre,COUNT(p.id) AS completadas,
            (SELECT COUNT(*) FROM eq_captura_intentos ci WHERE ci.alumno_id=a.id AND ci.tipo <> 'cambio_pestana') AS captura_intentos
            FROM eq_alumnos a
            LEFT JOIN eq_cursos c ON c.id=a.curso_id
            LEFT JOIN eq_progreso p ON p.alumno_id=a.id AND p.completado=1";
    $conds = [];
    if ($cursoId) {
        $conds[] = "a.curso_id=" . intval($cursoId);
    }
    if ($rol !== 'todos') {
        $conds[] = "a.rol=" . $pdo->quote($rol);
    }
    if ($conds) {
        $sql .= " WHERE " . implode(" AND ", $conds);
    }
    $sql .= " GROUP BY a.id ORDER BY a.xp DESC";
    return $pdo->query($sql)->fetchAll();
}

function admin_curso_por_id(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM eq_cursos WHERE id=?");
    $q->execute([$id]);
    $row = $q->fetch();
    return $row ?: null;
}

function admin_curso_activo_por_id(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT id, nombre FROM eq_cursos WHERE id=? AND activo=1");
    $q->execute([$id]);
    $row = $q->fetch();
    return $row ?: null;
}

function admin_lecciones_ids_del_curso(PDO $pdo, int $cursoId): array
{
    $q = $pdo->prepare("SELECT leccion_id FROM eq_curso_lecciones WHERE curso_id=?");
    $q->execute([$cursoId]);
    return array_column($q->fetchAll(), 'leccion_id');
}

function admin_unidades_del_curso(PDO $pdo, int $cursoId): array
{
    try {
        $q = $pdo->prepare("
            SELECT DISTINCT u.id, u.titulo, u.icono, t.titulo AS tema_titulo, t.icono AS tema_icono, t.id AS tema_id
            FROM eq_unidades u
            JOIN eq_temas t ON t.id = u.tema_id AND t.activo = 1
            JOIN eq_curso_temas ct ON ct.tema_id = t.id AND ct.curso_id = ?
            WHERE u.activa = 1
            ORDER BY t.orden, u.orden
        ");
        $q->execute([$cursoId]);
        return $q->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

function admin_leccion_por_id(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM eq_lecciones WHERE id=?");
    $q->execute([$id]);
    $row = $q->fetch();
    return $row ?: null;
}

function admin_lecciones_para_prueba(PDO $pdo, int $cursoId = 0, int $unidadId = 0): array
{
    $params = [];
    $courseJoin = '';
    if ($cursoId > 0) {
        $courseJoin = "JOIN eq_curso_lecciones clf ON clf.leccion_id = l.id AND clf.curso_id = ? AND clf.activa = 1";
        $params[] = $cursoId;
    }

    $where = [];
    if ($unidadId > 0) {
        $where[] = "(
            EXISTS (SELECT 1 FROM eq_leccion_unidades lu2 WHERE lu2.leccion_id = l.id AND lu2.unidad_id = ?)
            OR l.unidad_id = ?
        )";
        $params[] = $unidadId;
        $params[] = $unidadId;
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $sql = "
        SELECT l.*,
               GROUP_CONCAT(DISTINCT COALESCE(u.id, ul.id) ORDER BY COALESCE(u.orden, ul.orden) SEPARATOR ',') AS unidad_ids,
               GROUP_CONCAT(DISTINCT CONCAT(COALESCE(u.icono, ul.icono), ' ', COALESCE(u.titulo, ul.titulo)) ORDER BY COALESCE(u.orden, ul.orden) SEPARATOR ' · ') AS unidades_nombre,
               (
                 SELECT GROUP_CONCAT(c.nombre ORDER BY c.nombre SEPARATOR ', ')
                 FROM eq_curso_lecciones cl2
                 JOIN eq_cursos c ON c.id = cl2.curso_id
                 WHERE cl2.leccion_id = l.id AND cl2.activa = 1
               ) AS cursos_nombre
        FROM eq_lecciones l
        $courseJoin
        LEFT JOIN eq_leccion_unidades lu ON lu.leccion_id = l.id
        LEFT JOIN eq_unidades u ON u.id = lu.unidad_id
        LEFT JOIN eq_unidades ul ON ul.id = l.unidad_id
        $whereSql
        GROUP BY l.id
        ORDER BY COALESCE(MIN(u.orden), l.orden), l.orden, l.titulo
    ";
    $q = $pdo->prepare($sql);
    $q->execute($params);
    return $q->fetchAll();
}

function admin_leccion_checks_estaticos(array $leccion): array
{
    $archivo = basename((string)($leccion['archivo'] ?? ''));
    $ruta = __DIR__ . '/../../lecciones/' . $archivo;
    $xpMax = max(0, (int)($leccion['xp_max'] ?? 0));
    $pctAprobacion = max(1, min(100, (int)($leccion['pct_aprobacion'] ?? 90)));
    $checks = [];
    $add = function (string $level, string $title, string $detail) use (&$checks): void {
        $checks[] = ['level' => $level, 'title' => $title, 'detail' => $detail];
    };

    if ($archivo === '' || !is_file($ruta) || !is_readable($ruta)) {
        $add('fail', 'Archivo HTML disponible', 'No se pudo leer el archivo de la lección: ' . ($archivo ?: 'sin archivo'));
        return $checks;
    }

    $html = (string)file_get_contents($ruta);
    $clean = preg_replace('/<!--[\s\S]*?-->/u', '', $html) ?? $html;
    $completionDefs = preg_match_all('/function\s+(showCompletion|finishQuest)\s*\(|(?:window\.)?(showCompletion|finishQuest)\s*=/i', $clean);
    $completionCalls = preg_match_all('/\b(showCompletion|finishQuest)\s*\(/i', $clean);
    $hasState = preg_match('/(?:window\.)?state\s*=|const\s+state\s*=|let\s+state\s*=|var\s+state\s*=/i', $clean);
    $hasReadableScore = preg_match('/state\.(points|pts|score|puntaje|total)\b|\bptsN\d+\b/i', $clean);
    $stateIsWindowVisible = preg_match('/window\.state\s*=\s*state|window\.state\s*=\s*\{/i', $clean);
    $usesLexicalState = preg_match('/\b(?:const|let)\s+state\s*=/i', $clean);
    $scoreModel = admin_lesson_score_model($clean);
    $minPts = (int)ceil($xpMax * ($pctAprobacion / 100));

    $add(preg_match('/^<!doctype html>/i', trim($clean)) ? 'ok' : 'fail', 'Documento HTML completo', 'Debe empezar con <!DOCTYPE html>.');
    $add((preg_match('/<html[\s>]/i', $clean) && preg_match('/<\/html>/i', $clean)) ? 'ok' : 'fail', 'Estructura HTML válida', 'Debe incluir apertura y cierre de <html>.');
    $add(preg_match('/<script[\s>]/i', $clean) ? 'ok' : 'fail', 'Incluye JavaScript', 'La lección necesita JS para evaluar respuestas y finalizar.');
    $add($hasState ? 'ok' : 'fail', 'Declara estado de juego', 'Se espera un objeto state para que el contenedor lea el puntaje.');
    $add((!$usesLexicalState || $stateIsWindowVisible) ? 'ok' : 'warn', 'state visible para guardar', 'Si usa const/let state, debe hacer window.state = state para que la plataforma lea el puntaje.');
    $add($hasReadableScore ? 'ok' : 'fail', 'Puntaje compatible con guardado', 'Puede usar state.points, state.pts, score o campos ptsN1, ptsN2, etc.');
    $add($completionDefs > 0 ? 'ok' : 'fail', 'Tiene función de finalización', 'Debe definir showCompletion() o finishQuest().');
    $add($completionCalls > $completionDefs ? 'ok' : 'warn', 'Ejecuta la finalización', 'Debe llamar showCompletion() o finishQuest() cuando el alumno termina.');
    $add(!preg_match('/guardar_resultado\.php|api\/guardar_resultado|fetch\s*\(\s*[\'"][^\'"]*guardar/i', $clean) ? 'ok' : 'fail', 'No guarda por su cuenta', 'El guardado debe hacerlo leccion.php para no duplicar o romper progreso.');
    $add(!preg_match('/\b(fetch|XMLHttpRequest|sendBeacon|WebSocket)\s*\(/i', $clean) ? 'ok' : 'warn', 'Sin red propia', 'Las llamadas de red externas suelen romper la prueba o depender de internet.');
    $add(!preg_match('/<\?(?:php|=)?/i', $clean) ? 'ok' : 'fail', 'Sin PHP embebido', 'Las lecciones deben ser HTML/CSS/JS estático.');
    $add(!preg_match('/<iframe\b|<object\b|<embed\b/i', $clean) ? 'ok' : 'fail', 'Sin embebidos peligrosos', 'No se permiten iframe/object/embed dentro de lecciones.');
    $add($xpMax > 0 ? 'ok' : 'fail', 'XP máximo configurado', 'XP máximo actual: ' . $xpMax . '.');
    $add($xpMax >= $minPts ? 'ok' : 'fail', 'Aprobación posible', "Con puntaje máximo alcanza el mínimo de aprobación: $minPts/$xpMax.");
    if ($scoreModel['max_points'] > 0) {
        $platformMax = $xpMax > 0 ? min($scoreModel['max_points'], $xpMax) : $scoreModel['max_points'];
        $add(
            $platformMax >= $minPts ? 'ok' : 'fail',
            'Ciclo completo aprueba en plataforma',
            'Puntaje máximo detectable: ' . $scoreModel['max_points'] . '. La API guardaría hasta ' . $platformMax . ' de ' . $xpMax . '; mínimo requerido: ' . $minPts . '. Fuente: ' . $scoreModel['source'] . '.'
        );
    } else {
        $add('warn', 'Puntaje máximo no detectable', 'No se pudo calcular automáticamente el puntaje máximo del ciclo completo; probá manualmente esta lección.');
    }

    return $checks;
}

function admin_lesson_score_model(string $html): array
{
    $clean = preg_replace('/<!--[\s\S]*?-->/u', '', $html) ?? $html;
    $maxPoints = 0;
    $source = 'no detectado';

    if (preg_match('/\b(?:const|let|var)\s+MAX_POINTS\s*=\s*(\d+)/i', $clean, $m)) {
        $maxPoints = (int)$m[1];
        $source = 'MAX_POINTS';
    } elseif (preg_match('/\b(?:const|let|var)\s+total\s*=\s*(\d+)\s*;/i', $clean, $m)) {
        $maxPoints = (int)$m[1];
        $source = 'total fijo';
    } elseif (preg_match('/\b(?:state\.points|state\.pts|total|totalPts|score|targetScore|points)\s*\/\s*(\d+)\s*\)?\s*\*\s*100/i', $clean, $m)) {
        $maxPoints = (int)$m[1];
        $source = 'porcentaje de puntaje';
    } elseif (preg_match('/\bde\s+(200|400)\s+posibles\b/i', $clean, $m)) {
        $maxPoints = (int)$m[1];
        $source = 'texto de puntaje total';
    } elseif (preg_match('/\/\s*(200|400)\s*(?:pts|puntos)?\b/i', $clean, $m)) {
        $maxPoints = (int)$m[1];
        $source = 'marcador de puntaje total';
    }

    if ($maxPoints <= 0) {
        $parts = [];
        if (preg_match_all('/state\.ptsN\d+\}\s*\/\s*(\d+)/i', $clean, $matches)) {
            foreach ($matches[1] as $n) $parts[] = (int)$n;
        }
        if (!$parts && preg_match_all('/id=["\']rep-n\d+["\'][^>]*>.*?<\/[^>]+>\s*\/\s*(\d+)/is', $clean, $matches)) {
            foreach ($matches[1] as $n) $parts[] = (int)$n;
        }
        if (!$parts && preg_match_all('/id=["\']res-n\d+["\'][^>]*>\s*<\/[^>]+>\s*\/\s*(\d+)/is', $clean, $matches)) {
            foreach ($matches[1] as $n) $parts[] = (int)$n;
        }
        if ($parts) {
            $maxPoints = array_sum($parts);
            $source = 'sumatoria de reporte por nivel';
        }
    }

    if ($maxPoints <= 0) {
        $pointsByCategory = [];
        if (preg_match_all('/addPoints\s*\(\s*(\d+)\s*,\s*[\'"](ptsN\d+)[\'"]\s*\)/i', $clean, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $pointsByCategory[$match[2]] = max($pointsByCategory[$match[2]] ?? 0, (int)$match[1]);
            }
        }
        $questionCounts = [];
        if (preg_match_all('/\b(?:const|let|var)\s+q(\d+)\s*=\s*\[/i', $clean, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as $idx => $match) {
                $num = (int)$match[0];
                $start = strpos($clean, '[', $matches[0][$idx][1]);
                if ($start === false) continue;
                $end = admin_find_matching_bracket($clean, $start, '[', ']');
                if ($end === null) continue;
                $body = substr($clean, $start + 1, $end - $start - 1);
                $questionCounts['ptsN' . $num] = max(1, preg_match_all('/\{/', $body));
            }
        }
        foreach ($pointsByCategory as $cat => $pts) {
            $maxPoints += $pts * ($questionCounts[$cat] ?? 1);
        }
        if ($maxPoints > 0) {
            $source = 'preguntas por puntos';
        }
    }

    return ['max_points' => $maxPoints, 'source' => $source];
}

function admin_find_matching_bracket(string $text, int $start, string $open, string $close): ?int
{
    $depth = 0;
    $quote = null;
    $escape = false;
    $len = strlen($text);
    for ($i = $start; $i < $len; $i++) {
        $ch = $text[$i];
        if ($quote !== null) {
            if ($escape) {
                $escape = false;
            } elseif ($ch === '\\') {
                $escape = true;
            } elseif ($ch === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($ch === '"' || $ch === "'" || $ch === '`') {
            $quote = $ch;
            continue;
        }
        if ($ch === $open) {
            $depth++;
        } elseif ($ch === $close) {
            $depth--;
            if ($depth === 0) return $i;
        }
    }
    return null;
}

function admin_notas_secuencia_prueba(PDO $pdo, int $cursoId): array
{
    if ($cursoId <= 0) {
        return [];
    }
    try {
        $q = $pdo->prepare("
            SELECT l.id, l.titulo, l.obligatoria, l.orden,
                   COALESCE(lu.unidad_id, l.unidad_id, 0) AS unidad_id,
                   COALESCE(u.orden, 9999) AS unidad_orden,
                   u.titulo AS unidad_titulo
            FROM eq_curso_lecciones cl
            JOIN eq_lecciones l ON l.id = cl.leccion_id AND l.activa = 1
            LEFT JOIN (
                SELECT leccion_id, MIN(unidad_id) AS unidad_id
                FROM eq_leccion_unidades
                GROUP BY leccion_id
            ) lu ON lu.leccion_id = l.id
            LEFT JOIN eq_unidades u ON u.id = COALESCE(lu.unidad_id, l.unidad_id)
            WHERE cl.curso_id = ? AND cl.activa = 1
            ORDER BY unidad_orden, l.orden, l.id
        ");
        $q->execute([$cursoId]);
        $rows = $q->fetchAll();
    } catch (Throwable $e) {
        return [];
    }

    $notes = [];
    $count = count($rows);
    for ($i = 0; $i < $count; $i++) {
        $actual = $rows[$i];
        $next = $rows[$i + 1] ?? null;
        if ((int)($actual['obligatoria'] ?? 1) === 0) {
            $notes[(int)$actual['id']] = [
                'level' => 'ok',
                'title' => 'Optativa: no bloquea',
                'detail' => 'Esta lección no impide avanzar aunque no esté aprobada.'
            ];
        } elseif ($next && (int)$next['unidad_id'] === (int)$actual['unidad_id']) {
            $notes[(int)$actual['id']] = [
                'level' => 'ok',
                'title' => 'Desbloquea la siguiente lección',
                'detail' => 'Al aprobarla, la siguiente lección de la misma unidad queda habilitada.'
            ];
        } elseif ($next) {
            $notes[(int)$actual['id']] = [
                'level' => 'ok',
                'title' => 'Cierra paso de unidad',
                'detail' => 'Si las obligatorias de esta unidad están completas, la próxima unidad queda disponible; si el docente cierra la unidad, también libera el avance.'
            ];
        } else {
            $notes[(int)$actual['id']] = [
                'level' => 'ok',
                'title' => 'Última lección del curso',
                'detail' => 'No hay una lección posterior asignada en este curso.'
            ];
        }
    }
    return $notes;
}
