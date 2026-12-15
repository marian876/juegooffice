<?php
require_once __DIR__ . '/api/config.php';
requireLogin();
$alumno = alumnoLogueado();
$pdo    = db();
ensureAvatarCustomColumn($pdo);
ensureMapBackgroundSettings($pdo);
ensureCourseContentControls($pdo);


// Refrescar datos del alumno
if (empty($alumno['is_admin']) || $alumno['id'] > 0) {
    $aRow = $pdo->prepare("SELECT * FROM eq_alumnos WHERE id=?");
    $aRow->execute([$alumno['id']]);
    $res = $aRow->fetch();
    if ($res) {
        $alumno = alumno_para_sesion($res);
        $_SESSION['alumno'] = $alumno;
    }
}

$partesNombre = explode(' ', trim($alumno['nombre'] ?? ''), 2);
$nombreVal = $partesNombre[0] ?? '';
$apellidoVal = $partesNombre[1] ?? '';

$cursoNombrePerfil = $alumno['curso_nombre'] ?? 'Sin curso asignado';
if (!empty($alumno['curso_id'])) {
    try {
        $cursoPerfilQ = $pdo->prepare("SELECT nombre FROM eq_cursos WHERE id=?");
        $cursoPerfilQ->execute([(int)$alumno['curso_id']]);
        $cursoNombrePerfil = $cursoPerfilQ->fetchColumn() ?: $cursoNombrePerfil;
    } catch (Throwable $e) {}
}

// Temas del curso del alumno
$temasAlumno = [];
$cursoTieneTemasConfigurados = false;
try {
    $ctCount = $pdo->prepare("SELECT COUNT(*) FROM eq_curso_temas WHERE curso_id=?");
    $ctCount->execute([$alumno['curso_id'] ?? 0]);
    $cursoTieneTemasConfigurados = (int)$ctCount->fetchColumn() > 0;
    $tQ = $pdo->prepare("
        SELECT t.*, ct.activa AS curso_tema_activo FROM eq_temas t
        INNER JOIN eq_curso_temas ct ON ct.tema_id=t.id AND ct.curso_id=?
        WHERE t.activo=1 AND (
          ct.activa=1 OR EXISTS (
            SELECT 1 FROM eq_progreso p
            JOIN eq_lecciones l ON l.id=p.leccion_id
            JOIN eq_unidades u ON u.id=l.unidad_id
            WHERE p.alumno_id=? AND u.tema_id=t.id
          )
        )
        ORDER BY ct.orden, t.orden
    ");
    $tQ->execute([$alumno['curso_id'] ?? 0, $alumno['id'] ?? 0]);
    $temasAlumno = $tQ->fetchAll();
} catch(Exception $e) {}

// Tema activo (por GET o primero disponible)
$temaActivoId = intval($_GET['tema'] ?? ($temasAlumno[0]['id'] ?? 0));
$temaActivo   = null;
foreach ($temasAlumno as $t) {
    if ($t['id'] == $temaActivoId) { $temaActivo = $t; break; }
}
if (!$temaActivo && !empty($temasAlumno)) {
    $temaActivo   = $temasAlumno[0];
    $temaActivoId = $temaActivo['id'];
}
$temaActivoTrabajable = !empty($temaActivo) && (int)($temaActivo['curso_tema_activo'] ?? 1) === 1;

// Unidades del tema activo
$unidades = [];
try {
    if ($temaActivoId) {
        $uQ = $pdo->prepare("
            SELECT u.*, COALESCE(cu.activa,1) AS curso_unidad_activa, COALESCE(cu.cerrada,0) AS curso_unidad_cerrada
            FROM eq_unidades u
            LEFT JOIN eq_curso_unidades cu ON cu.unidad_id=u.id AND cu.curso_id=?
            WHERE u.activa=1 AND u.tema_id=? AND (
              COALESCE(cu.activa,1)=1 OR EXISTS (
                SELECT 1 FROM eq_progreso p
                JOIN eq_lecciones l ON l.id=p.leccion_id
                WHERE p.alumno_id=? AND l.unidad_id=u.id
              )
            )
            ORDER BY u.orden
        ");
        $uQ->execute([$alumno['curso_id'] ?? 0, $temaActivoId, $alumno['id'] ?? 0]);
        $unidades = $uQ->fetchAll();
    } else {
        $uQ = $pdo->prepare("
            SELECT u.*, COALESCE(cu.activa,1) AS curso_unidad_activa, COALESCE(cu.cerrada,0) AS curso_unidad_cerrada
            FROM eq_unidades u
            LEFT JOIN eq_curso_unidades cu ON cu.unidad_id=u.id AND cu.curso_id=?
            WHERE u.activa=1 AND (
              COALESCE(cu.activa,1)=1 OR EXISTS (
                SELECT 1 FROM eq_progreso p
                JOIN eq_lecciones l ON l.id=p.leccion_id
                WHERE p.alumno_id=? AND l.unidad_id=u.id
              )
            )
            ORDER BY u.orden
        ");
        $uQ->execute([$alumno['curso_id'] ?? 0, $alumno['id'] ?? 0]);
        $unidades = $uQ->fetchAll();
    }
} catch(Exception $e) {}

// Lecciones con progreso filtradas por curso del alumno
$stmt = $pdo->prepare("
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
$stmt->execute([$alumno['curso_id'] ?? 0, $alumno['id'], $alumno['curso_id'] ?? 0, $temaActivoId ?: 0, $alumno['id'] ?? 0]);
$todasLecciones = $stmt->fetchAll();

// Si no hay temas, cargar todas las lecciones
if (empty($temasAlumno) && !$cursoTieneTemasConfigurados) {
    $stmt2 = $pdo->prepare("
        SELECT l.*, l.obligatoria, l.pct_aprobacion,
               LEAST(p.pts, l.xp_max) AS pts,
               LEAST(p.xp_ganado, l.xp_max) AS xp_ganado,
               p.completado, p.intentos
        FROM eq_lecciones l
        INNER JOIN eq_curso_lecciones cl ON cl.leccion_id=l.id AND cl.curso_id=? AND cl.activa=1
        LEFT JOIN eq_progreso p ON p.leccion_id=l.id AND p.alumno_id=?
        WHERE l.activa=1 ORDER BY l.unidad_id, l.orden
    ");
    $stmt2->execute([$alumno['curso_id'] ?? 0, $alumno['id']]);
    $todasLecciones = $stmt2->fetchAll();
}

// Agrupar por unidad
$leccionesPorUnidad = [];
foreach ($todasLecciones as $lec) {
    $uid = $lec['unidad_id'] ?? 0;
    $leccionesPorUnidad[$uid][] = $lec;
}
$lecciones = $todasLecciones;

// Logros del alumno
$misLogros = [];
$misLogroIds = [];
if (empty($alumno['is_admin']) || $alumno['id'] > 0) {
    $logros = $pdo->prepare("SELECT l.* FROM eq_logros l JOIN eq_logros_alumno la ON la.logro_id=l.id WHERE la.alumno_id=?");
    $logros->execute([$alumno['id']]);
    $misLogros   = $logros->fetchAll();
    $misLogroIds = array_column($misLogros, 'clave');
}

// XP para barra de nivel
$xpNivelActual = xpParaNivel($alumno['nivel']);
$xpAcumulado   = $alumno['xp'];
$n = 1;
while ($n < $alumno['nivel']) { $xpAcumulado -= xpParaNivel($n); $n++; }
$pctNivel = min(100, round(($xpAcumulado / max($xpNivelActual,1)) * 100));

$avatares = ['','🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];
$av = avatarEmoji($alumno, $avatares);
$mapBgInfo = mapBackgroundInfo($pdo, $alumno);
$mapBgUrl = $mapBgInfo['url'];
$mapBgImageCss = $mapBgUrl ? ",\n    url('" . htmlspecialchars($mapBgUrl, ENT_QUOTES) . "') center/cover no-repeat" : '';
$mapBgChoices = $mapBgInfo['student_choices'];
$puedeElegirFondo = !empty($mapBgInfo['permite_alumno']) && empty($alumno['is_admin']) && (int)($alumno['id'] ?? 0) > 0;

$perfilMsg = '';
$perfilTipo = 'ok';
$fondoMsg = '';
$fondoTipo = 'ok';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'actualizar_perfil') {
    if (!csrf_token_valid()) {
        $perfilMsg = 'Token CSRF inválido. Recargá la página e intentá de nuevo.';
        $perfilTipo = 'warn';
    } elseif (!empty($alumno['is_admin']) || (int)($alumno['id'] ?? 0) <= 0) {
        $perfilMsg = 'El modo prueba no modifica datos de usuario.';
        $perfilTipo = 'warn';
    } else {
        $nombre_pila = trim($_POST['nombre_perfil'] ?? '');
        $apellido    = trim($_POST['apellido_perfil'] ?? '');
        $nombre = trim($nombre_pila . ' ' . $apellido);
        $email = strtolower(trim($_POST['email'] ?? ''));
        $avatar = max(1, min(10, intval($_POST['avatar'] ?? $alumno['avatar'])));
        $avatarCustom = normalizarAvatarCustom($_POST['avatar_custom'] ?? '');
        $pass = trim($_POST['password'] ?? '');

        if (!$nombre_pila || !$apellido || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $perfilMsg = 'Revisá nombre y correo.';
            $perfilTipo = 'warn';
        } elseif (!nombrePersonaValido($nombre_pila) || !nombrePersonaValido($apellido)) {
            $perfilMsg = 'El nombre y el apellido solo pueden tener letras, espacios, puntos, apóstrofos y guiones.';
            $perfilTipo = 'warn';
        } elseif ($pass !== '' && strlen($pass) < PASSWORD_MIN_LEN) {
            $perfilMsg = 'La contraseña debe tener al menos ' . PASSWORD_MIN_LEN . ' caracteres.';
            $perfilTipo = 'warn';
        } else {
            try {
                if ($pass !== '') {
                    $up = $pdo->prepare("UPDATE eq_alumnos SET nombre=?, nombre_pila=?, apellido=?, email=?, avatar=?, avatar_custom=?, password_hash=? WHERE id=?");
                    $up->execute([$nombre, $nombre_pila, $apellido, $email, $avatar, $avatarCustom ?: null, password_hash($pass, PASSWORD_DEFAULT), $alumno['id']]);
                } else {
                    $up = $pdo->prepare("UPDATE eq_alumnos SET nombre=?, nombre_pila=?, apellido=?, email=?, avatar=?, avatar_custom=? WHERE id=?");
                    $up->execute([$nombre, $nombre_pila, $apellido, $email, $avatar, $avatarCustom ?: null, $alumno['id']]);
                }
                $_SESSION['alumno']['nombre'] = $nombre;
                $_SESSION['alumno']['nombre_pila'] = $nombre_pila;
                $_SESSION['alumno']['apellido'] = $apellido;
                $_SESSION['alumno']['email'] = $email;
                $_SESSION['alumno']['avatar'] = $avatar;
                $_SESSION['alumno']['avatar_custom'] = $avatarCustom;
                header('Location: index.php?perfil=ok'); exit;
            } catch (PDOException $e) {
                $perfilMsg = 'Ese correo ya está registrado en otra cuenta.';
                $perfilTipo = 'warn';
            }
        }
    }
}
if (($_GET['perfil'] ?? '') === 'ok') $perfilMsg = 'Perfil actualizado.';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'actualizar_fondo') {
    if (!csrf_token_valid()) {
        $fondoMsg = 'Token CSRF inválido. Recargá la página e intentá de nuevo.';
        $fondoTipo = 'warn';
    } elseif (!empty($alumno['is_admin']) || (int)($alumno['id'] ?? 0) <= 0) {
        $fondoMsg = 'El modo prueba no modifica datos de usuario.';
        $fondoTipo = 'warn';
    } elseif (!$puedeElegirFondo) {
        $fondoMsg = 'Este curso no permite cambiar el fondo propio.';
        $fondoTipo = 'warn';
    } else {
        $fondoMapa = normalizeStudentMapBackgroundChoice($_POST['fondo_mapa'] ?? '', $alumno);
        $fondoArchivo = studentOwnedMapBackground($alumno);
        $fondoNombre = trim((string)($alumno['fondo_mapa_nombre'] ?? ''));
        if (isset($_FILES['nuevo_fondo']) && ($_FILES['nuevo_fondo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $upload = saveStudentMapBackgroundUpload($_FILES['nuevo_fondo'], (int)$alumno['id'], $fondoArchivo);
            if (!empty($upload['ok'])) {
                $fondoMapa = $upload['path'];
                $fondoArchivo = $upload['path'];
                $fondoNombre = trim((string)($upload['label'] ?? '')) ?: basename($upload['path']);
            } else {
                $fondoMsg = $upload['error'] ?? 'No se pudo subir la imagen.';
                $fondoTipo = 'warn';
            }
        }
        if (!$fondoMsg) {
            $up = $pdo->prepare("UPDATE eq_alumnos SET fondo_mapa=?, fondo_mapa_archivo=?, fondo_mapa_nombre=? WHERE id=?");
            $up->execute([$fondoMapa, $fondoArchivo, $fondoNombre ?: null, $alumno['id']]);
            $_SESSION['alumno']['fondo_mapa'] = $fondoMapa;
            $_SESSION['alumno']['fondo_mapa_archivo'] = $fondoArchivo;
            $_SESSION['alumno']['fondo_mapa_nombre'] = $fondoNombre ?: null;
            header('Location: index.php?fondo=ok'); exit;
        }
    }
}

// Posición global del alumno
$miPos = 0;
if (empty($alumno['is_admin']) || $alumno['id'] > 0) {
    $posRow = $pdo->prepare("SELECT COUNT(*)+1 AS pos FROM eq_alumnos WHERE xp > ? AND rol='alumno' AND aprobado=1");
    $posRow->execute([$alumno['xp']]);
    $miPos = (int)($posRow->fetchColumn());
}

?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Excel Funciones — Mapa</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800;900&display=swap" rel="stylesheet">
<style>
:root{
  --bg:#0d0d1a;--card:rgba(255,255,255,0.07);--border:rgba(255,255,255,0.1);
  --green:#00e676;--blue:#448aff;--yellow:#ffd740;--pink:#ff4081;--purple:#e040fb;
  --orange:#ff6d00;--cyan:#00e5ff;--text:#f0f0ff;--muted:#8888aa;--dark:#070714;
}
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Nunito',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;
  background-image:radial-gradient(ellipse at 10% 0%,rgba(68,138,255,0.15) 0%,transparent 50%),
    radial-gradient(ellipse at 90% 100%,rgba(224,64,251,0.12) 0%,transparent 50%);}

/* HEADER */
.header{position:sticky;top:0;z-index:100;background:rgba(13,13,26,0.92);
  backdrop-filter:blur(20px);border-bottom:1px solid var(--border);
  padding:12px 20px;display:flex;align-items:center;justify-content:space-between;gap:12px;}
.header-logo{display:flex;align-items:center;gap:10px;}
.header-logo .hicon{font-size:24px;}
.header-logo span{font-size:18px;font-weight:900;background:linear-gradient(135deg,var(--green),var(--blue));
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;}
.header-pills{display:flex;gap:8px;flex-wrap:wrap;}
.pill{background:rgba(255,255,255,0.08);border:1px solid var(--border);border-radius:20px;
  padding:6px 12px;font-size:13px;font-weight:800;display:flex;align-items:center;gap:5px;white-space:nowrap;}
.pill.xp{color:var(--yellow);}
.pill.racha{color:var(--orange);}
.pill.nivel{color:var(--blue);}
.pill.pos{color:var(--purple);}
.profile-chip{display:flex;align-items:center;gap:8px;background:rgba(255,255,255,0.05);
  border:1px solid var(--border);border-radius:20px;padding:5px 14px 5px 6px;
  cursor:pointer;transition:all .2s;font-family:'Nunito',sans-serif;color:var(--text);}
.profile-chip:hover{background:rgba(255,255,255,0.09);transform:translateY(-1px);}
.user-menu-wrap{position:relative;}
.user-menu{position:absolute;right:0;top:calc(100% + 9px);min-width:160px;padding:8px;border-radius:16px;
  background:rgba(18,18,42,0.98);border:1px solid var(--border);box-shadow:0 18px 45px rgba(0,0,0,0.45);
  display:none;z-index:120;backdrop-filter:blur(12px);}
.user-menu.show{display:block;}
.user-menu button{width:100%;display:flex;align-items:center;gap:9px;padding:10px 11px;border:0;border-radius:12px;
  background:transparent;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;font-weight:900;
  cursor:pointer;text-align:left;}
.user-menu button:hover{background:rgba(255,255,255,0.08);}
.profile-avatar-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:8px;margin-top:8px;}
.profile-avatar{aspect-ratio:1;border:2px solid var(--border);background:rgba(255,255,255,0.06);
  border-radius:12px;font-size:24px;display:flex;align-items:center;justify-content:center;
  cursor:pointer;transition:all .2s;}
.profile-avatar.selected{border-color:var(--green);background:rgba(0,230,118,0.15);transform:scale(1.06);}
.profile-avatar-note{font-size:12px;color:var(--muted);line-height:1.5;margin:7px 0 8px;}
.profile-custom-avatar{display:flex;gap:8px;align-items:center;margin-top:10px;}
.profile-custom-avatar input{text-align:center;font-size:22px;padding:9px 10px;max-width:76px;}
.profile-custom-avatar span{font-size:12px;color:var(--muted);line-height:1.4;}
.profile-field{margin-bottom:12px;text-align:left;}
.profile-field label{display:block;font-size:11px;font-weight:900;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:5px;}
.profile-field input{width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);
  border-radius:12px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;}
.profile-field input:focus{border-color:var(--green);}
.profile-field input[readonly]{opacity:.75;cursor:not-allowed;background:rgba(255,255,255,0.035);}
.profile-msg{font-size:13px;font-weight:800;margin-bottom:12px;}
.profile-msg.ok{color:var(--green);}
.profile-msg.warn{color:var(--yellow);}
.background-modal{max-width:440px;text-align:left;}
.background-modal .modal-icon,.background-modal h2{text-align:center;}
.profile-field select,.profile-field input[type=file]{width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);
  border:1.5px solid var(--border);border-radius:12px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;}
.profile-field select:focus,.profile-field input[type=file]:focus{border-color:var(--green);}
.background-choice-list{display:grid;gap:8px;margin-top:8px;}
.background-choice{display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:14px;
  border:1px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.045);cursor:pointer;}
.background-choice:hover{background:rgba(255,255,255,0.075);}
.background-choice input{width:auto;accent-color:#00e676;}
.background-choice span{font-size:13px;font-weight:800;color:var(--text);}

/* TOP WORKSPACE */
.top-workspace{background:rgba(13,13,26,0.72);border-bottom:1px solid var(--border);padding:12px 20px 14px;}
.top-workspace-row{display:grid;grid-template-columns:minmax(260px,1fr) auto;gap:18px;align-items:center;}
.topic-strip{display:flex;gap:8px;overflow-x:auto;scrollbar-width:none;padding-bottom:2px;}
.topic-strip::-webkit-scrollbar{display:none;}
.topic-link{display:flex;align-items:center;gap:8px;padding:10px 16px;border-radius:16px;font-size:14px;font-weight:900;text-decoration:none;
  white-space:nowrap;transition:all .2s;border:1px solid rgba(255,255,255,0.08);color:var(--muted);background:rgba(5,7,16,0.72);}
.topic-link:hover{color:var(--text);background:rgba(8,12,24,0.9);}
.topic-link.active{background:rgba(5,7,16,0.96);border-color:rgba(0,230,118,0.58);color:var(--text);
  box-shadow:0 0 0 1px rgba(0,230,118,0.14),0 10px 22px rgba(0,0,0,0.2);}
.topic-link-icon{font-size:20px;}
.topic-count{background:rgba(255,255,255,0.1);border-radius:20px;padding:2px 8px;font-size:12px;}
.xp-bar-wrap{margin-top:10px;}
.xp-bar-labels{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;}
.xp-bar-track{height:7px;background:rgba(255,255,255,0.08);border-radius:20px;overflow:hidden;}
.xp-bar-fill{height:100%;border-radius:20px;background:linear-gradient(90deg,var(--green),var(--cyan));transition:width 1s ease;}

/* NAV TABS */
.nav-tabs{display:flex;gap:8px;overflow-x:auto;scrollbar-width:none;}
.nav-tabs::-webkit-scrollbar{display:none;}
.ntab{padding:10px 18px;border-radius:18px;font-size:14px;font-weight:900;border:1px solid rgba(255,255,255,0.12);
  color:var(--muted);background:rgba(255,255,255,0.045);cursor:pointer;white-space:nowrap;transition:all .2s;font-family:'Nunito',sans-serif;}
.ntab:hover{color:var(--text);background:rgba(255,255,255,0.06);}
.ntab.active{background:rgba(5,7,16,0.96);border-color:rgba(0,230,118,0.62);color:var(--green);}

/* PANELS */
.panel{display:none;padding:22px 20px 80px;max-width:1080px;margin:0 auto;}
.panel.active{display:block;}

/* MUNDO DE MISIONES */
#panel-mapa{max-width:980px;}
.map-path{position:relative;width:100%;display:flex;flex-direction:column;align-items:center;gap:0;
  min-height:760px;padding:58px clamp(18px,4vw,54px) 70px;border-radius:34px;overflow:hidden;
  background:
    linear-gradient(180deg,rgba(5,8,18,0.08),rgba(5,8,18,0.22)),
    radial-gradient(ellipse at center,rgba(7,12,24,0.02) 0%,rgba(7,12,24,0.34) 78%)<?= $mapBgImageCss ?>,
    #05050b;
  border:1px solid rgba(255,255,255,0.1);box-shadow:inset 0 1px 0 rgba(255,255,255,0.08),0 24px 70px rgba(0,0,0,0.28);}
.map-path::before{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(5,8,18,0.62) 0%,transparent 24%,transparent 76%,rgba(5,8,18,0.62) 100%);pointer-events:none;z-index:0;}
.map-path::after{content:"";position:absolute;inset:0;background:radial-gradient(ellipse at center,transparent 44%,rgba(5,8,18,0.42) 100%);pointer-events:none;z-index:0;}
.mission-route-svg{position:absolute;inset:0;width:100%;height:100%;z-index:1;pointer-events:none;overflow:visible;}
.mission-route-glow,.mission-route-line{fill:none;stroke-linecap:round;stroke-linejoin:round;}
.mission-route-glow{stroke-width:16px;opacity:.2;filter:url(#routeGlow);}
.mission-route-line{stroke-width:5px;stroke-dasharray:10 12;animation:route-flow 9s linear infinite;}
.mission-route-glow.done,.mission-route-line.done{stroke:#00e676;}
.mission-route-glow.active,.mission-route-line.active{stroke:#ffd740;}
.mission-route-glow.locked,.mission-route-line.locked{stroke:#6f7896;}
.mission-route-line.active{filter:drop-shadow(0 0 8px rgba(255,215,64,.42));}
.mission-route-line.done{filter:drop-shadow(0 0 7px rgba(0,230,118,.34));}
.mission-route-dot{fill:#07101d;stroke-width:3px;filter:drop-shadow(0 0 8px rgba(0,0,0,.45));}
.mission-route-dot.done{stroke:#00e676;}
.mission-route-dot.active{stroke:#ffd740;}
.mission-route-dot.locked{stroke:#6f7896;}
.mission-avatar{position:absolute;left:0;top:0;z-index:3;width:42px;height:42px;border-radius:50%;
  display:flex;align-items:center;justify-content:center;background:rgba(4,7,16,0.92);
  border:2px solid var(--yellow);box-shadow:0 10px 26px rgba(0,0,0,0.45),0 0 18px rgba(255,215,64,0.32);
  pointer-events:auto;cursor:grab;touch-action:none;user-select:none;offset-anchor:center;transform:translate(-50%,-50%);
  transition:left .18s ease-out,top .18s ease-out,box-shadow .2s,border-color .2s;}
.mission-avatar span{font-size:25px;line-height:1;filter:drop-shadow(0 2px 3px rgba(0,0,0,.45));animation:avatar-bob .72s ease-in-out infinite alternate;}
.mission-avatar.idle span{animation:none;}
.mission-avatar.dragging{cursor:grabbing;transition:box-shadow .2s,border-color .2s;
  box-shadow:0 12px 30px rgba(0,0,0,0.5),0 0 22px rgba(0,229,255,0.38);border-color:var(--cyan);}
.mission-avatar.wrong{border-color:var(--pink);box-shadow:0 12px 30px rgba(0,0,0,0.5),0 0 22px rgba(255,64,129,0.45);}
.mission-avatar.arrived{border-color:var(--green);box-shadow:0 12px 30px rgba(0,0,0,0.5),0 0 22px rgba(0,230,118,0.45);}
@keyframes avatar-bob{from{transform:translateY(1px) rotate(-4deg);}to{transform:translateY(-3px) rotate(4deg);}}
@keyframes route-flow{to{stroke-dashoffset:-44;}}
.map-node-wrap{position:relative;z-index:2;width:100%;display:flex;flex-direction:column;}
.map-node-wrap.route-left{align-items:flex-start;padding-left:14%;}
.map-node-wrap.route-right{align-items:flex-end;padding-right:14%;}
.map-connector{position:relative;z-index:2;width:4px;height:50px;margin:0 auto;border-radius:999px;background:transparent;}
.map-connector.done{background:transparent;}
.map-node{position:relative;width:218px;min-height:68px;cursor:default;
  display:grid;grid-template-columns:50px 1fr 34px;align-items:center;gap:9px;
  padding:9px 10px;border-radius:22px;background:rgba(4,7,16,0.95);
  border:2px solid var(--node-color,rgba(68,138,255,0.74));backdrop-filter:blur(14px);
  box-shadow:0 12px 28px rgba(0,0,0,0.36),inset 0 1px 0 rgba(255,255,255,0.08),0 0 0 1px rgba(0,0,0,0.45);
  transition:transform .2s,box-shadow .2s,border-color .2s,background .2s;}
.map-node::before{content:"";position:absolute;inset:-2px;border-radius:26px;z-index:-1;
  background:var(--node-color,rgba(68,138,255,0.8));opacity:.18;filter:blur(10px);}
.map-node:hover:not(.locked),.map-node.drag-over{transform:translateY(-4px) scale(1.03);background:rgba(5,9,20,0.98);
  box-shadow:0 18px 38px rgba(0,0,0,0.46),0 0 24px color-mix(in srgb,var(--node-color,rgba(68,138,255,0.8)) 32%,transparent);}
.map-node.done{border-color:rgba(0,230,118,0.78);}
.map-node.done::before{background:var(--green);opacity:.2;}
.map-node.active-node{border-color:rgba(255,215,64,0.72);animation:pulse-node 2.2s infinite;}
.map-node.active-node::before{background:var(--yellow);opacity:.22;}
.map-node.locked{opacity:.48;cursor:not-allowed;filter:grayscale(.75);}
@keyframes pulse-node{0%,100%{box-shadow:0 0 0 4px rgba(255,215,64,0.13),0 12px 28px rgba(0,0,0,0.32);}50%{box-shadow:0 0 0 8px rgba(255,215,64,0.06),0 18px 38px rgba(0,0,0,0.4);}}
.node-icon-wrap{position:relative;display:flex;align-items:center;justify-content:center;}
.node-index{position:absolute;left:-8px;top:-12px;min-width:26px;height:26px;border-radius:50%;
  display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,var(--yellow),#fff2a6);
  box-shadow:0 4px 12px rgba(0,0,0,0.28);z-index:2;}
.node-index strong{font-size:11px;line-height:1;color:#101018;}
.node-icon{width:48px;height:48px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:23px;flex-shrink:0;
  box-shadow:inset 0 0 0 1px rgba(255,255,255,0.1),0 8px 18px rgba(0,0,0,0.24);}
.node-info{min-width:0;}
.node-info h3{font-size:15px;font-weight:900;letter-spacing:.5px;text-transform:uppercase;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.node-info p,.node-formula{display:none;}
.node-meta{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:6px;}
.node-status{width:34px;height:34px;border-radius:50%;display:flex;align-items:center;justify-content:center;
  flex-shrink:0;font-size:16px;background:rgba(255,255,255,0.13);border:1px solid rgba(255,255,255,0.14);
  box-shadow:inset 0 0 0 1px rgba(255,255,255,0.04);}
.map-node.active-node .node-status{background:rgba(255,215,64,0.22);border-color:rgba(255,215,64,0.45);color:var(--yellow);}
.map-node.done .node-status{background:rgba(0,230,118,0.18);border-color:rgba(0,230,118,0.35);color:var(--green);}
.node-xp,.node-tag{display:inline-flex;align-items:center;font-size:10px;font-weight:900;
  padding:3px 8px;border-radius:999px;background:rgba(255,215,64,0.16);color:var(--yellow);}
.node-tag.opt{background:rgba(224,64,251,0.15);color:#f08cff;}
.node-tag.min{background:rgba(255,255,255,0.08);color:var(--muted);}
.node-stars{font-size:14px;margin-top:4px;}

/* UNIDAD SEPARADOR */
.unit-sep{position:relative;z-index:2;width:min(100%,540px);border-radius:999px;padding:10px 14px;margin:18px 0 6px;
  display:flex;align-items:center;gap:10px;border:1px solid rgba(255,255,255,0.14);
  background:rgba(4,7,16,0.9);backdrop-filter:blur(12px);box-shadow:0 10px 24px rgba(0,0,0,0.22);}
.unit-sep.can-toggle{cursor:pointer;transition:transform .2s,border-color .2s,box-shadow .2s;}
.unit-sep.can-toggle:hover{transform:translateY(-2px);box-shadow:0 14px 30px rgba(0,0,0,0.3),0 0 18px rgba(0,230,118,0.12);}
.unit-sep.active-u{border-color:rgba(68,138,255,0.58);background:rgba(4,7,16,0.92);}
.unit-sep.done-u{border-color:rgba(0,230,118,0.54);background:rgba(4,7,16,0.92);}
.unit-sep.locked-u{opacity:.4;}
.unit-sep-icon{font-size:22px;}
.unit-sep-info{flex:1;}
.unit-sep-title{font-size:13px;font-weight:900;color:var(--text);}
.unit-sep-desc{font-size:11px;color:var(--muted);margin-top:2px;}
.unit-sep-badge{font-size:11px;font-weight:800;padding:3px 9px;border-radius:20px;}
.unit-toggle-icon{display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;border-radius:50%;
  margin-left:8px;background:rgba(255,255,255,0.08);color:var(--green);font-size:13px;font-weight:900;transition:transform .2s;}
.unit-sep[aria-expanded="true"] .unit-toggle-icon{transform:rotate(180deg);}
.unit-lessons{position:relative;z-index:2;width:100%;display:contents;}
.unit-lessons.collapsed{display:none;}
.badge-done{background:rgba(0,230,118,0.15);color:var(--green);}
.badge-prog{background:rgba(68,138,255,0.15);color:var(--blue);}
.badge-lock{background:rgba(255,255,255,0.06);color:var(--muted);}

/* RANKING */
.rank-tab{padding:8px 16px;border-radius:20px;font-size:13px;font-weight:800;cursor:pointer;
  border:1px solid var(--border);background:rgba(255,255,255,0.05);color:var(--muted);
  transition:all .2s;font-family:'Nunito',sans-serif;}
.rank-tab.active{background:rgba(255,215,64,0.15);border-color:var(--yellow);color:var(--yellow);}
.rank-pos-wrap{display:flex;flex-direction:column;align-items:center;gap:2px;flex-shrink:0;min-width:44px;}
.rank-num{font-size:14px;font-weight:900;}
.rank-num.gold{color:var(--yellow);}
.rank-num.silver{color:#ccc;}
.rank-num.bronze{color:#cd7f32;}
.rank-medal{font-size:20px;line-height:1;}
.rank-card{background:rgba(255,255,255,0.05);border:1px solid var(--border);
  border-radius:16px;padding:14px 18px;margin-bottom:10px;display:flex;align-items:center;gap:14px;transition:all .2s;}
.rank-card:hover{background:rgba(255,255,255,0.08);}
.rank-card.me{border-color:var(--yellow);background:rgba(255,215,64,0.06);}
.rank-av{font-size:28px;flex-shrink:0;}
.rank-info{flex:1;}
.rname{font-size:15px;font-weight:800;}
.rsub{font-size:12px;color:var(--muted);}
.rank-xp{font-size:18px;font-weight:900;color:var(--yellow);}

/* LOGROS */
.logros-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;}
.logro-card{background:rgba(255,255,255,0.05);border:1px solid var(--border);
  border-radius:16px;padding:16px;text-align:center;transition:all .2s;}
.logro-card.obtenido{border-color:rgba(255,215,64,0.4);background:rgba(255,215,64,0.05);}
.logro-card.bloqueado{opacity:.35;filter:grayscale(1);}
.logro-icon{font-size:36px;margin-bottom:8px;}
.logro-name{font-size:13px;font-weight:800;margin-bottom:4px;}
.logro-desc{font-size:11px;color:var(--muted);line-height:1.4;}
.logro-xp{display:inline-block;margin-top:6px;font-size:11px;font-weight:800;
  padding:2px 8px;border-radius:10px;background:rgba(255,215,64,0.15);color:var(--yellow);}

/* MODAL */
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,0.75);z-index:200;
  display:none;align-items:flex-start;justify-content:center;backdrop-filter:blur(6px);
  overflow-y:auto;padding:40px 20px;}
.modal-overlay.show{display:flex;}
.modal{background:#12122a;border:1px solid var(--border);border-radius:24px;
  padding:32px;max-width:380px;width:90%;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,0.6);
  margin:auto;}
.modal-icon{font-size:52px;margin-bottom:12px;}
.modal h2{font-size:22px;font-weight:900;margin-bottom:8px;}
.modal p{font-size:14px;color:var(--muted);margin-bottom:24px;line-height:1.6;}
.modal-meta{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;margin-bottom:24px;}
.meta-pill{padding:6px 14px;border-radius:20px;font-size:13px;font-weight:800;}
.meta-pill.xp{background:rgba(255,215,64,0.15);color:var(--yellow);}
.meta-pill.pts{background:rgba(0,230,118,0.15);color:var(--green);}
.modal-btns{display:flex;flex-direction:column;gap:10px;}
.mbtn{padding:13px;border:none;border-radius:14px;font-size:15px;font-weight:900;
  cursor:pointer;font-family:'Nunito',sans-serif;transition:all .2s;}
.mbtn.primary{background:linear-gradient(135deg,var(--green),#00bfa5);color:#000;}
.mbtn.primary:hover{transform:translateY(-2px);box-shadow:0 8px 24px rgba(0,230,118,0.3);}
.mbtn.secondary{background:rgba(255,255,255,0.08);color:var(--text);}

/* TOAST */
.toast{position:fixed;bottom:24px;left:50%;transform:translateX(-50%) translateY(calc(100% + 40px));
  background:#1a1a3a;border:1px solid var(--yellow);border-radius:16px;
  padding:14px 20px;display:flex;align-items:center;gap:12px;z-index:300;
  font-weight:800;opacity:0;visibility:hidden;transition:transform .4s cubic-bezier(.34,1.56,.64,1),opacity .2s ease,visibility 0s linear .4s;box-shadow:0 8px 32px rgba(0,0,0,0.5);
  pointer-events:none;}
.toast.show{transform:translateX(-50%) translateY(0);opacity:1;visibility:visible;transition:transform .4s cubic-bezier(.34,1.56,.64,1),opacity .2s ease;pointer-events:auto;}
.toast.bonus-toast{bottom:90px;border-color:var(--green);}
.toast-icon{font-size:28px;}
.toast-text .tt{font-size:11px;color:var(--yellow);text-transform:uppercase;letter-spacing:.5px;}
.toast-text .tb{font-size:15px;color:var(--text);}

.section-title{font-size:13px;font-weight:900;color:var(--muted);text-transform:uppercase;
  letter-spacing:1px;margin-bottom:16px;padding-bottom:8px;border-bottom:1px solid var(--border);}
.logout-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 13px;border-radius:12px;
  background:rgba(255,64,129,0.12);border:1px solid rgba(255,64,129,0.32);
  color:var(--pink);font-size:12px;font-weight:900;text-decoration:none;cursor:pointer;
  transition:all .2s;}
.logout-btn:hover{background:rgba(255,64,129,0.2);transform:translateY(-1px);color:var(--pink);}
.trial-exit-btn{
  display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:14px;
  background:rgba(255,215,64,0.14);border:1px solid rgba(255,215,64,0.45);
  color:var(--yellow);font-size:12px;font-weight:900;text-decoration:none;
  box-shadow:0 6px 18px rgba(0,0,0,0.22);transition:all .2s;
}
.trial-exit-btn:hover{background:rgba(255,215,64,0.22);transform:translateY(-1px);color:var(--yellow);}

@media (max-width: 900px){
  .header{flex-wrap:wrap;}
  .top-workspace-row{grid-template-columns:1fr;gap:10px;}
  .nav-tabs{justify-content:flex-start;}
  .panel{padding-top:16px;}
  .map-node-wrap.route-left,.map-node-wrap.route-right{align-items:center;padding-left:0;padding-right:0;}
}
@media (max-width: 560px){
  .top-workspace{padding:10px 12px 12px;}
  .topic-link,.ntab{font-size:13px;padding:9px 13px;}
  .map-path{min-height:680px;padding:24px 12px 42px;border-radius:24px;}
  .map-node,.unit-sep{width:min(100%,300px);}
  .map-node{grid-template-columns:48px 1fr 34px;min-height:72px;padding:9px 10px;gap:8px;}
  .node-info h3{font-size:14px;}
  .node-icon{width:46px;height:46px;}
  .node-status{width:34px;height:34px;}
}
/* ── CENTRO 3D ─────────────────────────────── */
#panel-centro{max-width:1280px;padding:14px 14px 60px;}
.centro3d{position:relative;width:100%;height:min(74vh,720px);min-height:420px;border-radius:22px;overflow:hidden;
  background:linear-gradient(180deg,#cfeaff,#fff3d6);box-shadow:0 18px 50px rgba(0,0,0,.35);outline:none;
  touch-action:none;user-select:none;-webkit-user-select:none;}
.centro3d:fullscreen{border-radius:0;height:100%;}
.c3d-canvas{display:block;width:100%;height:100%;}
.c3d-cargando{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-weight:900;color:#37474f;font-size:18px;padding:20px;text-align:center;}
.c3d-ayuda{margin-top:10px;color:var(--muted);font-size:13px;text-align:center;line-height:1.8;}
.c3d-ayuda kbd{display:inline-block;min-width:20px;padding:0 5px;margin:0 1px;border-radius:5px;border:1px solid var(--border);background:rgba(255,255,255,.07);font-family:inherit;font-size:12px;}
.c3d-link{background:none;border:none;color:#4fc3f7;font:inherit;font-weight:800;cursor:pointer;text-decoration:underline;margin-left:6px;}
.c3d-hud{position:absolute;inset:0;pointer-events:none;font-family:'Nunito',sans-serif;}
.c3d-objetivo{position:absolute;top:14px;left:50%;transform:translateX(-50%);display:flex;align-items:center;gap:10px;max-width:calc(100% - 220px);
  background:rgba(255,255,255,.92);color:#263238;padding:8px 16px 8px 10px;border-radius:999px;font-weight:900;font-size:14px;box-shadow:0 6px 18px rgba(0,0,0,.18);}
.c3d-objetivo-txt{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.c3d-flecha{width:28px;height:28px;flex:none;border-radius:50%;background:#ff9100;color:#fff;display:flex;align-items:center;justify-content:center;font-size:14px;}
.c3d-mira{position:absolute;left:50%;top:50%;width:8px;height:8px;margin:-4px 0 0 -4px;border-radius:50%;background:#fff;box-shadow:0 0 0 2px rgba(0,0,0,.35);}
.c3d-aviso{position:absolute;left:50%;bottom:26px;transform:translate(-50%,12px);opacity:0;transition:all .2s;text-align:center;
  background:rgba(255,255,255,.95);color:#263238;padding:12px 22px;border-radius:18px;box-shadow:0 10px 26px rgba(0,0,0,.22);max-width:min(520px,calc(100% - 40px));}
.c3d-aviso.on{opacity:1;transform:translate(-50%,0);}
.c3d-aviso.disponible{border:3px solid #ff9100;} .c3d-aviso.completa{border:3px solid #43a047;} .c3d-aviso.bloqueada{border:3px solid #e53935;}
.c3d-aviso-titulo{font-weight:900;font-size:17px;} .c3d-aviso-sub{font-weight:700;font-size:13px;color:#546e7a;margin-top:2px;}
.c3d-toast{position:absolute;left:16px;bottom:16px;max-width:min(380px,calc(100% - 32px));background:#263238;color:#fff;font-weight:800;font-size:14px;
  padding:12px 16px;border-radius:16px;opacity:0;transform:translateY(10px);transition:all .25s;box-shadow:0 10px 24px rgba(0,0,0,.3);}
.c3d-toast.on{opacity:1;transform:none;}
.c3d-minimapa{position:absolute;top:12px;right:12px;width:130px;height:130px;filter:drop-shadow(0 6px 12px rgba(0,0,0,.25));}
.c3d-botones{position:absolute;top:150px;right:12px;display:flex;flex-direction:column;gap:8px;align-items:flex-end;pointer-events:auto;}
.c3d-btn{border:none;border-radius:999px;background:rgba(255,255,255,.92);color:#263238;font:900 13px 'Nunito',sans-serif;padding:8px 14px;cursor:pointer;box-shadow:0 4px 12px rgba(0,0,0,.2);}
.c3d-btn:hover{background:#fff;}
.c3d-portada{position:absolute;inset:0;display:none;align-items:center;justify-content:center;background:rgba(20,40,70,.35);backdrop-filter:blur(3px);padding:16px;}
.c3d-portada.on{display:flex;}
.c3d-tarjeta{background:#fffaf2;color:#263238;border-radius:26px;padding:26px 28px;max-width:440px;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,.35);}
.c3d-tarjeta h2{font-size:26px;font-weight:900;margin:4px 0;}
.c3d-tarjeta p{font-size:14px;font-weight:700;color:#546e7a;margin:8px 0;line-height:1.45;}
.c3d-tarjeta .c3d-tarjeta-tema{color:#00897b;font-weight:900;font-size:15px;}
.c3d-tarjeta .c3d-tarjeta-ctrl{font-size:12px;background:#eef6ff;border-radius:12px;padding:8px 10px;color:#37474f;}
.c3d-tarjeta-ico{font-size:46px;}
.c3d-entrar{margin-top:10px;border:none;border-radius:999px;padding:12px 34px;font:900 17px 'Nunito',sans-serif;color:#fff;cursor:pointer;
  background:linear-gradient(135deg,#ff9100,#ff5e62);box-shadow:0 8px 0 #c2410c,0 14px 24px rgba(255,94,98,.35);transition:transform .1s;}
.c3d-entrar:active{transform:translateY(4px);box-shadow:0 4px 0 #c2410c;}
.c3d-joy{position:absolute;width:120px;height:120px;border-radius:50%;background:rgba(255,255,255,.25);border:3px solid rgba(255,255,255,.7);display:none;pointer-events:none;}
.c3d-joy.on{display:block;}
.c3d-perilla{position:absolute;left:50%;top:50%;width:54px;height:54px;margin:-27px 0 0 -27px;border-radius:50%;background:rgba(255,255,255,.9);}
.c3d-usar{position:absolute;right:22px;bottom:24px;width:84px;height:84px;border-radius:50%;border:none;display:none;
  background:linear-gradient(135deg,#ff9100,#ff5e62);color:#fff;font:900 17px 'Nunito',sans-serif;box-shadow:0 8px 20px rgba(0,0,0,.3);}
.c3d-usar.on{display:block;}
.c3d-tactil .c3d-mira{display:none;}
.c3d-tactil .c3d-aviso{bottom:120px;}
.c3d-saliendo .c3d-canvas{transition:filter .4s;filter:brightness(1.6) blur(2px);}
@media (max-width:640px){
  .centro3d{height:calc(100vh - 210px);min-height:380px;border-radius:16px;}
  .c3d-minimapa{width:92px;height:92px;}
  .c3d-botones{top:110px;}
  .c3d-objetivo{left:12px;transform:none;max-width:calc(100% - 120px);font-size:12px;}
}
</style>
<?= gameProtectionAssets() ?>
</head>
<body>

<!-- HEADER -->
<div class="header">
  <div class="header-logo">
    <span class="hicon">📊</span>
    <span>Microsoft Quest</span>
    <?php if (isset($_SESSION['modo_prueba']) && $_SESSION['modo_prueba']): ?>
    <span style="background:var(--yellow);color:#000;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:900;margin-left:8px;vertical-align:middle;">MODO PRUEBA · <?= htmlspecialchars($alumno['curso_nombre'] ?? 'Curso') ?></span>
    <?php endif; ?>
  </div>
  <div class="header-pills">
    <div class="pill xp">⭐ <?= number_format($alumno['xp']) ?> XP</div>
    <div class="pill racha">🔥 <?= $alumno['racha'] ?> sem</div>
    <div class="pill nivel">Nv <?= $alumno['nivel'] ?></div>
    <div class="pill pos">#<?= $miPos ?></div>
  </div>
  <div style="display:flex;align-items:center;gap:10px;">
    <div class="user-menu-wrap">
      <button type="button" class="profile-chip" onclick="toggleUserMenu(event)" aria-haspopup="true" aria-expanded="false">
        <span style="font-size:22px;"><?= $av ?></span>
        <span style="font-size:13px;font-weight:800;color:var(--text);max-width:160px;
          overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
          <?= htmlspecialchars($nombreVal) ?>
        </span>
      </button>
      <div class="user-menu" id="user-menu">
        <button type="button" onclick="openProfileModal()"><span>👤</span><span>Perfil</span></button>
        <?php if ($puedeElegirFondo): ?>
        <button type="button" onclick="openBackgroundModal()"><span>🖼️</span><span>Fondo</span></button>
        <?php endif; ?>
      </div>
    </div>
    <?php if (isset($_SESSION['modo_prueba']) && $_SESSION['modo_prueba']): ?>
      <a href="admin/index.php?salir_modo_prueba=1" class="trial-exit-btn">↩ Salir modo prueba</a>
      <a href="logout.php" class="logout-btn">⏻ Salir</a>
    <?php else: ?>
      <a href="logout.php" class="logout-btn">⏻ Salir</a>
    <?php endif; ?>
  </div>
</div>

<div class="top-workspace">
  <div class="top-workspace-row">
    <?php if(count($temasAlumno) >= 1): ?>
    <!-- SELECTOR DE TEMAS -->
    <div class="topic-strip" aria-label="Temas disponibles">
    <?php foreach($temasAlumno as $t):
      $isActiveT = $t['id'] == $temaActivoId;
      $lecsDeT = array_filter($todasLecciones, fn($l) => in_array($l['unidad_id']??-1,
        array_column(array_filter($unidades, fn($u)=>($u['tema_id']??0)==$t['id']),'id')));
      $compT  = count(array_filter($lecsDeT, fn($l)=>($l['completado']??false)));
      $totalT = count($lecsDeT);
    ?>
    <a href="?tema=<?= $t['id'] ?>" class="topic-link <?= $isActiveT ? 'active' : '' ?>">
      <span class="topic-link-icon"><?= $t['icono'] ?></span>
      <?= htmlspecialchars($t['titulo']) ?>
      <?php if($totalT > 0): ?>
      <span class="topic-count"><?= $compT ?>/<?= $totalT ?></span>
      <?php endif; ?>
    </a>
    <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div></div>
    <?php endif; ?>

    <!-- NAV TABS -->
    <div class="nav-tabs" role="tablist" aria-label="Secciones principales">
      <button id="tab-centro" type="button" class="ntab" role="tab" aria-controls="panel-centro" aria-selected="false" onclick="showPanel('centro', this)">🏢 Centro 3D</button>
      <button id="tab-mapa" type="button" class="ntab active" role="tab" aria-controls="panel-mapa" aria-selected="true" onclick="showPanel('mapa', this)">🗺️ Mapa</button>
      <button id="tab-ranking" type="button" class="ntab" role="tab" aria-controls="panel-ranking" aria-selected="false" onclick="showPanel('ranking', this)">🏆 Ranking</button>
      <button id="tab-logros" type="button" class="ntab" role="tab" aria-controls="panel-logros" aria-selected="false" onclick="showPanel('logros', this)">🎖️ Logros</button>
    </div>
  </div>

  <!-- XP BAR -->
  <div class="xp-bar-wrap" aria-label="Barra de progreso de nivel">
    <div class="xp-bar-labels">
      <span>Nivel <?= $alumno['nivel'] ?></span>
      <span><?= $xpAcumulado ?> / <?= $xpNivelActual ?> XP</span>
      <span>Nivel <?= $alumno['nivel']+1 ?></span>
    </div>
    <div class="xp-bar-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $pctNivel ?>" aria-label="Progreso hacia el siguiente nivel">
      <div class="xp-bar-fill" style="width:0%"></div>
    </div>
  </div>
</div>

<!-- PANEL: MAPA -->
<div class="panel active" id="panel-mapa" role="tabpanel" aria-labelledby="tab-mapa">
  <div class="map-path">
    <svg class="mission-route-svg" id="mission-route-svg" aria-hidden="true">
      <defs>
        <filter id="routeGlow" x="-30%" y="-30%" width="160%" height="160%">
          <feGaussianBlur stdDeviation="5" result="blur"/>
          <feMerge>
            <feMergeNode in="blur"/>
            <feMergeNode in="SourceGraphic"/>
          </feMerge>
        </filter>
      </defs>
    </svg>
    <div class="mission-avatar idle" id="mission-avatar" aria-hidden="true"><span><?= $av ?></span></div>
    <?php
    $modoPrueba = $_SESSION['modo_prueba'] ?? false;

    function unidadCompleta(array $lecs): bool {
        if (empty($lecs)) return false;
        foreach ($lecs as $l) {
            if (!($l['obligatoria'] ?? 1)) continue; // optativas no cuentan
            $pct    = ($l['xp_max'] > 0) ? (($l['pts'] ?? 0) / $l['xp_max']) : 0;
            $pctMin = ($l['pct_aprobacion'] ?? 90) / 100;
            if (!($l['completado'] ?? false) || $pct < $pctMin) return false;
        }
        return true;
    }
    function unidadCerradaCurso(array $unidad): bool {
        return !empty($unidad['curso_unidad_cerrada']);
    }
    function unidadActivaCurso(array $unidad): bool {
        return (int)($unidad['curso_unidad_activa'] ?? 1) === 1;
    }

    $nodosRenderizados = 0;
    // Datos para el Centro 3D: mismo cálculo de bloqueos que el mapa.
    $mundo3d = [];
    $unidadActivaInicialAsignada = false;
    $unidadAnteriorRenderizada = null;
    $lecsUnidadAnterior = [];

    // Si hay unidades, mostrar por unidad
    if (!empty($unidades)) {
        foreach ($unidades as $unidad):
            $lecsU = $leccionesPorUnidad[$unidad['id']] ?? [];
            if (empty($lecsU)) continue;

            // Desbloqueo secuencial
            if ($modoPrueba) {
                $uDesbloq = true;
            } elseif (!$temaActivoTrabajable) {
                $uDesbloq = false;
            } else {
                if ($unidadAnteriorRenderizada === null) {
                    $uDesbloq = true;
                } else {
                    $uDesbloq = unidadCompleta($lecsUnidadAnterior) || unidadCerradaCurso($unidadAnteriorRenderizada);
                }
            }
            $uCompleta   = unidadCompleta($lecsU);
            $uActivaCurso = unidadActivaCurso($unidad);
            $uCerrada    = unidadCerradaCurso($unidad);
            $totalLecs   = count($lecsU);
            $completadas = count(array_filter($lecsU, fn($l) => ($l['completado']??false) && (($l['pts']??0)/max($l['xp_max'],1))>=0.9));
            $unitDomId = 'unit-lessons-' . (int)$unidad['id'];
            if (!$uActivaCurso) {
                $uDesbloq = false;
            }
            $unitActiveDefault = $uActivaCurso && $uDesbloq && !$uCompleta && !$uCerrada && !$unidadActivaInicialAsignada;
            if ($unitActiveDefault) {
                $unidadActivaInicialAsignada = true;
            }
            $unitCollapsed = !$unitActiveDefault;
            $mundoUnidad = [
                'id' => (int)$unidad['id'],
                'titulo' => (string)$unidad['titulo'],
                'icono' => (string)($unidad['icono'] ?? '📦'),
                'estado' => !$uActivaCurso ? 'inactiva' : (!$uDesbloq ? 'bloqueada' : ($uCompleta ? 'completa' : ($uCerrada ? 'cerrada' : 'activa'))),
                'lecciones' => [],
            ];

            // Separador de unidad
            if ($nodosRenderizados > 0): ?>
            <div class="map-connector <?= $uCompleta ? 'done' : '' ?>"></div>
            <?php endif; ?>
            <div class="unit-sep can-toggle <?= (!$uDesbloq || !$uActivaCurso) ? 'locked-u' : (($uCompleta || $uCerrada) ? 'done-u' : 'active-u') ?>"
              role="button" tabindex="0" aria-expanded="<?= $unitCollapsed ? 'false' : 'true' ?>" aria-controls="<?= $unitDomId ?>" onclick="toggleUnitLessons(this)" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();toggleUnitLessons(this);}"
              >
              <div class="unit-sep-icon"><?= $unidad['icono'] ?></div>
              <div class="unit-sep-info">
                <div class="unit-sep-title"><?= htmlspecialchars($unidad['titulo']) ?></div>
                <?php if($unidad['descripcion']): ?><div class="unit-sep-desc"><?= htmlspecialchars($unidad['descripcion']) ?></div><?php endif; ?>
              </div>
              <div>
                <?php if(!$uActivaCurso): ?>
                <span class="unit-sep-badge badge-lock">Inactiva</span>
                <span class="unit-toggle-icon">⌄</span>
                <?php elseif(!$uDesbloq): ?>
                <span class="unit-sep-badge badge-lock">🔒 Bloqueada</span>
                <span class="unit-toggle-icon">⌄</span>
                <?php elseif($uCerrada && !$uCompleta): ?>
                <span class="unit-sep-badge badge-lock">⏳ Cerrada</span>
                <span class="unit-toggle-icon">⌄</span>
                <?php elseif($uCompleta): ?>
                <span class="unit-sep-badge badge-done">✅ Lista</span>
                <span class="unit-toggle-icon">⌄</span>
                <?php else: ?>
                <span class="unit-sep-badge badge-prog"><?= $completadas ?>/<?= $totalLecs ?></span>
                <span class="unit-toggle-icon">⌄</span>
                <?php endif; ?>
              </div>
            </div>

            <div class="unit-lessons <?= $unitCollapsed ? 'collapsed' : '' ?>" id="<?= $unitDomId ?>">
            <?php foreach ($lecsU as $j => $lec):
              $pts   = intval($lec['pts'] ?? 0);
              $xpMax = intval($lec['xp_max']);
              $pct   = $xpMax > 0 ? ($pts / $xpMax) : 0;
              $completado = ($lec['completado'] ?? false) && $pct >= 0.9;
              $stars = $completado ? ($pct >= .95 ? 3 : ($pct >= .92 ? 2 : 1)) : 0;

              if ($modoPrueba) {
                  $locked = false;
              } else {
                  if (!$uActivaCurso || !$uDesbloq || !$temaActivoTrabajable || ($uCerrada && !$completado)) { $locked = true; }
                  elseif ($j === 0) { $locked = false; }
                  else {
                      // Solo bloquea si la lección anterior es obligatoria y no está completada
                      $prevObl = ($lecsU[$j-1]['obligatoria'] ?? 1);
                      $prevPct = ($lecsU[$j-1]['xp_max']>0) ? (($lecsU[$j-1]['pts']??0)/$lecsU[$j-1]['xp_max']) : 0;
                      $prevPctMin = ($lecsU[$j-1]['pct_aprobacion'] ?? 90) / 100;
                      $locked = $prevObl && (!($lecsU[$j-1]['completado']??false) || $prevPct < $prevPctMin);
                  }
              }

              $nodeClass  = $locked ? 'locked' : ($completado ? 'done' : 'active-node');
              $statusIcon = $locked ? '🔒' : ($completado ? '✅' : '▶');
              $mundoUnidad['lecciones'][] = [
                  'id' => (int)$lec['id'], 'titulo' => (string)$lec['titulo'], 'icono' => (string)$lec['icono'],
                  'color' => (string)$lec['color'], 'xp' => $xpMax, 'pts' => $pts, 'estrellas' => $stars,
                  'estado' => $locked ? 'bloqueada' : ($completado ? 'completa' : 'disponible'),
              ];
              $missionNumber = sprintf('%02d', $nodosRenderizados + 1);
              $routeClass = ($nodosRenderizados % 2 === 0) ? 'route-left' : 'route-right';
            ?>
            <div class="map-connector <?= ($j > 0 && !$locked) ? 'done' : '' ?>"></div>
            <div class="map-node-wrap <?= $routeClass ?>">
              <div class="map-node <?= $nodeClass ?>" style="--node-color:<?= htmlspecialchars($lec['color']) ?>;"
                <?php if(!$locked): ?>
                data-id="<?= $lec['id'] ?>"
                data-titulo="<?= htmlspecialchars($lec['titulo'], ENT_QUOTES) ?>"
                data-desc="<?= htmlspecialchars($lec['descripcion']??'', ENT_QUOTES) ?>"
                data-icono="<?= htmlspecialchars($lec['icono'], ENT_QUOTES) ?>"
                data-color="<?= htmlspecialchars($lec['color'], ENT_QUOTES) ?>"
                data-xpmax="<?= $xpMax ?>"
                data-pts="<?= $pts ?>"
                data-stars="<?= $stars ?>"
                data-archivo="<?= htmlspecialchars($lec['archivo'], ENT_QUOTES) ?>"
                <?php endif; ?>>
                <div class="node-icon-wrap">
                  <div class="node-index"><strong><?= $missionNumber ?></strong></div>
                  <div class="node-icon" style="background:<?= htmlspecialchars($lec['color']) ?>22;"><?= $lec['icono'] ?></div>
                </div>
                <div class="node-info">
                  <h3><?= htmlspecialchars($lec['titulo']) ?></h3>
                  <div class="node-meta">
                    <div class="node-xp">⭐ <?= $xpMax ?> XP</div>
                    <?php if(!($lec['obligatoria']??1)): ?>
                    <span class="node-tag opt">Optativa</span>
                    <?php endif; ?>
                    <?php if(($lec['pct_aprobacion']??90) != 90): ?>
                    <span class="node-tag min">Min <?= $lec['pct_aprobacion'] ?>%</span>
                    <?php endif; ?>
                  </div>
                  <?php if ($stars > 0): ?><div class="node-stars"><?= str_repeat('⭐',$stars).str_repeat('☆',3-$stars) ?></div><?php endif; ?>
                </div>
                <div class="node-status"><?= $statusIcon ?></div>
              </div>
            </div>
            <?php $nodosRenderizados++; endforeach; ?>
            </div>
            <?php
            $mundo3d[] = $mundoUnidad;
            $unidadAnteriorRenderizada = $unidad;
            $lecsUnidadAnterior = $lecsU;
            endforeach;

    } else {
        // Sin unidades: mostrar todas las lecciones en orden
        foreach ($todasLecciones as $i => $lec):
          $pts   = intval($lec['pts'] ?? 0);
          $xpMax = intval($lec['xp_max']);
          $pct   = $xpMax > 0 ? ($pts / $xpMax) : 0;
          $completado = ($lec['completado'] ?? false) && $pct >= 0.9;
          $stars = $completado ? ($pct >= .95 ? 3 : ($pct >= .92 ? 2 : 1)) : 0;
          if ($modoPrueba) {
              $locked = false;
          } else {
              if ($i === 0) {
                  $locked = false;
              } else {
                  $prevObl    = ($todasLecciones[$i-1]['obligatoria'] ?? 1);
                  $prevPct    = max($todasLecciones[$i-1]['xp_max'],1) > 0
                                ? (($todasLecciones[$i-1]['pts']??0) / max($todasLecciones[$i-1]['xp_max'],1))
                                : 0;
                  $prevPctMin = ($todasLecciones[$i-1]['pct_aprobacion'] ?? 90) / 100;
                  $locked     = $prevObl && (!($todasLecciones[$i-1]['completado']??false) || $prevPct < $prevPctMin);
              }
          }
          $nodeClass = $locked ? 'locked' : ($completado ? 'done' : 'active-node');
          $statusIcon = $locked ? '🔒' : ($completado ? '✅' : '▶');
          if (!$mundo3d) { $mundo3d[] = ['id' => 0, 'titulo' => 'Lecciones', 'icono' => '📚', 'estado' => 'activa', 'lecciones' => []]; }
          $mundo3d[0]['lecciones'][] = [
              'id' => (int)$lec['id'], 'titulo' => (string)$lec['titulo'], 'icono' => (string)$lec['icono'],
              'color' => (string)$lec['color'], 'xp' => $xpMax, 'pts' => $pts, 'estrellas' => $stars,
              'estado' => $locked ? 'bloqueada' : ($completado ? 'completa' : 'disponible'),
          ];
          $missionNumber = sprintf('%02d', $i + 1);
          $routeClass = ($i % 2 === 0) ? 'route-left' : 'route-right';
          if ($i > 0): ?><div class="map-connector <?= ($todasLecciones[$i-1]['completado']??false) ? 'done' : '' ?>"></div><?php endif; ?>
          <div class="map-node-wrap <?= $routeClass ?>">
            <div class="map-node <?= $nodeClass ?>" style="--node-color:<?= htmlspecialchars($lec['color']) ?>;"
              <?php if(!$locked): ?>
              data-id="<?= $lec['id'] ?>"
              data-titulo="<?= htmlspecialchars($lec['titulo'], ENT_QUOTES) ?>"
              data-desc="<?= htmlspecialchars($lec['descripcion']??'', ENT_QUOTES) ?>"
              data-icono="<?= htmlspecialchars($lec['icono'], ENT_QUOTES) ?>"
              data-color="<?= htmlspecialchars($lec['color'], ENT_QUOTES) ?>"
              data-xpmax="<?= $xpMax ?>"
              data-pts="<?= $pts ?>"
              data-stars="<?= $stars ?>"
              data-archivo="<?= htmlspecialchars($lec['archivo'], ENT_QUOTES) ?>"
              <?php endif; ?>>
              <div class="node-icon-wrap">
                <div class="node-index"><strong><?= $missionNumber ?></strong></div>
                <div class="node-icon" style="background:<?= htmlspecialchars($lec['color']) ?>22;"><?= $lec['icono'] ?></div>
              </div>
              <div class="node-info">
                <h3><?= htmlspecialchars($lec['titulo']) ?></h3>
                <div class="node-meta">
                  <div class="node-xp">⭐ <?= $xpMax ?> XP</div>
                </div>
                <?php if ($stars > 0): ?><div class="node-stars"><?= str_repeat('⭐',$stars).str_repeat('☆',3-$stars) ?></div><?php endif; ?>
              </div>
              <div class="node-status"><?= $statusIcon ?></div>
            </div>
          </div>
        <?php endforeach;
    }
    ?>
  </div>
</div>

<!-- PANEL: CENTRO 3D (se arma con assets/js/centro3d.js) -->
<div class="panel" id="panel-centro" role="tabpanel" aria-labelledby="tab-centro">
  <div id="centro3d" class="centro3d" tabindex="-1">
    <div class="c3d-cargando" id="c3d-cargando">🏗️ Armando el centro de informática…</div>
  </div>
  <p class="c3d-ayuda">Caminá con <kbd>W</kbd><kbd>A</kbd><kbd>S</kbd><kbd>D</kbd> o las flechas, mirá con el mouse y usá las computadoras con <kbd>E</kbd>. En el celular: joystick a la izquierda, deslizá a la derecha para mirar.
    <button type="button" class="c3d-link" onclick="showPanel('mapa', document.getElementById('tab-mapa'))">Ver el mapa clásico</button></p>
</div>
<script type="application/json" id="centro3d-datos"><?= json_encode([
    'tema' => $temaActivo ? ['id' => (int)$temaActivo['id'], 'titulo' => (string)$temaActivo['titulo'], 'icono' => (string)($temaActivo['icono'] ?? '📘')] : null,
    'alumno' => ['nombre' => (string)(preg_split('/\s+/', trim((string)($alumno['nombre'] ?? '')))[0] ?? '')],
    'modoPrueba' => (bool)$modoPrueba,
    'unidades' => $mundo3d,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>

<!-- PANEL: RANKING -->
<div class="panel" id="panel-ranking" role="tabpanel" aria-labelledby="tab-ranking">
  <div class="section-title">🏆 Ranking</div>
  <div style="display:flex;gap:6px;margin-bottom:20px;flex-wrap:wrap;">
    <button class="rank-tab active" id="rtab-curso" onclick="switchRanking('curso')">🎓 Mi curso</button>
    <button class="rank-tab" id="rtab-promo" onclick="switchRanking('promo')">📚 Mi promoción</button>
    <button class="rank-tab" id="rtab-colegio" onclick="switchRanking('colegio')">🏫 Colegio</button>
  </div>
  <div id="ranking-list"><div style="text-align:center;color:var(--muted);padding:40px;">Cargando...</div></div>
</div>

<!-- PANEL: LOGROS -->
<div class="panel" id="panel-logros" role="tabpanel" aria-labelledby="tab-logros">
  <div class="section-title">🎖️ Logros desbloqueados (<?= count($misLogros) ?>)</div>
  <div class="logros-grid">
    <?php
    $todosLogros = db()->query("SELECT * FROM eq_logros WHERE activo=1 ORDER BY xp_bonus")->fetchAll();
    foreach ($todosLogros as $lg):
      $obtenido = in_array($lg['clave'], $misLogroIds);
    ?>
    <div class="logro-card <?= $obtenido ? 'obtenido' : 'bloqueado' ?>">
      <div class="logro-icon"><?= $lg['icono'] ?></div>
      <div class="logro-name"><?= htmlspecialchars($lg['nombre']) ?></div>
      <div class="logro-desc"><?= htmlspecialchars($lg['descripcion']??'') ?></div>
      <div class="logro-xp">+<?= $lg['xp_bonus'] ?> XP</div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- MODAL -->
<div class="modal-overlay" id="modal">
  <div class="modal">
    <div class="modal-icon" id="m-icon">📗</div>
    <h2 id="m-title">Lección</h2>
    <p id="m-desc"></p>
    <div class="modal-meta">
      <div class="meta-pill xp" id="m-xp">⭐ XP</div>
      <div class="meta-pill pts" id="m-pts" style="display:none"></div>
    </div>
    <div class="modal-btns">
      <button class="mbtn primary" id="m-btn-ir">🚀 ¡Empezar lección!</button>
      <button class="mbtn secondary" onclick="closeModal()">Cancelar</button>
    </div>
  </div>
</div>

<!-- PERFIL -->
<div class="modal-overlay" id="profile-modal">
  <div class="modal">
    <div class="modal-icon"><?= $av ?></div>
    <h2>Mi perfil</h2>
    <?php if ($perfilMsg): ?><div class="profile-msg <?= $perfilTipo ?>"><?= htmlspecialchars($perfilMsg) ?></div><?php endif; ?>
    <?php if (!empty($alumno['is_admin'])): ?>
      <p>En modo prueba los datos no se modifican.</p>
      <div class="modal-btns"><button class="mbtn secondary" onclick="closeProfileModal()">Cerrar</button></div>
    <?php else: ?>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="actualizar_perfil">
      <input type="hidden" name="avatar" id="profile-avatar-val" value="<?= (int)$alumno['avatar'] ?>">
      <div class="profile-field" style="display:flex;gap:12px;">
        <div style="flex:1;">
          <label>Nombre</label>
          <input name="nombre_perfil" value="<?= htmlspecialchars($nombreVal) ?>" required style="width:100%;">
        </div>
        <div style="flex:1;">
          <label>Apellido</label>
          <input name="apellido_perfil" value="<?= htmlspecialchars($apellidoVal) ?>" required style="width:100%;">
        </div>
      </div>
      <div class="profile-field">
        <label>Correo</label>
        <input type="email" name="email" value="<?= htmlspecialchars($alumno['email'] ?? '') ?>" required>
      </div>
      <div class="profile-field">
        <label>Curso</label>
        <input value="<?= htmlspecialchars($cursoNombrePerfil) ?>" readonly>
      </div>
      <div class="profile-field">
        <label>Nueva contraseña</label>
        <input type="password" name="password" placeholder="Dejar vacío para no cambiar">
      </div>
      <div class="profile-field">
        <label>Avatar</label>
        <div class="profile-avatar-note">Podés elegir uno de la lista o escribir un emoji nuevo. Solo se guarda un emoji.</div>
        <div class="profile-avatar-grid">
          <?php for($i=1;$i<=10;$i++): ?>
          <button type="button" class="profile-avatar <?= (empty($alumno['avatar_custom']) && $i==(int)$alumno['avatar'])?'selected':'' ?>" onclick="selectProfileAvatar(<?= $i ?>, this)"><?= $avatares[$i] ?></button>
          <?php endfor; ?>
        </div>
        <div class="profile-custom-avatar">
          <input name="avatar_custom" id="profile-avatar-custom" value="<?= htmlspecialchars($alumno['avatar_custom'] ?? '') ?>" maxlength="8" placeholder="✨" oninput="selectProfileCustomAvatar(this)">
          <span>Tipo de objeto permitido: emoji, por ejemplo ✨, 🚀, 🧠 o 📚.</span>
        </div>
      </div>
      <div class="modal-btns">
        <button class="mbtn primary" type="submit">Guardar cambios</button>
        <button class="mbtn secondary" type="button" onclick="closeProfileModal()">Cancelar</button>
      </div>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php if ($puedeElegirFondo): ?>
<!-- FONDO -->
<div class="modal-overlay" id="background-modal">
  <div class="modal background-modal">
    <div class="modal-icon">🖼️</div>
    <h2>Fondo del mapa</h2>
    <?php if ($fondoMsg): ?><div class="profile-msg <?= $fondoTipo ?>"><?= htmlspecialchars($fondoMsg) ?></div><?php endif; ?>
    <form method="POST" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="actualizar_fondo">
      <div class="profile-field">
        <label>Cargar imagen</label>
        <input type="file" name="nuevo_fondo" accept="image/png,image/jpeg,image/webp">
        <div class="profile-avatar-note">Cada alumno puede tener una sola imagen propia. Si subís otra, reemplaza la anterior.</div>
      </div>
      <div class="profile-field">
        <label>Elegir fondo</label>
        <div class="background-choice-list">
          <?php $alumnoFondoActual = normalizeStudentMapBackgroundChoice($alumno['fondo_mapa'] ?? '', $alumno); ?>
          <label class="background-choice">
            <input type="radio" name="fondo_mapa" value="" <?= !$alumnoFondoActual ? 'checked' : '' ?>>
            <span>Fondo predeterminado del curso</span>
          </label>
          <?php foreach ($mapBgChoices as $bgPath => $bgLabel): ?>
          <label class="background-choice">
            <input type="radio" name="fondo_mapa" value="<?= htmlspecialchars($bgPath) ?>" <?= $alumnoFondoActual === $bgPath ? 'checked' : '' ?>>
            <span>Mi fondo: <?= htmlspecialchars($bgLabel) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="modal-btns">
        <button class="mbtn primary" type="submit">Guardar fondo</button>
        <button class="mbtn secondary" type="button" onclick="closeBackgroundModal()">Cancelar</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- TOAST logros -->
<div class="toast" id="toast" role="status" aria-live="polite">
  <div class="toast-icon" id="toast-icon">🏅</div>
  <div class="toast-text">
    <div class="tt">¡Nuevo logro desbloqueado!</div>
    <div class="tb" id="toast-name">Nombre</div>
  </div>
</div>

<!-- TOAST bonus primer intento -->
<div class="toast bonus-toast" id="toast-bonus" role="status" aria-live="polite">
  <div class="toast-icon">⚡</div>
  <div class="toast-text">
    <div class="tt" style="color:var(--green);">¡Primera vez! Bonus</div>
    <div class="tb" id="toast-bonus-xp">+10 XP extra</div>
  </div>
</div>

<script>
const alumnoId = <?= (int)$alumno['id'] ?>;
const avatares = ['','🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];

// Escapa texto que viene de la BD antes de meterlo en innerHTML (los nombres los escriben los alumnos).
function escapeHtml(text) {
  return String(text ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
}
let rankingActual = 'curso';

function toggleUserMenu(event) {
  event.stopPropagation();
  const menu = document.getElementById('user-menu');
  const btn = event.currentTarget;
  const show = !menu?.classList.contains('show');
  document.querySelectorAll('.user-menu.show').forEach(m => m.classList.remove('show'));
  if (menu && show) {
    menu.classList.add('show');
    btn?.setAttribute('aria-expanded', 'true');
  } else {
    btn?.setAttribute('aria-expanded', 'false');
  }
}
function closeUserMenu() {
  document.querySelectorAll('.user-menu.show').forEach(m => m.classList.remove('show'));
  document.querySelectorAll('.profile-chip[aria-expanded="true"]').forEach(b => b.setAttribute('aria-expanded', 'false'));
}
function openProfileModal() {
  closeUserMenu();
  document.getElementById('profile-modal')?.classList.add('show');
}
function openBackgroundModal() {
  closeUserMenu();
  document.getElementById('background-modal')?.classList.add('show');
}
function closeProfileModal() {
  document.getElementById('profile-modal')?.classList.remove('show');
}
function closeBackgroundModal() {
  document.getElementById('background-modal')?.classList.remove('show');
}
document.addEventListener('click', closeUserMenu);
function selectProfileAvatar(n, el) {
  document.getElementById('profile-avatar-val').value = n;
  const custom = document.getElementById('profile-avatar-custom');
  if (custom) custom.value = '';
  document.querySelectorAll('.profile-avatar').forEach(a => a.classList.remove('selected'));
  el.classList.add('selected');
}
function selectProfileCustomAvatar(input) {
  if (input.value.trim()) {
    document.querySelectorAll('.profile-avatar').forEach(a => a.classList.remove('selected'));
  }
}
<?php if ($perfilMsg): ?>
window.addEventListener('DOMContentLoaded', openProfileModal);
<?php endif; ?>
<?php if ($fondoMsg): ?>
window.addEventListener('DOMContentLoaded', openBackgroundModal);
<?php endif; ?>

function missionRouteState(node) {
  if (node.classList.contains('locked')) return 'locked';
  if (node.classList.contains('done')) return 'done';
  return 'active';
}
function missionRouteSegmentState(fromNode, toNode) {
  if (toNode.classList.contains('locked')) return 'locked';
  if (fromNode.classList.contains('done') && toNode.classList.contains('done')) return 'done';
  return 'active';
}
function missionRoutePath(a, b) {
  const tension = Math.max(70, Math.min(220, Math.abs(b.x - a.x) * 0.52));
  const direction = b.x >= a.x ? 1 : -1;
  const c1x = a.x + direction * tension;
  const c2x = b.x - direction * tension;
  const midLift = Math.min(38, Math.abs(b.y - a.y) * 0.18);
  return `M ${a.x.toFixed(1)} ${a.y.toFixed(1)} C ${c1x.toFixed(1)} ${(a.y + midLift).toFixed(1)}, ${c2x.toFixed(1)} ${(b.y - midLift).toFixed(1)}, ${b.x.toFixed(1)} ${b.y.toFixed(1)}`;
}
function createRoutePath(d, className) {
  const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
  path.setAttribute('d', d);
  path.setAttribute('class', className);
  return path;
}
function createRouteDot(point, state) {
  const dot = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
  dot.setAttribute('cx', point.x.toFixed(1));
  dot.setAttribute('cy', point.y.toFixed(1));
  dot.setAttribute('r', '6');
  dot.setAttribute('class', `mission-route-dot ${state}`);
  return dot;
}
let missionAvatarChallenge = null;
let missionAvatarDragReady = false;
function positionMissionAvatar(point) {
  const avatar = document.getElementById('mission-avatar');
  if (!avatar || !point) return;
  avatar.style.display = 'flex';
  avatar.classList.add('idle');
  avatar.classList.remove('dragging', 'wrong', 'arrived');
  avatar.style.offsetPath = '';
  avatar.style.offsetDistance = '';
  avatar.style.left = `${point.x.toFixed(1)}px`;
  avatar.style.top = `${point.y.toFixed(1)}px`;
}
function closestDistanceToPath(path, point) {
  if (!path) return Infinity;
  const length = path.getTotalLength();
  let best = Infinity;
  const steps = Math.max(48, Math.min(140, Math.ceil(length / 7)));
  for (let i = 0; i <= steps; i++) {
    const p = path.getPointAtLength((length * i) / steps);
    const dist = Math.hypot(p.x - point.x, p.y - point.y);
    if (dist < best) best = dist;
  }
  return best;
}
function configureMissionAvatarChallenge(points, activePaths) {
  const avatar = document.getElementById('mission-avatar');
  if (!avatar || !points.length) return;
  const activeIndex = points.findIndex(point => point.state === 'active');

  if (activeIndex === -1) {
    const target = points[points.length - 1];
    missionAvatarChallenge = {
      paths: [],
      start: target,
      target,
      targets: [target],
      tolerance: 0,
      arrivedDistance: 0,
      dragging: false,
      instant: true
    };
    positionMissionAvatar(target);
    return;
  }

  const startIndex = activeIndex > 0 ? activeIndex - 1 : 0;
  const startPoint = points[startIndex];
  const targets = points.slice(activeIndex).filter(point => point.state !== 'locked');

  if (targets.length === 0 || activePaths.length === 0) {
    missionAvatarChallenge = {
      paths: [],
      start: startPoint,
      target: startPoint,
      targets: [startPoint],
      tolerance: 0,
      arrivedDistance: 0,
      dragging: false,
      instant: true
    };
    positionMissionAvatar(startPoint);
    return;
  }

  missionAvatarChallenge = {
    paths: activePaths,
    start: startPoint,
    target: targets[0], // for backwards compatibility
    targets: targets,
    tolerance: 30,
    arrivedDistance: 28,
    dragging: false
  };
  positionMissionAvatar(startPoint);
}
function enterMissionFromAvatar(target) {
  const lessonId = target?.node?.dataset?.id;
  if (!lessonId) return;
  window.location.href = 'leccion.php?id=' + encodeURIComponent(lessonId);
}
function resetMissionAvatarChallenge() {
  if (!missionAvatarChallenge) return;
  const avatar = document.getElementById('mission-avatar');
  if (!avatar) return;
  avatar.classList.remove('dragging', 'arrived');
  avatar.classList.add('wrong');
  if (missionAvatarChallenge.targets) {
    missionAvatarChallenge.targets.forEach(t => t.node.classList.remove('drag-over'));
  }
  window.setTimeout(() => positionMissionAvatar(missionAvatarChallenge.start), 180);
}
function setupMissionAvatarDrag() {
  if (missionAvatarDragReady) return;
  const map = document.querySelector('.map-path');
  const avatar = document.getElementById('mission-avatar');
  if (!map || !avatar) return;
  missionAvatarDragReady = true;

  avatar.addEventListener('pointerdown', event => {
    if (!missionAvatarChallenge) return;
    event.preventDefault();
    if (missionAvatarChallenge.instant) {
      enterMissionFromAvatar(missionAvatarChallenge.target);
      return;
    }
    missionAvatarChallenge.dragging = true;
    avatar.setPointerCapture?.(event.pointerId);
    avatar.classList.remove('idle', 'wrong', 'arrived');
    avatar.classList.add('dragging');
  });

  avatar.addEventListener('pointermove', event => {
    if (!missionAvatarChallenge?.dragging) return;
    const rect = map.getBoundingClientRect();
    const point = {
      x: event.clientX - rect.left,
      y: event.clientY - rect.top
    };

    let minDistance = Infinity;
    for (const path of missionAvatarChallenge.paths) {
      const dist = closestDistanceToPath(path, point);
      if (dist < minDistance) {
        minDistance = dist;
      }
    }

    if (minDistance > missionAvatarChallenge.tolerance) {
      missionAvatarChallenge.dragging = false;
      avatar.releasePointerCapture?.(event.pointerId);
      resetMissionAvatarChallenge();
      return;
    }
    avatar.style.left = `${point.x.toFixed(1)}px`;
    avatar.style.top = `${point.y.toFixed(1)}px`;

    let currentTargetHovered = null;
    for (const target of missionAvatarChallenge.targets) {
      const dist = Math.hypot(point.x - target.x, point.y - target.y);
      if (dist <= missionAvatarChallenge.arrivedDistance) {
        currentTargetHovered = target.node;
      }
    }
    missionAvatarChallenge.targets.forEach(t => t.node.classList.remove('drag-over'));
    if (currentTargetHovered) {
      currentTargetHovered.classList.add('drag-over');
    }
  });

  avatar.addEventListener('pointerup', event => {
    if (!missionAvatarChallenge?.dragging) return;
    missionAvatarChallenge.dragging = false;
    avatar.releasePointerCapture?.(event.pointerId);

    if (missionAvatarChallenge.targets) {
      missionAvatarChallenge.targets.forEach(t => t.node.classList.remove('drag-over'));
    }

    const rect = map.getBoundingClientRect();
    const point = {
      x: event.clientX - rect.left,
      y: event.clientY - rect.top
    };

    let closestTarget = null;
    let minTargetDist = Infinity;
    for (const target of missionAvatarChallenge.targets) {
      const dist = Math.hypot(point.x - target.x, point.y - target.y);
      if (dist < minTargetDist) {
        minTargetDist = dist;
        closestTarget = target;
      }
    }

    if (closestTarget && minTargetDist <= missionAvatarChallenge.arrivedDistance) {
      avatar.classList.remove('dragging');
      positionMissionAvatar(closestTarget);
      avatar.classList.add('arrived');
      window.setTimeout(() => enterMissionFromAvatar(closestTarget), 180);
    } else {
      resetMissionAvatarChallenge();
    }
  });

  avatar.addEventListener('pointercancel', event => {
    if (!missionAvatarChallenge?.dragging) return;
    missionAvatarChallenge.dragging = false;
    avatar.releasePointerCapture?.(event.pointerId);
    if (missionAvatarChallenge.targets) {
      missionAvatarChallenge.targets.forEach(t => t.node.classList.remove('drag-over'));
    }
    resetMissionAvatarChallenge();
  });
}
function toggleUnitLessons(header) {
  const targetId = header?.getAttribute('aria-controls');
  const lessons = targetId ? document.getElementById(targetId) : null;
  if (!lessons) return;
  const willOpen = lessons.classList.contains('collapsed');
  lessons.classList.toggle('collapsed', !willOpen);
  header.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
  requestAnimationFrame(drawMissionRoute);
}
function drawMissionRoute() {
  const map = document.querySelector('.map-path');
  const svg = document.getElementById('mission-route-svg');
  if (!map || !svg) return;
  const nodes = Array.from(map.querySelectorAll('.map-node')).filter(node => {
    const rect = node.getBoundingClientRect();
    return rect.width > 0 && rect.height > 0;
  });
  const defs = svg.querySelector('defs')?.cloneNode(true);
  svg.replaceChildren();
  if (defs) svg.appendChild(defs);
  if (!nodes.length) {
    missionAvatarChallenge = null;
    const avatar = document.getElementById('mission-avatar');
    if (avatar) avatar.style.display = 'none';
    return;
  }

  const mapRect = map.getBoundingClientRect();
  svg.setAttribute('viewBox', `0 0 ${mapRect.width.toFixed(1)} ${mapRect.height.toFixed(1)}`);
  const points = nodes.map(node => {
    const rect = node.getBoundingClientRect();
    return {
      x: rect.left - mapRect.left + rect.width / 2,
      y: rect.top - mapRect.top + rect.height / 2,
      state: missionRouteState(node),
      node
    };
  });
  const activeIndex = points.findIndex(point => point.state === 'active');
  const activeChallengePaths = [];

  for (let i = 0; i < points.length - 1; i++) {
    const state = missionRouteSegmentState(points[i].node, points[i + 1].node);
    const d = missionRoutePath(points[i], points[i + 1]);
    svg.appendChild(createRoutePath(d, `mission-route-glow ${state}`));
    svg.appendChild(createRoutePath(d, `mission-route-line ${state}`));
    if (state !== 'locked') {
      const hitPath = createRoutePath(d, 'mission-route-hit');
      hitPath.setAttribute('opacity', '0');
      svg.appendChild(hitPath);
      activeChallengePaths.push(hitPath);
    }
  }
  points.forEach(point => svg.appendChild(createRouteDot(point, point.state)));
  configureMissionAvatarChallenge(points, activeChallengePaths);
  setupMissionAvatarDrag();
}
window.addEventListener('DOMContentLoaded', drawMissionRoute);
window.addEventListener('load', drawMissionRoute);
window.addEventListener('resize', () => window.requestAnimationFrame(drawMissionRoute));

// Panel nav — pasamos el elemento clickeado directamente
function showPanel(id, el) {
  document.querySelectorAll('.panel').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.ntab').forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected','false'); });
  document.getElementById('panel-' + id).classList.add('active');
  if (el) {
    el.classList.add('active');
    el.setAttribute('aria-selected','true');
  }
  if (id === 'ranking') setTimeout(() => loadRanking(rankingActual), 50);
  if (id === 'mapa') requestAnimationFrame(drawMissionRoute);
  if (id === 'centro' || id === 'mapa') { try { localStorage.setItem('eq_vista', id); } catch (e) {} }
  document.dispatchEvent(new CustomEvent('eq:panel', { detail: id }));
}

// Modal via data-attributes (evita problemas con comillas en títulos)
function openModalDesdeNodo(el) {
  const id     = el.dataset.id;
  const titulo = el.dataset.titulo;
  const desc   = el.dataset.desc;
  const icono  = el.dataset.icono;
  const xpMax  = el.dataset.xpmax;
  const pts    = parseInt(el.dataset.pts) || 0;
  const stars  = parseInt(el.dataset.stars) || 0;

  document.getElementById('m-icon').textContent  = icono;
  document.getElementById('m-title').textContent = titulo;
  document.getElementById('m-desc').textContent  = desc || '';
  document.getElementById('m-xp').textContent    = '⭐ ' + xpMax + ' XP';
  const ptsEl = document.getElementById('m-pts');
  if (pts > 0) { ptsEl.style.display = ''; ptsEl.textContent = '✅ Mejor: ' + pts + ' pts'; }
  else { ptsEl.style.display = 'none'; }
  const btn = document.getElementById('m-btn-ir');
  btn.textContent = stars > 0 ? '🔄 Volver a jugar' : '🚀 ¡Empezar lección!';
  btn.onclick = () => { window.location.href = 'leccion.php?id=' + id; };
  document.getElementById('modal').classList.add('show');
}
function closeModal() { document.getElementById('modal').classList.remove('show'); }
document.getElementById('modal').addEventListener('click', e => { if (e.target === e.currentTarget) closeModal(); });

// Ranking
function switchRanking(tipo) {
  rankingActual = tipo;
  document.querySelectorAll('.rank-tab').forEach(t => t.classList.remove('active'));
  document.getElementById('rtab-' + tipo).classList.add('active');
  loadRanking(tipo);
}

async function loadRanking(tipo) {
  tipo = tipo || rankingActual;
  const cont = document.getElementById('ranking-list');
  if (!cont) return;
  cont.innerHTML = '<div style="text-align:center;color:var(--muted);padding:40px;">Cargando...</div>';
  try {
    const res  = await fetch('api/get_ranking.php?tipo=' + encodeURIComponent(tipo));
    const data = await res.json();
    const top5 = data.top5 || [];
    const yo   = data.yo   || null;
    const posClases = ['gold', 'silver', 'bronze'];

    function renderCard(a, real) {
      const isMe    = a.id == alumnoId;
      const posIdx  = real - 1;
      const posClass = posIdx < 3 ? posClases[posIdx] : '';
      const medalla  = real===1?'🥇':real===2?'🥈':real===3?'🥉':'';
      const av = a.avatar_custom || avatares[a.avatar] || '🦊';
      return `<div class="rank-card ${isMe ? 'me' : ''}">
        <div class="rank-pos-wrap">
          <div class="rank-num ${posClass}">#${Number(real) || ''}</div>
          ${medalla ? `<div class="rank-medal">${medalla}</div>` : ''}
        </div>
        <div class="rank-av">${escapeHtml(av)}</div>
        <div class="rank-info">
          <div class="rname">${escapeHtml(a.nombre)}${isMe ? ' <span style="color:var(--yellow);font-size:11px;">(Vos)</span>' : ''}</div>
          <div class="rsub">Nv ${Number(a.nivel) || 1} · ${Number(a.lecciones_completadas) || 0} lec · 🔥 ${Number(a.racha) || 0} sem</div>
        </div>
        <div class="rank-xp">⭐ ${Number(a.xp).toLocaleString()}</div>
      </div>`;
    }

    let html = top5.map((a, i) => renderCard(a, i + 1)).join('');
    const yoEnTop = top5.some(a => a.id == alumnoId);
    if (!yoEnTop && yo) {
      html += '<div style="text-align:center;color:var(--muted);font-size:13px;padding:8px 0;letter-spacing:1px;">• • •</div>';
      html += renderCard(yo, yo.posicion);
    }
    cont.innerHTML = html || '<div style="text-align:center;color:var(--muted);padding:40px;">Sin datos aún.</div>';
  } catch(e) {
    cont.innerHTML = '<div style="text-align:center;color:var(--muted);padding:40px;">Error al cargar el ranking.</div>';
  }
}

// Toast logros
window.addEventListener('message', e => {
  if (e.data?.type === 'logro') showToast(e.data.icono, e.data.nombre);
  if (e.data?.type === 'resultado') actualizarXP(e.data);
  if (e.data?.type === 'bonus_primer_intento') showToastBonus(e.data.xp);
});
function showToast(icono, nombre) {
  const t = document.getElementById('toast');
  document.getElementById('toast-icon').textContent = icono;
  document.getElementById('toast-name').textContent = nombre;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 3500);
}
function showToastBonus(xp) {
  const t = document.getElementById('toast-bonus');
  document.getElementById('toast-bonus-xp').textContent = '+' + xp + ' XP extra por aprobar a la primera 🎯';
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 3000);
}
function actualizarXP(data) {
  document.querySelector('.pill.xp').textContent = '⭐ ' + Number(data.xp_total).toLocaleString() + ' XP';
  document.querySelector('.pill.nivel').textContent = 'Nv ' + data.nivel;
  document.querySelector('.pill.racha').textContent = '🔥 ' + data.racha + ' sem';
  const progress = document.querySelector('.xp-bar-track');
  if (progress) {
    progress.setAttribute('aria-valuenow', '<?= $pctNivel ?>');
  }
}

// Animar barra XP
setTimeout(() => {
  const bar = document.querySelector('.xp-bar-fill');
  if (bar) bar.style.width = '<?= $pctNivel ?>%';
}, 200);
// Recordar la última vista (mapa clásico o centro 3D)
try { if (localStorage.getItem('eq_vista') === 'centro') showPanel('centro', document.getElementById('tab-centro')); } catch (e) {}
</script>
<script type="importmap">{"imports":{"three":"./assets/vendor/three/three.module.min.js","three/addons/":"./assets/vendor/three/"}}</script>
<script>
// Si el navegador no tiene WebGL, se queda con el mapa clásico.
(function () {
  var ok = false;
  try { var c = document.createElement('canvas'); ok = !!(window.WebGLRenderingContext && (c.getContext('webgl2') || c.getContext('webgl'))); } catch (e) {}
  if (!ok || !('noModule' in HTMLScriptElement.prototype)) {
    var t = document.getElementById('tab-centro'); if (t) t.style.display = 'none';
    var p = document.getElementById('panel-centro');
    if (p && p.classList.contains('active')) showPanel('mapa', document.getElementById('tab-mapa'));
    return;
  }
  var s = document.createElement('script'); s.type = 'module'; s.src = 'assets/js/centro3d.js?v=<?= @filemtime(__DIR__ . '/assets/js/centro3d.js') ?>';
  document.body.appendChild(s);
})();
</script>
</body>
</html>
