<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_valid()) {
        $sec = $_POST['_sec'] ?? $redirectSec;
        $extra = isset($_POST['_uv']) ? ['uv' => $_POST['_uv']] : [];
        header("Location: " . admin_redirect_url($sec, 'Token CSRF inválido. Recargá la página y volvé a guardar.', 'warn', $extra));
        exit;
    } else {
        $msg = '';
        $msgTipo = 'ok';
        $accion = $_POST['accion'] ?? '';
        // El permiso se decide por la ACCIÓN, nunca por el `_sec` que manda el navegador.
        // Un POST sin `accion` (p. ej. el formulario de login del panel) no ejecuta nada acá.
        $seccionAccion = $accion === '' ? '' : admin_seccion_de_accion($accion);
        if ($seccionAccion === null) {
            header("Location: " . admin_redirect_url('dashboard', '⚠️ Acción desconocida.', 'warn'));
            exit;
        }
        if ($seccionAccion !== '' && !admin_tiene_permiso($seccionAccion)) {
            header("Location: " . admin_redirect_url('dashboard', '⚠️ No tenés permiso para esa acción.', 'warn'));
            exit;
        }
        // Acciones sobre una cuenta concreta: solo un administrador puede tocar cuentas de docentes o administradores.
        if (in_array($accion, admin_acciones_sobre_usuario(), true)
            && !admin_puede_gestionar_usuario($pdo, intval($_POST['id'] ?? 0))) {
            header("Location: " . admin_redirect_url('alumnos', '⚠️ Solo un administrador puede modificar cuentas de docentes o administradores.', 'warn'));
            exit;
        }

        // ── Temas ──
        if ($accion === 'nuevo_tema') {
        $titulo = trim($_POST['titulo'] ?? '');
        $desc   = trim($_POST['descripcion'] ?? '');
        $icono  = trim($_POST['icono'] ?? '📘');
        $color  = trim($_POST['color'] ?? '#448aff');
        $orden  = intval($_POST['orden'] ?? 1);
        if ($titulo) {
            $pdo->prepare("INSERT INTO eq_temas (titulo,descripcion,icono,color,orden) VALUES (?,?,?,?,?)")
                ->execute([$titulo,$desc,$icono,$color,$orden]);
            $msg = '✅ Tema creado.';
        } else { $msg = '⚠️ El título es obligatorio.'; $msgTipo='warn'; }
    }
    if ($accion === 'editar_tema') {
        $id     = intval($_POST['id']);
        $titulo = trim($_POST['titulo'] ?? '');
        $desc   = trim($_POST['descripcion'] ?? '');
        $icono  = trim($_POST['icono'] ?? '📘');
        $color  = trim($_POST['color'] ?? '#448aff');
        $orden  = intval($_POST['orden'] ?? 1);
        $activo = isset($_POST['activo']) ? 1 : 0;
        $pdo->prepare("UPDATE eq_temas SET titulo=?,descripcion=?,icono=?,color=?,orden=?,activo=? WHERE id=?")
            ->execute([$titulo,$desc,$icono,$color,$orden,$activo,$id]);
        $msg = '✅ Tema actualizado.';
    }
    if ($accion === 'eliminar_tema') {
        $id = intval($_POST['id']);
        $n = (int)$pdo->query("SELECT COUNT(*) FROM eq_unidades WHERE tema_id=$id")->fetchColumn();
        if ($n > 0) {
            $msg = '⚠️ No podés eliminar un tema que tiene unidades asignadas.'; $msgTipo='warn';
        } else {
            $pdo->prepare("DELETE FROM eq_curso_temas WHERE tema_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM eq_temas WHERE id=?")->execute([$id]);
            $msg = '🗑️ Tema eliminado.';
        }
    }
    if ($accion === 'asignar_temas_curso') {
        $curso_id = intval($_POST['curso_id']);
        ensureCourseContentControls($pdo);
        $temas_sel = array_map('intval', $_POST['temas_sel'] ?? []);
        $todosTemas = $pdo->query("SELECT id, orden FROM eq_temas ORDER BY orden")->fetchAll();
        foreach ($todosTemas as $i => $temaRow) {
            $tid = (int)$temaRow['id'];
            $activa = in_array($tid, $temas_sel, true) ? 1 : 0;
            $ordenTema = (int)($temaRow['orden'] ?? ($i + 1));
            $pdo->prepare("
                INSERT INTO eq_curso_temas (curso_id, tema_id, orden, activa) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE orden=VALUES(orden), activa=VALUES(activa)
            ")->execute([$curso_id, $tid, $ordenTema, $activa]);
        }
        $msg = '✅ Temas del curso actualizados.';
    }

    if ($accion === 'guardar_unidades_curso') {
        $curso_id = intval($_POST['curso_id'] ?? 0);
        ensureCourseContentControls($pdo);
        $unidadesActivas = array_map('intval', $_POST['unidades_activas'] ?? []);
        $unidadesCerradas = array_map('intval', $_POST['unidades_cerradas'] ?? []);
        $rows = $pdo->query("SELECT id FROM eq_unidades")->fetchAll();
        foreach ($rows as $row) {
            $uid = (int)$row['id'];
            $activa = in_array($uid, $unidadesActivas, true) ? 1 : 0;
            $cerrada = in_array($uid, $unidadesCerradas, true) ? 1 : 0;
            if (!$activa) $cerrada = 0;
            $pdo->prepare("
                INSERT INTO eq_curso_unidades (curso_id, unidad_id, activa, cerrada) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE activa=VALUES(activa), cerrada=VALUES(cerrada)
            ")->execute([$curso_id, $uid, $activa, $cerrada]);
        }
        $msg = '✅ Unidades del curso actualizadas.';
    }

    // ── Períodos ──
    if ($accion === 'nuevo_periodo') {
        $nombre = trim($_POST['nombre'] ?? '');
        $desde  = $_POST['fecha_desde'] ?? '';
        $hasta  = $_POST['fecha_hasta'] ?? '';
        if ($nombre && $desde && $hasta) {
            $pdo->prepare("INSERT INTO eq_periodos (nombre,fecha_desde,fecha_hasta) VALUES (?,?,?)")
                ->execute([$nombre, $desde, $hasta]);
            $msg = '✅ Período creado.';
        } else { $msg = '⚠️ Completá todos los campos.'; $msgTipo='warn'; }
    }
    if ($accion === 'editar_periodo') {
        $id     = intval($_POST['id']);
        $nombre = trim($_POST['nombre'] ?? '');
        $desde  = $_POST['fecha_desde'] ?? '';
        $hasta  = $_POST['fecha_hasta'] ?? '';
        if ($nombre && $desde && $hasta) {
            $pdo->prepare("UPDATE eq_periodos SET nombre=?,fecha_desde=?,fecha_hasta=? WHERE id=?")
                ->execute([$nombre,$desde,$hasta,$id]);
            $msg = '✅ Período actualizado.';
        }
    }
    if ($accion === 'eliminar_periodo') {
        $pdo->prepare("DELETE FROM eq_periodos WHERE id=?")->execute([intval($_POST['id'])]);
        $msg = '🗑️ Período eliminado.';
    }

    // ── Unidades ──
    if ($accion === 'nueva_unidad') {
        $titulo = trim($_POST['titulo'] ?? '');
        $desc   = trim($_POST['descripcion'] ?? '');
        $icono  = trim($_POST['icono'] ?? '📦');
        $orden  = intval($_POST['orden'] ?? 99);
        if ($titulo) {
            $tema_id_nu = intval($_POST['tema_id'] ?? 0) ?: null;
            $pdo->prepare("INSERT INTO eq_unidades (titulo,descripcion,icono,orden,tema_id) VALUES (?,?,?,?,?)")
                ->execute([$titulo, $desc, $icono, $orden, $tema_id_nu]);
            $msg = '✅ Unidad creada correctamente.';
        } else { $msg = '⚠️ El título es obligatorio.'; $msgTipo = 'warn'; }
    }
    if ($accion === 'editar_unidad') {
        $id = intval($_POST['id']);
        $tema_id_u = intval($_POST['tema_id'] ?? 0) ?: null;
        $pdo->prepare("UPDATE eq_unidades SET titulo=?,descripcion=?,icono=?,orden=?,activa=?,tema_id=? WHERE id=?")
            ->execute([trim($_POST['titulo']),trim($_POST['descripcion']),trim($_POST['icono']),intval($_POST['orden']),isset($_POST['activa'])?1:0,$tema_id_u,$id]);
        $msg = '✅ Unidad actualizada.';
    }
    if ($accion === 'eliminar_unidad') {
        $id = intval($_POST['id']);
        $pdo->prepare("UPDATE eq_lecciones SET unidad_id=NULL WHERE unidad_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM eq_unidades WHERE id=?")->execute([$id]);
        $msg = '🗑️ Unidad eliminada. Las lecciones quedaron sin unidad.';
    }

    // ── Cursos ──
    if ($accion === 'nuevo_curso') {
        $nombre       = trim($_POST['nombre'] ?? '');
        $matriculacion = isset($_POST['matriculacion']) ? 1 : 0;
        $fondoMapa = normalizeMapBackground($_POST['fondo_mapa'] ?? '');
        $permitirFondoAlumno = isset($_POST['permitir_fondo_alumno']) ? 1 : 0;
        $politicaCapturas = $_POST['politica_capturas'] ?? 'registrar';
        if (!in_array($politicaCapturas, ['bloquear','registrar','permitir'], true)) $politicaCapturas = 'registrar';
        $politicaPestanas = $_POST['politica_pestanas'] ?? 'mensaje';
        if (!in_array($politicaPestanas, ['permitir','mensaje','bloquear','ocultar'], true)) $politicaPestanas = 'mensaje';
        if ($nombre) {
            $pdo->prepare("INSERT INTO eq_cursos (nombre, matriculacion, politica_capturas, politica_pestanas, fondo_mapa, permitir_fondo_alumno) VALUES (?,?,?,?,?,?)")
                ->execute([$nombre, $matriculacion, $politicaCapturas, $politicaPestanas, $fondoMapa, $permitirFondoAlumno]);
            // Asignar todas las lecciones activas al nuevo curso por defecto
            $nuevoCursoId = $pdo->lastInsertId();
            ensureCourseContentControls($pdo);
            $temasCursoNuevo = $pdo->query("SELECT id, orden FROM eq_temas WHERE activo=1 ORDER BY orden")->fetchAll();
            foreach ($temasCursoNuevo as $t) {
                $pdo->prepare("INSERT IGNORE INTO eq_curso_temas (curso_id,tema_id,orden,activa) VALUES (?,?,?,1)")
                    ->execute([$nuevoCursoId, (int)$t['id'], (int)($t['orden'] ?? 1)]);
            }
            $unidadesCursoNuevo = $pdo->query("SELECT id FROM eq_unidades WHERE activa=1")->fetchAll();
            foreach ($unidadesCursoNuevo as $u) {
                $pdo->prepare("INSERT IGNORE INTO eq_curso_unidades (curso_id,unidad_id,activa,cerrada) VALUES (?,?,1,0)")
                    ->execute([$nuevoCursoId, (int)$u['id']]);
            }
            $lecs = $pdo->query("SELECT id FROM eq_lecciones WHERE activa=1")->fetchAll();
            foreach ($lecs as $l) {
                $pdo->prepare("INSERT IGNORE INTO eq_curso_lecciones (curso_id,leccion_id) VALUES (?,?)")->execute([$nuevoCursoId,$l['id']]);
            }
            $msg = '✅ Curso agregado. Se asignaron todas las lecciones activas por defecto.';
        } else { $msg='⚠️ Ingresá el nombre del curso.'; $msgTipo='warn'; }
    }
    if ($accion === 'editar_curso') {
        $nombre = trim($_POST['nombre'] ?? '');
        $fondoMapa = normalizeMapBackground($_POST['fondo_mapa'] ?? '');
        $permitirFondoAlumno = isset($_POST['permitir_fondo_alumno']) ? 1 : 0;
        $politicaCapturas = $_POST['politica_capturas'] ?? 'registrar';
        if (!in_array($politicaCapturas, ['bloquear','registrar','permitir'], true)) $politicaCapturas = 'registrar';
        $politicaPestanas = $_POST['politica_pestanas'] ?? 'mensaje';
        if (!in_array($politicaPestanas, ['permitir','mensaje','bloquear','ocultar'], true)) $politicaPestanas = 'mensaje';
        if ($nombre) {
            $cursoIdEdit = intval($_POST['id']);
            $pdo->prepare("UPDATE eq_cursos SET nombre=?, politica_capturas=?, politica_pestanas=?, fondo_mapa=?, permitir_fondo_alumno=? WHERE id=?")
                ->execute([$nombre,$politicaCapturas,$politicaPestanas,$fondoMapa,$permitirFondoAlumno,$cursoIdEdit]);
            if (!$permitirFondoAlumno) {
                $pdo->prepare("UPDATE eq_alumnos SET fondo_mapa=NULL WHERE curso_id=?")->execute([$cursoIdEdit]);
            }
            $msg='✅ Curso actualizado.';
        }
    }
    if ($accion === 'toggle_curso') {
        $pdo->prepare("UPDATE eq_cursos SET activo=1-activo WHERE id=?")->execute([intval($_POST['id'])]);
    }
    if ($accion === 'toggle_matriculacion') {
        $pdo->prepare("UPDATE eq_cursos SET matriculacion=1-matriculacion WHERE id=?")->execute([intval($_POST['id'])]);
    }
    if ($accion === 'eliminar_curso') {
        $id = intval($_POST['id']);
        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM eq_curso_lecciones WHERE curso_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM eq_curso_temas WHERE curso_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM eq_curso_unidades WHERE curso_id=?")->execute([$id]);
            // Los alumnos del curso quedan sin curso (antes quedaban apuntando a un curso inexistente).
            $pdo->prepare("UPDATE eq_alumnos SET curso_id=NULL WHERE curso_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM eq_cursos WHERE id=?")->execute([$id]);
            $pdo->commit();
            $msg='🗑️ Curso eliminado. Sus alumnos quedaron sin curso asignado.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[ExcelQuest][eliminar_curso] ' . $e->getMessage());
            $msg='❌ No se pudo eliminar el curso.'; $msgTipo='warn';
        }
    }

    if ($accion === 'desbloquear_captura') {
        $id = intval($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE eq_alumnos SET captura_bloqueado=0, captura_bloqueado_fecha=NULL, captura_bloqueado_motivo=NULL WHERE id=?")->execute([$id]);
        $msg = '✅ Alumno desbloqueado.';
    }

    // ── Lecciones del curso (guardar asignaciones) ──
    if ($accion === 'guardar_lecciones_curso') {
        $curso_id   = intval($_POST['curso_id'] ?? 0);
        $seleccionadas = array_map('intval', $_POST['lecciones'] ?? []);
        // Borrar todas las asignaciones actuales del curso
        $pdo->prepare("DELETE FROM eq_curso_lecciones WHERE curso_id=?")->execute([$curso_id]);
        // Insertar las seleccionadas
        foreach ($seleccionadas as $lid) {
            $pdo->prepare("INSERT INTO eq_curso_lecciones (curso_id,leccion_id,activa) VALUES (?,?,1)")->execute([$curso_id,$lid]);
        }
        $msg = '✅ Lecciones del curso actualizadas correctamente.';
    }

    // ── Lecciones ──
    if ($accion === 'instalar_modulo_herramientas') {
        if (!admin_es_administrador()) {
            $msg = '⚠️ Solo un administrador puede instalar módulos de lecciones.'; $msgTipo = 'warn';
        } else {
            try {
                $r = admin_instalar_modulo_herramientas($pdo, (array)($_POST['cursos_modulo'] ?? []));
                $msg = '✅ Módulo Herramientas de Excel: '
                    . ($r['tema_nuevo'] ? 'tema creado, ' : '')
                    . $r['unidades_nuevas'] . ' unidades nuevas, '
                    . $r['lecciones_nuevas'] . ' lecciones nuevas'
                    . ($r['lecciones_existentes'] ? ' (' . $r['lecciones_existentes'] . ' ya estaban)' : '')
                    . ', activado en ' . $r['cursos'] . ' curso(s).';
            } catch (Throwable $e) {
                error_log('[ExcelQuest][modulo_herramientas] ' . $e->getMessage());
                $msg = '⚠️ No se pudo instalar el módulo: ' . ($e instanceof RuntimeException ? $e->getMessage() : 'error de base de datos.');
                $msgTipo = 'warn';
            }
        }
    }
    if ($accion === 'nueva_leccion') {
        $titulo=trim($_POST['titulo']??''); $desc=trim($_POST['descripcion']??'');
        $icono=trim($_POST['icono']??'📗'); $color=trim($_POST['color']??'#217346');
        $xp_max=intval($_POST['xp_max']??100); $orden=intval($_POST['orden']??99); $activa=isset($_POST['activa'])?1:0;
        $tipo = ($_POST['tipo'] ?? 'contenido') === 'evaluacion' ? 'evaluacion' : 'contenido';
        $archivo='';
        $htmlPegado = trim($_POST['html_pegado'] ?? '');

        if ($errHtml = admin_lesson_html_require_admin()) {
            $msg = '⚠️ ' . $errHtml; $msgTipo = 'warn';
        }
        elseif ($tipo === 'evaluacion') {
            $originalUpload = admin_lesson_uploaded_xlsx($_FILES['archivo_original'] ?? [], 'original');
            $modeloUpload = admin_lesson_uploaded_xlsx($_FILES['archivo_modelo'] ?? [], 'modelo');
            if (!$titulo) {
                $msg = '⚠️ Completá el título de la evaluación.'; $msgTipo = 'warn';
            } elseif (!$originalUpload['ok']) {
                $msg = '⚠️ ' . $originalUpload['error']; $msgTipo = 'warn';
            } elseif (!$modeloUpload['ok']) {
                $msg = '⚠️ ' . $modeloUpload['error']; $msgTipo = 'warn';
            } else {
                try {
                    require_once __DIR__ . '/../tools/generar_leccion_excel.php';
                    $base = slugify($titulo);
                    $result = generar_leccion_excel(
                        $titulo,
                        $originalUpload['path'],
                        $modeloUpload['path'],
                        'lecciones/' . $base . '.html',
                        $xp_max
                    );
                    $validation = admin_lesson_html_validate((string)file_get_contents($result['html_path']));
                    if (!$validation['ok']) {
                        @unlink($result['html_path']);
                        $msg='⚠️ Evaluación generada inválida: '.implode(' ', $validation['errors']); $msgTipo='warn';
                    } else {
                        $archivo = $result['html_file'];
                    }
                } catch (Throwable $e) {
                    $msg = '⚠️ No se pudo generar la evaluación: ' . $e->getMessage(); $msgTipo = 'warn';
                }
            }
        }
        // Opción 1: archivo subido
        elseif (isset($_FILES['archivo']) && $_FILES['archivo']['error']===0) {
            $carpeta = __DIR__.'/../lecciones/';
            if (!is_dir($carpeta)) mkdir($carpeta, 0755, true);
            $n=preg_replace('/[^a-z0-9_\-]/','_',strtolower(pathinfo($_FILES['archivo']['name'],PATHINFO_FILENAME))).'.html';
            $dest=$carpeta.$n;
            $uploaded = admin_lesson_uploaded_html($_FILES['archivo']);
            if ($uploaded['ok'] && admin_lesson_html_save($dest, $uploaded['html'])) $archivo=$n;
            else { $msg='⚠️ '.($uploaded['error'] ?? 'No se pudo guardar el HTML.'); $msgTipo='warn'; }
        }
        // Opción 2: código HTML pegado directamente
        elseif ($htmlPegado && $titulo) {
            $carpeta = __DIR__.'/../lecciones/';
            if (!is_dir($carpeta)) mkdir($carpeta, 0755, true);
            // Nombre limpio: quitar tildes, reemplazar espacios y puntos por guión bajo
            $base = $titulo;
            $base = str_replace(['á','é','í','ó','ú','ä','ë','ï','ö','ü','à','è','ì','ò','ù','Á','É','Í','Ó','Ú','ñ','Ñ'],
                                ['a','e','i','o','u','a','e','i','o','u','a','e','i','o','u','a','e','i','o','u','n','n'], $base);
            $base = strtolower($base);
            $base = preg_replace('/[^a-z0-9]+/', '_', $base);
            $base = trim($base, '_');
            $n = $base . '.html';
            // Si ya existe ese archivo, agregar número
            $carpetaCheck = __DIR__.'/../lecciones/';
            if (file_exists($carpetaCheck.$n)) {
                $i = 2;
                while (file_exists($carpetaCheck.$base.'_'.$i.'.html')) $i++;
                $n = $base.'_'.$i.'.html';
            }
            $dest = $carpeta.$n;
            $validation = admin_lesson_html_validate($htmlPegado);
            if (!$validation['ok']) {
                $msg='⚠️ HTML rechazado: '.implode(' ', $validation['errors']); $msgTipo='warn';
            } elseif (admin_lesson_html_save($dest, $validation['html'])) $archivo = $n;
            else { $msg='❌ No se pudo guardar. Verificá permisos de la carpeta lecciones/.'; $msgTipo='warn'; }
        }

        $unidad_id_prim = intval($_POST['unidad_id'] ?? 0) ?: null;
        $obligatoria    = isset($_POST['obligatoria'])    ? 1 : 0;
        $pct_aprobacion = intval($_POST['pct_aprobacion'] ?? 90);
        if (!$unidad_id_prim && !$msg) {
            $msg = '⚠️ Seleccioná una unidad para la lección.'; $msgTipo = 'warn';
        }
        if ($titulo && $archivo && (!$msg || $msgTipo !== 'warn')) {
            $pdo->prepare("INSERT INTO eq_lecciones (titulo,descripcion,tipo,icono,color,archivo,orden,xp_max,activa,unidad_id,obligatoria,pct_aprobacion) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")->execute([$titulo,$desc,$tipo,$icono,$color,$archivo,$orden,$xp_max,$activa,$unidad_id_prim,$obligatoria,$pct_aprobacion]);
            $newLid = $pdo->lastInsertId();
            if ($unidad_id_prim) $pdo->prepare("INSERT IGNORE INTO eq_leccion_unidades (leccion_id,unidad_id) VALUES (?,?)")->execute([$newLid,$unidad_id_prim]);
            $cs = $pdo->query("SELECT id FROM eq_cursos")->fetchAll();
            foreach($cs as $c) $pdo->prepare("INSERT IGNORE INTO eq_curso_lecciones (curso_id,leccion_id) VALUES (?,?)")->execute([$c['id'],$newLid]);
            $msg=($tipo === 'evaluacion' ? '✅ Evaluación creada' : '✅ Lección agregada') . ' y asignada a todos los cursos. Archivo: '.$archivo;
        } elseif (!$msg) { $msg=$tipo === 'evaluacion' ? '⚠️ Completá el título y subí el Excel original y el Excel modelo.' : '⚠️ Completá el título y subí un archivo o pegá el código HTML.'; $msgTipo='warn'; }
    }
    if ($accion === 'editar_meta') {
        $id=intval($_POST['id']); $archivo=trim($_POST['archivo_actual']??'');
        $tipoEdit = ($_POST['tipo'] ?? 'contenido') === 'evaluacion' ? 'evaluacion' : 'contenido';
        $tipoActualEdit = ($_POST['tipo_actual'] ?? 'contenido') === 'evaluacion' ? 'evaluacion' : 'contenido';
        $subioOriginalEdit = isset($_FILES['archivo_original_edit']) && ($_FILES['archivo_original_edit']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $subioModeloEdit = isset($_FILES['archivo_modelo_edit']) && ($_FILES['archivo_modelo_edit']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($tipoEdit === 'evaluacion' && ($subioOriginalEdit || $subioModeloEdit || $tipoActualEdit !== 'evaluacion')) {
            if ($errHtml = admin_lesson_html_require_admin()) {
                $msg = '⚠️ ' . $errHtml; $msgTipo = 'warn';
            } elseif (!$subioOriginalEdit || !$subioModeloEdit) {
                $msg = '⚠️ Para regenerar una evaluación, subí juntos el Excel original y el Excel modelo.'; $msgTipo = 'warn';
            } else {
                $originalUpload = admin_lesson_uploaded_xlsx($_FILES['archivo_original_edit'], 'original');
                $modeloUpload = admin_lesson_uploaded_xlsx($_FILES['archivo_modelo_edit'], 'modelo');
                if (!$originalUpload['ok']) {
                    $msg = '⚠️ ' . $originalUpload['error']; $msgTipo = 'warn';
                } elseif (!$modeloUpload['ok']) {
                    $msg = '⚠️ ' . $modeloUpload['error']; $msgTipo = 'warn';
                } else {
                    try {
                        require_once __DIR__ . '/../tools/generar_leccion_excel.php';
                        $base = slugify(trim($_POST['titulo'] ?? 'evaluacion_excel'));
                        $result = generar_leccion_excel(
                            trim($_POST['titulo'] ?? 'Evaluación Excel'),
                            $originalUpload['path'],
                            $modeloUpload['path'],
                            'lecciones/' . $base . '.html',
                            intval($_POST['xp_max'] ?? 200)
                        );
                        $validation = admin_lesson_html_validate((string)file_get_contents($result['html_path']));
                        if (!$validation['ok']) {
                            @unlink($result['html_path']);
                            $msg='⚠️ Evaluación generada inválida: '.implode(' ', $validation['errors']); $msgTipo='warn';
                        } else {
                            $archivo = $result['html_file'];
                        }
                    } catch (Throwable $e) {
                        $msg = '⚠️ No se pudo regenerar la evaluación: ' . $e->getMessage(); $msgTipo = 'warn';
                    }
                }
            }
        } elseif ($tipoEdit === 'contenido' && isset($_FILES['nuevo_archivo']) && $_FILES['nuevo_archivo']['error']===0) {
            if ($errHtml = admin_lesson_html_require_admin()) {
                $msg = '⚠️ ' . $errHtml; $msgTipo = 'warn';
            } else {
                $n=preg_replace('/[^a-z0-9_\-]/','_',strtolower(pathinfo($_FILES['nuevo_archivo']['name'],PATHINFO_FILENAME))).'.html';
                $dest=__DIR__.'/../lecciones/'.$n;
                $uploaded = admin_lesson_uploaded_html($_FILES['nuevo_archivo']);
                if ($uploaded['ok'] && admin_lesson_html_save($dest, $uploaded['html'])) $archivo=$n;
                else { $msg='⚠️ '.($uploaded['error'] ?? 'No se pudo guardar el HTML.'); $msgTipo='warn'; }
            }
        }
        if (!$msg || $msgTipo !== 'warn') {
            $uid_edit       = intval($_POST['unidad_id'] ?? 0) ?: null;
            $obl_edit       = isset($_POST['obligatoria'])    ? 1 : 0;
            $pct_edit       = intval($_POST['pct_aprobacion'] ?? 90);
            if (!$uid_edit) {
                $msg = '⚠️ Seleccioná una unidad para la lección.'; $msgTipo = 'warn';
            }
        }
        if (!$msg || $msgTipo !== 'warn') {
            $pdo->prepare("UPDATE eq_lecciones SET titulo=?,descripcion=?,tipo=?,icono=?,color=?,archivo=?,orden=?,xp_max=?,activa=?,unidad_id=?,obligatoria=?,pct_aprobacion=? WHERE id=?")
                ->execute([trim($_POST['titulo']),trim($_POST['descripcion']),$tipoEdit,trim($_POST['icono']),trim($_POST['color']),$archivo,intval($_POST['orden']),intval($_POST['xp_max']),isset($_POST['activa'])?1:0,$uid_edit,$obl_edit,$pct_edit,$id]);
            $pdo->prepare("DELETE FROM eq_leccion_unidades WHERE leccion_id=?")->execute([$id]);
            if ($uid_edit) $pdo->prepare("INSERT IGNORE INTO eq_leccion_unidades (leccion_id,unidad_id) VALUES (?,?)")->execute([$id,$uid_edit]);
            if (!$msg) $msg='✅ Lección actualizada.';
        }
    }
    if ($accion === 'guardar_html') {
        $archivo=trim($_POST['archivo_nombre']??''); $html=$_POST['html_contenido']??'';
        if ($errHtml = admin_lesson_html_require_admin()) {
            $msg = '⚠️ ' . $errHtml; $msgTipo = 'warn';
        } elseif ($archivo && $html) {
            $ruta=__DIR__.'/../lecciones/'.basename($archivo);
            $validation = admin_lesson_html_validate($html);
            if (!$validation['ok']) {
                $msg='⚠️ HTML rechazado: '.implode(' ', $validation['errors']); $msgTipo='warn';
            } elseif (admin_lesson_html_save($ruta,$validation['html'])) $msg='✅ HTML guardado.';
            else { $msg='❌ No se pudo guardar. Verificá permisos de lecciones/.'; $msgTipo='warn'; }
        }
    }
    if ($accion === 'toggle_activa') { $pdo->prepare("UPDATE eq_lecciones SET activa=1-activa WHERE id=?")->execute([intval($_POST['id'])]); }
    // ── Logros ──
    if ($accion === 'nuevo_logro') {
        $clave  = preg_replace('/[^a-z0-9_]/', '_', strtolower(trim($_POST['clave'] ?? '')));
        $nombre = trim($_POST['nombre'] ?? '');
        $desc   = trim($_POST['descripcion'] ?? '');
        $icono  = trim($_POST['icono'] ?? '🏅');
        $cond   = trim($_POST['condicion'] ?? '');
        $valor  = intval($_POST['valor'] ?? 0);
        $xp     = intval($_POST['xp_bonus'] ?? 0);
        if ($clave && $nombre && $cond) {
            try {
                $pdo->prepare("INSERT INTO eq_logros (clave,nombre,descripcion,icono,condicion,valor,xp_bonus,activo) VALUES (?,?,?,?,?,?,?,1)")
                    ->execute([$clave,$nombre,$desc,$icono,$cond,$valor,$xp]);
                $msg = '✅ Logro creado correctamente.';
            } catch (PDOException $e) {
                $msg = '⚠️ Esa clave ya existe. Usá una diferente.'; $msgTipo='warn';
            }
        } else { $msg = '⚠️ Completá clave, nombre y condición.'; $msgTipo='warn'; }
    }
    if ($accion === 'editar_logro') {
        $id    = intval($_POST['id']);
        $nombre = trim($_POST['nombre'] ?? '');
        $desc   = trim($_POST['descripcion'] ?? '');
        $icono  = trim($_POST['icono'] ?? '🏅');
        $cond   = trim($_POST['condicion'] ?? '');
        $valor  = intval($_POST['valor'] ?? 0);
        $xp     = intval($_POST['xp_bonus'] ?? 0);
        $activo = isset($_POST['activo']) ? 1 : 0;
        $pdo->prepare("UPDATE eq_logros SET nombre=?,descripcion=?,icono=?,condicion=?,valor=?,xp_bonus=?,activo=? WHERE id=?")
            ->execute([$nombre,$desc,$icono,$cond,$valor,$xp,$activo,$id]);
        $msg = '✅ Logro actualizado.';
    }
    if ($accion === 'eliminar_logro') {
        $id = intval($_POST['id']);
        $pdo->prepare("DELETE FROM eq_logros_alumno WHERE logro_id=?")->execute([$id]);
        $pdo->prepare("DELETE FROM eq_logros WHERE id=?")->execute([$id]);
        $msg = '🗑️ Logro eliminado.';
    }

    if ($accion === 'guardar_fondos_mapa') {
        $fondoRaw = trim((string)($_POST['fondo_mapa'] ?? ''));
        $fondo = $fondoRaw === '__none' ? '__none' : normalizeMapBackground($fondoRaw);
        $subioFondoNuevo = false;
        if (isset($_FILES['nuevo_fondo']) && ($_FILES['nuevo_fondo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upload = admin_uploaded_map_background($_FILES['nuevo_fondo']);
            if ($upload['ok']) {
                $fondo = $upload['path'];
                $subioFondoNuevo = true;
            } else {
                $msg = '⚠️ ' . ($upload['error'] ?? 'No se pudo subir el fondo.'); $msgTipo = 'warn';
            }
        }
        if (!$msg) {
            $cursoIds = array_map('intval', $_POST['curso_ids'] ?? []);
            $cursoIds = array_values(array_unique(array_filter($cursoIds)));
            if (!$cursoIds) {
                if ($subioFondoNuevo) {
                    $msg = '✅ Fondo cargado. Ahora podés seleccionarlo y aplicarlo a uno o varios cursos.';
                } else {
                    $msg = '⚠️ Seleccioná al menos un curso.'; $msgTipo = 'warn';
                }
            } else {
                $placeholders = implode(',', array_fill(0, count($cursoIds), '?'));
                $params = array_merge([$fondo], $cursoIds);
                $pdo->prepare("UPDATE eq_cursos SET fondo_mapa=? WHERE id IN ($placeholders)")
                    ->execute($params);
                $msg = '✅ Configuración de fondos actualizada para ' . count($cursoIds) . ' curso(s).';
            }
        }
    }

    if ($accion === 'generar_clave_gapi') {
        if (admin_es_administrador()) {
            gapi_generar_clave($pdo);
            $msg = '✅ Clave creada. Copiala en GAPI → Sistema → Datos del sistema.';
        } else { $msg = '⚠️ Solo un administrador puede crear la clave de GAPI.'; $msgTipo = 'warn'; }
    }

    // PRG: redirect after POST to avoid form resubmit on refresh
    if ($msg) {
        $sec = $_POST['_sec'] ?? $redirectSec;
        $extra = isset($_POST['_uv']) ? ['uv' => $_POST['_uv']] : [];
        header("Location: " . admin_redirect_url($sec, $msg, $msgTipo, $extra));
        exit;
    }

    if ($accion === 'aprobar_alumno') {
        // Aprobación manual: también anula el enlace de verificación pendiente, si había uno.
        $pdo->prepare("UPDATE eq_alumnos SET aprobado=1, verificacion_token=NULL, verificacion_expira=NULL WHERE id=?")->execute([intval($_POST['id'])]);
        $msg = '✅ Alumno aprobado. Ya puede ingresar.';
    }
    if ($accion === 'rechazar_alumno') {
        $id = intval($_POST['id']);
        $pdo->prepare("DELETE FROM eq_alumnos WHERE id=? AND aprobado=0")->execute([$id]);
        $msg = '🗑️ Solicitud rechazada y eliminada.';
    }
    if ($accion === 'crear_profesor') {
        $nombre  = trim($_POST['nombre'] ?? '');
        $email   = strtolower(trim($_POST['email'] ?? ''));
        $pass    = $_POST['password'] ?? '';
        $rolNuevo = in_array(($_POST['rol'] ?? 'profesor'), ['profesor','administrador'], true) ? $_POST['rol'] : 'profesor';
        if (!admin_es_administrador()) {
            $msg = '⚠️ Solo un administrador puede crear usuarios del panel.'; $msgTipo = 'warn';
        } elseif ($nombre && $email && strlen($pass) >= PASSWORD_MIN_LEN) {
            try {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                $pdo->prepare("INSERT INTO eq_alumnos (nombre,email,password_hash,avatar,aprobado,rol) VALUES (?,?,?,1,1,?)")
                    ->execute([$nombre, $email, $hash, $rolNuevo]);
                $msg = '✅ Usuario del panel creado correctamente.';
            } catch (PDOException $e) {
                $msg = '⚠️ Ese correo ya está registrado.'; $msgTipo = 'warn';
            }
        } else { $msg = '⚠️ Completá todos los campos (contraseña mínimo ' . PASSWORD_MIN_LEN . ' caracteres).'; $msgTipo = 'warn'; }
    }

    if ($accion === 'actualizar_perfil_admin') {
        $nombre = trim($_POST['nombre'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $avatar = max(1, min(10, intval($_POST['avatar'] ?? 1)));
        $avatarCustom = normalizarAvatarCustom($_POST['avatar_custom'] ?? '');
        $pass = trim($_POST['password'] ?? '');
        $adminId = (int)($_SESSION['admin_id'] ?? 0);

        if (!$nombre) {
            $msg = '⚠️ El nombre es obligatorio.'; $msgTipo = 'warn';
        } elseif ($adminId > 0 && (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            $msg = '⚠️ Revisá el correo.'; $msgTipo = 'warn';
        } elseif ($pass !== '' && strlen($pass) < PASSWORD_MIN_LEN) {
            $msg = '⚠️ La contraseña debe tener al menos ' . PASSWORD_MIN_LEN . ' caracteres.'; $msgTipo = 'warn';
        } elseif ($adminId > 0) {
            try {
                if ($pass !== '') {
                    $pdo->prepare("UPDATE eq_alumnos SET nombre=?, email=?, avatar=?, avatar_custom=?, password_hash=? WHERE id=? AND rol IN ('profesor','administrador')")
                        ->execute([$nombre, $email, $avatar, $avatarCustom ?: null, password_hash($pass, PASSWORD_DEFAULT), $adminId]);
                } else {
                    $pdo->prepare("UPDATE eq_alumnos SET nombre=?, email=?, avatar=?, avatar_custom=? WHERE id=? AND rol IN ('profesor','administrador')")
                        ->execute([$nombre, $email, $avatar, $avatarCustom ?: null, $adminId]);
                }
                $_SESSION['admin_nombre'] = $nombre;
                $_SESSION['admin_avatar'] = $avatar;
                $_SESSION['admin_avatar_custom'] = $avatarCustom;
                $msg = '✅ Perfil actualizado.';
            } catch (PDOException $e) {
                $msg = '⚠️ Ese correo ya está registrado.'; $msgTipo = 'warn';
            }
        } else {
            $_SESSION['admin_nombre'] = $nombre;
            $_SESSION['admin_avatar'] = $avatar;
            $_SESSION['admin_avatar_custom'] = $avatarCustom;
            $msg = '✅ Nombre del panel actualizado. La contraseña del admin principal se cambia en config.php.';
        }
        $sec = $_POST['_sec'] ?? $redirectSec;
        $extra = isset($_POST['_uv']) ? ['uv' => $_POST['_uv']] : [];
        header("Location: " . admin_redirect_url($sec, $msg, $msgTipo, $extra));
        exit;
    }

    if ($accion === 'cambiar_rol') {
        $id  = intval($_POST['id']);
        $rol = in_array(($_POST['rol'] ?? 'alumno'), ['alumno','profesor','administrador'], true) ? $_POST['rol'] : 'alumno';
        if (!admin_es_administrador()) {
            $msg = '⚠️ Solo un administrador puede cambiar roles.'; $msgTipo = 'warn';
        } else {
            $pdo->prepare("UPDATE eq_alumnos SET rol=? WHERE id=?")->execute([$rol, $id]);
            if ((int)($_SESSION['admin_id'] ?? 0) === $id) {
                $_SESSION['admin_rol'] = $rol;
                $_SESSION['admin_permisos'] = admin_permisos_por_defecto($rol);
            }
            $msg = '✅ Rol actualizado.';
        }
    }

    if ($accion === 'guardar_permisos_usuario') {
        $id = intval($_POST['id'] ?? 0);
        if (!admin_es_administrador()) {
            $msg = '⚠️ Solo un administrador puede asignar permisos.'; $msgTipo = 'warn';
        } else {
            $q = $pdo->prepare("SELECT rol FROM eq_alumnos WHERE id=? AND rol IN ('profesor','administrador')");
            $q->execute([$id]);
            $rolPermiso = (string)($q->fetchColumn() ?: '');
            if (!$rolPermiso) {
                $msg = '⚠️ Usuario no encontrado.'; $msgTipo = 'warn';
            } elseif ($rolPermiso === 'administrador') {
                $pdo->prepare("UPDATE eq_alumnos SET admin_permisos=NULL WHERE id=?")->execute([$id]);
                $msg = '✅ El administrador mantiene acceso total.';
            } else {
                $permisos = admin_normalizar_permisos($_POST['permisos'] ?? [], $rolPermiso);
                $pdo->prepare("UPDATE eq_alumnos SET admin_permisos=? WHERE id=?")
                    ->execute([json_encode($permisos, JSON_UNESCAPED_UNICODE), $id]);
                if ((int)($_SESSION['admin_id'] ?? 0) === $id) {
                    $_SESSION['admin_permisos'] = $permisos;
                }
                $msg = '✅ Permisos actualizados.';
            }
        }
    }

    if ($accion === 'editar_alumno') {
        $id          = intval($_POST['id']);
        $nombre_pila = trim($_POST['nombre_pila'] ?? '');
        $apellido    = trim($_POST['apellido'] ?? '');
        $nombre      = trim($nombre_pila . ' ' . $apellido);
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $curso_id = intval($_POST['curso_id'] ?? 0) ?: null;
        $avatar   = intval($_POST['avatar'] ?? 1);
        $rolAlumno = in_array(($_POST['rol'] ?? 'alumno'), ['alumno','profesor','administrador'], true) ? $_POST['rol'] : 'alumno';
        if ($nombre_pila && $apellido && $email && (!nombrePersonaValido($nombre_pila) || !nombrePersonaValido($apellido))) {
            $msg = '⚠️ El nombre y el apellido solo pueden tener letras, espacios, puntos, apóstrofos y guiones.'; $msgTipo = 'warn';
        } elseif ($nombre_pila && $apellido && $email) {
            try {
                if (admin_es_administrador()) {
                    $pdo->prepare("UPDATE eq_alumnos SET nombre=?, nombre_pila=?, apellido=?, email=?, curso_id=?, avatar=?, rol=? WHERE id=?")
                        ->execute([$nombre, $nombre_pila, $apellido, $email, $curso_id, $avatar, $rolAlumno, $id]);
                } else {
                    $pdo->prepare("UPDATE eq_alumnos SET nombre=?, nombre_pila=?, apellido=?, email=?, curso_id=?, avatar=? WHERE id=?")
                        ->execute([$nombre, $nombre_pila, $apellido, $email, $curso_id, $avatar, $id]);
                }
            $msg = '✅ Datos del usuario actualizados.';
            } catch (PDOException $e) {
                $msg = '⚠️ Ese correo ya está registrado en otra cuenta.'; $msgTipo = 'warn';
            }
        } else { $msg = '⚠️ Nombre, apellido y correo son obligatorios.'; $msgTipo = 'warn'; }
    }

    if ($accion === 'cambiar_pass') {
        $id          = intval($_POST['id']);
        $pass        = trim($_POST['password'] ?? '');
        $passConfirm = trim($_POST['password_confirm'] ?? '');
        if ($pass !== $passConfirm) {
            $msg = '⚠️ Las contraseñas no coinciden.'; $msgTipo = 'warn';
        } elseif (strlen($pass) >= PASSWORD_MIN_LEN) {
            $pdo->prepare("UPDATE eq_alumnos SET password_hash=? WHERE id=?")
                ->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
            $msg = '✅ Contraseña actualizada correctamente.';
        } else { $msg = '⚠️ La contraseña debe tener al menos ' . PASSWORD_MIN_LEN . ' caracteres.'; $msgTipo = 'warn'; }
    }

    if ($accion === 'eliminar_alumno') {
        $id = intval($_POST['id']);
        if ($id === (int)($_SESSION['admin_id'] ?? 0)) {
            $msg = '⚠️ No podés eliminar tu propia cuenta.'; $msgTipo = 'warn';
        } else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("DELETE FROM eq_progreso WHERE alumno_id=?")->execute([$id]);
                $pdo->prepare("DELETE FROM eq_logros_alumno WHERE alumno_id=?")->execute([$id]);
                $pdo->prepare("DELETE FROM eq_captura_intentos WHERE alumno_id=?")->execute([$id]);
                $pdo->prepare("DELETE FROM eq_alumnos WHERE id=?")->execute([$id]);
                $pdo->commit();
                $msg = '🗑️ Usuario eliminado.';
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('[ExcelQuest][eliminar_alumno] ' . $e->getMessage());
                $msg = '❌ No se pudo eliminar el usuario.'; $msgTipo = 'warn';
            }
        }
    }

    if ($accion === 'eliminar_leccion') {
        $id = intval($_POST['id']);
        $q = $pdo->prepare("SELECT archivo FROM eq_lecciones WHERE id=?");
        $q->execute([$id]);
        $row = $q->fetch();
        // Alumnos con progreso en esta lección: hay que recalcular su XP después de borrarla.
        $afectadosQ = $pdo->prepare("SELECT DISTINCT alumno_id FROM eq_progreso WHERE leccion_id=?");
        $afectadosQ->execute([$id]);
        $afectados = array_map('intval', $afectadosQ->fetchAll(PDO::FETCH_COLUMN));

        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM eq_curso_lecciones WHERE leccion_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM eq_leccion_unidades WHERE leccion_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM eq_progreso WHERE leccion_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM eq_lecciones WHERE id=?")->execute([$id]);
            foreach ($afectados as $alumnoAfectado) {
                recalcularXpAlumno($pdo, $alumnoAfectado);
            }
            $pdo->commit();
            $msg = '🗑️ Lección eliminada correctamente.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[ExcelQuest][eliminar_leccion] ' . $e->getMessage());
            $msg = '❌ No se pudo eliminar la lección.'; $msgTipo = 'warn';
            $row = null;
        }

        // Borrar el archivo HTML solo si ninguna otra lección lo usa.
        if ($row && $row['archivo']) {
            $otras = $pdo->prepare("SELECT COUNT(*) FROM eq_lecciones WHERE archivo=?");
            $otras->execute([$row['archivo']]);
            $ruta = __DIR__ . '/../lecciones/' . basename($row['archivo']);
            if ((int)$otras->fetchColumn() > 0) {
                $msg .= ' El archivo HTML se conservó porque lo usa otra lección.';
            } elseif (file_exists($ruta) && !@unlink($ruta)) {
                $msg .= ' No se pudo borrar el archivo; borralo a mano de la carpeta lecciones/.';
            }
        }
    }

    if ($msg) {
        $sec = $_POST['_sec'] ?? $redirectSec;
        $extra = isset($_POST['_uv']) ? ['uv' => $_POST['_uv']] : [];
        header("Location: " . admin_redirect_url($sec, $msg, $msgTipo, $extra));
        exit;
    }
}
}
