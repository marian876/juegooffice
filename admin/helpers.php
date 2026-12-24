<?php
function admin_rol_actual(): string
{
    // Sin rol conocido se asume el de menor privilegio.
    return $_SESSION['admin_rol'] ?? 'profesor';
}

function admin_es_administrador(): bool
{
    return admin_rol_actual() === 'administrador';
}

function admin_catalogo_permisos(): array
{
    return [
        'dashboard' => ['grupo' => 'General', 'label' => 'Dashboard'],
        'configuracion' => ['grupo' => 'General', 'label' => 'Configuración'],
        'cursos' => ['grupo' => 'Organización', 'label' => 'Cursos'],
        'temas' => ['grupo' => 'Organización', 'label' => 'Temas'],
        'unidades' => ['grupo' => 'Organización', 'label' => 'Unidades'],
        'lecciones' => ['grupo' => 'Organización', 'label' => 'Lecciones'],
        'plantillas' => ['grupo' => 'Organización', 'label' => 'Plantillas'],
        'alumnos' => ['grupo' => 'Usuarios', 'label' => 'Usuarios'],
        'pendientes' => ['grupo' => 'Usuarios', 'label' => 'Solicitudes'],
        'logros' => ['grupo' => 'Gamificación', 'label' => 'Logros'],
        'reportes' => ['grupo' => 'Reportes', 'label' => 'Reportes'],
        'plagio' => ['grupo' => 'Reportes', 'label' => 'Plagio'],
        'desbloqueos' => ['grupo' => 'Reportes', 'label' => 'Desbloqueos'],
    ];
}

function admin_permisos_por_defecto(string $rol): array
{
    $todos = array_keys(admin_catalogo_permisos());
    if ($rol === 'administrador') {
        return $todos;
    }
    return ['dashboard', 'configuracion', 'cursos', 'temas', 'unidades', 'lecciones', 'plantillas', 'alumnos', 'pendientes', 'logros', 'reportes'];
}

function admin_normalizar_permisos($raw, string $rol): array
{
    if ($rol === 'administrador') {
        return array_keys(admin_catalogo_permisos());
    }
    $permitidos = array_keys(admin_catalogo_permisos());
    $items = [];
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $items = $decoded;
        }
    } elseif (is_array($raw)) {
        $items = $raw;
    }
    $items = array_values(array_intersect($permitidos, array_filter(array_map('strval', $items))));
    return $items ?: admin_permisos_por_defecto($rol);
}

/**
 * Vuelve a leer rol y permisos del usuario del panel desde la BD en cada request,
 * para que quitarle permisos o el rol a un docente tenga efecto inmediato.
 * Devuelve false si la cuenta ya no existe, no está aprobada o dejó de ser docente/administrador.
 */
function admin_refrescar_sesion(PDO $pdo): bool
{
    if (empty($_SESSION['admin'])) {
        return false;
    }
    $adminId = (int)($_SESSION['admin_id'] ?? 0);
    if ($adminId <= 0) {
        return false;
    }
    $q = $pdo->prepare("SELECT nombre, rol, admin_permisos, aprobado FROM eq_alumnos WHERE id=?");
    $q->execute([$adminId]);
    $row = $q->fetch();
    if (!$row || empty($row['aprobado']) || !in_array($row['rol'] ?? '', ['profesor', 'administrador'], true)) {
        return false;
    }
    $_SESSION['admin_rol'] = $row['rol'];
    $_SESSION['admin_permisos'] = admin_normalizar_permisos($row['admin_permisos'] ?? null, $row['rol']);
    return true;
}

/** Para los endpoints sueltos del panel (reportes, exportaciones, detalle). Corta con 403 si no hay acceso. */
function admin_exigir_permiso(string $seccion): void
{
    if (!admin_refrescar_sesion(db()) || !admin_tiene_permiso($seccion)) {
        http_response_code(403);
        exit('Acceso denegado');
    }
}

function admin_tiene_permiso(string $seccion): bool
{
    if (admin_es_administrador()) {
        return true;
    }
    $permisos = $_SESSION['admin_permisos'] ?? admin_permisos_por_defecto(admin_rol_actual());
    return in_array($seccion, is_array($permisos) ? $permisos : [], true);
}

/**
 * Sección (permiso) que exige cada acción POST del panel.
 * '' = acción permitida a cualquier usuario del panel. null = acción desconocida (se rechaza).
 * Si agregás una acción nueva en actions.php, sumala acá o va a ser rechazada.
 */
function admin_seccion_de_accion(string $accion): ?string
{
    static $mapa = [
        'actualizar_perfil_admin'  => '',
        'nuevo_tema'               => 'temas',
        'editar_tema'              => 'temas',
        'eliminar_tema'            => 'temas',
        'nueva_unidad'             => 'unidades',
        'editar_unidad'            => 'unidades',
        'eliminar_unidad'          => 'unidades',
        'nuevo_curso'              => 'cursos',
        'editar_curso'             => 'cursos',
        'toggle_curso'             => 'cursos',
        'toggle_matriculacion'     => 'cursos',
        'eliminar_curso'           => 'cursos',
        'asignar_temas_curso'      => 'cursos',
        'guardar_unidades_curso'   => 'cursos',
        'guardar_lecciones_curso'  => 'cursos',
        'nueva_leccion'            => 'lecciones',
        'instalar_modulo_herramientas' => 'lecciones',
        'editar_meta'              => 'lecciones',
        'guardar_html'             => 'lecciones',
        'toggle_activa'            => 'lecciones',
        'eliminar_leccion'         => 'lecciones',
        'nuevo_logro'              => 'logros',
        'editar_logro'             => 'logros',
        'eliminar_logro'           => 'logros',
        'nuevo_periodo'            => 'reportes',
        'editar_periodo'           => 'reportes',
        'eliminar_periodo'         => 'reportes',
        'guardar_fondos_mapa'      => 'configuracion',
        'generar_clave_gapi'       => 'configuracion',
        'desbloquear_captura'      => 'desbloqueos',
        'aprobar_alumno'           => 'pendientes',
        'rechazar_alumno'          => 'pendientes',
        'crear_profesor'           => 'alumnos',
        'cambiar_rol'              => 'alumnos',
        'guardar_permisos_usuario' => 'alumnos',
        'editar_alumno'            => 'alumnos',
        'cambiar_pass'             => 'alumnos',
        'eliminar_alumno'          => 'alumnos',
    ];
    return $mapa[$accion] ?? null;
}

/** Acciones que modifican la cuenta indicada en $_POST['id']. */
function admin_acciones_sobre_usuario(): array
{
    return ['editar_alumno', 'cambiar_pass', 'eliminar_alumno', 'aprobar_alumno', 'rechazar_alumno', 'desbloquear_captura'];
}

/**
 * Un docente solo puede gestionar cuentas de alumnos.
 * Las cuentas de docentes y administradores solo las toca un administrador.
 */
function admin_puede_gestionar_usuario(PDO $pdo, int $usuarioId): bool
{
    if ($usuarioId <= 0) {
        return false;
    }
    if (admin_es_administrador()) {
        return true;
    }
    $q = $pdo->prepare("SELECT rol FROM eq_alumnos WHERE id=?");
    $q->execute([$usuarioId]);
    $rol = $q->fetchColumn();
    // false = la cuenta no existe (la acción no hará nada); null = fila vieja sin rol, se trata como alumno.
    return $rol === false || $rol === null || $rol === 'alumno';
}

function admin_rol_label(string $rol): string
{
    return $rol === 'administrador' ? 'Administrador' : ($rol === 'alumno' ? 'Alumno' : 'Docente');
}

function admin_redirect_url(string $sec, string $msg, string $tipo = 'ok', array $extra = []): string
{
    $params = array_merge(['sec' => $sec, 'msg' => $msg, 'tipo' => $tipo], $extra);
    return 'index.php?' . http_build_query($params);
}

function admin_lesson_html_require_admin(): ?string
{
    return admin_es_administrador() ? null : 'Solo un administrador puede crear o editar HTML ejecutable de lecciones.';
}

function admin_lesson_html_validate(string $html): array
{
    $html = trim($html);
    $errors = [];
    if ($html === '' || strlen($html) < 100) {
        $errors[] = 'El HTML está vacío o incompleto.';
    }
    if (strlen($html) > 900000) {
        $errors[] = 'El HTML supera el tamaño máximo permitido.';
    }
    if (!preg_match('/^\s*<!doctype html>/i', $html) || !preg_match('/<html[\s>]/i', $html) || !preg_match('/<\/html>\s*$/i', $html)) {
        $errors[] = 'Debe ser un documento HTML completo: <!DOCTYPE html> ... </html>.';
    }
    $blockedPatterns = [
        '/<\?(?:php|=)?/i' => 'No se permite código PHP.',
        // '/\b(?:src|href|action|formaction)\s*=\s*["\']\s*(?:https?:)?\/\//i' => 'No se permiten recursos o envíos externos.',
        '/\b(?:src|href|action|formaction)\s*=\s*["\']\s*(?:data|javascript):/i' => 'No se permiten URLs data: ni javascript:.',
        '/\b(?:fetch|XMLHttpRequest|sendBeacon|WebSocket)\s*\(/i' => 'No se permite comunicación directa de red desde la lección.',
        '/\b(?:localStorage|sessionStorage|indexedDB|cookie)\b/i' => 'No se permite usar almacenamiento del navegador ni cookies.',
        '/\b(?:top|opener|parent)\s*\.\s*location\b/i' => 'No se permite navegar ventanas externas.',
        '/<iframe\b|<object\b|<embed\b/i' => 'No se permiten iframes, object ni embed dentro de lecciones.',
        '/<meta[^>]+http-equiv\s*=\s*["\']?refresh/i' => 'No se permite redirección por meta refresh.',
    ];
    foreach ($blockedPatterns as $pattern => $message) {
        if (preg_match($pattern, $html)) {
            $errors[] = $message;
        }
    }
    if (preg_match('/guardar_resultado\.php|api\/guardar_resultado/i', $html)) {
        $errors[] = 'La lección no debe guardar directo; la plataforma guarda el resultado.';
    }
    if (!preg_match('/showCompletion|finishQuest|state\s*=|window\.state|state\.points|state\.pts/i', $html)) {
        $errors[] = 'No se detecta estructura compatible de finalización/puntaje.';
    }
    return ['ok' => !$errors, 'html' => $html, 'errors' => array_values(array_unique($errors))];
}

function admin_lesson_html_save(string $path, string $html): bool
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return false;
    }
    $tmp = tempnam($dir, '.eq_html_');
    if ($tmp === false) {
        return false;
    }
    $ok = file_put_contents($tmp, $html, LOCK_EX) !== false && rename($tmp, $path);
    if (!$ok && file_exists($tmp)) {
        @unlink($tmp);
    }
    if ($ok) {
        @chmod($path, 0644);
    }
    return $ok;
}

function admin_lesson_uploaded_html(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'No se pudo subir el archivo HTML.'];
    }
    $name = (string)($file['name'] ?? '');
    if (!preg_match('/\.html?$/i', $name)) {
        return ['ok' => false, 'error' => 'Solo se permiten archivos .html.'];
    }
    if ((int)($file['size'] ?? 0) > 900000) {
        return ['ok' => false, 'error' => 'El archivo HTML supera el tamaño máximo permitido.'];
    }
    $html = file_get_contents((string)$file['tmp_name']);
    if (!is_string($html)) {
        return ['ok' => false, 'error' => 'No se pudo leer el archivo HTML.'];
    }
    $validation = admin_lesson_html_validate($html);
    if (!$validation['ok']) {
        return ['ok' => false, 'error' => implode(' ', $validation['errors'])];
    }
    return ['ok' => true, 'html' => $validation['html']];
}

function admin_lesson_uploaded_xlsx(array $file, string $label): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Subí el archivo ' . $label . ' en formato .xlsx.'];
    }
    $name = (string)($file['name'] ?? '');
    if (!preg_match('/\.xlsx$/i', $name)) {
        return ['ok' => false, 'error' => 'El archivo ' . $label . ' debe ser .xlsx.'];
    }
    if ((int)($file['size'] ?? 0) > 8 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'El archivo ' . $label . ' supera 8 MB.'];
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'No se pudo leer el archivo ' . $label . '.'];
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        return ['ok' => false, 'error' => 'El archivo ' . $label . ' no parece ser un .xlsx válido.'];
    }
    $hasWorkbook = $zip->getFromName('xl/workbook.xml') !== false;
    $zip->close();
    if (!$hasWorkbook) {
        return ['ok' => false, 'error' => 'El archivo ' . $label . ' no contiene un libro Excel válido.'];
    }
    return ['ok' => true, 'path' => $tmp, 'name' => $name];
}

function admin_uploaded_map_background(array $file): array
{
    return saveMapBackgroundUpload($file);
}

// ── Módulo «Herramientas de Excel» ──────────────────────────
// Las lecciones se generan con tools/generar_modulo_herramientas.php. Cada archivo
// lecciones/herramientas_*.html trae en <meta name="eq-leccion"> dónde va (tema, unidad, orden, XP).

function admin_modulo_herramientas_lecciones(): array
{
    $lecciones = [];
    foreach (glob(dirname(__DIR__) . '/lecciones/herramientas_*.html') ?: [] as $ruta) {
        $inicio = (string) @file_get_contents($ruta, false, null, 0, 4096);
        if (!preg_match('/<meta name="eq-leccion" content="([^"]+)"/', $inicio, $m)) {
            continue;
        }
        $meta = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
        if (!is_array($meta) || ($meta['modulo'] ?? '') !== 'herramientas') {
            continue;
        }
        $meta['archivo'] = basename($ruta);
        $lecciones[] = $meta;
    }
    usort($lecciones, static fn($a, $b) => [(int)$a['unidad_orden'], (int)$a['orden']] <=> [(int)$b['unidad_orden'], (int)$b['orden']]);
    return $lecciones;
}

function admin_modulo_herramientas_estado(PDO $pdo): array
{
    $lecciones = admin_modulo_herramientas_lecciones();
    $instaladas = 0;
    if ($lecciones) {
        $marcas = implode(',', array_fill(0, count($lecciones), '?'));
        $q = $pdo->prepare("SELECT COUNT(*) FROM eq_lecciones WHERE archivo IN ($marcas)");
        $q->execute(array_column($lecciones, 'archivo'));
        $instaladas = (int) $q->fetchColumn();
    }
    return ['archivos' => count($lecciones), 'instaladas' => $instaladas, 'tema' => $lecciones[0]['tema'] ?? 'Herramientas de Excel'];
}

/**
 * Crea (o completa) el tema, sus unidades y sus lecciones, y los activa en los cursos elegidos.
 * Se puede ejecutar varias veces: lo que ya existe no se duplica ni se modifica.
 */
function admin_instalar_modulo_herramientas(PDO $pdo, array $cursoIds): array
{
    $lecciones = admin_modulo_herramientas_lecciones();
    if (!$lecciones) {
        throw new RuntimeException('No se encontraron los archivos lecciones/herramientas_*.html. Subilos al servidor primero.');
    }
    ensureCourseContentControls($pdo);
    ensureLessonTypeColumn($pdo);
    $cursoIds = array_values(array_unique(array_filter(array_map('intval', $cursoIds))));
    $res = ['tema_nuevo' => false, 'unidades_nuevas' => 0, 'lecciones_nuevas' => 0, 'lecciones_existentes' => 0, 'cursos' => 0];

    $pdo->beginTransaction();
    try {
        $primera = $lecciones[0];
        $q = $pdo->prepare("SELECT id, orden FROM eq_temas WHERE titulo=? ORDER BY id LIMIT 1");
        $q->execute([$primera['tema']]);
        $tema = $q->fetch();
        if ($tema) {
            $temaId = (int) $tema['id'];
            $temaOrden = (int) $tema['orden'];
        } else {
            $temaOrden = (int) $pdo->query("SELECT COALESCE(MAX(orden),0)+1 FROM eq_temas")->fetchColumn();
            $pdo->prepare("INSERT INTO eq_temas (titulo,descripcion,icono,color,orden) VALUES (?,?,?,?,?)")
                ->execute([$primera['tema'], $primera['tema_descripcion'], $primera['tema_icono'], $primera['tema_color'], $temaOrden]);
            $temaId = (int) $pdo->lastInsertId();
            $res['tema_nuevo'] = true;
        }

        $unidades = [];
        $buscarUnidad = $pdo->prepare("SELECT id FROM eq_unidades WHERE titulo=? AND tema_id=? ORDER BY id LIMIT 1");
        $crearUnidad = $pdo->prepare("INSERT INTO eq_unidades (titulo,descripcion,icono,orden,tema_id) VALUES (?,?,?,?,?)");
        $buscarLeccion = $pdo->prepare("SELECT id FROM eq_lecciones WHERE archivo=? ORDER BY id LIMIT 1");
        $crearLeccion = $pdo->prepare("
            INSERT INTO eq_lecciones (titulo,descripcion,tipo,icono,color,archivo,orden,xp_max,activa,unidad_id,obligatoria,pct_aprobacion)
            VALUES (?,?,'contenido',?,?,?,?,?,1,?,1,60)
        ");
        $vincularUnidad = $pdo->prepare("INSERT IGNORE INTO eq_leccion_unidades (leccion_id,unidad_id) VALUES (?,?)");
        $activarEnCurso = $pdo->prepare("
            INSERT INTO eq_curso_lecciones (curso_id,leccion_id,activa) VALUES (?,?,1)
            ON DUPLICATE KEY UPDATE activa=1
        ");
        $leccionIds = [];

        foreach ($lecciones as $l) {
            $clave = $l['unidad'];
            if (!isset($unidades[$clave])) {
                $buscarUnidad->execute([$l['unidad'], $temaId]);
                $uid = $buscarUnidad->fetchColumn();
                if (!$uid) {
                    $crearUnidad->execute([$l['unidad'], $l['unidad_descripcion'], $l['unidad_icono'], (int)$l['unidad_orden'], $temaId]);
                    $uid = $pdo->lastInsertId();
                    $res['unidades_nuevas']++;
                }
                $unidades[$clave] = (int) $uid;
            }
            $buscarLeccion->execute([$l['archivo']]);
            $lid = $buscarLeccion->fetchColumn();
            if ($lid) {
                $res['lecciones_existentes']++;
            } else {
                $crearLeccion->execute([$l['titulo'], $l['descripcion'], $l['icono'], $l['tema_color'], $l['archivo'], (int)$l['orden'], (int)$l['xp'], $unidades[$clave]]);
                $lid = $pdo->lastInsertId();
                $vincularUnidad->execute([(int)$lid, $unidades[$clave]]);
                $res['lecciones_nuevas']++;
            }
            $leccionIds[] = (int) $lid;
        }

        $cursoExiste = $pdo->prepare("SELECT 1 FROM eq_cursos WHERE id=?");
        $cursoTieneTemas = $pdo->prepare("SELECT COUNT(*) FROM eq_curso_temas WHERE curso_id=?");
        $activarTema = $pdo->prepare("
            INSERT INTO eq_curso_temas (curso_id, tema_id, orden, activa) VALUES (?,?,?,1)
            ON DUPLICATE KEY UPDATE activa=1
        ");
        foreach ($cursoIds as $cid) {
            $cursoExiste->execute([$cid]);
            if (!$cursoExiste->fetchColumn()) {
                continue;
            }
            foreach ($leccionIds as $lid) {
                $activarEnCurso->execute([$cid, $lid]);
            }
            // Solo si el curso ya organiza su mapa por temas; si no, las lecciones aparecen igual.
            $cursoTieneTemas->execute([$cid]);
            if ((int) $cursoTieneTemas->fetchColumn() > 0) {
                $activarTema->execute([$cid, $temaId, $temaOrden]);
            }
            $res['cursos']++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $res;
}
