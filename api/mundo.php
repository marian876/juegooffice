<?php
// Estado de temas, unidades y lecciones de un alumno.
// Lo usan el mapa clásico (index.php) y la Ciudad 3D, para que los bloqueos
// salgan siempre del mismo cálculo.

/** Unidades visibles de un tema para el curso del alumno (tema 0: todas). */
function mundo_unidades(PDO $pdo, array $alumno, int $temaId): array
{
    $cursoId = (int)($alumno['curso_id'] ?? 0);
    $alumnoId = (int)($alumno['id'] ?? 0);
    $filtroTema = $temaId ? 'AND u.tema_id=?' : '';
    $q = $pdo->prepare("
        SELECT u.*, COALESCE(cu.activa,1) AS curso_unidad_activa, COALESCE(cu.cerrada,0) AS curso_unidad_cerrada
        FROM eq_unidades u
        LEFT JOIN eq_curso_unidades cu ON cu.unidad_id=u.id AND cu.curso_id=?
        WHERE u.activa=1 $filtroTema AND (
          COALESCE(cu.activa,1)=1 OR EXISTS (
            SELECT 1 FROM eq_progreso p
            JOIN eq_lecciones l ON l.id=p.leccion_id
            WHERE p.alumno_id=? AND l.unidad_id=u.id
          )
        )
        ORDER BY u.orden
    ");
    $q->execute($temaId ? [$cursoId, $temaId, $alumnoId] : [$cursoId, $alumnoId]);
    return $q->fetchAll();
}

/** Lecciones activas del curso dentro de un tema, con el progreso del alumno. */
function mundo_lecciones(PDO $pdo, array $alumno, int $temaId): array
{
    $cursoId = (int)($alumno['curso_id'] ?? 0);
    $alumnoId = (int)($alumno['id'] ?? 0);
    $q = $pdo->prepare("
        SELECT l.*, l.obligatoria, l.pct_aprobacion,
               LEAST(p.pts, l.xp_max) AS pts,
               LEAST(p.xp_ganado, l.xp_max) AS xp_ganado,
               p.completado, p.intentos
        FROM eq_lecciones l
        INNER JOIN eq_curso_lecciones cl ON cl.leccion_id=l.id AND cl.curso_id=? AND cl.activa=1
        LEFT JOIN eq_progreso p ON p.leccion_id=l.id AND p.alumno_id=?
        WHERE l.activa=1 AND (l.unidad_id IS NULL OR l.unidad_id IN (
            SELECT u.id FROM eq_unidades u
            LEFT JOIN eq_curso_unidades cu ON cu.unidad_id=u.id AND cu.curso_id=?
            WHERE u.tema_id=? AND u.activa=1 AND (
                COALESCE(cu.activa,1)=1 OR EXISTS (
                    SELECT 1 FROM eq_progreso pp
                    JOIN eq_lecciones ll ON ll.id=pp.leccion_id
                    WHERE pp.alumno_id=? AND ll.unidad_id=u.id
                )
            )
        ))
        ORDER BY l.unidad_id, l.orden
    ");
    $q->execute([$cursoId, $alumnoId, $cursoId, $temaId, $alumnoId]);
    return $q->fetchAll();
}

/** Todas las lecciones del curso (cursos sin temas configurados). */
function mundo_lecciones_todas(PDO $pdo, array $alumno): array
{
    $q = $pdo->prepare("
        SELECT l.*, l.obligatoria, l.pct_aprobacion,
               LEAST(p.pts, l.xp_max) AS pts,
               LEAST(p.xp_ganado, l.xp_max) AS xp_ganado,
               p.completado, p.intentos
        FROM eq_lecciones l
        INNER JOIN eq_curso_lecciones cl ON cl.leccion_id=l.id AND cl.curso_id=? AND cl.activa=1
        LEFT JOIN eq_progreso p ON p.leccion_id=l.id AND p.alumno_id=?
        WHERE l.activa=1 ORDER BY l.unidad_id, l.orden
    ");
    $q->execute([(int)($alumno['curso_id'] ?? 0), (int)($alumno['id'] ?? 0)]);
    return $q->fetchAll();
}

function mundo_unidad_completa(array $lecs): bool
{
    if (empty($lecs)) return false;
    foreach ($lecs as $l) {
        if (!($l['obligatoria'] ?? 1)) continue; // optativas no cuentan
        $pct    = ($l['xp_max'] > 0) ? (($l['pts'] ?? 0) / $l['xp_max']) : 0;
        $pctMin = ($l['pct_aprobacion'] ?? 90) / 100;
        if (!($l['completado'] ?? false) || $pct < $pctMin) return false;
    }
    return true;
}

/** ¿Se aprobó la lección lo suficiente como para abrir la siguiente? */
function mundo_abre_siguiente(array $prev): bool
{
    if (!($prev['obligatoria'] ?? 1)) return true;
    $pct    = ((int)$prev['xp_max'] > 0) ? (($prev['pts'] ?? 0) / $prev['xp_max']) : 0;
    $pctMin = ($prev['pct_aprobacion'] ?? 90) / 100;
    return ($prev['completado'] ?? false) && $pct >= $pctMin;
}

/** Datos de una lección ya calculados (puntos, estrellas, bloqueo). */
function mundo_leccion(array $lec, bool $bloqueada): array
{
    $pts   = (int)($lec['pts'] ?? 0);
    $xpMax = (int)$lec['xp_max'];
    $pct   = $xpMax > 0 ? ($pts / $xpMax) : 0;
    $completado = ($lec['completado'] ?? false) && $pct >= 0.9;
    return [
        'lec' => $lec,
        'pts' => $pts,
        'xp' => $xpMax,
        'completado' => $completado,
        'estrellas' => $completado ? ($pct >= .95 ? 3 : ($pct >= .92 ? 2 : 1)) : 0,
        'bloqueada' => $bloqueada,
    ];
}

/**
 * Calcula unidades y lecciones de un tema con sus estados.
 * Con unidades: desbloqueo secuencial de unidades y de lecciones dentro de cada unidad.
 * Sin unidades («plano»): todas las lecciones en fila.
 */
function mundo_calcular(array $unidades, array $lecciones, bool $temaTrabajable, bool $modoPrueba): array
{
    $porUnidad = [];
    foreach ($lecciones as $lec) {
        $porUnidad[$lec['unidad_id'] ?? 0][] = $lec;
    }

    if (empty($unidades)) {
        $items = [];
        foreach ($lecciones as $i => $lec) {
            $bloq = !$modoPrueba && $i > 0 && !mundo_abre_siguiente($lecciones[$i - 1]);
            $items[] = mundo_leccion($lec, $bloq);
        }
        return ['plano' => true, 'unidades' => $items ? [[
            'unidad' => ['id' => 0, 'titulo' => 'Lecciones', 'icono' => '📚', 'descripcion' => ''],
            'desbloqueada' => true, 'completa' => false, 'activa' => true, 'cerrada' => false,
            'completadas' => count(array_filter($items, fn($x) => $x['completado'])),
            'lecciones' => $items,
        ]] : []];
    }

    $salida = [];
    $anterior = null;
    $lecsAnterior = [];
    foreach ($unidades as $unidad) {
        $lecsU = $porUnidad[$unidad['id']] ?? [];
        if (empty($lecsU)) continue;

        if ($modoPrueba) {
            $desbloq = true;
        } elseif (!$temaTrabajable) {
            $desbloq = false;
        } else {
            $desbloq = $anterior === null
                || mundo_unidad_completa($lecsAnterior)
                || !empty($anterior['curso_unidad_cerrada']);
        }
        $activa  = (int)($unidad['curso_unidad_activa'] ?? 1) === 1;
        $cerrada = !empty($unidad['curso_unidad_cerrada']);
        if (!$activa) $desbloq = false;

        $items = [];
        foreach ($lecsU as $j => $lec) {
            $pts   = (int)($lec['pts'] ?? 0);
            $xpMax = (int)$lec['xp_max'];
            $completado = ($lec['completado'] ?? false) && ($xpMax > 0 ? $pts / $xpMax : 0) >= 0.9;
            if ($modoPrueba) {
                $bloq = false;
            } elseif (!$activa || !$desbloq || !$temaTrabajable || ($cerrada && !$completado)) {
                $bloq = true;
            } else {
                // Solo bloquea si la lección anterior es obligatoria y no está aprobada
                $bloq = $j > 0 && !mundo_abre_siguiente($lecsU[$j - 1]);
            }
            $items[] = mundo_leccion($lec, $bloq);
        }

        $salida[] = [
            'unidad' => $unidad,
            'desbloqueada' => $desbloq,
            'completa' => mundo_unidad_completa($lecsU),
            'activa' => $activa,
            'cerrada' => $cerrada,
            'completadas' => count(array_filter($items, fn($x) => $x['completado'])),
            'lecciones' => $items,
        ];
        $anterior = $unidad;
        $lecsAnterior = $lecsU;
    }
    return ['plano' => false, 'unidades' => $salida];
}

/** Versión compacta para el JavaScript de la Ciudad 3D. */
function mundo_para_js(array $calc): array
{
    $unidades = [];
    foreach ($calc['unidades'] as $u) {
        $estado = !$u['activa'] ? 'inactiva'
            : (!$u['desbloqueada'] ? 'bloqueada'
            : ($u['completa'] ? 'completa'
            : ($u['cerrada'] ? 'cerrada' : 'activa')));
        $lecs = [];
        foreach ($u['lecciones'] as $x) {
            $lecs[] = [
                'id' => (int)$x['lec']['id'],
                'titulo' => (string)$x['lec']['titulo'],
                'icono' => (string)($x['lec']['icono'] ?? '💻'),
                'xp' => $x['xp'],
                'pts' => $x['pts'],
                'estrellas' => $x['estrellas'],
                'estado' => $x['bloqueada'] ? 'bloqueada' : ($x['completado'] ? 'completa' : 'disponible'),
            ];
        }
        $unidades[] = [
            'id' => (int)$u['unidad']['id'],
            'titulo' => (string)$u['unidad']['titulo'],
            'icono' => (string)($u['unidad']['icono'] ?? '📦'),
            'estado' => $estado,
            'lecciones' => $lecs,
        ];
    }
    return $unidades;
}

/**
 * Todos los temas del alumno, cada uno con sus unidades y lecciones calculadas:
 * son los edificios de la ciudad.
 */
function mundo_ciudad(PDO $pdo, array $alumno, array $temasAlumno, bool $cursoTieneTemas, bool $modoPrueba): array
{
    $temas = [];
    if (empty($temasAlumno)) {
        if ($cursoTieneTemas) return [];
        $calc = mundo_calcular([], mundo_lecciones_todas($pdo, $alumno), true, $modoPrueba);
        $temasAlumno = [['id' => 0, 'titulo' => 'Lecciones', 'icono' => '📚', 'color' => '#217346', 'curso_tema_activo' => 1, '_calc' => $calc]];
    }
    foreach ($temasAlumno as $t) {
        $tid = (int)$t['id'];
        $trabajable = (int)($t['curso_tema_activo'] ?? 1) === 1;
        $calc = $t['_calc'] ?? mundo_calcular(
            mundo_unidades($pdo, $alumno, $tid),
            mundo_lecciones($pdo, $alumno, $tid),
            $trabajable,
            $modoPrueba
        );
        $unidades = mundo_para_js($calc);
        $total = 0; $hechas = 0;
        foreach ($unidades as $u) {
            foreach ($u['lecciones'] as $l) { $total++; if ($l['estado'] === 'completa') $hechas++; }
        }
        $temas[] = [
            'id' => $tid,
            'titulo' => (string)$t['titulo'],
            'icono' => (string)($t['icono'] ?? '📘'),
            'color' => (string)($t['color'] ?? ''),
            'abierto' => $trabajable || $modoPrueba,
            'total' => $total,
            'hechas' => $hechas,
            'unidades' => $unidades,
        ];
    }
    return $temas;
}
