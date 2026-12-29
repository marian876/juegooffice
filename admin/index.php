<?php
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/models/admin_data.php';
require_once __DIR__ . '/models/gapi.php';
require_once __DIR__ . '/router.php';
require_once __DIR__ . '/controllers/AuthController.php';
require_once __DIR__ . '/controllers/AdminController.php';

admin_handle_trial_exit();
admin_require_login();

$pdo = db();
admin_bootstrap_storage($pdo);
ensureLessonTypeColumn($pdo);
admin_handle_trial_mode($pdo);

$requestMessage = admin_request_message();
$msg     = $requestMessage['msg'];
$msgTipo = $requestMessage['tipo'];

// PRG pattern: redirect after POST to avoid form resubmit warning
$redirectSec = $_GET['sec'] ?? 'dashboard';

$condiciones = admin_logro_condiciones();

require __DIR__ . '/actions.php';

// Unidades
$unidades = admin_unidades($pdo);
$unidadEditar = null;
if (isset($_GET['editar_unidad'])) {
    $unidadEditar = admin_unidad_por_id($pdo, intval($_GET['editar_unidad']));
}

// Temas
$temas = admin_temas_activos($pdo);

// Períodos para el reporte
$periodos = admin_periodos($pdo);

// Usuarios del panel
$profesores = admin_usuarios_panel($pdo);
$adminPerfil = null;
if (!empty($_SESSION['admin_id'])) {
    $adminPerfil = admin_usuario_panel_por_id($pdo, (int)$_SESSION['admin_id']);
}

// Logros
$todosLogros = admin_logros($pdo);
$logroEditar = null;
if (isset($_GET['editar_logro'])) {
    $logroEditar = admin_logro_por_id($pdo, intval($_GET['editar_logro']));
}

// Alumnos pendientes de aprobación
$pendientes = admin_alumnos_pendientes($pdo);

// Alumno a editar
$alumnoEditar = null;
if (isset($_GET['editar_alumno'])) {
    $alumnoEditar = admin_alumno_por_id($pdo, intval($_GET['editar_alumno']));
}

$usuariosVista = admin_resolve_usuarios_vista();
$mostrarFormProfe = $usuariosVista === 'permisos' && isset($_GET['nuevo_profesor']);
$usuarioPermisos = null;
if ($usuariosVista === 'permisos' && isset($_GET['permisos_usuario'])) {
    $usuarioPermisos = admin_usuario_panel_por_id($pdo, intval($_GET['permisos_usuario']));
}

// Datos
$lecciones    = admin_lecciones($pdo);
$leccionUnidades = admin_leccion_unidades($pdo);
$cursos       = admin_cursos_con_total_alumnos($pdo);
$cursosExportar = admin_cursos_para_exportar_alumnos($pdo);
$fondosMapa   = mapBackgroundChoices();
$dashboardTotales = admin_totales_dashboard($pdo);
$totalAlumnos = $dashboardTotales['total_alumnos'];
$totalComp    = $dashboardTotales['total_completaciones'];
$promedioXP   = $dashboardTotales['promedio_xp'];
$avatares     = ['','🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];
$adminAvatarId = $adminPerfil ? (int)($adminPerfil['avatar'] ?? 1) : (int)($_SESSION['admin_avatar'] ?? 1);
$adminAvatarCustom = $adminPerfil ? ($adminPerfil['avatar_custom'] ?? '') : ($_SESSION['admin_avatar_custom'] ?? '');
$adminAvatar   = avatarEmoji(['avatar'=>$adminAvatarId, 'avatar_custom'=>$adminAvatarCustom], $avatares);
$adminNombrePerfil = $adminPerfil['nombre'] ?? ($_SESSION['admin_nombre'] ?? 'Admin');
$adminEmailPerfil  = $adminPerfil['email'] ?? '';
$adminRolActual = admin_rol_actual();

$cursoFiltro = intval($_GET['curso'] ?? 0);
$filtroRolUsuarios = $_GET['frol'] ?? 'todos';
$rolesPermitidos = ['todos','alumno','profesor','administrador'];
if (!in_array($filtroRolUsuarios, $rolesPermitidos, true)) {
    $filtroRolUsuarios = 'todos';
}

$alumnos = admin_alumnos_filtrados($pdo, $cursoFiltro, $filtroRolUsuarios);

$plagioDesde = $_GET['plagio_desde'] ?? date('Y-m-01');
$plagioHasta = $_GET['plagio_hasta'] ?? date('Y-m-d');
$plagioCurso = intval($_GET['plagio_curso'] ?? 0);
$plagioAlumno = trim($_GET['plagio_alumno'] ?? '');
$plagioResumen = [];
$plagioDetalle = [];
$capturaBloqueados = [];
$plagioTotalIntentos = 0;
$plagioAlumnosMarcados = 0;
try {
    $wherePlagio = ["ci.fecha >= ?", "ci.fecha < DATE_ADD(?, INTERVAL 1 DAY)", "ci.tipo <> 'cambio_pestana'"];
    $paramsPlagio = [$plagioDesde, $plagioHasta];
    if ($plagioCurso) {
        $wherePlagio[] = "a.curso_id = ?";
        $paramsPlagio[] = $plagioCurso;
    }
    if ($plagioAlumno !== '') {
        $wherePlagio[] = "(a.nombre LIKE ? OR a.email LIKE ?)";
        $paramsPlagio[] = '%' . $plagioAlumno . '%';
        $paramsPlagio[] = '%' . $plagioAlumno . '%';
    }
    $whereSqlPlagio = implode(' AND ', $wherePlagio);
    $resQ = $pdo->prepare("
        SELECT a.id, a.nombre, a.apellido, a.nombre_pila, a.email, a.avatar, a.avatar_custom, c.nombre AS curso_nombre,
               COUNT(ci.id) AS intentos,
               MIN(ci.fecha) AS primera_fecha,
               MAX(ci.fecha) AS ultima_fecha
        FROM eq_captura_intentos ci
        JOIN eq_alumnos a ON a.id = ci.alumno_id
        LEFT JOIN eq_cursos c ON c.id = a.curso_id
        WHERE $whereSqlPlagio
        GROUP BY a.id
        ORDER BY intentos DESC, ultima_fecha DESC
    ");
    $resQ->execute($paramsPlagio);
    $plagioResumen = $resQ->fetchAll();
    $plagioTotalIntentos = array_sum(array_map('intval', array_column($plagioResumen, 'intentos')));
    $plagioAlumnosMarcados = count($plagioResumen);

    $detQ = $pdo->prepare("
        SELECT ci.*, a.nombre, a.apellido, a.nombre_pila, a.email, a.avatar, a.avatar_custom, c.nombre AS curso_nombre, l.titulo AS leccion_titulo
        FROM eq_captura_intentos ci
        JOIN eq_alumnos a ON a.id = ci.alumno_id
        LEFT JOIN eq_cursos c ON c.id = a.curso_id
        LEFT JOIN eq_lecciones l ON l.id = ci.leccion_id
        WHERE $whereSqlPlagio
        ORDER BY ci.fecha DESC
        LIMIT 300
    ");
    $detQ->execute($paramsPlagio);
    $plagioDetalle = $detQ->fetchAll();

    $bloqQ = $pdo->query("
        SELECT a.*, c.nombre AS curso_nombre
        FROM eq_alumnos a
        LEFT JOIN eq_cursos c ON c.id = a.curso_id
        WHERE a.captura_bloqueado = 1
        ORDER BY a.captura_bloqueado_fecha DESC, a.nombre
    ");
    $capturaBloqueados = $bloqQ->fetchAll();
} catch (Throwable $e) {
    $plagioResumen = [];
    $plagioDetalle = [];
    $capturaBloqueados = [];
}

// Curso seleccionado para asignar lecciones
$cursoAsignar = intval($_GET['asignar'] ?? 0);
$cursoAsignarData = null; $leccionesDelCurso = [];
$unidadesDelCurso = [];  // unidades de los temas asignados al curso
$filtroUnidadAsignar = intval($_GET['funi_lec'] ?? 0);
if ($cursoAsignar) {
    $cursoAsignarData = admin_curso_por_id($pdo, $cursoAsignar);
    $leccionesDelCurso = admin_lecciones_ids_del_curso($pdo, $cursoAsignar);
    $unidadesDelCurso = admin_unidades_del_curso($pdo, $cursoAsignar);
}

// Lección a editar
$leccionEditar=null; $htmlEditar='';
if (isset($_GET['editar'])) {
    $leccionEditar = admin_leccion_por_id($pdo, intval($_GET['editar']));
    if ($leccionEditar) { $ruta=__DIR__.'/../lecciones/'.basename($leccionEditar['archivo']); $htmlEditar=file_exists($ruta)?file_get_contents($ruta):''; }
}

$activeSection = admin_resolve_active_section([
    'requested' => $_GET['sec'] ?? 'dashboard',
    'leccion_editar' => $leccionEditar,
    'curso_asignar_data' => $cursoAsignarData,
    'asignar_temas' => isset($_GET['asignar_temas']),
    'alumno_editar' => $alumnoEditar,
    'logro_editar' => $logroEditar,
    'unidad_editar' => $unidadEditar,
]);

$plantillasPrompt = [
    'funciones' => [
        'titulo' => 'Excel - Funciones',
        'icono' => 'fx',
        'archivo' => 'prompt_excel_funciones.txt',
        'descripcion' => 'Para generar juegos de formulas y funciones de Excel con problemas, sintaxis y respuestas verificables.',
        'contenido' => <<<'PROMPT'
Actua como desarrollador senior frontend y disenador instruccional. Genera un unico archivo HTML completo para una leccion interactiva de Excel Quest sobre funciones de Excel.

TEMA DE LA LECCION:
- Funcion o grupo de funciones: [COMPLETAR: por ejemplo SUMA, PROMEDIO, SI, BUSCARV, XLOOKUP, CONTAR.SI, funciones de texto]
- Nivel del estudiante: [COMPLETAR]
- Contexto de los ejercicios: [COMPLETAR: colegio, ventas, asistencia, biblioteca, deportes, inventario, etc.]
- Cantidad de ejercicios: [COMPLETAR]
- Puntaje maximo total: [COMPLETAR, sugerido 200]

REQUISITOS TECNICOS OBLIGATORIOS PARA ESTE SITIO:
1. Entrega solo el codigo del archivo HTML, empezando con <!DOCTYPE html> y terminando con </html>.
2. Debe ser autocontenido: HTML + CSS + JavaScript en el mismo archivo. No uses frameworks, CDN, imagenes externas ni dependencias.
3. El juego se guarda en la plataforma cuando se llama a una funcion global showCompletion(). No hagas fetch propio ni guardes en otra API.
4. Declara un objeto global window.state o state con el puntaje acumulado. Debe existir state.points o state.pts con el puntaje final antes de llamar showCompletion().
5. El puntaje final no puede superar el puntaje maximo definido. Cada respuesta correcta suma puntos una sola vez.
6. Al finalizar todos los niveles, muestra una pantalla de reporte y llama showCompletion().
7. Incluye botones con clases reconocibles como .option-btn para opciones de multiple choice y usa arrays de preguntas q1, q2, q3, q4 cuando sea posible. Esto ayuda al modo prueba del panel docente.
8. No incluyas login, nombre obligatorio ni formularios de ingreso. La plataforma inyecta el nombre del alumno automaticamente.
9. Evita copiar texto de fuentes externas. Todo el contenido debe ser original.
10. Usa espanol claro para estudiantes y, cuando aplique, muestra nombres de funciones en Excel en espanol y equivalencias utiles.

ESTRUCTURA DIDACTICA REQUERIDA:
- Encabezado con titulo de la funcion, progreso y puntaje.
- Nivel 1: reconocer para que sirve la funcion.
- Nivel 2: identificar sintaxis correcta y argumentos.
- Nivel 3: elegir la formula adecuada para resolver problemas contextualizados.
- Nivel 4: escribir o completar formulas. Acepta variantes razonables cuando corresponda.
- Reporte final: puntaje total, desglose por nivel, estado aprobado/no aprobado con umbral 90%.

CONTENIDO QUE DEBES INCLUIR:
- Explicacion breve de la funcion: que hace, sintaxis y ejemplo.
- Tabla de datos simulada si la funcion necesita referencias.
- Distractores realistas: errores de separadores, rangos incorrectos, argumentos invertidos, funciones parecidas.
- Retroalimentacion inmediata en cada respuesta: correcta, incorrecta y una explicacion corta.
- Boton para pasar al siguiente nivel cuando se complete el nivel actual.

ESTILO:
- Interfaz moderna, oscura, legible y responsiva.
- Colores inspirados en Excel, pero con contraste alto.
- Botones grandes y claros para uso en aula.
- Sin texto que explique el funcionamiento tecnico de la plataforma.

SALIDA:
Devuelve solamente el HTML final listo para pegar en el panel Admin > Lecciones > Nueva leccion.
PROMPT
    ],
    'herramientas' => [
        'titulo' => 'Excel - Herramientas',
        'icono' => 'tools',
        'archivo' => 'prompt_excel_herramientas.txt',
        'descripcion' => 'Para juegos sobre herramientas de Excel: cinta, pestanas, grupos, comandos y casos de uso.',
        'contenido' => <<<'PROMPT'
Actua como desarrollador senior frontend y disenador instruccional. Genera un unico archivo HTML completo para una leccion interactiva de Excel Quest sobre herramientas de Excel.

TEMA DE LA LECCION:
- Herramienta o grupo de herramientas: [COMPLETAR: por ejemplo formato condicional, combinar celdas, ajustar texto, filtros, ordenar, hipervinculos, formato de numero]
- Version o idioma de Excel a trabajar: [COMPLETAR: espanol, ingles o ambos]
- Nivel del estudiante: [COMPLETAR]
- Contexto de uso: [COMPLETAR: planilla escolar, ventas, notas, inventario, calendario, etc.]
- Cantidad de ejercicios: [COMPLETAR]
- Puntaje maximo total: [COMPLETAR, sugerido 200]

REQUISITOS TECNICOS OBLIGATORIOS PARA ESTE SITIO:
1. Entrega solo el codigo del archivo HTML, empezando con <!DOCTYPE html> y terminando con </html>.
2. Debe ser autocontenido: HTML + CSS + JavaScript en el mismo archivo. No uses frameworks, CDN, imagenes externas ni dependencias.
3. El juego se guarda en la plataforma cuando se llama a una funcion global showCompletion(). No hagas fetch propio ni guardes en otra API.
4. Declara un objeto global window.state o state con el puntaje acumulado. Debe existir state.points o state.pts con el puntaje final antes de llamar showCompletion().
5. El puntaje final no puede superar el puntaje maximo definido. Cada respuesta correcta suma puntos una sola vez.
6. Al finalizar todos los niveles, muestra una pantalla de reporte y llama showCompletion().
7. Incluye botones con clases reconocibles como .option-btn para opciones y arrays de preguntas q1, q2, q3, q4 cuando sea posible. Esto ayuda al modo prueba del panel docente.
8. No incluyas login, nombre obligatorio ni formularios de ingreso. La plataforma inyecta el nombre del alumno automaticamente.
9. No uses capturas reales de Excel ni imagenes externas. Simula cinta, botones o mini planillas con HTML/CSS.

ESTRUCTURA DIDACTICA REQUERIDA:
- Encabezado con titulo, progreso y puntaje.
- Nivel 1: emparejar herramienta con descripcion.
- Nivel 2: ubicar herramienta en pestana/grupo o identificar su icono/accion.
- Nivel 3: elegir que herramienta conviene para una situacion concreta.
- Nivel 4: resolver mini desafios sobre una planilla simulada.
- Reporte final: puntaje total, desglose por nivel, estado aprobado/no aprobado con umbral 90%.

CONTENIDO QUE DEBES INCLUIR:
- Nombre de la herramienta en espanol y, si sirve, en ingles.
- Pestana y grupo de la cinta donde se encuentra.
- Que problema resuelve y que errores comunes debe evitar el alumno.
- Distractores realistas: herramientas parecidas, pestanas incorrectas, acciones que parecen validas pero no resuelven el caso.
- Retroalimentacion inmediata en cada respuesta.

ESTILO:
- Interfaz moderna, oscura, legible y responsiva.
- Representa planillas, celdas, cinta o botones con CSS simple.
- Botones grandes y claros para uso en aula.
- Sin texto que explique el funcionamiento tecnico de la plataforma.

SALIDA:
Devuelve solamente el HTML final listo para pegar en el panel Admin > Lecciones > Nueva leccion.
PROMPT
    ],
    'general' => [
        'titulo' => 'General - Cualquier tema',
        'icono' => 'template',
        'archivo' => 'prompt_general_juego_html.txt',
        'descripcion' => 'Plantilla con huecos para crear ejercicios HTML sobre cualquier materia o contenido.',
        'contenido' => <<<'PROMPT'
Actua como desarrollador senior frontend y disenador instruccional. Genera un unico archivo HTML completo para una leccion interactiva compatible con Excel Quest, pero el contenido puede ser de cualquier tema.

COMPLETA ESTOS DATOS ANTES DE GENERAR:
- Tema principal: [COMPLETAR: materia o habilidad que se quiere practicar]
- Objetivo de aprendizaje: [COMPLETAR: que debe saber hacer el alumno al terminar]
- Edad o nivel del estudiante: [COMPLETAR]
- Contexto narrativo o situacion: [COMPLETAR: laboratorio, tienda, viaje, caso historico, problema escolar, etc.]
- Tipos de preguntas deseadas: [COMPLETAR: multiple choice, verdadero/falso, ordenar pasos, completar texto, relacionar columnas, resolver casos]
- Cantidad de niveles: [COMPLETAR, sugerido 3 o 4]
- Cantidad de ejercicios por nivel: [COMPLETAR]
- Puntaje maximo total: [COMPLETAR, sugerido 200]
- Criterio de aprobacion: [COMPLETAR, sugerido 90%]
- Conceptos obligatorios que deben aparecer: [COMPLETAR lista]
- Errores comunes que deben convertirse en distractores: [COMPLETAR lista]
- Tono visual: [COMPLETAR: serio, gamer, laboratorio, minimalista, etc.]

REQUISITOS TECNICOS OBLIGATORIOS PARA ESTE SITIO:
1. Entrega solo el codigo del archivo HTML, empezando con <!DOCTYPE html> y terminando con </html>.
2. Debe ser autocontenido: HTML + CSS + JavaScript en el mismo archivo. No uses frameworks, CDN, imagenes externas ni dependencias.
3. El juego se guarda en la plataforma cuando se llama a una funcion global showCompletion(). No hagas fetch propio ni guardes en otra API.
4. Declara un objeto global window.state o state con el puntaje acumulado. Debe existir state.points o state.pts con el puntaje final antes de llamar showCompletion().
5. El puntaje final no puede superar el puntaje maximo definido. Cada respuesta correcta suma puntos una sola vez.
6. Al finalizar todos los niveles, muestra una pantalla de reporte y llama showCompletion().
7. Incluye botones con clases reconocibles como .option-btn para opciones y arrays de preguntas q1, q2, q3, q4 cuando sea posible. Esto ayuda al modo prueba del panel docente.
8. No incluyas login, nombre obligatorio ni formularios de ingreso. La plataforma inyecta el nombre del alumno automaticamente.
9. No uses contenido copiado de libros, webs o bancos de preguntas. Redacta ejercicios originales.

ESTRUCTURA DIDACTICA SUGERIDA:
- Pantalla principal con titulo, objetivo, progreso y puntaje.
- Nivel 1: reconocimiento de conceptos basicos.
- Nivel 2: comprension o relacion entre conceptos.
- Nivel 3: aplicacion en casos o problemas.
- Nivel 4: produccion, completar respuesta o resolver desafio.
- Reporte final con puntaje, desglose por nivel, recomendaciones y estado aprobado/no aprobado.

EXPLICACION DE LOS HUECOS:
- Tema principal: define de que tratara el juego.
- Objetivo de aprendizaje: marca que habilidad debe evaluar el juego.
- Nivel del estudiante: ajusta vocabulario, dificultad y cantidad de pistas.
- Contexto narrativo: hace que las preguntas no sean genericas.
- Tipos de preguntas: define las interacciones que debe programar el HTML.
- Puntaje maximo: debe coincidir con la suma de puntos de todos los ejercicios.
- Errores comunes: deben usarse como respuestas incorrectas plausibles.
- Conceptos obligatorios: asegura cobertura del contenido que el docente necesita.

ESTILO:
- Interfaz moderna, legible y responsiva.
- Botones grandes y claros para uso en aula.
- Retroalimentacion inmediata despues de cada respuesta.
- Sin texto que explique el funcionamiento tecnico de la plataforma.

SALIDA:
Devuelve solamente el HTML final listo para pegar en el panel Admin > Lecciones > Nueva leccion.
PROMPT
    ],
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Panel Docente — Excel Quest</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../assets/css/admin.css">

</head>
<body>
<script>
(function(){
  function clearStaleAdminLayers() {
    document.documentElement.classList.remove('eq-game-protected');
    document.body.style.pointerEvents = '';
    document.querySelectorAll('.profile-overlay.show,.preview-overlay.show,#eq-privacy-overlay.show').forEach(function(el){
      el.classList.remove('show');
    });
    var alumnoModal = document.getElementById('modal-alumno');
    if (alumnoModal) alumnoModal.style.display = 'none';
  }
  clearStaleAdminLayers();
  window.addEventListener('pageshow', clearStaleAdminLayers);
  document.addEventListener('DOMContentLoaded', clearStaleAdminLayers);
})();
</script>

<div class="header">
  <h1>📊 Excel Quest — Panel Docente</h1>
  <div class="header-actions">
    <form method="POST" action="index.php" class="trial-form">
      <?= csrf_field() ?>
      <input type="hidden" name="activar_modo_prueba" value="1">
      <select name="curso_prueba" required class="trial-select">
        <option value="">Curso para probar</option>
        <?php foreach($cursos as $c): ?>
        <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['nombre']) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="header-btn play">🎮 Jugar</button>
    </form>
    <?php if (!empty($_SESSION['modo_prueba'])): ?>
      <a href="?salir_modo_prueba=1" class="header-btn trial-exit">↩ Salir modo prueba</a>
    <?php endif; ?>
    <button type="button" class="admin-profile-chip" onclick="openAdminProfile()">
      <span class="avatar"><?= $adminAvatar ?></span>
      <span class="name"><?= htmlspecialchars($adminNombrePerfil) ?> · <?= htmlspecialchars(admin_rol_label($adminRolActual)) ?></span>
    </button>
    <a href="../logout.php" class="header-btn logout">⏻ Salir</a>
  </div>
</div>

<div class="profile-overlay" id="admin-profile-modal" onclick="if(event.target===this)closeAdminProfile()">
  <div class="profile-modal">
    <div class="profile-modal-head">
      <div class="profile-modal-icon" id="admin-profile-icon"><?= $adminAvatar ?></div>
      <div>
        <h2>Datos del usuario</h2>
        <p>Actualizá tu perfil, contraseña y avatar del panel.</p>
      </div>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="actualizar_perfil_admin">
      <input type="hidden" name="_sec" value="<?= htmlspecialchars($redirectSec) ?>">
      <input type="hidden" name="avatar" id="admin-avatar-input" value="<?= $adminAvatarId ?>">
      <div class="profile-field">
        <label>Nombre</label>
        <input name="nombre" value="<?= htmlspecialchars($adminNombrePerfil) ?>" required autocomplete="name">
      </div>
      <div class="profile-field">
        <label>Correo</label>
        <input name="email" value="<?= htmlspecialchars($adminEmailPerfil) ?>" <?= $adminPerfil ? 'required type="email"' : 'disabled type="text" placeholder="Admin principal de configuración"' ?> autocomplete="email">
      </div>
      <div class="profile-field">
        <label>Nueva contraseña</label>
        <input type="password" name="password" placeholder="<?= $adminPerfil ? 'Dejar vacío para conservarla' : 'Se cambia en config.php' ?>" <?= $adminPerfil ? '' : 'disabled' ?> autocomplete="new-password">
      </div>
      <label style="display:block;font-size:11px;font-weight:900;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:5px;">Avatar</label>
      <div class="avatar-note">Podés elegir uno de la lista o agregar un emoji nuevo. Solo se guarda un emoji.</div>
      <div class="avatar-grid">
        <?php for($i=1;$i<=10;$i++): ?>
        <button type="button" class="avatar-option <?= (!$adminAvatarCustom && $i===$adminAvatarId)?'selected':'' ?>" onclick="selectAdminAvatar(<?= $i ?>, this)"><?= $avatares[$i] ?></button>
        <?php endfor; ?>
      </div>
      <div class="custom-avatar-row">
        <input name="avatar_custom" id="admin-avatar-custom" value="<?= htmlspecialchars($adminAvatarCustom) ?>" maxlength="8" placeholder="✨" oninput="selectAdminCustomAvatar(this)">
        <span>Tipo de objeto permitido: emoji, por ejemplo ✨, 🚀, 🧠 o 📚.</span>
      </div>
      <div class="profile-actions">
        <button type="button" class="btn secondary" onclick="closeAdminProfile()">Cancelar</button>
        <button type="submit" class="btn primary">Guardar cambios</button>
      </div>
    </form>
  </div>
</div>

<div class="profile-overlay" id="edit-course-modal" onclick="if(event.target===this)closeEditCourseModal()">
  <div class="profile-modal">
    <div class="profile-modal-head">
      <div class="profile-modal-icon">✏️</div>
      <div>
        <h2>Editar Curso</h2>
        <p>Modificá la configuración, matrícula, estado y eliminación del curso.</p>
      </div>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="editar_curso">
      <input type="hidden" name="id" id="modal-edit-id">
      <input type="hidden" name="_sec" value="cursos">
      
      <div class="profile-field">
        <label>Nombre del curso</label>
        <input name="nombre" id="modal-edit-nombre" required>
      </div>

      <div class="profile-field">
        <label>Capturas y copias</label>
        <select name="politica_capturas" id="modal-edit-capturas" style="width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;outline:none;">
          <option value="bloquear">Bloquear y pedir desbloqueo</option>
          <option value="registrar">Registrar y dejar seguir</option>
          <option value="permitir">Permitir capturas/copias</option>
        </select>
      </div>

      <div class="profile-field">
        <label>Cambio de pestaña</label>
        <select name="politica_pestanas" id="modal-edit-pestanas" style="width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;outline:none;">
          <option value="permitir">Puede cambiar de pestaña</option>
          <option value="mensaje">Mostrar mensaje al cambiar</option>
          <option value="bloquear">Bloquear hasta autorización</option>
          <option value="ocultar">No permitir: ocultar contenido</option>
        </select>
      </div>

      <div class="profile-field">
        <label>Fondo del mapa</label>
        <select name="fondo_mapa" id="modal-edit-fondo" style="width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;outline:none;">
          <option value="">Usar fondo predeterminado</option>
          <option value="__none">Sin fondo</option>
          <?php foreach ($fondosMapa as $bgPath => $bgLabel): ?>
          <option value="<?= htmlspecialchars($bgPath) ?>"><?= htmlspecialchars($bgLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <label class="check-row" style="margin:4px 0 12px;">
        <input type="checkbox" name="permitir_fondo_alumno" id="modal-edit-permitir-fondo">
        Permitir que los alumnos de este curso elijan su fondo propio
      </label>

      <div style="margin:20px 0 15px; border-top:1px solid var(--border); padding-top:16px;">
        <label style="display:block;font-size:11px;font-weight:900;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">Estado y Acciones del Curso</label>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;justify-content:space-between;">
          <div style="display:flex;gap:8px;">
            <button type="button" class="btn" id="modal-btn-mat" style="padding:8px 12px;font-size:13px;" onclick="submitToggle('mat')"></button>
            <button type="button" class="btn secondary" id="modal-btn-act" style="padding:8px 12px;font-size:13px;" onclick="submitToggle('act')"></button>
          </div>
          <button type="button" class="btn danger" style="padding:8px 10px;font-size:16px;" onclick="submitDelete()" title="Eliminar curso">🗑️</button>
        </div>
      </div>

      <div class="profile-actions" style="margin-top:20px;border-top:1px solid var(--border);padding-top:16px;">
        <button type="button" class="btn secondary" onclick="closeEditCourseModal()">Cancelar</button>
        <button type="submit" class="btn primary">💾 Guardar cambios</button>
      </div>
    </form>
  </div>
</div>


<!-- MODAL NUEVO CURSO -->
<div class="profile-overlay" id="new-course-modal" onclick="if(event.target===this)closeNewCourseModal()">
  <div class="profile-modal">
    <div class="profile-modal-head">
      <div class="profile-modal-icon">🎓</div>
      <div>
        <h2>Nuevo curso</h2>
        <p>Completá los datos para crear un curso. Se asignarán todas las lecciones activas por defecto.</p>
      </div>
    </div>
    <form method="POST">
      <input type="hidden" name="accion" value="nuevo_curso">
      <input type="hidden" name="_sec" value="cursos">

      <div class="profile-field">
        <label>Nombre del curso *</label>
        <input name="nombre" placeholder="Ej: 3er Año B" required autocomplete="off">
      </div>

      <div class="profile-field">
        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
          <input type="checkbox" name="matriculacion" checked style="width:16px;height:16px;accent-color:var(--green);">
          <span>Matrícula abierta al registro</span>
        </label>
      </div>

      <div class="profile-field">
        <label>Capturas y copias</label>
        <select name="politica_capturas" style="width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;outline:none;">
          <option value="bloquear">Bloquear y pedir desbloqueo</option>
          <option value="registrar" selected>Registrar y dejar seguir</option>
          <option value="permitir">Permitir capturas/copias</option>
        </select>
      </div>

      <div class="profile-field">
        <label>Cambio de pestaña</label>
        <select name="politica_pestanas" style="width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;outline:none;">
          <option value="permitir">Puede cambiar de pestaña</option>
          <option value="mensaje" selected>Mostrar mensaje al cambiar</option>
          <option value="bloquear">Bloquear hasta autorización</option>
          <option value="ocultar">No permitir: ocultar contenido</option>
        </select>
      </div>

      <div class="profile-field">
        <label>Fondo del mapa</label>
        <select name="fondo_mapa" style="width:100%;padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;outline:none;">
          <option value="">Usar fondo predeterminado</option>
          <option value="__none">Sin fondo</option>
          <?php foreach ($fondosMapa as $bgPath => $bgLabel): ?>
          <option value="<?= htmlspecialchars($bgPath) ?>"><?= htmlspecialchars($bgLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="profile-field">
        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
          <input type="checkbox" name="permitir_fondo_alumno" style="width:16px;height:16px;accent-color:var(--green);">
          <span>Alumnos pueden cambiar su fondo</span>
        </label>
      </div>

      <div class="profile-actions" style="margin-top:20px;">
        <button type="button" class="btn secondary" onclick="closeNewCourseModal()">Cancelar</button>
        <button type="submit" class="btn primary">➕ Crear curso</button>
      </div>
    </form>
  </div>
</div>

<!-- MODAL EXPORTAR ALUMNOS -->
<div class="profile-overlay" id="export-students-modal" onclick="if(event.target===this)closeExportStudentsModal()">
  <div class="profile-modal" style="width:min(540px,100%);">
    <div class="profile-modal-head">
      <div class="profile-modal-icon">📤</div>
      <div>
        <h2>Exportar datos de alumnos</h2>
        <p>Seleccioná los cursos que querés incluir. Se exporta el hash de la contraseña para migrarlo a otro juego compatible; nunca la contraseña en texto plano.</p>
      </div>
    </div>
    <form method="POST" action="exportar_alumnos.php" onsubmit="return validateStudentExport()">
      <?= csrf_field() ?>
      <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px;">
        <span id="export-students-count" style="font-size:12px;color:var(--muted);font-weight:800;">0 cursos seleccionados</span>
        <button type="button" class="btn secondary" style="padding:6px 10px;font-size:12px;" onclick="toggleAllExportCourses()">Seleccionar todos</button>
      </div>
      <div style="max-height:310px;overflow-y:auto;border:1px solid var(--border);border-radius:10px;padding:8px;">
        <?php foreach($cursosExportar as $c): ?>
        <label class="check-row" style="margin:0 0 6px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
          <span style="display:flex;align-items:center;gap:10px;min-width:0;">
            <input class="export-course-check" type="checkbox" name="curso_ids[]" value="<?= (int)$c['id'] ?>" onchange="updateStudentExportCount()">
            <span style="overflow-wrap:anywhere;"><?= htmlspecialchars($c['nombre']) ?></span>
          </span>
          <span class="badge curso" style="white-space:nowrap;"><?= (int)$c['total_alumnos'] ?> alumnos</span>
        </label>
        <?php endforeach; ?>
        <?php if(empty($cursosExportar)): ?>
        <div style="padding:18px;text-align:center;color:var(--muted);font-size:13px;">No hay cursos disponibles.</div>
        <?php endif; ?>
      </div>
      <div id="export-students-error" style="display:none;color:var(--pink);font-size:12px;font-weight:800;margin-top:10px;">Selecciona al menos un curso.</div>
      <div class="profile-actions" style="margin-top:18px;">
        <button type="button" class="btn secondary" onclick="closeExportStudentsModal()">Cancelar</button>
        <button type="submit" class="btn primary" <?= empty($cursosExportar) ? 'disabled' : '' ?>>📥 Exportar CSV</button>
      </div>
    </form>
  </div>
</div>

<div class="layout">
  <div class="sidebar">
    <div class="slink-sep">General</div>
    <?php if(admin_tiene_permiso('dashboard')): ?>
    <a class="slink <?= $activeSection === 'dashboard' ? 'active' : '' ?>" id="sl-dashboard" href="?sec=dashboard">📊 Dashboard</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('configuracion')): ?>
    <a class="slink <?= $activeSection === 'configuracion' ? 'active' : '' ?>" id="sl-configuracion" href="?sec=configuracion">⚙️ Configuración</a>
    <?php endif; ?>
    <div class="slink-sep">Organización</div>
    <?php if(admin_tiene_permiso('cursos')): ?>
    <a class="slink <?= $activeSection === 'cursos' ? 'active' : '' ?>" id="sl-cursos" href="?sec=cursos">🎓 Cursos</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('temas')): ?>
    <a class="slink <?= $activeSection === 'temas' ? 'active' : '' ?>" id="sl-temas" href="?sec=temas">🗂️ Temas</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('unidades')): ?>
    <a class="slink <?= $activeSection === 'unidades' ? 'active' : '' ?>" id="sl-unidades" href="?sec=unidades">📦 Unidades</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('lecciones')): ?>
    <a class="slink <?= $activeSection === 'lecciones' ? 'active' : '' ?>" id="sl-lecciones" href="?sec=lecciones">📚 Lecciones</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('plantillas')): ?>
    <a class="slink <?= $activeSection === 'plantillas' ? 'active' : '' ?>" id="sl-plantillas" href="?sec=plantillas">🧩 Plantillas</a>
    <?php endif; ?>
    <div class="slink-sep">Usuarios</div>
    <?php if(admin_tiene_permiso('alumnos')): ?>
    <a class="slink <?= $activeSection === 'alumnos' && $usuariosVista === 'listado' ? 'active' : '' ?>" id="sl-alumnos" href="?sec=alumnos&uv=listado">👥 Usuarios</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('pendientes')): ?>
    <a class="slink <?= $activeSection === 'pendientes' ? 'active' : '' ?>" id="sl-pendientes" href="?sec=pendientes">
      ⏳ Solicitudes
      <?php if(!empty($pendientes)): ?>
      <span style="background:var(--pink);color:#fff;border-radius:20px;padding:1px 7px;font-size:11px;margin-left:4px;"><?= count($pendientes) ?></span>
      <?php endif; ?>
    </a>
    <?php endif; ?>
    <div class="slink-sep">Gamificación</div>
    <?php if(admin_tiene_permiso('logros')): ?>
    <a class="slink <?= $activeSection === 'logros' ? 'active' : '' ?>" id="sl-logros" href="?sec=logros">🏅 Logros</a>
    <?php endif; ?>
    <div class="slink-sep">Reportes</div>
    <?php if(admin_tiene_permiso('reportes')): ?>
    <a class="slink <?= $activeSection === 'reportes' ? 'active' : '' ?>" id="sl-reportes" href="?sec=reportes">📋 Reportes</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('plagio')): ?>
    <a class="slink <?= $activeSection === 'plagio' ? 'active' : '' ?>" id="sl-plagio" href="?sec=plagio">🛡️ Plagio</a>
    <?php endif; ?>
    <?php if(admin_tiene_permiso('desbloqueos')): ?>
    <a class="slink <?= $activeSection === 'desbloqueos' ? 'active' : '' ?>" id="sl-desbloqueos" href="?sec=desbloqueos">🔓 Desbloqueos</a>
    <?php endif; ?>
  </div>

  <div class="content">
    <?php if($msg): ?><div class="msg <?= $msgTipo ?>"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

    <?php require __DIR__ . '/views/sections/dashboard.php'; ?>
    <?php require __DIR__ . '/views/sections/configuracion.php'; ?>

    <!-- ══ TEMAS ══ -->
    <div class="section <?= $activeSection === 'temas' ? 'active' : '' ?>" id="sec-temas">
      <?php
      $temaEditar = null;
      if (isset($_GET['editar_tema'])) {
          $q = $pdo->prepare("SELECT * FROM eq_temas WHERE id=?");
          $q->execute([intval($_GET['editar_tema'])]);
          $temaEditar = $q->fetch();
      }
      ?>
      <div class="sec-title" style="display:flex;align-items:center;justify-content:space-between;">
        🗂️ Temas
        <?php if(!$temaEditar && !isset($_GET['nuevo_tema'])): ?>
        <a href="?sec=temas&nuevo_tema=1" class="btn primary" style="font-size:13px;padding:8px 16px;">➕ Nuevo tema</a>
        <?php endif; ?>
      </div>

      <?php if($temaEditar): ?>
      <!-- EDITAR TEMA -->
      <div style="margin-bottom:16px;"><a href="?sec=temas" class="btn secondary">← Volver</a></div>
      <div class="form-card">
        <h3>✏️ Editando: <?= htmlspecialchars($temaEditar['titulo']) ?></h3>
        <form method="POST" action="index.php?sec=temas">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="editar_tema">
          <input type="hidden" name="_sec" value="temas">
          <input type="hidden" name="id" value="<?= $temaEditar['id'] ?>">
          <div class="form-grid">
            <div class="field"><label>Título *</label><input name="titulo" value="<?= htmlspecialchars($temaEditar['titulo']) ?>" required></div>
            <div class="field"><label>Icono (emoji)</label><input name="icono" value="<?= htmlspecialchars($temaEditar['icono']) ?>" maxlength="5"></div>
            <div class="field"><label>Color</label><input type="color" name="color" value="<?= htmlspecialchars($temaEditar['color']) ?>"></div>
            <div class="field"><label>Orden</label><input type="number" name="orden" value="<?= $temaEditar['orden'] ?>" min="1"></div>
            <div class="field full"><label>Descripción</label><textarea name="descripcion"><?= htmlspecialchars($temaEditar['descripcion']??'') ?></textarea></div>
          </div>
          <label class="check-row" style="margin-top:8px;"><input type="checkbox" name="activo" <?= $temaEditar['activo']?'checked':'' ?>> Tema activo</label>
          <div style="margin-top:20px;display:flex;gap:10px;">
            <button class="btn primary" type="submit">💾 Guardar</button>
            <a href="?sec=temas" class="btn secondary">Cancelar</a>
          </div>
        </form>
      </div>

      <!-- Unidades de este tema -->
      <?php
      $unidadesDelTema = $pdo->prepare("SELECT * FROM eq_unidades WHERE tema_id=? AND activa=1 ORDER BY orden");
      $unidadesDelTema->execute([$temaEditar['id']]);
      $udt = $unidadesDelTema->fetchAll();
      ?>
      <?php if(!empty($udt)): ?>
      <div class="form-card" style="margin-top:16px;">
        <h3>📦 Unidades de este tema</h3>
        <div style="display:flex;flex-direction:column;gap:8px;">
          <?php foreach($udt as $u): ?>
          <div style="background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:10px;padding:10px 14px;display:flex;align-items:center;gap:10px;">
            <span style="font-size:20px;"><?= $u['icono'] ?></span>
            <span style="font-weight:800;flex:1;"><?= htmlspecialchars($u['titulo']) ?></span>
            <a href="?sec=unidades&editar_unidad=<?= $u['id'] ?>" class="btn edit" style="padding:5px 10px;font-size:12px;">✏️</a>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php elseif(isset($_GET['nuevo_tema'])): ?>
      <!-- NUEVO TEMA -->
      <div style="margin-bottom:16px;"><a href="?sec=temas" class="btn secondary">← Volver</a></div>
      <div class="form-card">
        <h3>➕ Nuevo tema</h3>
        <form method="POST" action="index.php?sec=temas&nuevo_tema=1">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="nuevo_tema">
          <input type="hidden" name="_sec" value="temas">
          <div class="form-grid">
            <div class="field"><label>Título *</label><input name="titulo" placeholder="Ej: Microsoft Excel" required></div>
            <div class="field"><label>Icono (emoji)</label><input name="icono" value="📘" maxlength="5"></div>
            <div class="field"><label>Color</label><input type="color" name="color" value="#448aff"></div>
            <div class="field"><label>Orden</label><input type="number" name="orden" value="<?= count($temas)+1 ?>" min="1"></div>
            <div class="field full"><label>Descripción</label><textarea name="descripcion" placeholder="¿De qué trata este tema?"></textarea></div>
          </div>
          <div style="margin-top:16px;display:flex;gap:10px;">
            <button class="btn primary" type="submit">➕ Crear tema</button>
            <a href="?sec=temas" class="btn secondary">Cancelar</a>
          </div>
        </form>
      </div>

      <?php else: ?>
      <!-- LISTADO DE TEMAS -->
      <?php if(empty($temas)): ?>
      <div style="text-align:center;padding:48px;color:var(--muted);">
        <div style="font-size:48px;margin-bottom:12px;">🗂️</div>
        <div style="font-size:15px;font-weight:700;">No hay temas creados aún</div>
        <a href="?sec=temas&nuevo_tema=1" class="btn primary" style="margin-top:16px;display:inline-block;">➕ Crear primer tema</a>
      </div>
      <?php else: ?>
      <div style="display:flex;flex-direction:column;gap:10px;">
        <?php foreach($temas as $t):
          $nUniT = (int)$pdo->query("SELECT COUNT(*) FROM eq_unidades WHERE tema_id={$t['id']} AND activa=1")->fetchColumn();
          $nCursT= (int)$pdo->query("SELECT COUNT(*) FROM eq_curso_temas WHERE tema_id={$t['id']}")->fetchColumn();
        ?>
        <div style="background:var(--card);border:1px solid var(--border);border-radius:14px;padding:16px 20px;display:flex;align-items:center;gap:16px;">
          <div style="width:48px;height:48px;border-radius:14px;display:flex;align-items:center;justify-content:center;font-size:24px;background:<?= $t['color'] ?>22;flex-shrink:0;"><?= $t['icono'] ?></div>
          <div style="flex:1;min-width:0;">
            <div style="font-weight:900;font-size:15px;"><?= htmlspecialchars($t['titulo']) ?></div>
            <div style="font-size:12px;color:var(--muted);margin-top:3px;"><?= htmlspecialchars($t['descripcion']??'') ?></div>
            <div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap;">
              <span style="font-size:11px;font-weight:800;padding:2px 8px;border-radius:20px;background:rgba(68,138,255,0.15);color:var(--blue);">📦 <?= $nUniT ?> unidad(es)</span>
              <span style="font-size:11px;font-weight:800;padding:2px 8px;border-radius:20px;background:rgba(0,230,118,0.12);color:var(--green);">🎓 <?= $nCursT ?> curso(s)</span>
              <span style="font-size:11px;font-weight:800;padding:2px 8px;border-radius:20px;background:<?= $t['activo']?'rgba(0,230,118,0.12)':'rgba(255,255,255,0.06)' ?>;color:<?= $t['activo']?'var(--green)':'var(--muted)' ?>;"><?= $t['activo']?'✅ Activo':'⏸ Inactivo' ?></span>
            </div>
          </div>
          <div style="display:flex;gap:8px;flex-shrink:0;">
            <a href="?sec=temas&editar_tema=<?= $t['id'] ?>" class="btn edit" style="padding:7px 10px;font-size:14px;" title="Editar tema">✏️</a>
            <?php if($nUniT === 0): ?>
            <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar este tema?')">
              <?= csrf_field() ?>
              <input type="hidden" name="accion" value="eliminar_tema">
              <input type="hidden" name="_sec" value="temas">
              <input type="hidden" name="id" value="<?= $t['id'] ?>">
              <button class="btn danger" style="padding:7px 10px;font-size:14px;" title="Eliminar tema">🗑️</button>
            </form>
            <?php else: ?>
            <button class="btn secondary" style="padding:7px 10px;font-size:14px;opacity:.4;cursor:not-allowed;" title="Tiene unidades asignadas — no se puede eliminar">🗑️</button>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php endif; ?>
    </div>

    <!-- ══ UNIDADES ══ -->
    <div class="section <?= $activeSection === 'unidades' ? 'active' : '' ?>" id="sec-unidades">
      <div class="sec-title" style="display:flex;align-items:center;justify-content:space-between;">
        📦 Unidades
        <?php if(!$unidadEditar): ?>
        <a href="?sec=unidades&nueva_unidad=1" class="btn primary" style="font-size:13px;padding:8px 16px;">➕ Nueva unidad</a>
        <?php endif; ?>
      </div>

      <?php if($unidadEditar): ?>
      <!-- EDITAR UNIDAD -->
      <div style="margin-bottom:16px;"><a href="?sec=unidades" class="btn secondary">← Volver</a></div>
      <div class="form-card">
        <h3>✏️ Editando: <?= htmlspecialchars($unidadEditar['titulo']) ?></h3>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="editar_unidad">
          <input type="hidden" name="id" value="<?= $unidadEditar['id'] ?>">
          <input type="hidden" name="_sec" value="unidades">
          <div class="form-grid">
            <div class="field"><label>Título *</label><input name="titulo" value="<?= htmlspecialchars($unidadEditar['titulo']) ?>" required></div>
            <div class="field"><label>Icono (emoji)</label><input name="icono" value="<?= htmlspecialchars($unidadEditar['icono']) ?>" maxlength="5"></div>
            <div class="field full"><label>Descripción</label><textarea name="descripcion"><?= htmlspecialchars($unidadEditar['descripcion']??'') ?></textarea></div>
            <div class="field"><label>Orden</label><input type="number" name="orden" value="<?= $unidadEditar['orden'] ?>" min="1"></div>
            <div class="field">
              <label>Tema al que pertenece</label>
              <select name="tema_id" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
                <option value="0">— Sin tema —</option>
                <?php foreach($temas as $t): ?>
                <option value="<?= $t['id'] ?>" <?= ($unidadEditar['tema_id']??0)==$t['id']?'selected':'' ?>>
                  <?= $t['icono'] ?> <?= htmlspecialchars($t['titulo']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <label class="check-row" style="margin-top:8px;"><input type="checkbox" name="activa" <?= $unidadEditar['activa']?'checked':'' ?>> Unidad activa</label>
          <div style="margin-top:20px;display:flex;gap:10px;">
            <button class="btn primary" type="submit">💾 Guardar cambios</button>
            <a href="?sec=unidades" class="btn secondary">Cancelar</a>
          </div>
        </form>
      </div>

      <?php elseif(isset($_GET['nueva_unidad'])): ?>
      <!-- NUEVA UNIDAD -->
      <div style="margin-bottom:16px;"><a href="?sec=unidades" class="btn secondary">← Volver</a></div>
      <div class="form-card">
        <h3>➕ Nueva unidad</h3>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="nueva_unidad">
          <input type="hidden" name="_sec" value="unidades">
          <div class="form-grid">
            <div class="field"><label>Título *</label><input name="titulo" placeholder="Ej: Unidad 1 — Fórmulas básicas" required></div>
            <div class="field"><label>Icono (emoji)</label><input name="icono" value="📦" maxlength="5"></div>
            <div class="field full"><label>Descripción</label><textarea name="descripcion" placeholder="¿Qué aprenden en esta unidad?"></textarea></div>
            <div class="field"><label>Orden</label><input type="number" name="orden" value="<?= count($unidades)+1 ?>" min="1"></div>
              <div class="field">
                <label>Tema al que pertenece</label>
                <select name="tema_id" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
                  <option value="0">— Sin tema —</option>
                  <?php foreach($temas as $t): ?>
                  <option value="<?= $t['id'] ?>"><?= $t['icono'] ?> <?= htmlspecialchars($t['titulo']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
          </div>
          <div style="margin-top:16px;display:flex;gap:10px;">
            <button class="btn primary" type="submit">➕ Crear unidad</button>
            <a href="?sec=unidades" class="btn secondary">Cancelar</a>
          </div>
        </form>
      </div>

      <?php else: ?>
      <!-- LISTADO -->
      <?php if(empty($unidades)): ?>
      <div style="text-align:center;padding:48px;color:var(--muted);">
        <div style="font-size:48px;margin-bottom:12px;">📦</div>
        <div style="font-size:15px;font-weight:700;">No hay unidades creadas aún</div>
        <a href="?sec=unidades&nueva_unidad=1" class="btn primary" style="margin-top:16px;display:inline-block;">➕ Crear primera unidad</a>
      </div>
      <?php else: ?>
      <!-- Filtro por tema -->
      <?php if(!empty($temas)): ?>
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;align-items:center;">
        <span style="font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;">Filtrar:</span>
        <a href="?sec=unidades" class="btn <?= !isset($_GET['ftema'])?'primary':'secondary' ?>" style="padding:6px 14px;font-size:12px;">Todas</a>
        <?php foreach($temas as $t): ?>
        <a href="?sec=unidades&ftema=<?= $t['id'] ?>" class="btn <?= (isset($_GET['ftema']) && $_GET['ftema']==$t['id'])?'primary':'secondary' ?>" style="padding:6px 14px;font-size:12px;">
          <?= $t['icono'] ?> <?= htmlspecialchars($t['titulo']) ?>
        </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div style="display:flex;flex-direction:column;gap:8px;" id="lista-unidades">
        <?php
        $filtroTema = isset($_GET['ftema']) ? intval($_GET['ftema']) : 0;
        foreach($unidades as $u):
          if ($filtroTema && ($u['tema_id']??0) != $filtroTema) continue;
          $nLU = $pdo->prepare("SELECT COUNT(*) FROM eq_lecciones WHERE unidad_id=? AND activa=1");
          $nLU->execute([$u['id']]); $cantLU = (int)$nLU->fetchColumn();
          // Tema de esta unidad
          $temaU = null;
          foreach($temas as $t) { if($t['id'] == ($u['tema_id']??0)) { $temaU = $t; break; } }
        ?>
        <div style="background:var(--card);border:1px solid var(--border);border-radius:14px;padding:14px 18px;
          display:flex;align-items:center;gap:14px;">
          <!-- Drag handle y orden -->
          <div style="font-size:20px;color:var(--muted);cursor:grab;user-select:none;" title="Orden <?= $u['orden'] ?>">⠿</div>
          <div style="font-size:26px;"><?= $u['icono'] ?></div>
          <div style="flex:1;min-width:0;">
            <div style="font-weight:900;font-size:15px;"><?= htmlspecialchars($u['titulo']) ?></div>
            <div style="font-size:12px;color:var(--muted);margin-top:2px;">
              <?= htmlspecialchars($u['descripcion']??'') ?>
            </div>
            <div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap;">
              <span style="font-size:11px;font-weight:800;padding:2px 8px;border-radius:20px;
                background:rgba(68,138,255,0.15);color:var(--blue);">📚 <?= $cantLU ?> lección(es)</span>
              <span style="font-size:11px;font-weight:800;padding:2px 8px;border-radius:20px;
                background:<?= $u['activa']?'rgba(0,230,118,0.12)':'rgba(255,255,255,0.06)' ?>;
                color:<?= $u['activa']?'var(--green)':'var(--muted)' ?>;">
                <?= $u['activa']?'✅ Activa':'⏸ Inactiva' ?>
              </span>
              <?php if($temaU): ?>
              <span style="font-size:11px;font-weight:800;padding:2px 8px;border-radius:20px;background:<?= $temaU['color'] ?>22;color:<?= $temaU['color'] ?>;">
                <?= $temaU['icono'] ?> <?= htmlspecialchars($temaU['titulo']) ?>
              </span>
              <?php endif; ?>
              <span style="font-size:11px;color:var(--muted);">Orden: <?= $u['orden'] ?></span>
            </div>
          </div>
          <div style="display:flex;gap:6px;flex-shrink:0;align-items:center;">
            <!-- Subir/bajar orden -->
            <form method="POST" style="display:inline">
              <input type="hidden" name="accion" value="editar_unidad">
              <input type="hidden" name="id" value="<?= $u['id'] ?>">
              <input type="hidden" name="titulo" value="<?= htmlspecialchars($u['titulo']) ?>">
              <input type="hidden" name="descripcion" value="<?= htmlspecialchars($u['descripcion']??'') ?>">
              <input type="hidden" name="icono" value="<?= htmlspecialchars($u['icono']) ?>">
              <input type="hidden" name="orden" value="<?= max(1,$u['orden']-1) ?>">
              <?php if($u['activa']): ?><input type="hidden" name="activa" value="1"><?php endif; ?>
              <input type="hidden" name="_sec" value="unidades">
              <button class="btn secondary" style="padding:6px 10px;font-size:14px;" title="Subir orden"
                <?= $u['orden']<=1?'disabled':'' ?>>↑</button>
            </form>
            <form method="POST" style="display:inline">
              <input type="hidden" name="accion" value="editar_unidad">
              <input type="hidden" name="id" value="<?= $u['id'] ?>">
              <input type="hidden" name="titulo" value="<?= htmlspecialchars($u['titulo']) ?>">
              <input type="hidden" name="descripcion" value="<?= htmlspecialchars($u['descripcion']??'') ?>">
              <input type="hidden" name="icono" value="<?= htmlspecialchars($u['icono']) ?>">
              <input type="hidden" name="orden" value="<?= $u['orden']+1 ?>">
              <?php if($u['activa']): ?><input type="hidden" name="activa" value="1"><?php endif; ?>
              <input type="hidden" name="_sec" value="unidades">
              <button class="btn secondary" style="padding:6px 10px;font-size:14px;" title="Bajar orden"
                <?= $u['orden']>=count($unidades)?'disabled':'' ?>>↓</button>
            </form>
            <a href="?sec=unidades&editar_unidad=<?= $u['id'] ?>" class="btn edit" style="padding:6px 10px;font-size:14px;" title="Editar unidad">✏️</a>
            <?php if($cantLU === 0): ?>
            <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar esta unidad?')">
              <input type="hidden" name="accion" value="eliminar_unidad">
              <input type="hidden" name="id" value="<?= $u['id'] ?>">
              <input type="hidden" name="_sec" value="unidades">
              <button class="btn danger" style="padding:6px 10px;font-size:14px;" title="Eliminar unidad">🗑️</button>
            </form>
            <?php else: ?>
            <button class="btn secondary" style="padding:6px 10px;font-size:14px;opacity:.4;cursor:not-allowed;"
              title="Tiene <?= $cantLU ?> lección(es) asignada(s) — no se puede eliminar">🗑️</button>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php endif; ?>
    </div>

    <!-- ══ CURSOS ══ -->
    <div class="section <?= $activeSection === 'cursos' ? 'active' : '' ?>" id="sec-cursos">
      <div class="sec-title">🎓 Organización — Cursos</div>

      <!-- Asignación de lecciones -->
      <?php
      $cursoAsignarTemas = null;
      if (isset($_GET['asignar_temas'])) {
          $q = $pdo->prepare("SELECT * FROM eq_cursos WHERE id=?");
          $q->execute([intval($_GET['asignar_temas'])]);
          $cursoAsignarTemas = $q->fetch();
      }
      ?>

      <?php if($cursoAsignarTemas): ?>
      <!-- ASIGNAR TEMAS AL CURSO -->
      <div style="margin-bottom:16px;"><a href="?sec=cursos" class="btn secondary">← Volver a cursos</a></div>
      <div class="form-card">
        <h3>🗂️ Temas de: <?= htmlspecialchars($cursoAsignarTemas['nombre']) ?></h3>
        <?php
        ensureCourseContentControls($pdo);
        $temasDelCurso = $pdo->prepare("SELECT tema_id FROM eq_curso_temas WHERE curso_id=? AND activa=1");
        $temasDelCurso->execute([$cursoAsignarTemas['id']]);
        $temasAsignados = array_column($temasDelCurso->fetchAll(), 'tema_id');
        $unitStatesCurso = courseUnitStates($pdo, (int)$cursoAsignarTemas['id']);
        ?>
        <form method="POST">
          <input type="hidden" name="accion" value="asignar_temas_curso">
          <input type="hidden" name="curso_id" value="<?= $cursoAsignarTemas['id'] ?>">
          <p style="color:var(--muted);font-size:13px;margin-bottom:16px;">Seleccioná los temas que trabajará este curso:</p>
          <?php if(empty($temas)): ?>
          <p style="color:var(--muted);">No hay temas creados. Creá temas primero desde el menú Temas.</p>
          <?php else: ?>
          <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:20px;">
            <?php foreach($temas as $t): ?>
            <label style="display:flex;align-items:center;gap:12px;cursor:pointer;background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:10px;padding:12px 16px;">
              <input type="checkbox" name="temas_sel[]" value="<?= $t['id'] ?>" <?= in_array($t['id'],$temasAsignados)?'checked':'' ?>
                style="width:18px;height:18px;accent-color:var(--green);">
              <span style="font-size:22px;"><?= $t['icono'] ?></span>
              <div>
                <div style="font-weight:800;"><?= htmlspecialchars($t['titulo']) ?></div>
                <div style="font-size:12px;color:var(--muted);"><?= htmlspecialchars($t['descripcion']??'') ?></div>
              </div>
            </label>
            <?php endforeach; ?>
          </div>
          <button class="btn primary" type="submit">💾 Guardar temas del curso</button>
          <?php endif; ?>
        </form>
      </div>

      <div class="form-card">
        <h3>📦 Unidades del curso</h3>
        <p style="color:var(--muted);font-size:13px;margin-bottom:16px;">
          Activa permite trabajar la unidad. Cerrada la deja visible, bloquea nuevos intentos y permite avanzar a la siguiente sin borrar progreso.
        </p>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="guardar_unidades_curso">
          <input type="hidden" name="curso_id" value="<?= $cursoAsignarTemas['id'] ?>">
          <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:20px;">
            <?php foreach($unidades as $u):
              $estadoUnidad = courseUnitState($unitStatesCurso, (int)$u['id']);
              $temaU = null; foreach($temas as $t){ if((int)$t['id']==(int)($u['tema_id']??0)){$temaU=$t;break;} }
            ?>
            <div style="display:grid;grid-template-columns:1fr auto auto;gap:12px;align-items:center;background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:10px;padding:12px 16px;">
              <div style="display:flex;align-items:center;gap:12px;">
                <span style="font-size:22px;"><?= $u['icono'] ?></span>
                <div>
                  <div style="font-weight:800;"><?= htmlspecialchars($u['titulo']) ?></div>
                  <div style="font-size:12px;color:var(--muted);"><?= $temaU ? ($temaU['icono'].' '.htmlspecialchars($temaU['titulo'])) : 'Sin tema' ?></div>
                </div>
              </div>
              <label style="display:flex;align-items:center;gap:7px;font-size:13px;font-weight:800;color:var(--text);">
                <input type="checkbox" name="unidades_activas[]" value="<?= $u['id'] ?>" <?= !empty($estadoUnidad['activa']) ? 'checked' : '' ?> style="width:18px;height:18px;accent-color:var(--green);">
                Activa
              </label>
              <label style="display:flex;align-items:center;gap:7px;font-size:13px;font-weight:800;color:var(--text);">
                <input type="checkbox" name="unidades_cerradas[]" value="<?= $u['id'] ?>" <?= !empty($estadoUnidad['cerrada']) ? 'checked' : '' ?> style="width:18px;height:18px;accent-color:var(--yellow);">
                Cerrada
              </label>
            </div>
            <?php endforeach; ?>
          </div>
          <button class="btn primary" type="submit">💾 Guardar unidades del curso</button>
        </form>
      </div>

      <?php elseif($cursoAsignarData): ?>
      <div style="margin-bottom:16px;">
        <a href="index.php?sec=cursos" class="btn secondary">← Volver a cursos</a>
      </div>
      <div class="form-card">
        <h3>📚 Lecciones para: <?= htmlspecialchars($cursoAsignarData['nombre']) ?></h3>
        <p style="font-size:13px;color:var(--muted);margin-bottom:20px;">
          Seleccioná las lecciones que verán los alumnos de este curso en su mapa de progreso.
        </p>

        <?php if (!empty($unidadesDelCurso)): ?>
        <!-- Filtro por unidad -->
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:16px;flex-wrap:wrap;">
          <span style="font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;">Filtrar:</span>
          <a href="?sec=cursos&asignar=<?= $cursoAsignar ?>" class="btn <?= !$filtroUnidadAsignar ? 'primary' : 'secondary' ?>" style="padding:6px 12px;font-size:12px;">Todas las lecciones</a>
          <?php foreach ($unidadesDelCurso as $uf): ?>
          <a href="?sec=cursos&asignar=<?= $cursoAsignar ?>&funi_lec=<?= $uf['id'] ?>" class="btn <?= $filtroUnidadAsignar == $uf['id'] ? 'primary' : 'secondary' ?>" style="padding:6px 12px;font-size:12px;">
            <?= $uf['icono'] ?> <?= htmlspecialchars($uf['titulo']) ?>
          </a>
          <?php endforeach; ?>
          <?php if ($filtroUnidadAsignar): ?>
          <span style="font-size:12px;color:var(--muted);margin-left:8px;">
            <?php
              $fuTotal = 0; $fuSel = 0;
              foreach ($lecciones as $l) {
                $uidsLec = array_column($leccionUnidades[$l['id']] ?? [], 'id');
                if (in_array($filtroUnidadAsignar, $uidsLec)) {
                  $fuTotal++;
                  if (in_array($l['id'], $leccionesDelCurso)) $fuSel++;
                }
              }
            ?>
            <?= $fuSel ?>/<?= $fuTotal ?> asignadas
          </span>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="guardar_lecciones_curso">
          <input type="hidden" name="curso_id" value="<?= $cursoAsignar ?>">

          <div class="assign-actions">
            <span class="sel-counter" id="sel-counter">0 seleccionadas</span>
            <button type="button" class="btn secondary" onclick="selAll(true)" style="padding:6px 12px;font-size:12px;">☑ Todas</button>
            <button type="button" class="btn secondary" onclick="selAll(false)" style="padding:6px 12px;font-size:12px;">☐ Ninguna</button>
          </div>

          <div class="assign-grid" id="assign-grid">
            <?php foreach($lecciones as $l):
              // Filtrar por unidad si está seleccionada
              if ($filtroUnidadAsignar) {
                $uidsLec = array_column($leccionUnidades[$l['id']] ?? [], 'id');
                if (!in_array($filtroUnidadAsignar, $uidsLec)) continue;
              }
              $sel = in_array($l['id'], $leccionesDelCurso);
            ?>
            <div class="assign-card <?= $sel ? 'selected' : '' ?>" onclick="toggleCard(this, <?= $l['id'] ?>)" data-id="<?= $l['id'] ?>">
              <div class="ac-check"><?= $sel ? '✓' : '' ?></div>
              <div class="ac-icon"><?= $l['icono'] ?></div>
              <div class="ac-info">
                <div class="ac-title"><?= htmlspecialchars($l['titulo']) ?></div>
                <div class="ac-sub"><?= htmlspecialchars($l['descripcion'] ?? '') ?></div>
                <div class="ac-xp">⭐ <?= $l['xp_max'] ?> XP</div>
              </div>
              <input type="checkbox" name="lecciones[]" value="<?= $l['id'] ?>"
                     style="display:none" <?= $sel ? 'checked' : '' ?>>
            </div>
            <?php endforeach; ?>
          </div>

          <div style="display:flex;gap:10px;margin-top:8px;">
            <button class="btn primary" type="submit">💾 Guardar asignación</button>
            <a href="index.php?sec=cursos" class="btn secondary">Cancelar</a>
          </div>
        </form>
      </div>

      <?php else: ?>
      <!-- Lista de cursos -->
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;">
        <div></div>
        <button type="button" class="btn primary" onclick="openNewCourseModal()">➕ Nuevo curso</button>
      </div>

      <div class="form-card">
        <h3>Cursos registrados</h3>
        <?php if(empty($cursos)): ?>
        <p style="color:var(--muted);font-size:14px;">No hay cursos creados aún.</p>
        <?php else: ?>
        <div class="table-wrap"><table>
          <thead><tr><th>Curso</th><th>Alumnos</th><th>Lecciones asignadas</th><th>Estado</th><th>Fondo</th><th>Alumno cambia</th><th>Capturas</th><th>Pestañas</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach($cursos as $c):
            $nLec = $pdo->prepare("SELECT COUNT(*) FROM eq_curso_lecciones cl JOIN eq_lecciones l ON l.id=cl.leccion_id WHERE cl.curso_id=? AND l.activa=1 AND cl.activa=1");
            $nLec->execute([$c['id']]); $cantLec = $nLec->fetchColumn();
            $totalLecActivas = $pdo->query("SELECT COUNT(*) FROM eq_lecciones WHERE activa=1")->fetchColumn();
          ?>
          <tr>
            <td>
              <strong><?=htmlspecialchars($c['nombre'])?></strong>
            </td>
            <td><strong style="color:var(--blue)"><?=$c['total_alumnos']?></strong></td>
            <td>
              <span style="font-weight:800;color:<?=$cantLec>0?'var(--green)':'var(--pink)'?>">
                <?=$cantLec?> de <?=$totalLecActivas?>
              </span>
            </td>
            <td><span class="badge <?=$c['activo']?'on':'off'?>"><?=$c['activo']?'Activo':'Inactivo'?></span></td>
            <td>
              <?php $fondoCursoNormalizado = normalizeMapBackground($c['fondo_mapa'] ?? null); ?>
              <?php if ($fondoCursoNormalizado === '__none'): ?>
                <span class="badge off">Sin fondo</span>
              <?php elseif ($fondoCursoNormalizado): ?>
                <span class="badge curso"><?= htmlspecialchars(basename($fondoCursoNormalizado)) ?></span>
              <?php else: ?>
                <span class="badge off">Predeterminado</span>
              <?php endif; ?>
            </td>
            <td><span class="badge <?= !empty($c['permitir_fondo_alumno']) ? 'on' : 'off' ?>"><?= !empty($c['permitir_fondo_alumno']) ? 'Sí' : 'No' ?></span></td>
            <td>
              <?php
                $pol = $c['politica_capturas'] ?? 'registrar';
                $polLabel = ['bloquear'=>'Bloquea','registrar'=>'Registra','permitir'=>'Permite'][$pol] ?? 'Registra';
                $polClass = $pol === 'bloquear' ? 'off' : ($pol === 'registrar' ? 'curso' : 'on');
              ?>
              <span class="badge <?= $polClass ?>"><?= $polLabel ?></span>
            </td>
            <td>
              <?php
                $tabPol = $c['politica_pestanas'] ?? 'mensaje';
                $tabLabel = ['permitir'=>'Permite','mensaje'=>'Mensaje','bloquear'=>'Bloquea','ocultar'=>'Oculta'][$tabPol] ?? 'Mensaje';
                $tabClass = $tabPol === 'bloquear' ? 'off' : ($tabPol === 'permitir' ? 'on' : 'curso');
              ?>
              <span class="badge <?= $tabClass ?>"><?= $tabLabel ?></span>
            </td>
            <td>
              <div class="actions">
                <a href="?sec=cursos&asignar_temas=<?=$c['id']?>" class="btn primary" style="padding:6px 12px;font-size:12px;" title="Temas del curso">🗂️</a>
                <a href="?sec=cursos&asignar=<?=$c['id']?>" class="btn assign" style="padding:6px 12px;font-size:12px;" title="Lecciones del curso">📚</a>
                <button class="btn edit" onclick='abrirModalEditarCurso(<?= json_encode($c, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' style="padding:6px 12px;font-size:12px;" title="Editar curso">✏️</button>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- ══ LECCIONES ══ -->
    <div class="section <?= $activeSection === 'lecciones' ? 'active' : '' ?>" id="sec-lecciones">
      <div class="sec-title" style="display:flex;align-items:center;justify-content:space-between;">
        📚 Lecciones
        <?php if(!$leccionEditar && !isset($_GET['nueva_leccion'])): ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;">
          <a href="?sec=lecciones&probar_lecciones=1" class="btn edit" style="font-size:13px;padding:8px 16px;">🧪 Probar</a>
          <a href="?sec=lecciones&nueva_leccion=1" class="btn primary" style="font-size:13px;padding:8px 16px;">➕ Nueva lección</a>
        </div>
        <?php endif; ?>
      </div>

      <?php if(!$leccionEditar && !isset($_GET['nueva_leccion']) && empty($_GET['probar_lecciones']) && admin_es_administrador()):
        $moduloHerr = admin_modulo_herramientas_estado($pdo);
        if ($moduloHerr['archivos'] > 0): ?>
      <!-- MÓDULO HERRAMIENTAS DE EXCEL -->
      <div class="form-card" style="margin-bottom:18px;">
        <h3 style="margin-top:0;">🧰 Módulo «<?= htmlspecialchars($moduloHerr['tema']) ?>»</h3>
        <p style="color:var(--muted);font-size:13px;margin:4px 0 12px;">
          <?= (int)$moduloHerr['archivos'] ?> lecciones listas: para cada cinta (Inicio, Insertar, Disposición de página, Fórmulas, Datos, Revisar y Vista)
          «¿Dónde está?», «¿Para qué sirve?» y «Problemas prácticos», más un desafío final.
          <?php if ($moduloHerr['instaladas'] >= $moduloHerr['archivos']): ?>
            <strong style="color:var(--accent,#00e676);">Ya está instalado.</strong> Podés volver a usar el botón para activarlo en otros cursos.
          <?php elseif ($moduloHerr['instaladas'] > 0): ?>
            <strong style="color:#ffd740;">Instalado en parte (<?= (int)$moduloHerr['instaladas'] ?>).</strong> El botón agrega lo que falta.
          <?php endif; ?>
        </p>
        <form method="POST" onsubmit="return confirm('¿Instalar el módulo Herramientas de Excel y activarlo en los cursos marcados?')">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="instalar_modulo_herramientas">
          <div style="font-size:13px;font-weight:700;margin-bottom:6px;">Activarlo en estos cursos:</div>
          <div style="display:flex;flex-wrap:wrap;gap:8px 16px;margin-bottom:12px;">
            <?php foreach ($cursos as $cm): ?>
            <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;">
              <input type="checkbox" name="cursos_modulo[]" value="<?= (int)$cm['id'] ?>"> <?= htmlspecialchars($cm['nombre']) ?>
            </label>
            <?php endforeach; ?>
          </div>
          <button class="btn primary" type="submit" style="font-size:13px;padding:8px 16px;">🧰 Instalar / activar módulo</button>
        </form>
      </div>
      <?php endif; endif; ?>

      <?php if($leccionEditar): ?>
      <!-- EDITAR LECCIÓN -->
      <div style="margin-bottom:16px;"><a href="index.php?sec=lecciones" class="btn secondary">← Volver a lecciones</a></div>
      <div class="form-card">
        <h3>✏️ Editando: <?=htmlspecialchars($leccionEditar['titulo'])?></h3>
        <div class="etabs">
          <button class="etab active" id="etab-meta" onclick="switchTab('meta')">⚙️ Datos generales</button>
          <button class="etab ht" id="etab-html" onclick="switchTab('html')">📝 Editar HTML</button>
        </div>
        <div id="epanel-meta">
          <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="accion" value="editar_meta">
            <input type="hidden" name="id" value="<?=$leccionEditar['id']?>">
            <input type="hidden" name="archivo_actual" value="<?=htmlspecialchars($leccionEditar['archivo'])?>">
            <input type="hidden" name="tipo_actual" value="<?=htmlspecialchars($leccionEditar['tipo'] ?? 'contenido')?>">
            <div class="form-grid">
              <div class="field"><label>Título</label><input name="titulo" value="<?=htmlspecialchars($leccionEditar['titulo'])?>" required></div>
              <div class="field">
                <label>Tipo</label>
                <select name="tipo" id="edit-lesson-type" onchange="setTipoEdicion(this.value)">
                  <?php $tipoActual = $leccionEditar['tipo'] ?? 'contenido'; ?>
                  <option value="contenido" <?=$tipoActual==='contenido'?'selected':''?>>Contenido</option>
                  <option value="evaluacion" <?=$tipoActual==='evaluacion'?'selected':''?>>Evaluación</option>
                </select>
                <small style="color:var(--muted);font-size:11px;">Las evaluaciones corrigen archivos Excel subidos por el alumno.</small>
              </div>
              <div class="field"><label>Icono</label><input name="icono" value="<?=htmlspecialchars($leccionEditar['icono'])?>" maxlength="5"></div>
              <div class="field full"><label>Descripción</label><textarea name="descripcion"><?=htmlspecialchars($leccionEditar['descripcion']??'')?></textarea></div>
              <div class="field"><label>Color</label><input type="color" name="color" value="<?=htmlspecialchars($leccionEditar['color'])?>"></div>
              <div class="field"><label>XP máximo</label><input type="number" name="xp_max" value="<?=$leccionEditar['xp_max']?>" min="10" max="500"></div>
              <div class="field">
                <label>% mínimo para aprobar</label>
                <input type="number" name="pct_aprobacion" value="<?=$leccionEditar['pct_aprobacion']??90?>" min="1" max="100">
                <small style="color:var(--muted);font-size:11px;">Ej: 90 = necesita el 90% del puntaje máximo</small>
              </div>
              <div class="field">
                <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
                  <input type="checkbox" name="obligatoria" value="1" <?=($leccionEditar['obligatoria']??1)?'checked':''?> style="width:16px;height:16px;accent-color:var(--green);">
                  <span>Lección obligatoria</span>
                </label>
                <small style="color:var(--muted);font-size:11px;">Si no está marcada, es optativa y no bloquea el avance</small>
              </div>
              <?php
                $unidadActualId = (int)($leccionEditar['unidad_id'] ?? 0);
                if (!$unidadActualId && !empty($leccionUnidades[$leccionEditar['id']] ?? [])) {
                    $unidadActualId = (int)($leccionUnidades[$leccionEditar['id']][0]['id'] ?? 0);
                }
                $temaActualId = 0;
                foreach ($unidades as $uTemaActual) {
                    if ((int)$uTemaActual['id'] === $unidadActualId) {
                        $temaActualId = (int)($uTemaActual['tema_id'] ?? 0);
                        break;
                    }
                }
              ?>
              <div class="field">
                <label>Tema</label>
                <select id="edit-tema-select" onchange="filtrarUnidadesPorTema('edit')" data-current-unit="<?=$unidadActualId?>">
                  <option value="0" <?=$temaActualId===0?'selected':''?>>Sin tema</option>
                  <?php foreach($temas as $t): ?>
                  <option value="<?=$t['id']?>" <?=$temaActualId===(int)$t['id']?'selected':''?>><?=$t['icono']?> <?=htmlspecialchars($t['titulo'])?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field">
                <label>Unidad</label>
                <select name="unidad_id" id="edit-unidad-select" required>
                  <option value="">Seleccioná una unidad</option>
                  <?php foreach($unidades as $u): ?>
                  <option value="<?=$u['id']?>" data-tema="<?= (int)($u['tema_id'] ?? 0) ?>" <?=$unidadActualId===(int)$u['id']?'selected':''?>><?=$u['icono']?> <?=htmlspecialchars($u['titulo'])?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field"><label>Orden</label><input type="number" name="orden" value="<?=$leccionEditar['orden']?>" min="1"></div>
              <div class="field full" id="edit-content-file-panel">
                <label>Reemplazar HTML <small style="text-transform:none;color:var(--muted)">(opcional)</small></label>
                <input type="file" name="nuevo_archivo" accept=".html">
                <span style="font-size:11px;color:var(--muted);margin-top:2px;">Actual: <code style="color:var(--green)"><?=htmlspecialchars($leccionEditar['archivo'])?></code></span>
              </div>
              <div class="field full" id="edit-evaluation-file-panel" style="display:none;">
                <label>Reemplazar archivos de evaluación <small style="text-transform:none;color:var(--muted)">(opcional)</small></label>
                <div class="info-card" style="margin:0 0 12px;padding:12px;">
                  <p>Para regenerar la corrección, cargá juntos el Excel original del ejercicio y el Excel modelo/correcto.</p>
                </div>
                <div class="form-grid">
                  <div class="field">
                    <label>Nuevo archivo original</label>
                    <input type="file" name="archivo_original_edit" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
                  </div>
                  <div class="field">
                    <label>Nuevo archivo modelo/correcto</label>
                    <input type="file" name="archivo_modelo_edit" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
                  </div>
                </div>
                <span style="font-size:11px;color:var(--muted);margin-top:2px;">HTML actual generado: <code style="color:var(--green)"><?=htmlspecialchars($leccionEditar['archivo'])?></code></span>
              </div>
            </div>
            <label class="check-row"><input type="checkbox" name="activa" <?=$leccionEditar['activa']?'checked':''?>> Lección activa</label>
            <div style="margin-top:20px;"><button class="btn primary" type="submit">💾 Guardar cambios</button></div>
          </form>
        </div>
        <div id="epanel-html" style="display:none;">
          <div class="info-card" style="margin-bottom:16px;">
            <p>Editá el HTML directamente. Usá <strong>Vista previa</strong> antes de guardar.</p>
          </div>
          <form method="POST" id="form-html">
            <input type="hidden" name="accion" value="guardar_html">
            <input type="hidden" name="id" value="<?=$leccionEditar['id']?>">
            <input type="hidden" name="archivo_nombre" value="<?=htmlspecialchars($leccionEditar['archivo'])?>">
            <div class="editor-toolbar">
              <span>📄 <?=htmlspecialchars($leccionEditar['archivo'])?></span>
              <div style="display:flex;gap:8px;">
                <button type="button" class="btn secondary" onclick="formatearHtml()" style="padding:6px 12px;font-size:12px;">⚡ Indentar</button>
                <button type="button" class="btn edit" onclick="previewHtml()" style="padding:6px 12px;font-size:12px;">👁️ Vista previa</button>
                <button type="button" class="btn primary" onclick="testHtmlEditor()" style="padding:6px 12px;font-size:12px;">🧪 Test</button>
              </div>
            </div>
            <textarea id="html-editor" name="html_contenido" spellcheck="false" oninput="updateCount()"><?=htmlspecialchars($htmlEditar)?></textarea>
            <div class="char-count" id="char-count"></div>
            <div class="test-report" id="html-test-report"></div>
            <div style="display:flex;gap:10px;margin-top:14px;">
              <button class="btn primary" type="submit">💾 Guardar HTML</button>
              <button type="button" class="btn secondary" onclick="switchTab('meta')">← Volver a datos</button>
            </div>
          </form>
        </div>
      </div>

      <?php elseif(isset($_GET['nueva_leccion'])): ?>
      <!-- NUEVA LECCIÓN -->
      <div style="margin-bottom:16px;"><a href="?sec=lecciones" class="btn secondary">← Volver a lecciones</a></div>

      <div class="form-card">
        <h3>Datos de la lección</h3>
        <form method="POST" enctype="multipart/form-data" id="form-nueva">
          <input type="hidden" name="accion" value="nueva_leccion"><input type="hidden" name="_sec" value="nueva">
          <div class="form-grid">
            <div class="field"><label>Título *</label><input name="titulo" placeholder="Ej: Función BUSCARV" required></div>
            <div class="field">
              <label>Tipo de lección *</label>
              <select name="tipo" id="lesson-type" onchange="setTipoLeccion(this.value)">
                <option value="contenido">Contenido</option>
                <option value="evaluacion">Evaluación</option>
              </select>
              <small style="color:var(--muted);font-size:11px;">Contenido usa HTML interactivo. Evaluación corrige un Excel.</small>
            </div>
            <div class="field"><label>Icono (emoji)</label><input name="icono" value="📗" maxlength="5"></div>
            <div class="field full"><label>Descripción</label><textarea name="descripcion" placeholder="Breve descripción"></textarea></div>
            <div class="field"><label>Color del nodo</label><input type="color" name="color" value="#217346"></div>
            <div class="field"><label>XP máximo</label><input type="number" name="xp_max" value="200" min="10" max="500"></div>
            <div class="field">
                <label>% mínimo para aprobar</label>
                <input type="number" name="pct_aprobacion" value="90" min="1" max="100">
                <small style="color:var(--muted);font-size:11px;">Ej: 90 = necesita el 90% del puntaje máximo</small>
              </div>
              <div class="field">
                <label style="display:flex;align-items:center;gap:10px;cursor:pointer;">
                  <input type="checkbox" name="obligatoria" value="1" checked style="width:16px;height:16px;accent-color:var(--green);">
                  <span>Lección obligatoria</span>
                </label>
                <small style="color:var(--muted);font-size:11px;">Si no está marcada, es optativa y no bloquea el avance</small>
              </div>
            <div class="field">
              <label>Tema</label>
              <select id="new-tema-select" onchange="filtrarUnidadesPorTema('new')">
                <option value="0" <?=empty($temas)?'selected':''?>>Sin tema</option>
                <?php foreach($temas as $idxTema => $t): ?>
                <option value="<?=$t['id']?>" <?=$idxTema===0?'selected':''?>><?=$t['icono']?> <?=htmlspecialchars($t['titulo'])?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label>Unidad *</label>
              <select name="unidad_id" id="new-unidad-select" required>
                <option value="">Seleccioná una unidad</option>
                <?php foreach($unidades as $u): ?>
                <option value="<?=$u['id']?>" data-tema="<?= (int)($u['tema_id'] ?? 0) ?>"><?=$u['icono']?> <?=htmlspecialchars($u['titulo'])?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field"><label>Orden en el mapa</label><input type="number" name="orden" value="<?=count($lecciones)+1?>" min="1"></div>
          </div>

          <div id="panel-contenido-leccion">
          <!-- Selector de método -->
          <div style="margin:20px 0 16px;">
            <label style="font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:10px;">Método de carga *</label>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
              <div class="metodo-opt selected" id="opt-pegar" onclick="setMetodo('pegar')">
                <span style="font-size:20px;">📋</span>
                <span>Pegar código</span>
                <small>Desde Gemini u otro generador</small>
              </div>
              <div class="metodo-opt" id="opt-subir" onclick="setMetodo('subir')">
                <span style="font-size:20px;">📁</span>
                <span>Subir archivo</span>
                <small>Tengo el .html guardado</small>
              </div>
            </div>
          </div>

          <!-- Panel: pegar código -->
          <div id="panel-pegar">
            <div class="field">
              <label>Código HTML <small style="text-transform:none;color:var(--muted)">(pegá el código generado por Gemini)</small></label>
              <div style="position:relative;">
                <textarea name="html_pegado" id="html-pegado" placeholder="<!DOCTYPE html>&#10;<html>&#10;  ...&#10;</html>"
                  style="width:100%;min-height:280px;padding:14px 16px;background:#080816;border:1.5px solid var(--border);
                  border-radius:10px;color:#7fffc4;font-family:'Consolas',monospace;font-size:12px;
                  line-height:1.6;outline:none;resize:vertical;font-family:'Nunito',sans-serif;"
                  oninput="updatePasteCount()"></textarea>
                <div style="position:absolute;top:10px;right:12px;display:flex;gap:6px;">
                  <button type="button" onclick="limpiarPegado()" class="btn secondary" style="padding:4px 10px;font-size:11px;">🗑 Limpiar</button>
                  <button type="button" onclick="previewPegado()" class="btn edit" style="padding:4px 10px;font-size:11px;">👁 Preview</button>
                </div>
              </div>
              <div id="paste-count" style="font-size:11px;color:var(--muted);text-align:right;margin-top:4px;"></div>
            </div>
          </div>

          <!-- Panel: subir archivo -->
          <div id="panel-subir" style="display:none;">
            <div class="field">
              <label>Archivo HTML</label>
              <input type="file" name="archivo" accept=".html" id="input-archivo">
            </div>
          </div>
          </div>

          <div id="panel-evaluacion-leccion" style="display:none;margin:20px 0 16px;">
            <div class="info-card" style="margin-bottom:14px;">
              <p><strong>Evaluación con Excel:</strong> subí el archivo inicial que descarga el alumno y el archivo modelo con el resultado correcto. El sistema generará la corrección automática.</p>
            </div>
            <div class="form-grid">
              <div class="field">
                <label>Archivo original del ejercicio *</label>
                <input type="file" name="archivo_original" id="input-original-xlsx" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
                <small style="color:var(--muted);font-size:11px;">Este archivo será descargado por el alumno.</small>
              </div>
              <div class="field">
                <label>Archivo modelo/correcto *</label>
                <input type="file" name="archivo_modelo" id="input-modelo-xlsx" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
                <small style="color:var(--muted);font-size:11px;">Se usará como respuesta esperada para corregir.</small>
              </div>
            </div>
          </div>

          <label class="check-row"><input type="checkbox" name="activa" checked> Activar inmediatamente en el mapa</label>
          <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap;">
            <button class="btn primary" type="submit">📤 Agregar lección</button>
            <button type="button" class="btn edit" onclick="previewPegado()" id="btn-preview-bottom" style="padding:9px 16px;">👁 Vista previa</button>
            <button type="button" class="btn secondary" onclick="testHtmlPegado()" id="btn-test-bottom" style="padding:9px 16px;">🧪 Test del HTML</button>
          </div>
          <div class="test-report" id="paste-test-report"></div>
        </form>
      </div>

      <div class="info-card" id="content-help-card">
        <p style="font-weight:800;color:var(--yellow);margin-bottom:8px;">💡 ¿Cómo usar con Gemini?</p>
        <p>
          1. Abrí tu Gema en Gemini y escribí el nombre de la función<br>
          2. Gemini genera el HTML completo — copiás todo el código<br>
          3. Pegás el código en el campo de arriba<br>
          4. Completás título, icono, color y XP → <strong>Agregar lección</strong><br>
          5. La lección aparece en el mapa de todos los cursos automáticamente
        </p>
      </div>

      <?php elseif(isset($_GET['probar_lecciones'])): ?>
      <!-- PROBAR LECCIONES -->
      <?php
      $testCurso = intval($_GET['test_curso'] ?? 0);
      $testUnidad = intval($_GET['test_unidad'] ?? 0);
      $leccionesPrueba = admin_lecciones_para_prueba($pdo, $testCurso, $testUnidad);
      $notasSecuencia = admin_notas_secuencia_prueba($pdo, $testCurso);
      $payloadPrueba = [];
      foreach ($leccionesPrueba as $lp) {
          $checks = admin_leccion_checks_estaticos($lp);
          if (isset($notasSecuencia[(int)$lp['id']])) {
              $checks[] = $notasSecuencia[(int)$lp['id']];
          } else {
              $checks[] = [
                  'level' => $testCurso ? 'warn' : 'ok',
                  'title' => $testCurso ? 'Secuencia no encontrada' : 'Secuencia por curso',
                  'detail' => $testCurso ? 'No se pudo ubicar esta lección dentro del orden del curso seleccionado.' : 'Elegí un curso para auditar el desbloqueo entre lecciones.'
              ];
          }
          $payloadPrueba[] = [
              'id' => (int)$lp['id'],
              'titulo' => $lp['titulo'],
              'icono' => $lp['icono'],
              'archivo' => $lp['archivo'],
              'xp_max' => (int)$lp['xp_max'],
              'pct_aprobacion' => (int)($lp['pct_aprobacion'] ?? 90),
              'activa' => (int)$lp['activa'],
              'obligatoria' => (int)($lp['obligatoria'] ?? 1),
              'unidades' => $lp['unidades_nombre'] ?: 'Sin unidad',
              'cursos' => $lp['cursos_nombre'] ?: 'Sin cursos asignados',
              'checks' => $checks,
          ];
      }
      ?>
      <div style="margin-bottom:16px;"><a href="?sec=lecciones" class="btn secondary">← Volver a lecciones</a></div>

      <div class="form-card" style="margin-bottom:16px;">
        <h3>🧪 Probar funcionamiento de lecciones</h3>
        <p style="color:var(--muted);font-size:13px;line-height:1.55;margin-top:4px;">
          Esta vista revisa que cada lección pueda finalizar, guardar puntaje compatible con la plataforma y liberar el avance esperado del curso.
          No modifica progreso real de alumnos.
        </p>
        <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-top:16px;">
          <input type="hidden" name="sec" value="lecciones">
          <input type="hidden" name="probar_lecciones" value="1">
          <div class="field" style="margin:0;min-width:220px;">
            <label>Curso</label>
            <select name="test_curso">
              <option value="0">Todos los cursos</option>
              <?php foreach($cursos as $c): ?>
              <option value="<?=$c['id']?>" <?=$testCurso===(int)$c['id']?'selected':''?>><?=htmlspecialchars($c['nombre'])?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field" style="margin:0;min-width:220px;">
            <label>Unidad</label>
            <select name="test_unidad">
              <option value="0">Todas las unidades</option>
              <?php foreach($unidades as $u): ?>
              <option value="<?=$u['id']?>" <?=$testUnidad===(int)$u['id']?'selected':''?>><?=$u['icono']?> <?=htmlspecialchars($u['titulo'])?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <button class="btn secondary" type="submit">🔎 Filtrar</button>
          <a class="btn secondary" href="?sec=lecciones&probar_lecciones=1">Limpiar</a>
          <?php if($testCurso): ?>
          <button class="btn edit" type="submit" form="form-modo-prueba-curso" style="margin-left:auto;">🎮 Abrir modo prueba del curso</button>
          <?php endif; ?>
        </form>
        <?php if($testCurso): ?>
        <form id="form-modo-prueba-curso" method="POST" action="index.php" style="display:none;">
          <?= csrf_field() ?>
          <input type="hidden" name="activar_modo_prueba" value="1">
          <input type="hidden" name="curso_prueba" value="<?= (int)$testCurso ?>">
        </form>
        <?php endif; ?>
      </div>

      <div class="form-card" style="margin-bottom:16px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
          <div>
            <h3 style="margin:0;">Lecciones a probar</h3>
            <p style="color:var(--muted);font-size:12px;margin-top:4px;"><?=count($payloadPrueba)?> lección(es) encontradas</p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="button" class="btn secondary" onclick="toggleLessonAuditSelection(true)" style="padding:8px 13px;font-size:12px;">Seleccionar todas</button>
            <button type="button" class="btn secondary" onclick="toggleLessonAuditSelection(false)" style="padding:8px 13px;font-size:12px;">Deseleccionar</button>
            <button type="button" class="btn primary" onclick="runLessonAudit()" style="padding:8px 16px;font-size:12px;">▶ Ejecutar Probar</button>
          </div>
        </div>

        <div class="table-wrap"><table>
          <thead><tr><th style="width:42px;"></th><th>Lección</th><th>Unidad</th><th>Cursos</th><th>XP</th><th>Estado</th></tr></thead>
          <tbody>
          <?php foreach($payloadPrueba as $lp): ?>
          <tr>
            <td><input type="checkbox" class="lesson-audit-check" value="<?=$lp['id']?>" checked style="width:17px;height:17px;accent-color:var(--green);"></td>
            <td>
              <strong><?=$lp['icono']?> <?=htmlspecialchars($lp['titulo'])?></strong>
              <div style="font-size:11px;color:var(--muted);margin-top:2px;"><?=htmlspecialchars($lp['archivo'])?></div>
            </td>
            <td style="font-size:12px;"><?=htmlspecialchars($lp['unidades'])?></td>
            <td style="font-size:12px;"><?=htmlspecialchars($lp['cursos'])?></td>
            <td style="color:var(--yellow);font-weight:900;"><?=$lp['xp_max']?> · min <?=$lp['pct_aprobacion']?>%</td>
            <td>
              <span class="badge <?=$lp['activa']?'on':'off'?>"><?=$lp['activa']?'Activa':'Oculta'?></span>
              <?php if(!$lp['obligatoria']): ?><span class="badge" style="background:rgba(224,64,251,.12);color:#f08cff;">Optativa</span><?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>

      <div class="form-card" id="lesson-audit-results" style="display:none;"></div>
      <script>
      window.LESSON_AUDIT_DATA = <?= json_encode($payloadPrueba, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      </script>

      <?php else: ?>
      <!-- LISTADO DE LECCIONES -->
      <?php
      $filtroUni  = intval($_GET['funi'] ?? 0);
      $filtroTemaL= intval($_GET['ftemal'] ?? 0);
      ?>
      <!-- Filtros -->
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;align-items:center;">
        <?php if(!empty($temas)): ?>
        <select onchange="location.href='?sec=lecciones&ftemal='+this.value+'&funi=0'"
          style="padding:7px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
          <option value="0">Todos los temas</option>
          <?php foreach($temas as $t): ?>
          <option value="<?=$t['id']?>" <?=$t['id']==$filtroTemaL?'selected':''?>><?=$t['icono']?> <?=htmlspecialchars($t['titulo'])?></option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>
        <select onchange="location.href='?sec=lecciones&funi='+this.value+'&ftemal=<?=$filtroTemaL?>'"
          style="padding:7px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;min-width:200px;">
          <option value="0">Todas las unidades</option>
          <?php foreach($unidades as $u):
            if ($filtroTemaL && ($u['tema_id']??0) != $filtroTemaL) continue; ?>
          <option value="<?=$u['id']?>" <?=$u['id']==$filtroUni?'selected':''?>><?=$u['icono']?> <?=htmlspecialchars($u['titulo'])?></option>
          <?php endforeach; ?>
        </select>
        <?php if($filtroUni || $filtroTemaL): ?>
        <a href="?sec=lecciones" class="btn secondary" style="padding:7px 12px;font-size:12px;">✕ Limpiar</a>
        <?php endif; ?>
        <span style="font-size:12px;color:var(--muted);margin-left:auto;">
          <?php
          $totalFiltradas = 0;
          foreach($lecciones as $l) {
            if ($filtroUni) {
              $uids = array_column($leccionUnidades[$l['id']]??[], 'id');
              if (!in_array($filtroUni, $uids)) continue;
            } elseif ($filtroTemaL) {
              $tids = array_column($leccionUnidades[$l['id']]??[], 'tema_id');
              // tema_id is not directly in leccion — use unidad's tema
              $temasL = array_column($leccionUnidades[$l['id']]??[], 'tema_titulo');
              $tidsU  = [];
              foreach($temas as $t2) {
                $unidsT = array_filter($leccionUnidades[$l['id']]??[], fn($u)=>$u['tema_titulo']==$t2['titulo']);
                if (!empty($unidsT) && $t2['id']==$filtroTemaL) $tidsU[] = $t2['id'];
              }
              if (empty($tidsU)) continue;
            }
            $totalFiltradas++;
          }
          echo $totalFiltradas . ' lección(es)';
          ?>
        </span>
      </div>
      <div class="table-wrap"><table>
        <thead><tr><th>Ord</th><th>Icono</th><th>Título</th><th>Tipo</th><th>Unidad</th><th>XP</th><th>Estado</th><th>Acciones</th></tr></thead>
        <tbody>
        <?php foreach($lecciones as $l):
          $unisDeLec = $leccionUnidades[$l['id']] ?? [];
          // Aplicar filtro
          if ($filtroUni) {
            $uids = array_column($unisDeLec, 'id');
            if (!in_array($filtroUni, $uids)) continue;
          } elseif ($filtroTemaL) {
            $encontrado = false;
            foreach ($unisDeLec as $uRow) {
              foreach ($temas as $t2) {
                if ($t2['id'] == $filtroTemaL && isset($uRow['tema_titulo']) && $t2['titulo'] == $uRow['tema_titulo']) {
                  $encontrado = true; break 2;
                }
              }
            }
            if (!$encontrado) continue;
          }
        ?>
        <tr>
          <td style="font-weight:800;color:var(--muted)"><?=$l['orden']?></td>
          <td style="font-size:22px"><?=$l['icono']?></td>
          <td><strong><?=htmlspecialchars($l['titulo'])?></strong></td>
          <td>
            <?php $tipoL = $l['tipo'] ?? 'contenido'; ?>
            <span class="badge <?=$tipoL==='evaluacion'?'curso':'on'?>"><?=$tipoL==='evaluacion'?'Evaluación':'Contenido'?></span>
          </td>
          <td>
            <?php if(empty($unisDeLec)): ?>
            <span style="color:var(--muted);font-size:12px;">— Sin unidad</span>
            <?php else: ?>
            <div style="display:flex;flex-wrap:wrap;gap:4px;">
              <?php foreach($unisDeLec as $uRow): ?>
              <span style="font-size:11px;font-weight:800;padding:2px 7px;border-radius:20px;
                background:<?=$uRow['tema_color']??'rgba(255,255,255,0.08)'?>22;
                color:<?=$uRow['tema_color']??'var(--muted)'?>;border:1px solid <?=$uRow['tema_color']??'var(--border)'?>44;">
                <?=$uRow['icono']?> <?=htmlspecialchars($uRow['titulo'])?>
              </span>
              <?php endforeach; ?>
            </div>
            <?php endif; ?>
          </td>
          <td style="color:var(--yellow);font-weight:800"><?=$l['xp_max']?></td>
          <td><span class="badge <?=$l['activa']?'on':'off'?>"><?=$l['activa']?'Activa':'Oculta'?></span></td>
          <td><div class="actions">
            <a href="?editar=<?=$l['id']?>&sec=lecciones" class="btn edit" title="Editar lección">✏️</a>
            <form method="POST" style="display:inline"><input type="hidden" name="accion" value="toggle_activa"><input type="hidden" name="id" value="<?=$l['id']?>"><button class="btn secondary" title="<?=$l['activa']?'Ocultar lección':'Activar lección'?>"><?=$l['activa']?'🙈':'👁️'?></button></form>
            <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar?')"><input type="hidden" name="accion" value="eliminar_leccion"><input type="hidden" name="id" value="<?=$l['id']?>"><button class="btn danger" title="Eliminar lección">🗑️</button></form>
          </div></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>

    <!-- ══ PLANTILLAS ══ -->
    <div class="section <?= $activeSection === 'plantillas' ? 'active' : '' ?>" id="sec-plantillas">
      <div class="sec-title" style="display:flex;align-items:center;justify-content:space-between;">
        🧩 Plantillas de prompts
        <button type="button" class="btn primary" onclick="showTemplateForm()" style="font-size:13px;padding:8px 16px;">➕ Nueva plantilla</button>
      </div>

      <div class="info-card" style="margin-bottom:18px;" id="template-info-card">
        <p>
          Estas plantillas resumen el contrato que necesitan los HTML de las lecciones: archivo completo y autocontenido,
          puntaje en <code>state.points</code> o <code>state.pts</code>, y llamada final a <code>showCompletion()</code>
          para que la plataforma guarde el progreso.
        </p>
      </div>

      <div id="template-list-panel">
        <div class="table-wrap"><table>
          <thead><tr><th>Plantilla</th><th>Estado</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach($plantillasPrompt as $clave => $tpl): ?>
          <tr>
            <td>
              <strong><?= htmlspecialchars($tpl['titulo']) ?></strong>
              <div style="font-size:11px;color:var(--muted);margin-top:2px;"><?= htmlspecialchars($tpl['descripcion']) ?></div>
            </td>
            <td><span class="badge on">Base</span></td>
            <td>
              <div class="actions">
                <button type="button" class="btn edit" onclick="viewPromptTemplate('base','<?= htmlspecialchars($clave) ?>')" title="Ver plantilla">👁️</button>
                <button type="button" class="btn secondary" onclick="copyPromptTemplate('base','<?= htmlspecialchars($clave) ?>')" title="Copiar prompt">📋</button>
                <button type="button" class="btn assign" onclick="editPromptTemplate('base','<?= htmlspecialchars($clave) ?>')" title="Editar como plantilla propia">✏️</button>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
          <tbody id="custom-template-table"></tbody>
        </table></div>
      </div>

      <div class="form-card" id="template-view-panel" style="display:none;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px;">
          <div>
            <h3 id="template-view-title" style="margin-bottom:4px;"></h3>
            <div id="template-view-meta" style="font-size:12px;color:var(--muted);"></div>
          </div>
          <button type="button" class="btn secondary" onclick="showTemplateList()">← Volver</button>
        </div>
        <textarea class="template-preview" id="template-view-body" readonly style="min-height:430px;"></textarea>
        <div style="display:flex;gap:10px;margin-top:14px;flex-wrap:wrap;">
          <button type="button" class="btn secondary" onclick="copyCurrentTemplate()">📋 Copiar</button>
          <button type="button" class="btn assign" onclick="editCurrentTemplate()">✏️ Editar</button>
        </div>
      </div>

      <div class="form-card" id="template-form-panel" style="display:none;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px;">
          <h3 id="template-form-title">➕ Nueva plantilla</h3>
          <button type="button" class="btn secondary" onclick="showTemplateList()">← Volver</button>
        </div>
        <input type="hidden" id="custom-template-id">
        <div class="form-grid">
          <div class="field"><label>Nombre de la plantilla</label><input id="custom-template-title" placeholder="Ej: Ciencias - Laboratorio"></div>
          <div class="field"><label>Nombre de archivo</label><input id="custom-template-file" placeholder="prompt_ciencias_laboratorio.txt"></div>
          <div class="field full"><label>Descripción</label><textarea id="custom-template-desc" placeholder="Breve descripción de para qué sirve esta plantilla"></textarea></div>
          <div class="field full"><label>Prompt</label><textarea id="custom-template-body" style="min-height:360px;" placeholder="Pegá o escribí acá el prompt de tu plantilla..."></textarea></div>
        </div>
        <div style="display:flex;gap:10px;margin-top:16px;flex-wrap:wrap;">
          <button type="button" class="btn primary" onclick="saveCustomTemplate()">💾 Guardar plantilla</button>
          <button type="button" class="btn secondary" onclick="clearCustomTemplateForm()">Limpiar</button>
        </div>
      </div>
    </div>

    <!-- ══ USUARIOS ══ -->
    <div class="section <?= $activeSection === 'alumnos' ? 'active' : '' ?>" id="sec-alumnos">
      <div class="sec-title">👥 Usuarios</div>
      <div style="color:var(--muted);font-size:13px;margin-top:-8px;margin-bottom:16px;">
        Alumnos, docentes y administradores en una sola tabla, con filtro por rol.
      </div>

      <div class="curso-filter" style="margin-bottom:12px;">
        <a href="?sec=alumnos&uv=listado" class="cf-btn <?= $usuariosVista==='listado' ? 'active' : '' ?>">Listado</a>
        <a href="?sec=alumnos&uv=permisos" class="cf-btn <?= $usuariosVista==='permisos' ? 'active' : '' ?>">Permisos</a>
      </div>

      <?php if($usuariosVista === 'listado'): ?>
      <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;margin-bottom:16px;">
        <div style="color:var(--muted);font-size:13px;">Listado unificado de usuarios del sitio.</div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;">
          <?php if (admin_es_administrador()): ?>
          <button type="button" class="btn secondary" onclick="openExportStudentsModal()">📤 Exportar alumnos</button>
          <?php endif; ?>
          <a href="?sec=alumnos&uv=permisos&nuevo_profesor=1" class="btn primary">➕ Nuevo usuario</a>
        </div>
      </div>
      <div class="curso-filter" style="margin-bottom:12px;">
        <a href="?sec=alumnos&frol=todos" class="cf-btn <?= $filtroRolUsuarios==='todos' ? 'active' : '' ?>">Todos</a>
        <a href="?sec=alumnos&frol=alumno" class="cf-btn <?= $filtroRolUsuarios==='alumno' ? 'active' : '' ?>">Alumnos</a>
        <a href="?sec=alumnos&frol=profesor" class="cf-btn <?= $filtroRolUsuarios==='profesor' ? 'active' : '' ?>">Docentes</a>
        <a href="?sec=alumnos&frol=administrador" class="cf-btn <?= $filtroRolUsuarios==='administrador' ? 'active' : '' ?>">Administradores</a>
      </div>
      <?php endif; ?>

      <?php if($alumnoEditar): ?>
      <!-- ── EDITOR DE USUARIO ── -->
      <div style="margin-bottom:16px;">
        <a href="?sec=alumnos" class="btn secondary">← Volver a usuarios</a>
      </div>
      <div class="form-card">
        <h3>✏️ Editando: <?= htmlspecialchars(($alumnoEditar['apellido'] ?? '') . ', ' . ($alumnoEditar['nombre_pila'] ?? $alumnoEditar['nombre'])) ?></h3>

        <!-- TABS -->
        <div style="display:flex;gap:6px;margin-bottom:20px;border-bottom:1px solid var(--border);padding-bottom:12px;">
          <button class="etab active" id="atab-datos" onclick="switchATab('datos')">👤 Datos personales</button>
          <button class="etab" id="atab-pass" onclick="switchATab('pass')">🔑 Cambiar contraseña</button>
        </div>

        <!-- DATOS PERSONALES -->
        <div id="apanel-datos">
          <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="accion" value="editar_alumno">
            <input type="hidden" name="id" value="<?= $alumnoEditar['id'] ?>">
            <div class="form-grid">
              <div class="field"><label>Nombre *</label>
                <input name="nombre_pila" value="<?= htmlspecialchars($alumnoEditar['nombre_pila'] ?? '') ?>" required></div>
              <div class="field"><label>Apellido *</label>
                <input name="apellido" value="<?= htmlspecialchars($alumnoEditar['apellido'] ?? '') ?>" required></div>
              <div class="field"><label>Correo institucional *</label>
                <input type="email" name="email" value="<?= htmlspecialchars($alumnoEditar['email'] ?? $alumnoEditar['usuario'] ?? '') ?>" required></div>
              <div class="field"><label>Curso</label>
                <select name="curso_id" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
                  <option value="0">Sin curso</option>
                  <?php foreach($cursos as $c): ?>
                  <option value="<?= $c['id'] ?>" <?= $c['id']==$alumnoEditar['curso_id']?'selected':'' ?>>
                    <?= htmlspecialchars($c['nombre']) ?>
                  </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <?php if(admin_es_administrador()): ?>
              <div class="field"><label>Rol</label>
                <select name="rol" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
                  <?php foreach(['alumno'=>'Alumno','profesor'=>'Docente','administrador'=>'Administrador'] as $rv=>$rl): ?>
                  <option value="<?= $rv ?>" <?= ($alumnoEditar['rol'] ?? 'alumno')===$rv?'selected':'' ?>><?= $rl ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <?php endif; ?>
              <div class="field"><label>Avatar</label>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:4px;">
                  <?php
                  $avList = ['🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];
                  foreach($avList as $i=>$av): ?>
                  <label style="cursor:pointer;">
                    <input type="radio" name="avatar" value="<?= $i+1 ?>"
                      <?= ($alumnoEditar['avatar']==$i+1)?'checked':'' ?>
                      style="display:none;" onchange="this.closest('.field').querySelectorAll('span').forEach(s=>s.style.border='2px solid transparent');this.nextElementSibling.style.border='2px solid var(--green)';">
                    <span style="font-size:26px;border:2px solid <?= ($alumnoEditar['avatar']==$i+1)?'var(--green)':'transparent' ?>;
                      border-radius:10px;padding:4px;display:inline-block;transition:all .2s;"
                      onclick="this.previousElementSibling.checked=true;this.closest('.field').querySelectorAll('span').forEach(s=>s.style.border='2px solid transparent');this.style.border='2px solid var(--green)';">
                      <?= $av ?>
                    </span>
                  </label>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>
            <div style="margin-top:20px;display:flex;gap:10px;flex-wrap:wrap;">
              <button class="btn primary" type="submit">💾 Guardar cambios</button>
              <a href="?sec=alumnos" class="btn secondary">Cancelar</a>
            </div>
          </form>
        </div>

        <!-- CAMBIAR CONTRASEÑA -->
        <div id="apanel-pass" style="display:none;">
          <div style="background:rgba(255,215,64,0.06);border:1px solid rgba(255,215,64,0.2);border-radius:12px;padding:14px 18px;margin-bottom:20px;font-size:13px;color:var(--muted);">
            💡 La nueva contraseña debe tener al menos 8 caracteres. El alumno podrá usarla en su próximo ingreso.
          </div>
          <form method="POST" onsubmit="return checkPass(this)">
            <?= csrf_field() ?>
            <input type="hidden" name="accion" value="cambiar_pass">
            <input type="hidden" name="id" value="<?= $alumnoEditar['id'] ?>">
            <div class="form-grid">
              <div class="field"><label>Nueva contraseña *</label>
                <input type="password" name="password" placeholder="mínimo 8 caracteres" required minlength="8"></div>
              <div class="field"><label>Confirmar contraseña</label>
                <input type="password" name="password_confirm" id="pass-confirm" placeholder="repetí la contraseña" required minlength="8"></div>
            </div>
            <div id="pass-error" style="color:var(--pink);font-size:13px;font-weight:700;margin-top:8px;display:none;">
              ⚠️ Las contraseñas no coinciden.
            </div>
            <div style="margin-top:20px;">
              <button class="btn primary" type="submit">🔑 Cambiar contraseña</button>
            </div>
          </form>
        </div>

        <!-- ZONA PELIGROSA -->
        <div style="margin-top:24px;padding-top:20px;border-top:1px solid var(--border);">
          <div style="font-size:12px;font-weight:800;color:var(--pink);text-transform:uppercase;letter-spacing:.5px;margin-bottom:12px;">⚠️ Zona peligrosa</div>
          <form method="POST" onsubmit="return confirm('¿Eliminar a <?= htmlspecialchars(addslashes($alumnoEditar['nombre'] ?? ''), ENT_QUOTES) ?> y todo su progreso? Esta acción no se puede deshacer.')">
            <input type="hidden" name="accion" value="eliminar_alumno">
            <input type="hidden" name="id" value="<?= $alumnoEditar['id'] ?>">
            <button class="btn danger" type="submit" title="Eliminar usuario y todo su progreso">🗑️ Eliminar usuario</button>
          </form>
        </div>
      </div>

      <?php elseif($usuariosVista === 'listado'): ?>
      <!-- ── LISTA DE USUARIOS ── -->
      <div style="margin:12px 0;max-width:380px;">
        <label style="font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px;">Filtrar por curso</label>
        <select onchange="filtrarAlumnosPorCurso(this.value)"
          style="width:100%;padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
          <option value="0" <?= !$cursoFiltro ? 'selected' : '' ?>>Todos los cursos (<?= $totalAlumnos ?>)</option>
          <?php foreach($cursos as $c): ?>
          <option value="<?= $c['id'] ?>" <?= $cursoFiltro==$c['id'] ? 'selected' : '' ?>>
            <?= htmlspecialchars($c['nombre']) ?> (<?= (int)$c['total_alumnos'] ?>)
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <!-- Búsqueda -->
      <div style="margin:12px 0;">
        <input oninput="filtrarAlumnos()" id="buscar-alumno"
          placeholder="🔍 Buscar por nombre..."
          style="width:100%;max-width:360px;padding:9px 14px;background:rgba(255,255,255,0.06);
          border:1px solid var(--border);border-radius:10px;color:var(--text);
          font-family:'Nunito',sans-serif;font-size:13px;">
      </div>
      <div class="table-wrap"><table id="tabla-alumnos">
        <thead><tr>
          <th class="sortable" onclick="sortAlumnosTabla(0)" style="position:sticky;left:0;z-index:2;background:#111827;"># <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(1)" style="position:sticky;left:36px;z-index:2;background:#111827;min-width:160px;">Usuario <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(2)">Curso <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(3)">Correo <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(4)">XP <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(5)">Nivel <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(6)">Lecciones <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(7)">Capturas <span class="sort-icon-al">↕</span></th>
          <th class="sortable" onclick="sortAlumnosTabla(8)" title="Rol">R <span class="sort-icon-al">↕</span></th>
          <th>Acciones</th></tr></thead>
        <tbody>
        <?php foreach($alumnos as $i=>$a): ?>
        <tr>
          <td style="position:sticky;left:0;background:#111827;z-index:1;"><?=$i+1?></td>
          <td style="position:sticky;left:36px;background:#111827;z-index:1;min-width:160px;">
            <span onclick="verDetalleAlumno(<?= $a['id'] ?>)" style="cursor:pointer;">
              <?= avatarEmoji($a, $avatares) ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars(($a['apellido'] ?? '') ? ($a['apellido'] . ', ' . ($a['nombre_pila'] ?? '')) : ($a['nombre'] ?? '')) ?></strong>
            </span>
          </td>
          <td><span class="badge curso"><?=htmlspecialchars($a['curso_nombre']??'Sin curso')?></span></td>
          <td style="color:var(--muted);font-size:12px"><?=htmlspecialchars($a['email'] ?? $a['usuario'] ?? '')?></td>
          <td style="color:var(--yellow);font-weight:800"><?=number_format($a['xp'])?></td>
          <td><?=$a['nivel']?></td>
          <td><?=$a['completadas']?></td>
          <td><a href="?sec=plagio&plagio_alumno=<?= urlencode($a['nombre']) ?>" style="color:<?= ((int)$a['captura_intentos'] > 0) ? 'var(--pink)' : 'var(--muted)' ?>;font-weight:900;text-decoration:none;"><?= number_format((int)$a['captura_intentos']) ?></a></td>
          <td><span class="badge <?= ($a['rol'] ?? 'alumno') === 'administrador' ? 'on' : (($a['rol'] ?? 'alumno') === 'profesor' ? 'curso' : 'off') ?>"><?= htmlspecialchars(admin_rol_label($a['rol'] ?? 'alumno')) ?></span></td>
          <td>
            <a href="?sec=alumnos&editar_alumno=<?=$a['id']?>" class="btn edit" style="padding:6px 10px;font-size:14px;" title="Editar usuario">✏️</a>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if(empty($alumnos)): ?>
        <tr><td colspan="10" style="text-align:center;color:var(--muted);padding:32px;">No hay usuarios en este filtro.</td></tr>
        <?php endif; ?>
        </tbody>
      </table></div>
      <?php else: ?>
      <?php if(!admin_es_administrador()): ?>
      <div class="form-card">
        <h3>🔐 Permisos</h3>
        <div class="msg warn">Solo un administrador puede asignar permisos a docentes.</div>
      </div>
      <?php elseif($usuarioPermisos): ?>
      <div style="margin-bottom:16px;">
        <a href="?sec=alumnos&uv=permisos" class="btn secondary">← Volver a permisos</a>
      </div>
      <div class="form-card">
        <h3>🔑 Permisos de <?= htmlspecialchars($usuarioPermisos['nombre']) ?></h3>
        <p style="color:var(--muted);font-size:13px;margin-bottom:16px;">
          Rol: <strong><?= htmlspecialchars(admin_rol_label($usuarioPermisos['rol'] ?? 'profesor')) ?></strong>.
          <?php if(($usuarioPermisos['rol'] ?? '') === 'administrador'): ?>
          El administrador tiene acceso total siempre.
          <?php else: ?>
          Activá o desactivá las opciones del panel que puede ver y modificar este docente.
          <?php endif; ?>
        </p>
        <?php if(($usuarioPermisos['rol'] ?? '') === 'administrador'): ?>
        <div class="msg ok">✅ Acceso total habilitado por rol administrador.</div>
        <?php else: ?>
        <?php
          $permisosUsuario = admin_normalizar_permisos($usuarioPermisos['admin_permisos'] ?? null, $usuarioPermisos['rol'] ?? 'profesor');
          $grupoActual = '';
        ?>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="guardar_permisos_usuario">
          <input type="hidden" name="_sec" value="alumnos">
          <input type="hidden" name="_uv" value="permisos">
          <input type="hidden" name="id" value="<?= $usuarioPermisos['id'] ?>">
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
            <?php foreach(admin_catalogo_permisos() as $clave=>$perm): ?>
              <?php if($grupoActual !== $perm['grupo']): $grupoActual = $perm['grupo']; ?>
              <div style="grid-column:1/-1;font-size:11px;font-weight:900;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-top:6px;"><?= htmlspecialchars($grupoActual) ?></div>
              <?php endif; ?>
              <label class="check-row" style="margin:0;">
                <input type="checkbox" name="permisos[]" value="<?= htmlspecialchars($clave) ?>" <?= in_array($clave, $permisosUsuario, true) ? 'checked' : '' ?>>
                <?= htmlspecialchars($perm['label']) ?>
              </label>
            <?php endforeach; ?>
          </div>
          <div style="display:flex;gap:10px;margin-top:18px;">
            <button class="btn primary" type="submit">💾 Guardar permisos</button>
            <a href="?sec=alumnos&uv=permisos" class="btn secondary">Cancelar</a>
          </div>
        </form>
        <?php endif; ?>
      </div>

      <?php elseif($mostrarFormProfe): ?>
      <div style="margin-bottom:16px;">
        <a href="?sec=alumnos&uv=permisos" class="btn secondary">← Volver a permisos</a>
      </div>
      <div class="form-card">
        <h3>➕ Agregar usuario del panel</h3>
        <div style="background:rgba(68,138,255,0.08);border:1px solid rgba(68,138,255,0.2);border-radius:10px;padding:12px 16px;margin-bottom:16px;font-size:13px;color:var(--muted);">
          Los docentes pueden ingresar al panel con los permisos asignados. Los administradores pueden cambiar todo.
        </div>
        <form method="POST" autocomplete="off">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="crear_profesor">
          <input type="hidden" name="_sec" value="alumnos">
          <input type="hidden" name="_uv" value="permisos">
          <div class="form-grid">
            <div class="field"><label>Nombre completo *</label>
              <input name="nombre" placeholder="Ej: María García" required autocomplete="off"></div>
            <div class="field"><label>Correo *</label>
              <input type="email" name="email" placeholder="profe@sil.edu.py" required autocomplete="off"></div>
            <div class="field"><label>Contraseña *</label>
              <input type="password" name="password" placeholder="mínimo 8 caracteres" required minlength="8" autocomplete="new-password"></div>
            <div class="field"><label>Rol *</label>
              <select name="rol" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
                <option value="profesor">Docente</option>
                <option value="administrador">Administrador</option>
              </select>
            </div>
          </div>
          <div style="display:flex;gap:10px;margin-top:16px;">
            <button class="btn primary" type="submit">➕ Crear usuario</button>
            <a href="?sec=alumnos&uv=permisos" class="btn secondary">Cancelar</a>
          </div>
        </form>
      </div>

      <?php else: ?>
      <div style="display:flex;justify-content:space-between;gap:12px;align-items:center;margin-bottom:16px;">
        <div style="color:var(--muted);font-size:13px;">Asigná qué opciones del panel pueden abrir los docentes. Los administradores siempre tienen permiso total.</div>
        <a href="?sec=alumnos&uv=permisos&nuevo_profesor=1" class="btn primary">➕ Agregar usuario</a>
      </div>
      <div class="form-card">
        <h3>Usuarios con acceso al panel</h3>
        <?php if(empty($profesores)): ?>
        <p style="color:var(--muted);font-size:14px;">No hay usuarios del panel registrados aún.</p>
        <?php else: ?>
        <div class="table-wrap"><table>
          <thead><tr><th>Nombre</th><th>Correo</th><th>Rol</th><th>Permisos</th><th>Acciones</th></tr></thead>
          <tbody>
          <?php foreach($profesores as $p): ?>
          <tr>
            <td>
              <span onclick="verDetalleAlumno(<?= $p['id'] ?>)" style="cursor:pointer;">
                <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars($p['nombre']) ?></strong>
              </span>
            </td>
            <td style="color:var(--muted);font-size:12px"><?= htmlspecialchars($p['email']??'') ?></td>
            <td><span class="badge <?= ($p['rol'] ?? '') === 'administrador' ? 'on' : 'curso' ?>"><?= htmlspecialchars(admin_rol_label($p['rol'] ?? 'profesor')) ?></span></td>
            <td style="font-size:12px;color:var(--muted);">
              <?= ($p['rol'] ?? '') === 'administrador' ? 'Acceso total' : count(admin_normalizar_permisos($p['admin_permisos'] ?? null, $p['rol'] ?? 'profesor')) . ' permiso(s)' ?>
            </td>
            <td>
              <div class="actions">
                <a href="?sec=alumnos&editar_alumno=<?= $p['id'] ?>" class="btn edit" style="padding:6px 10px;font-size:14px;" title="Editar usuario">✏️</a>
                <a href="?sec=alumnos&uv=permisos&permisos_usuario=<?= $p['id'] ?>" class="btn primary" style="padding:6px 10px;font-size:14px;" title="Permisos">🔑</a>
                <form method="POST" style="display:inline" onsubmit="return confirm('¿Convertir a alumno?')">
                  <?= csrf_field() ?>
                  <input type="hidden" name="accion" value="cambiar_rol">
                  <input type="hidden" name="_sec" value="alumnos">
                  <input type="hidden" name="_uv" value="permisos">
                  <input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <input type="hidden" name="rol" value="alumno">
                  <button class="btn secondary" style="padding:6px 10px;font-size:14px;" title="Convertir a alumno">🔄</button>
                </form>
                <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar este usuario?')">
                  <?= csrf_field() ?>
                  <input type="hidden" name="accion" value="eliminar_alumno">
                  <input type="hidden" name="_sec" value="alumnos">
                  <input type="hidden" name="_uv" value="permisos">
                  <input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <button class="btn danger" style="padding:6px 10px;font-size:14px;" title="Eliminar usuario">🗑️</button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <?php endif; ?>
    </div>
    <!-- ══ LOGROS ══ -->
    <div class="section <?= $activeSection === 'logros' ? 'active' : '' ?>" id="sec-logros">
      <div class="sec-title">🏅 Gestión de logros</div>



      <?php if($logroEditar): ?>
      <!-- EDITAR LOGRO -->
      <div style="margin-bottom:16px;"><a href="?sec=logros" class="btn secondary">← Volver a logros</a></div>
      <div class="form-card">
        <h3>✏️ Editando: <?= htmlspecialchars($logroEditar['nombre']) ?></h3>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="editar_logro">
          <input type="hidden" name="id" value="<?= $logroEditar['id'] ?>">
          <div class="form-grid">
            <div class="field"><label>Nombre *</label>
              <input name="nombre" value="<?= htmlspecialchars($logroEditar['nombre']) ?>" required></div>
            <div class="field"><label>Icono (emoji)</label>
              <input name="icono" value="<?= htmlspecialchars($logroEditar['icono']) ?>" maxlength="5"></div>
            <div class="field full"><label>Descripción</label>
              <textarea name="descripcion"><?= htmlspecialchars($logroEditar['descripcion']??'') ?></textarea></div>
            <div class="field">
              <label>Condición *</label>
              <select name="condicion" id="edit-cond" onchange="updateValorEdit()" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
                <?php foreach($condiciones as $clave=>$info): ?>
                <option value="<?= $clave ?>" <?= $logroEditar['condicion']===$clave?'selected':'' ?>>
                  <?= htmlspecialchars($info['label']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field" id="edit-valor-wrap">
              <label>Valor <small id="edit-hint" style="text-transform:none;color:var(--muted)"></small></label>
              <input type="number" name="valor" id="edit-valor" value="<?= $logroEditar['valor'] ?>" min="0"></div>
            <div class="field"><label>XP que otorga</label>
              <input type="number" name="xp_bonus" value="<?= $logroEditar['xp_bonus'] ?>" min="0"></div>
          </div>
          <label class="check-row" style="margin-top:8px;">
            <input type="checkbox" name="activo" <?= $logroEditar['activo']?'checked':'' ?>>
            Logro activo (se evalúa en cada lección)
          </label>
          <div style="margin-top:20px;display:flex;gap:10px;">
            <button class="btn primary" type="submit">💾 Guardar cambios</button>
          </div>
        </form>
      </div>

      <?php else: ?>
      <!-- BOTÓN PARA MOSTRAR FORMULARIO -->
      <div style="margin-bottom:20px;">
        <button type="button" class="btn primary" onclick="toggleNuevoLogro()" id="btn-nuevo-logro">➕ Crear logro</button>
      </div>

      <!-- NUEVO LOGRO (oculto por defecto) -->
      <div class="form-card" id="nuevo-logro-form" style="display:none;">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px;">
          <h3>➕ Nuevo logro</h3>
          <button type="button" class="btn secondary" onclick="toggleNuevoLogro()" style="padding:6px 12px;font-size:12px;">✕ Cancelar</button>
        </div>
        <form method="POST">
          <?= csrf_field() ?>
          <input type="hidden" name="accion" value="nuevo_logro"><input type="hidden" name="_sec" value="logros">
          <div class="form-grid">
            <div class="field"><label>Clave interna * <small style="text-transform:none;color:var(--muted)">(sin espacios)</small></label>
              <input name="clave" placeholder="Ej: super_rapido" required></div>
            <div class="field"><label>Nombre visible *</label>
              <input name="nombre" placeholder="Ej: Super Rápido" required></div>
            <div class="field"><label>Icono (emoji)</label>
              <input name="icono" value="🏅" maxlength="5"></div>
            <div class="field"><label>XP que otorga</label>
              <input type="number" name="xp_bonus" value="50" min="0"></div>
            <div class="field full"><label>Descripción</label>
              <textarea name="descripcion" placeholder="¿Cómo se obtiene este logro?"></textarea></div>
            <div class="field">
              <label>Condición *</label>
              <select name="condicion" id="new-cond" onchange="updateValorNew()" style="padding:11px 14px;background:rgba(255,255,255,0.06);border:1.5px solid var(--border);border-radius:10px;color:var(--text);font-size:14px;font-family:'Nunito',sans-serif;outline:none;width:100%;">
                <option value="">— Seleccioná una condición —</option>
                <?php foreach($condiciones as $clave=>$info): ?>
                <option value="<?= $clave ?>" data-usa="<?= $info['usa_valor']?'1':'0' ?>" data-hint="<?= htmlspecialchars($info['hint']) ?>">
                  <?= htmlspecialchars($info['label']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field" id="new-valor-wrap" style="display:none;">
              <label>Valor <small id="new-hint" style="text-transform:none;color:var(--muted)"></small></label>
              <input type="number" name="valor" id="new-valor" value="0" min="0">
            </div>
          </div>
          <div style="margin-top:20px;"><button class="btn primary" type="submit">➕ Crear logro</button></div>
        </form>
      </div>

      <!-- LISTADO -->
      <div class="table-wrap"><table>
        <thead>
          <tr><th>Icono</th><th>Nombre</th><th>Condición</th><th>Valor</th><th>XP</th><th>Estado</th><th>Acciones</th></tr>
        </thead>
        <tbody>
        <?php foreach($todosLogros as $lg):
          $condLabel = $condiciones[$lg['condicion']]['label'] ?? $lg['condicion'];
          $usaValor  = $condiciones[$lg['condicion']]['usa_valor'] ?? true;
        ?>
        <tr>
          <td style="font-size:24px"><?= $lg['icono'] ?></td>
          <td>
            <strong><?= htmlspecialchars($lg['nombre']) ?></strong>
            <div style="font-size:11px;color:var(--muted)"><?= htmlspecialchars($lg['descripcion']??'') ?></div>
          </td>
          <td style="font-size:12px;color:var(--muted)"><?= htmlspecialchars($condLabel) ?></td>
          <td style="font-weight:800;color:var(--blue)"><?= $usaValor ? $lg['valor'] : '—' ?></td>
          <td style="font-weight:800;color:var(--yellow)">+<?= $lg['xp_bonus'] ?> XP</td>
          <td><span class="badge <?= $lg['activo']?'on':'off' ?>"><?= $lg['activo']?'Activo':'Inactivo' ?></span></td>
          <td>
            <div class="actions">
              <a href="?sec=logros&editar_logro=<?= $lg['id'] ?>" class="btn edit" style="padding:6px 10px;font-size:14px;" title="Editar logro">✏️</a>
              <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar este logro y quitárselo a todos los alumnos?')">
                <input type="hidden" name="accion" value="eliminar_logro">
                <input type="hidden" name="id" value="<?= $lg['id'] ?>">
                <button class="btn danger" style="padding:6px 10px;font-size:14px;" title="Eliminar logro">🗑️</button>
              </form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if(empty($todosLogros)): ?>
        <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:32px;">No hay logros creados.</td></tr>
        <?php endif; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>

    <?php require __DIR__ . '/views/sections/pendientes.php'; ?>

    <!-- ══ REPORTES ══ -->
    <div class="section <?= $activeSection === 'reportes' ? 'active' : '' ?>" id="sec-reportes">
      <div class="sec-title">📋 Reportes</div>

      <!-- Sub-tabs -->
      <div style="display:flex;gap:6px;margin-bottom:24px;">
        <button class="rep-tab active" id="rtab-diario" onclick="switchRepTab('diario')">📡 Tiempo real</button>
        <button class="rep-tab" id="rtab-periodo" onclick="switchRepTab('periodo')">📅 Por período</button>
        <button class="rep-tab" id="rtab-registro" onclick="switchRepTab('registro')">📋 Períodos guardados</button>
        <button class="rep-tab" id="rtab-unidades" onclick="switchRepTab('unidades')">📦 Por unidades</button>
        <button class="rep-tab" id="rtab-lecciones" onclick="switchRepTab('lecciones')">📚 Por lecciones</button>
        <button class="rep-tab" id="rtab-diario2" onclick="switchRepTab('diario2')">📋 Trabajo del día</button>
      </div>

      <!-- ── TAB DIARIO ── -->
      <div id="rpanel-diario" style="display:none;">
        <?php
        $hoyRep   = date('Y-m-d');
        $cursoRD  = intval($_GET['curso_rd'] ?? 0);
        $sqlWD    = $cursoRD ? "AND a.curso_id=$cursoRD" : "";
        $actHoy   = $pdo->query("
            SELECT a.id, a.nombre, a.apellido, a.nombre_pila, a.avatar, c.nombre AS curso,
                   l.titulo, LEAST(p.pts, l.xp_max) AS pts, p.completado, p.segundos, p.fecha
            FROM eq_progreso p
            JOIN eq_alumnos a ON a.id=p.alumno_id
            JOIN eq_lecciones l ON l.id=p.leccion_id
            LEFT JOIN eq_cursos c ON c.id=a.curso_id
            WHERE DATE(p.fecha)='$hoyRep' $sqlWD
            ORDER BY p.fecha DESC
        ")->fetchAll();

        // Alumnos activos hoy (únicos)
        $alumnosHoy = $pdo->query("
            SELECT DISTINCT a.id, a.nombre, a.apellido, a.nombre_pila, a.avatar, a.xp, a.nivel, c.nombre AS curso,
                   COUNT(p.id) AS acciones,
                   SUM(p.completado) AS completadas_hoy,
                   SUM(LEAST(p.pts, l.xp_max)) AS pts_hoy
            FROM eq_progreso p
            JOIN eq_alumnos a ON a.id=p.alumno_id
            JOIN eq_lecciones l ON l.id=p.leccion_id
            LEFT JOIN eq_cursos c ON c.id=a.curso_id
            WHERE DATE(p.fecha)='$hoyRep' $sqlWD
            GROUP BY a.id ORDER BY pts_hoy DESC
        ")->fetchAll();
        ?>

        <!-- Filtro curso -->
        <div style="display:flex;align-items:flex-end;gap:12px;margin-bottom:20px;flex-wrap:wrap;">
          <div style="min-width:260px;">
            <label style="font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px;">Curso</label>
            <select onchange="location.href='?sec=reportes&curso_rd='+this.value"
              style="width:100%;padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
              <option value="0" <?= !$cursoRD?'selected':'' ?>>Todos los cursos</option>
              <?php foreach($cursos as $c): ?>
              <option value="<?= $c['id'] ?>" <?= $cursoRD==$c['id']?'selected':'' ?>><?= htmlspecialchars($c['nombre']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <span style="font-size:12px;color:var(--muted);margin-left:auto;">
            🕐 Hoy <?= date('d/m/Y') ?> · actualizar: <a href="?sec=reportes" style="color:var(--green);">↻ Refrescar</a>
          </span>
        </div>

        <!-- Resumen del día -->
        <div class="stats-row" style="margin-bottom:20px;">
          <div class="stat g"><div class="val"><?= count($alumnosHoy) ?></div><div class="lbl">Alumnos activos hoy</div></div>
          <div class="stat b"><div class="val"><?= count($actHoy) ?></div><div class="lbl">Actividades registradas</div></div>
          <div class="stat y"><div class="val"><?= array_sum(array_column($alumnosHoy,'completadas_hoy')) ?></div><div class="lbl">Lecciones completadas</div></div>
          <div class="stat p"><div class="val"><?= array_sum(array_column($alumnosHoy,'pts_hoy')) ?></div><div class="lbl">Puntos totales hoy</div></div>
        </div>

        <?php if(empty($alumnosHoy)): ?>
        <div style="text-align:center;padding:48px;color:var(--muted);">
          <div style="font-size:48px;margin-bottom:12px;">📭</div>
          <div style="font-size:15px;font-weight:700;">Sin actividad hoy todavía</div>
        </div>
        <?php else: ?>

        <!-- Tabla de alumnos activos hoy -->
        <div class="form-card" style="margin-bottom:20px;">
          <h3>👥 Alumnos activos hoy</h3>
          <div class="table-wrap"><table>
            <thead><tr><th>Alumno</th><th>Curso</th><th>Acciones</th><th>Completadas</th><th>Puntos hoy</th><th>XP total</th><th>Nivel</th></tr></thead>
            <tbody>
            <?php foreach($alumnosHoy as $a): ?>
            <tr>
              <td>
                <span onclick="verDetalleAlumno(<?= $a['id'] ?>)" style="cursor:pointer;">
                  <?= $avatares[$a['avatar']]??'🦊' ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars(($a['apellido'] ?? '') ? ($a['apellido'] . ', ' . ($a['nombre_pila'] ?? '')) : ($a['nombre'] ?? '')) ?></strong>
                </span>
              </td>
              <td><span class="badge curso"><?= htmlspecialchars($a['curso']??'—') ?></span></td>
              <td style="text-align:center"><?= $a['acciones'] ?></td>
              <td style="text-align:center;color:var(--green);font-weight:800"><?= $a['completadas_hoy'] ?></td>
              <td style="color:var(--yellow);font-weight:800"><?= $a['pts_hoy'] ?></td>
              <td style="color:var(--blue);font-weight:800"><?= number_format($a['xp']) ?></td>
              <td><?= $a['nivel'] ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>

        <!-- Actividad cronológica -->
        <div class="form-card">
          <h3>⏱️ Actividad cronológica</h3>
          <div class="table-wrap"><table>
            <thead><tr><th>Hora</th><th>Alumno</th><th>Curso</th><th>Lección</th><th>Puntos</th><th>Estado</th></tr></thead>
            <tbody>
            <?php foreach($actHoy as $a): ?>
            <tr>
              <td style="color:var(--muted);font-size:12px;white-space:nowrap"><?= date('H:i', strtotime($a['fecha'])) ?></td>
              <td>
                <span onclick="verDetalleAlumno(<?= $a['id'] ?>)" style="cursor:pointer;">
                  <?= $avatares[$a['avatar']]??'🦊' ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars(($a['apellido'] ?? '') ? ($a['apellido'] . ', ' . ($a['nombre_pila'] ?? '')) : ($a['nombre'] ?? '')) ?></strong>
                </span>
              </td>
              <td><span class="badge curso" style="font-size:10px"><?= htmlspecialchars($a['curso']??'—') ?></span></td>
              <td style="font-size:13px"><?= htmlspecialchars($a['titulo']) ?></td>
              <td style="font-weight:800;color:var(--yellow)"><?= $a['pts'] ?></td>
              <td>
                <?php if($a['completado']): ?>
                <span class="badge on">✅ Completa</span>
                <?php else: ?>
                <span class="badge off">⏳ En curso</span>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
        <?php endif; ?>
      </div>

      <!-- ── TAB PERIODO ── -->
      <div id="rpanel-periodo" style="display:none;">
        <?php
        $repPeriodoId = intval($_GET['rep_periodo'] ?? 0);
        $repCursoId   = intval($_GET['rep_curso'] ?? 0);
        $repDesde     = $_GET['rep_desde'] ?? '';
        $repHasta     = $_GET['rep_hasta'] ?? '';
        if ($repDesde && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $repDesde)) $repDesde = '';
        if ($repHasta && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $repHasta)) $repHasta = '';
        $repAlumnos   = [];

        $repTab = $_GET['rep_tab'] ?? '';
        if ($repTab === 'periodo' || $repTab === 'registro') {
            if ($repPeriodoId) {
                $q = $pdo->prepare("SELECT * FROM eq_periodos WHERE id=?");
                $q->execute([$repPeriodoId]);
                $repPer = $q->fetch();
                if ($repPer) { $repDesde = $repPer['fecha_desde']; $repHasta = $repPer['fecha_hasta']; }
            }
            if ($repDesde && $repHasta) {
                $sqlCurso2 = $repCursoId ? "AND a.curso_id=$repCursoId" : "";
                $repAlumnos = $pdo->query("
                    SELECT a.id, a.nombre, a.apellido, a.nombre_pila, a.avatar, a.xp, a.nivel, a.racha,
                           c.nombre AS curso,
                           COUNT(DISTINCT p.leccion_id) AS lecciones_hechas,
                           COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0) AS xp_lecciones,
                           COALESCE((
                               SELECT SUM(l2.xp_max)
                               FROM eq_progreso p2
                               JOIN eq_lecciones l2 ON l2.id=p2.leccion_id
                               WHERE p2.alumno_id=a.id
                                 AND DATE(p2.fecha) BETWEEN '$repDesde' AND '$repHasta'
                           ),0) AS xp_posible,
                           COALESCE((
                               SELECT SUM(lg.xp_bonus)
                               FROM eq_logros_alumno la2
                               JOIN eq_logros lg ON lg.id=la2.logro_id
                               WHERE la2.alumno_id=a.id
                                 AND DATE(la2.fecha) BETWEEN '$repDesde' AND '$repHasta'
                           ),0) AS xp_logros_periodo,
                           (SELECT COUNT(*) FROM eq_logros_alumno la WHERE la.alumno_id=a.id) AS logros,
                           COALESCE((
                               SELECT SUM(LEAST(p3.xp_ganado, l3.xp_max))
                               FROM eq_progreso p3
                               JOIN eq_lecciones l3 ON l3.id=p3.leccion_id
                               WHERE p3.alumno_id=a.id
                                 AND DATE(p3.fecha) BETWEEN
                                   DATE_SUB('$repDesde', INTERVAL DATEDIFF('$repHasta','$repDesde')+1 DAY)
                                   AND DATE_SUB('$repDesde', INTERVAL 1 DAY)
                           ),0) AS xp_periodo_anterior
                    FROM eq_alumnos a
                    LEFT JOIN eq_cursos c ON c.id=a.curso_id
                    LEFT JOIN eq_progreso p ON p.alumno_id=a.id
                        AND DATE(p.fecha) BETWEEN '$repDesde' AND '$repHasta'
                    LEFT JOIN eq_lecciones l ON l.id=p.leccion_id
                    WHERE a.aprobado=1 $sqlCurso2
                    GROUP BY a.id ORDER BY (COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0) + COALESCE((SELECT SUM(lg2.xp_bonus) FROM eq_logros_alumno la3 JOIN eq_logros lg2 ON lg2.id=la3.logro_id WHERE la3.alumno_id=a.id AND DATE(la3.fecha) BETWEEN '$repDesde' AND '$repHasta'),0)) DESC
                ")->fetchAll();
            }
        }
        ?>

        <!-- Selector de rango -->
        <div style="background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:14px;padding:16px 20px;margin-bottom:20px;">
          <div style="font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px;">Seleccioná un rango</div>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <input type="date" id="rep-desde" value="<?= $repDesde ?>"
              style="padding:9px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
            <span style="color:var(--muted);font-weight:800;">→</span>
            <input type="date" id="rep-hasta" value="<?= $repHasta ?>"
              style="padding:9px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
            <button onclick="aplicarRango()" class="btn primary" style="padding:9px 16px;font-size:13px;">📊 Ver</button>
            <button onclick="rangoHoy()" class="btn secondary" style="padding:7px 12px;font-size:12px;">Hoy</button>
            <button onclick="rangoRapido(7)" class="btn secondary" style="padding:7px 12px;font-size:12px;">7 días</button>
            <button onclick="rangoRapido(15)" class="btn secondary" style="padding:7px 12px;font-size:12px;">15 días</button>
            <button onclick="rangoRapido(30)" class="btn secondary" style="padding:7px 12px;font-size:12px;">30 días</button>
          </div>
        </div>

        <?php if($repDesde && $repHasta && ($_GET['rep_tab']??'') === 'periodo'): ?>
        <!-- Filtros y exportar -->
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px;">
          <div>
            <label style="font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px;">Curso</label>
            <select onchange="filtrarCurso(this.value)"
              style="padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
              <option value="0">Todos los cursos</option>
              <?php foreach($cursos as $c): ?>
              <option value="<?= $c['id'] ?>" <?= $c['id']==$repCursoId?'selected':'' ?>><?= htmlspecialchars($c['nombre']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div style="display:flex;gap:8px;align-items:flex-end;">
            <button onclick="exportarReporte('xlsx')" class="btn primary" style="padding:9px 16px;font-size:13px;">📥 Exportar XLSX</button>
            <button onclick="exportarReporte('csv')" class="btn secondary" style="padding:9px 14px;font-size:13px;">⬇ CSV</button>
            <button onclick="window.print()" class="btn secondary" style="padding:9px 14px;font-size:13px;">🖨️</button>
          </div>
        </div>

        <?php if(empty($repAlumnos)): ?>
        <div style="text-align:center;padding:40px;color:var(--muted);">
          <div style="font-size:40px;margin-bottom:12px;">📭</div>
          <div style="font-size:15px;font-weight:700;">Sin actividad en este período</div>
        </div>
        <?php else: ?>
        <?php
        $totalXpPeriodo = array_sum(array_column($repAlumnos,'xp_lecciones')) + array_sum(array_column($repAlumnos,'xp_logros_periodo'));
        ?>

        <!-- Barra búsqueda + contadores -->
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;flex-wrap:wrap;">
          <input oninput="filtrarRepTabla()" id="f-alumno" placeholder="🔍 Alumno..."
            style="flex:1;min-width:140px;padding:8px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
          <select onchange="filtrarRepTabla()" id="f-curso"
            style="flex:1;min-width:150px;padding:8px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
            <option value="">Todos los cursos</option>
            <?php foreach($cursos as $c): ?>
            <option value="<?= htmlspecialchars($c['nombre'], ENT_QUOTES) ?>"><?= htmlspecialchars($c['nombre']) ?></option>
            <?php endforeach; ?>
          </select>
          <div style="font-size:12px;color:var(--muted);white-space:nowrap;padding:0 4px;">
            <?= count($repAlumnos) ?> alumnos · <?= array_sum(array_column($repAlumnos,'lecciones_hechas')) ?> act · <?= number_format($totalXpPeriodo) ?> XP &nbsp;·&nbsp; <span id="rep-sel-count">0</span> sel · Ver <span id="rep-visible-count"><?= count($repAlumnos) ?></span>
          </div>
        </div>

        <div class="table-wrap"><table id="rep-tabla">
          <thead>
            <tr>
            <th style="width:36px;">
              <input type="checkbox" id="rep-check-all" onchange="repSelAll(this.checked)"
                style="width:16px;height:16px;accent-color:var(--green);cursor:pointer;">
            </th>
            <th onclick="sortRepTabla(0)" style="cursor:pointer;user-select:none;">Alumno <span class="sort-icon">↕</span></th>
            <th onclick="sortRepTabla(1)" style="cursor:pointer;user-select:none;">Curso <span class="sort-icon">↕</span></th>
            <th onclick="sortRepTabla(2)" style="cursor:pointer;user-select:none;">XP / Posible <span class="sort-icon">↕</span></th>
            <th onclick="sortRepTabla(3)" style="cursor:pointer;user-select:none;">% <span class="sort-icon">↕</span></th>
            <th onclick="sortRepTabla(4)" style="cursor:pointer;user-select:none;">Lecciones <span class="sort-icon">↕</span></th>
            <th onclick="sortRepTabla(5)" style="cursor:pointer;user-select:none;">Logros <span class="sort-icon">↕</span></th>
            <th onclick="sortRepTabla(6)" style="cursor:pointer;user-select:none;">Racha <span class="sort-icon">↕</span></th>
            <th onclick="sortRepTabla(7)" style="cursor:pointer;user-select:none;">Tendencia <span class="sort-icon">↕</span></th>
          </tr>
          </thead>
          <tbody>
          <?php foreach($repAlumnos as $a):
            $pct = $a['xp_posible']>0 ? min(100,round((($a['xp_lecciones']??0)/$a['xp_posible'])*100)) : (($a['xp_lecciones']??0)>0?100:0);
            $xp_periodo = ($a['xp_lecciones']??0) + ($a['xp_logros_periodo']??0);
            $av  = $avatares[$a['avatar']] ?? '🦊';
          ?>
          <tr>
            <td><input type="checkbox" class="rep-check" data-id="<?= $a['id'] ?>" onchange="repUpdateCount()"
              style="width:16px;height:16px;accent-color:var(--green);cursor:pointer;"></td>
            <td>
              <span onclick="verDetalleAlumno(<?= $a['id'] ?>)"
                style="cursor:pointer;color:var(--text);">
                <?= $av ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars(($a['apellido'] ?? '') ? ($a['apellido'] . ', ' . ($a['nombre_pila'] ?? '')) : ($a['nombre'] ?? '')) ?></strong>
              </span>
            </td>
            <td><span class="badge curso"><?= htmlspecialchars($a['curso']??'—') ?></span></td>
            <td>
              <span style="color:var(--yellow);font-weight:800;"><?= number_format($xp_periodo) ?></span>
              <span style="color:var(--muted);font-size:12px;"> / <?= number_format($a['xp_posible']) ?></span>
              <?php if(($a['xp_logros_periodo']??0) > 0): ?>
              <div style="font-size:10px;color:var(--muted);">🏅 +<?= $a['xp_logros_periodo'] ?> logros</div>
              <?php endif; ?>
            </td>
            <td><span style="font-weight:800;color:<?= $pct>=90?'var(--green)':($pct>=60?'var(--yellow)':'var(--pink)') ?>"><?= $pct ?>%</span></td>
            <td style="text-align:center"><?= $a['lecciones_hechas'] ?></td>
            <td style="text-align:center"><?= $a['logros']>0 ? '🏅 '.$a['logros'] : '—' ?></td>
            <td>🔥<?= $a['racha'] ?></td>
            <?php
              $xpAct  = ($a['xp_lecciones'] ?? 0);
              $xpAnt  = (int)($a['xp_periodo_anterior'] ?? 0);
              $diff   = $xpAct - $xpAnt;
              if ($xpAnt === 0 && $xpAct === 0) {
                  $tend = '<span style="color:var(--muted);">—</span>';
              } elseif ($xpAnt === 0) {
                  $tend = '<span style="color:var(--green);">★ Nuevo</span>';
              } elseif ($diff > 0) {
                  $tend = '<span style="color:var(--green);">▲ +'.number_format($diff).'</span>';
              } elseif ($diff < 0) {
                  $tend = '<span style="color:var(--pink);">▼ '.number_format($diff).'</span>';
              } else {
                  $tend = '<span style="color:var(--muted);">= Sin cambio</span>';
              }
            ?>
            <td style="font-size:13px;font-weight:800;"><?= $tend ?></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php endif; ?>
        <?php elseif(!$repDesde): ?>
        <div style="text-align:center;padding:40px;color:var(--muted);">
          <div style="font-size:40px;margin-bottom:12px;">📅</div>
          <div style="font-size:15px;font-weight:700;">Seleccioná un rango de fechas para ver el reporte</div>
        </div>
        <?php endif; ?>
      </div>

      <!-- ── TAB REGISTRO ── -->
      <div id="rpanel-registro" style="display:none;">
        <!-- Crear nuevo período -->
        <div style="background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:14px;padding:16px 20px;margin-bottom:20px;">
          <div style="font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:12px;">➕ Nuevo período</div>
          <form method="POST" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;">
            <input type="hidden" name="accion" value="nuevo_periodo">
            <input type="hidden" name="_sec" value="reportes">
            <input type="hidden" name="_rep_tab" value="registro">
            <input name="nombre" placeholder="Nombre del período" required
              style="flex:1;min-width:180px;padding:9px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
            <input type="date" name="fecha_desde" required
              style="padding:9px 10px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
            <input type="date" name="fecha_hasta" required
              style="padding:9px 10px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
            <button class="btn primary" type="submit" style="padding:9px 14px;font-size:13px;">➕ Guardar período</button>
          </form>
        </div>

        <!-- Lista de períodos -->
        <?php if(empty($periodos)): ?>
        <div style="text-align:center;padding:40px;color:var(--muted);">
          <div style="font-size:40px;margin-bottom:12px;">📋</div>
          <div style="font-size:15px;font-weight:700;">No hay períodos guardados aún</div>
        </div>
        <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:8px;">
          <?php foreach($periodos as $p): ?>
          <div style="background:rgba(255,255,255,0.03);border:1px solid var(--border);border-radius:12px;padding:12px 16px;">
            <div id="pv-<?= $p['id'] ?>" style="display:flex;align-items:center;gap:12px;">
              <div style="flex:1;">
                <div style="font-weight:800;font-size:14px;"><?= htmlspecialchars($p['nombre']) ?></div>
                <div style="font-size:12px;color:var(--muted);margin-top:2px;"><?= date('d/m/Y',strtotime($p['fecha_desde'])) ?> → <?= date('d/m/Y',strtotime($p['fecha_hasta'])) ?></div>
              </div>
              <div style="display:flex;gap:6px;flex-shrink:0;">
                <a href="?sec=reportes&rep_tab=periodo&rep_periodo=<?= $p['id'] ?>" class="btn primary" style="padding:6px 14px;font-size:12px;">📊 Ver</a>
                <button class="btn edit" onclick="editPeriodoAdmin(<?= $p['id'] ?>)" style="padding:6px 10px;font-size:12px;">✏️</button>
                <form method="POST" style="display:inline" onsubmit="return confirm('¿Eliminar este período?')">
                  <input type="hidden" name="accion" value="eliminar_periodo">
                  <input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <input type="hidden" name="_sec" value="reportes">
                  <button class="btn danger" style="padding:6px 10px;font-size:14px;" title="Eliminar período">🗑️</button>
            <form method="POST" id="pf-<?= $p['id'] ?>" style="display:none;">
              <input type="hidden" name="accion" value="editar_periodo">
              <input type="hidden" name="id" value="<?= $p['id'] ?>">
              <input type="hidden" name="_sec" value="reportes">
              <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-top:10px;">
                <input name="nombre" value="<?= htmlspecialchars($p['nombre']) ?>"
                  style="flex:1;min-width:140px;padding:7px 10px;background:rgba(255,255,255,0.08);border:1px solid var(--border);border-radius:8px;color:var(--text);font-family:'Nunito',sans-serif;font-size:12px;">
                <input type="date" name="fecha_desde" value="<?= $p['fecha_desde'] ?>"
                  style="padding:7px 8px;background:rgba(255,255,255,0.08);border:1px solid var(--border);border-radius:8px;color:var(--text);font-family:'Nunito',sans-serif;font-size:12px;">
                <input type="date" name="fecha_hasta" value="<?= $p['fecha_hasta'] ?>"
                  style="padding:7px 8px;background:rgba(255,255,255,0.08);border:1px solid var(--border);border-radius:8px;color:var(--text);font-family:'Nunito',sans-serif;font-size:12px;">
                <button class="btn primary" type="submit" style="padding:7px 12px;font-size:12px;">💾 Guardar</button>
                <button type="button" class="btn secondary" onclick="cancelEditPeriodoAdmin(<?= $p['id'] ?>)" style="padding:7px 10px;font-size:12px;">✕</button>
              </div>
            </form>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>



      <!-- ── TAB UNIDADES ── -->
      <div id="rpanel-unidades" style="display:none;">
        <?php
        $repUnidadId = intval($_GET['rep_unidad'] ?? 0);
        $repCursoIdU = intval($_GET['rep_curso_u'] ?? 0);
        $repUnidad   = null;
        $repAlumnosU = [];

        if ($repUnidadId) {
            $uQ = $pdo->prepare("SELECT * FROM eq_unidades WHERE id=?");
            $uQ->execute([$repUnidadId]);
            $repUnidad = $uQ->fetch();

            if ($repUnidad) {
                // Lecciones de esta unidad
                $lecsU = $pdo->prepare("SELECT id, titulo, xp_max, obligatoria FROM eq_lecciones WHERE unidad_id=? AND activa=1 ORDER BY orden");
                $lecsU->execute([$repUnidadId]);
                $leccionesUnidad = $lecsU->fetchAll();
                $totalLecU  = count($leccionesUnidad);
                $xpMaxTotal = array_sum(array_column($leccionesUnidad, 'xp_max'));
                $lecIds     = array_column($leccionesUnidad, 'id');

                if (!empty($lecIds)) {
                    $inPlaceholders = implode(',', array_fill(0, count($lecIds), '?'));
                    $sqlCursoU = $repCursoIdU ? "AND a.curso_id=?" : "";
                    $params = $lecIds;
                    if ($repCursoIdU) $params[] = $repCursoIdU;
                    $stmtU = $pdo->prepare("
                        SELECT a.id, a.nombre, a.apellido, a.nombre_pila, a.avatar, a.nivel, a.racha, a.xp,
                               c.nombre AS curso,
                               COUNT(DISTINCT p.leccion_id) AS lecs_hechas,
                               COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0) AS xp_ganado,
                               COALESCE(SUM(CASE WHEN p.completado=1 THEN 1 ELSE 0 END),0) AS lecs_completadas
                        FROM eq_alumnos a
                        LEFT JOIN eq_cursos c ON c.id=a.curso_id
                        LEFT JOIN eq_progreso p ON p.alumno_id=a.id AND p.leccion_id IN ($inPlaceholders)
                        LEFT JOIN eq_lecciones l ON l.id=p.leccion_id
                        WHERE a.aprobado=1 $sqlCursoU
                        GROUP BY a.id
                        ORDER BY xp_ganado DESC
                    ");
                    $stmtU->execute($params);
                    $repAlumnosU = $stmtU->fetchAll();
                }
            }
        }
        ?>

        <!-- Selector de unidad -->
        <div style="background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:14px;padding:16px 20px;margin-bottom:20px;">
          <div style="font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px;">Seleccioná una unidad</div>
          <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <!-- Filtro por tema -->
          <?php if(!empty($temas)): ?>
          <div>
            <label style="font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px;">Filtrar por tema</label>
            <select onchange="location.href='?sec=reportes&rep_tab=unidades&rep_tema_u='+this.value+'&rep_curso_u=<?= $repCursoIdU ?>'"
              style="padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
              <option value="0">Todos los temas</option>
              <?php
              $repTemaIdU = intval($_GET['rep_tema_u'] ?? 0);
              foreach($temas as $t): ?>
              <option value="<?= $t['id'] ?>" <?= $t['id']==$repTemaIdU?'selected':'' ?>><?= $t['icono'] ?> <?= htmlspecialchars($t['titulo']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>

          <select onchange="location.href='?sec=reportes&rep_tab=unidades&rep_tema_u=<?= $repTemaIdU ?>&rep_unidad='+this.value+'&rep_curso_u=<?= $repCursoIdU ?>'"
              style="flex:1;min-width:220px;padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
              <option value="0">— Seleccioná una unidad —</option>
              <?php foreach($unidades as $u):
                if ($repTemaIdU && ($u['tema_id'] ?? 0) != $repTemaIdU) continue;
              ?>
              <option value="<?= $u['id'] ?>" <?= $u['id']==$repUnidadId?'selected':'' ?>>
                <?= $u['icono'] ?> <?= htmlspecialchars($u['titulo']) ?>
              </option>
              <?php endforeach; ?>
            </select>
            <?php if($repUnidadId): ?>
            <select onchange="location.href='?sec=reportes&rep_tab=unidades&rep_unidad=<?= $repUnidadId ?>&rep_curso_u='+this.value"
              style="padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
              <option value="0">Todos los cursos</option>
              <?php foreach($cursos as $c): ?>
              <option value="<?= $c['id'] ?>" <?= $c['id']==$repCursoIdU?'selected':'' ?>><?= htmlspecialchars($c['nombre']) ?></option>
              <?php endforeach; ?>
            </select>
            <button onclick="exportarReporteU('xlsx')" class="btn primary" style="padding:9px 16px;font-size:13px;">📥 XLSX</button>
            <button onclick="exportarReporteU('csv')" class="btn secondary" style="padding:9px 14px;font-size:13px;">⬇ CSV</button>
            <?php endif; ?>
          </div>
        </div>

        <?php if(!$repUnidadId): ?>
        <div style="text-align:center;padding:48px;color:var(--muted);">
          <div style="font-size:48px;margin-bottom:12px;">📦</div>
          <div style="font-size:15px;font-weight:700;">Seleccioná una unidad para ver el reporte</div>
        </div>

        <?php elseif($repUnidad): ?>
        <!-- Info de la unidad -->
        <div style="background:rgba(68,138,255,0.06);border:1px solid rgba(68,138,255,0.25);border-radius:14px;padding:16px 20px;margin-bottom:16px;display:flex;gap:16px;align-items:center;flex-wrap:wrap;">
          <div style="font-size:36px;"><?= $repUnidad['icono'] ?></div>
          <div style="flex:1;">
            <div style="font-size:17px;font-weight:900;color:var(--text);"><?= htmlspecialchars($repUnidad['titulo']) ?></div>
            <div style="font-size:13px;color:var(--muted);margin-top:4px;"><?= htmlspecialchars($repUnidad['descripcion']??'') ?></div>
          </div>
          <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <span style="background:rgba(0,230,118,0.12);border:1px solid rgba(0,230,118,0.3);border-radius:20px;padding:5px 14px;font-size:12px;font-weight:800;color:var(--green);">📚 <?= $totalLecU ?> lecciones</span>
            <span style="background:rgba(255,215,64,0.12);border:1px solid rgba(255,215,64,0.3);border-radius:20px;padding:5px 14px;font-size:12px;font-weight:800;color:var(--yellow);">⭐ <?= number_format($xpMaxTotal) ?> XP máx</span>
          </div>
        </div>

        <!-- Barra búsqueda + contador -->
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;flex-wrap:wrap;">
          <input oninput="filtrarTablaU()" id="fu-alumno" placeholder="🔍 Alumno..."
            style="flex:1;min-width:140px;padding:8px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
          <select onchange="filtrarTablaU()" id="fu-curso"
            style="flex:1;min-width:150px;padding:8px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
            <option value="">Todos los cursos</option>
            <?php foreach($cursos as $c): ?>
            <option value="<?= htmlspecialchars($c['nombre'], ENT_QUOTES) ?>"><?= htmlspecialchars($c['nombre']) ?></option>
            <?php endforeach; ?>
          </select>
          <div style="font-size:12px;color:var(--muted);white-space:nowrap;padding:0 4px;">
            <?= count($repAlumnosU) ?> alumnos · <span id="fu-sel-count">0</span> sel · Ver <span id="fu-visible-count"><?= count($repAlumnosU) ?></span>
          </div>
        </div>

        <!-- Tabla -->
        <div class="table-wrap"><table id="tabla-unidad">
          <thead>
            <tr>
              <th style="width:36px;">
                <input type="checkbox" id="fu-check-all" onchange="fuSelAll(this.checked)"
                  style="width:16px;height:16px;accent-color:var(--green);cursor:pointer;">
              </th>
              <th onclick="sortTablaU(0)" style="cursor:pointer;user-select:none;">Alumno <span class="sort-icon-u">↕</span></th>
              <th onclick="sortTablaU(1)" style="cursor:pointer;user-select:none;">Curso <span class="sort-icon-u">↕</span></th>
              <th onclick="sortTablaU(2)" style="cursor:pointer;user-select:none;">XP / Máx <span class="sort-icon-u">↕</span></th>
              <th onclick="sortTablaU(3)" style="cursor:pointer;user-select:none;">% <span class="sort-icon-u">↕</span></th>
              <th onclick="sortTablaU(4)" style="cursor:pointer;user-select:none;">Lecciones <span class="sort-icon-u">↕</span></th>
              <th onclick="sortTablaU(5)" style="cursor:pointer;user-select:none;">Estado <span class="sort-icon-u">↕</span></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach($repAlumnosU as $a):
            $pct      = $xpMaxTotal > 0 ? min(100, round(($a['xp_ganado']/$xpMaxTotal)*100)) : 0;
            $av       = $avatares[$a['avatar']] ?? '🦊';
            $completa = ($a['lecs_completadas'] >= $totalLecU) && $totalLecU > 0;
            $iniciada = $a['lecs_hechas'] > 0;
          ?>
          <tr>
            <td><input type="checkbox" class="fu-check" data-id="<?= $a['id'] ?>" onchange="fuUpdateCount()"
              style="width:16px;height:16px;accent-color:var(--green);cursor:pointer;"></td>
            <td>
              <span onclick="verDetalleAlumno(<?= $a['id'] ?>)" style="cursor:pointer;">
                <?= $av ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars(($a['apellido'] ?? '') ? ($a['apellido'] . ', ' . ($a['nombre_pila'] ?? '')) : ($a['nombre'] ?? '')) ?></strong>
              </span>
            </td>
            <td><span class="badge curso"><?= htmlspecialchars($a['curso']??'—') ?></span></td>
            <td>
              <span style="color:var(--yellow);font-weight:800;"><?= number_format($a['xp_ganado']) ?></span>
              <span style="color:var(--muted);font-size:12px;"> / <?= number_format($xpMaxTotal) ?></span>
            </td>
            <td><span style="font-weight:800;color:<?= $pct>=90?'var(--green)':($pct>=60?'var(--yellow)':'var(--pink)') ?>"><?= $pct ?>%</span></td>
            <td style="text-align:center;">
              <span style="font-weight:800;"><?= $a['lecs_completadas'] ?></span>
              <span style="color:var(--muted);font-size:12px;"> / <?= $totalLecU ?></span>
            </td>
            <td>
              <?php if($completa): ?>
              <span style="background:rgba(0,230,118,0.12);border:1px solid rgba(0,230,118,0.3);border-radius:20px;padding:3px 10px;font-size:12px;font-weight:800;color:var(--green);">✅ Completa</span>
              <?php elseif($iniciada): ?>
              <span style="background:rgba(255,215,64,0.12);border:1px solid rgba(255,215,64,0.3);border-radius:20px;padding:3px 10px;font-size:12px;font-weight:800;color:var(--yellow);">⏳ En curso</span>
              <?php else: ?>
              <span style="background:rgba(255,255,255,0.05);border:1px solid var(--border);border-radius:20px;padding:3px 10px;font-size:12px;font-weight:800;color:var(--muted);">— Sin iniciar</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php endif; ?>
      </div>



      <!-- ── TAB LECCIONES ── -->
      <div id="rpanel-lecciones" style="display:none;">
        <?php
        $repCursoL = intval($_GET['rep_curso_l'] ?? 0);
        $repUnidadL = intval($_GET['rep_unidad_l'] ?? 0);
        $repLeccionesRaw = $_GET['rep_lecciones'] ?? [];
        if (!is_array($repLeccionesRaw)) $repLeccionesRaw = [$repLeccionesRaw];
        $repLeccionesSel = array_values(array_unique(array_filter(array_map('intval', $repLeccionesRaw))));
        $unidadesCursoL = [];
        $leccionesCursoL = [];
        $alumnosCursoL = [];
        $progresoLeccionesL = [];

        if ($repCursoL) {
            $qUnitsL = $pdo->prepare("
                SELECT DISTINCT u.id, u.titulo, u.icono, u.orden, t.titulo AS tema_titulo, t.icono AS tema_icono
                FROM eq_curso_lecciones cl
                JOIN eq_lecciones l ON l.id = cl.leccion_id AND l.activa = 1
                LEFT JOIN eq_leccion_unidades lu ON lu.leccion_id = l.id
                JOIN eq_unidades u ON u.id = COALESCE(lu.unidad_id, l.unidad_id)
                LEFT JOIN eq_temas t ON t.id = u.tema_id
                WHERE cl.curso_id = ? AND cl.activa = 1
                ORDER BY COALESCE(t.orden, 9999), u.orden, u.titulo
            ");
            $qUnitsL->execute([$repCursoL]);
            $unidadesCursoL = $qUnitsL->fetchAll();

            $paramsL = [$repCursoL];
            $whereUnidadL = '';
            if ($repUnidadL) {
                $whereUnidadL = "AND (lu.unidad_id = ? OR l.unidad_id = ?)";
                $paramsL[] = $repUnidadL;
                $paramsL[] = $repUnidadL;
            }
            $qLecs = $pdo->prepare("
                SELECT l.id, l.titulo, l.icono, l.xp_max, l.pct_aprobacion, l.orden,
                       GROUP_CONCAT(DISTINCT CONCAT(COALESCE(ur.icono, ul.icono), ' ', COALESCE(ur.titulo, ul.titulo)) ORDER BY COALESCE(ur.orden, ul.orden) SEPARATOR ' · ') AS unidades_nombre
                FROM eq_curso_lecciones cl
                JOIN eq_lecciones l ON l.id = cl.leccion_id AND l.activa = 1
                LEFT JOIN eq_leccion_unidades lu ON lu.leccion_id = l.id
                LEFT JOIN eq_unidades ur ON ur.id = lu.unidad_id
                LEFT JOIN eq_unidades ul ON ul.id = l.unidad_id
                WHERE cl.curso_id = ? AND cl.activa = 1 $whereUnidadL
                GROUP BY l.id
                ORDER BY COALESCE(MIN(ur.orden), MIN(ul.orden), 9999), l.orden, l.titulo
            ");
            $qLecs->execute($paramsL);
            $leccionesCursoL = $qLecs->fetchAll();
            $idsDisponiblesL = array_map('intval', array_column($leccionesCursoL, 'id'));
            $repLeccionesSel = array_values(array_intersect($repLeccionesSel, $idsDisponiblesL));

            if (!empty($repLeccionesSel)) {
                $qAl = $pdo->prepare("
                    SELECT id, nombre, apellido, nombre_pila, avatar
                    FROM eq_alumnos
                    WHERE curso_id = ? AND aprobado = 1
                    ORDER BY apellido, nombre_pila, nombre
                ");
                $qAl->execute([$repCursoL]);
                $alumnosCursoL = $qAl->fetchAll();

                $inL = implode(',', array_fill(0, count($repLeccionesSel), '?'));
                $qProg = $pdo->prepare("
                    SELECT p.alumno_id, p.leccion_id, LEAST(p.pts, l.xp_max) AS pts,
                           LEAST(p.xp_ganado, l.xp_max) AS xp_ganado,
                           p.completado, p.intentos, p.fecha, l.xp_max, l.pct_aprobacion
                    FROM eq_progreso p
                    JOIN eq_lecciones l ON l.id = p.leccion_id
                    JOIN eq_alumnos a ON a.id = p.alumno_id
                    WHERE a.curso_id = ? AND p.leccion_id IN ($inL)
                ");
                $qProg->execute(array_merge([$repCursoL], $repLeccionesSel));
                foreach ($qProg->fetchAll() as $row) {
                    $progresoLeccionesL[(int)$row['alumno_id']][(int)$row['leccion_id']] = $row;
                }
            }
        }
        $leccionesIndexL = [];
        foreach ($leccionesCursoL as $lecL) {
            $leccionesIndexL[(int)$lecL['id']] = $lecL;
        }
        ?>

        <div style="background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:14px;padding:16px 20px;margin-bottom:20px;">
          <div style="font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px;">Filtrar lecciones</div>
          <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <select onchange="location.href='?sec=reportes&rep_tab=lecciones&rep_curso_l='+this.value"
              style="min-width:240px;padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
              <option value="0">— Seleccioná un curso —</option>
              <?php foreach($cursos as $c): ?>
              <option value="<?= $c['id'] ?>" <?= $c['id']==$repCursoL?'selected':'' ?>><?= htmlspecialchars($c['nombre']) ?></option>
              <?php endforeach; ?>
            </select>

            <?php if($repCursoL): ?>
            <select onchange="location.href='?sec=reportes&rep_tab=lecciones&rep_curso_l=<?= $repCursoL ?>&rep_unidad_l='+this.value"
              style="min-width:240px;padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:'Nunito',sans-serif;font-size:13px;">
              <option value="0">Todas las unidades del curso</option>
              <?php foreach($unidadesCursoL as $u): ?>
              <option value="<?= $u['id'] ?>" <?= $u['id']==$repUnidadL?'selected':'' ?>>
                <?= $u['icono'] ?> <?= htmlspecialchars($u['titulo']) ?>
              </option>
              <?php endforeach; ?>
            </select>
            <?php endif; ?>
          </div>
        </div>

        <?php if(!$repCursoL): ?>
        <div style="text-align:center;padding:48px;color:var(--muted);">
          <div style="font-size:48px;margin-bottom:12px;">📚</div>
          <div style="font-size:15px;font-weight:700;">Seleccioná un curso para ver sus lecciones por unidad</div>
        </div>
        <?php else: ?>
        <form method="GET" id="form-rep-lecciones">
          <input type="hidden" name="sec" value="reportes">
          <input type="hidden" name="rep_tab" value="lecciones">
          <input type="hidden" name="rep_curso_l" value="<?= $repCursoL ?>">
          <input type="hidden" name="rep_unidad_l" value="<?= $repUnidadL ?>">

          <div class="form-card" style="margin-bottom:18px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
              <div>
                <h3 style="margin:0;">Lecciones del curso</h3>
                <p style="color:var(--muted);font-size:12px;margin-top:4px;"><?= count($leccionesCursoL) ?> lección(es) disponibles · <span id="rl-sel-count"><?= count($repLeccionesSel) ?></span> seleccionada(s)</p>
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="button" class="btn secondary" onclick="rlSelAll(true)" style="padding:8px 13px;font-size:12px;">Seleccionar todas</button>
                <button type="button" class="btn secondary" onclick="rlSelAll(false)" style="padding:8px 13px;font-size:12px;">Deseleccionar</button>
                <button class="btn primary" type="submit" style="padding:8px 16px;font-size:12px;">🔎 Verificar seleccionadas</button>
              </div>
            </div>
            <div class="table-wrap"><table>
              <thead><tr><th style="width:42px;"></th><th>Lección</th><th>Unidad</th><th>XP</th><th>Mínimo</th></tr></thead>
              <tbody>
              <?php foreach($leccionesCursoL as $lecL):
                $lidL = (int)$lecL['id'];
                $minL = (int)ceil(((int)($lecL['pct_aprobacion'] ?? 90) / 100) * (int)$lecL['xp_max']);
              ?>
              <tr>
                <td><input type="checkbox" class="rl-check" name="rep_lecciones[]" value="<?= $lidL ?>" <?= in_array($lidL, $repLeccionesSel, true)?'checked':'' ?> onchange="rlUpdateCount()" style="width:17px;height:17px;accent-color:var(--green);"></td>
                <td><strong><?= htmlspecialchars($lecL['icono'] ?? '📘') ?> <?= htmlspecialchars($lecL['titulo']) ?></strong></td>
                <td style="font-size:12px;color:var(--muted);"><?= htmlspecialchars($lecL['unidades_nombre'] ?: 'Sin unidad') ?></td>
                <td style="font-weight:900;color:var(--yellow);"><?= (int)$lecL['xp_max'] ?></td>
                <td style="font-size:12px;"><?= $minL ?> pts · <?= (int)($lecL['pct_aprobacion'] ?? 90) ?>%</td>
              </tr>
              <?php endforeach; ?>
              <?php if(empty($leccionesCursoL)): ?>
              <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:28px;">No hay lecciones asignadas con estos filtros.</td></tr>
              <?php endif; ?>
              </tbody>
            </table></div>
          </div>
        </form>

        <?php if(!empty($repLeccionesSel)): ?>
        <div class="form-card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px;">
            <div>
              <h3 style="margin:0;">Verificación por alumno</h3>
              <p style="color:var(--muted);font-size:12px;margin-top:4px;"><?= count($alumnosCursoL) ?> alumno(s) · <?= count($repLeccionesSel) ?> lección(es)</p>
            </div>
            <input id="rl-f-alumno" oninput="rlFiltrarAlumnos()" placeholder="🔍 Alumno..."
              style="min-width:220px;padding:8px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
          </div>
          <div class="table-wrap"><table id="tabla-rep-lecciones" style="border-collapse:separate;border-spacing:0;">
            <thead>
              <tr>
                <th style="position:sticky;left:0;z-index:5;background:#111827;min-width:220px;box-shadow:8px 0 14px rgba(0,0,0,.22);">Alumno</th>
                <?php foreach($repLeccionesSel as $lidL):
                  $lecL = $leccionesIndexL[$lidL] ?? null;
                  if (!$lecL) continue;
                ?>
                <th style="min-width:150px;"><?= htmlspecialchars($lecL['icono'] ?? '📘') ?> <?= htmlspecialchars($lecL['titulo']) ?></th>
                <?php endforeach; ?>
                <th>Resumen</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach($alumnosCursoL as $alL):
              $okCountL = 0;
              $workedCountL = 0;
            ?>
            <tr>
              <td style="position:sticky;left:0;z-index:3;background:#111827;min-width:220px;box-shadow:8px 0 14px rgba(0,0,0,.2);">
                <span onclick="verDetalleAlumno(<?= $alL['id'] ?>)" style="cursor:pointer;">
                  <?= $avatares[$alL['avatar']]??'🦊' ?>
                  <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars(($alL['apellido'] ?? '') ? ($alL['apellido'] . ', ' . ($alL['nombre_pila'] ?? '')) : ($alL['nombre'] ?? '')) ?></strong>
                </span>
              </td>
              <?php foreach($repLeccionesSel as $lidL):
                $lecL = $leccionesIndexL[$lidL] ?? null;
                if (!$lecL) continue;
                $progL = $progresoLeccionesL[(int)$alL['id']][$lidL] ?? null;
                $xpMaxL = max(1, (int)$lecL['xp_max']);
                $pctMinL = ((int)($lecL['pct_aprobacion'] ?? 90)) / 100;
                $ptsL = $progL ? (int)$progL['pts'] : 0;
                $pctL = $progL ? min(100, round(($ptsL / $xpMaxL) * 100)) : 0;
                $approvedL = $progL && !empty($progL['completado']) && ($ptsL / $xpMaxL) >= $pctMinL;
                if ($progL) $workedCountL++;
                if ($approvedL) $okCountL++;
              ?>
              <td>
                <?php if($approvedL): ?>
                <span class="badge on">✅ <?= $ptsL ?>/<?= $xpMaxL ?></span>
                <?php elseif($progL): ?>
                <span class="badge off">⏳ <?= $ptsL ?>/<?= $xpMaxL ?> · <?= $pctL ?>%</span>
                <?php else: ?>
                <span style="color:var(--muted);font-size:12px;">— Sin iniciar</span>
                <?php endif; ?>
              </td>
              <?php endforeach; ?>
              <td style="font-weight:900;color:<?= $okCountL===count($repLeccionesSel)?'var(--green)':($workedCountL?'var(--yellow)':'var(--muted)') ?>;">
                <?= $okCountL ?>/<?= count($repLeccionesSel) ?> aprobadas
              </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
      </div>



      <!-- ── TAB TRABAJO DEL DÍA ── -->
      <div id="rpanel-diario2" style="display:none;">
        <?php
        $repFechaD  = $_GET['rep_fecha_d'] ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $repFechaD)) $repFechaD = date('Y-m-d');
        $repCursoD  = intval($_GET['rep_curso_d'] ?? 0);

        // Todos los alumnos con su actividad en la fecha seleccionada
        // y comparación con su último día anterior de actividad
        $sqlCursoD = $repCursoD ? "AND a.curso_id = $repCursoD" : "";

        $alumnosDia = $pdo->query("
            SELECT
                a.id, a.nombre, a.apellido, a.nombre_pila, a.avatar, a.nivel, a.racha,
                c.nombre AS curso,
                -- Actividad en la fecha seleccionada
                COALESCE((
                    SELECT SUM(LEAST(p.xp_ganado, l.xp_max))
                    FROM eq_progreso p
                    JOIN eq_lecciones l ON l.id=p.leccion_id
                    WHERE p.alumno_id = a.id AND DATE(p.fecha) = '$repFechaD'
                ),0) AS xp_hoy,
                COALESCE((
                    SELECT COUNT(*)
                    FROM eq_progreso p
                    WHERE p.alumno_id = a.id AND DATE(p.fecha) = '$repFechaD'
                ),0) AS lecs_hoy,
                -- Último día anterior con actividad
                (
                    SELECT DATE(p.fecha)
                    FROM eq_progreso p
                    WHERE p.alumno_id = a.id AND DATE(p.fecha) < '$repFechaD'
                    ORDER BY p.fecha DESC LIMIT 1
                ) AS ultimo_dia,
                -- XP en ese último día anterior
                COALESCE((
                    SELECT SUM(LEAST(p2.xp_ganado, l2.xp_max))
                    FROM eq_progreso p2
                    JOIN eq_lecciones l2 ON l2.id=p2.leccion_id
                    WHERE p2.alumno_id = a.id
                      AND DATE(p2.fecha) = (
                          SELECT DATE(p3.fecha)
                          FROM eq_progreso p3
                          WHERE p3.alumno_id = a.id AND DATE(p3.fecha) < '$repFechaD'
                          ORDER BY p3.fecha DESC LIMIT 1
                      )
                ),0) AS xp_dia_ant

            FROM eq_alumnos a
            LEFT JOIN eq_cursos c ON c.id = a.curso_id
            WHERE a.aprobado = 1 $sqlCursoD
            ORDER BY xp_hoy DESC, a.nombre ASC
        ")->fetchAll();
        ?>

        <!-- Filtros -->
        <div style="background:rgba(255,255,255,0.04);border:1px solid var(--border);border-radius:14px;padding:16px 20px;margin-bottom:20px;">
          <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
            <div>
              <label style="font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px;">Fecha</label>
              <div style="display:flex;gap:8px;align-items:center;">
                <input type="date" id="d2-fecha" value="<?= $repFechaD ?>"
                  style="padding:9px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
                <button onclick="aplicarFechaD()" class="btn primary" style="padding:9px 14px;font-size:13px;">Ver</button>
                <button onclick="fechaDHoy()" class="btn secondary" style="padding:9px 12px;font-size:12px;">Hoy</button>
                <button onclick="fechaDAnterior(-1)" class="btn secondary" style="padding:9px 10px;font-size:13px;">◀</button>
                <button onclick="fechaDAnterior(1)" class="btn secondary" style="padding:9px 10px;font-size:13px;">▶</button>
              </div>
            </div>
            <div>
              <label style="font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px;">Curso</label>
              <select onchange="location.href='?sec=reportes&rep_tab=diario2&rep_fecha_d=<?= $repFechaD ?>&rep_curso_d='+this.value"
                style="padding:9px 14px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
                <option value="0">Todos los cursos</option>
                <?php foreach($cursos as $c): ?>
                <option value="<?= $c['id'] ?>" <?= $c['id']==$repCursoD?'selected':'' ?>><?= htmlspecialchars($c['nombre']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div style="font-size:13px;color:var(--muted);padding-bottom:2px;">
              <?php
                $trabajaronHoy = count(array_filter($alumnosDia, fn($a) => $a['xp_hoy'] > 0));
                $sinActividad  = count($alumnosDia) - $trabajaronHoy;
              ?>
              <span style="color:var(--green);font-weight:800;"><?= $trabajaronHoy ?></span> trabajaron ·
              <span style="color:var(--muted);"><?= $sinActividad ?> sin actividad</span>
            </div>
          </div>
        </div>

        <!-- Búsqueda -->
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:10px;flex-wrap:wrap;">
          <input oninput="filtrarTablaD2()" id="fd2-alumno" placeholder="🔍 Alumno..."
            style="flex:1;min-width:140px;padding:8px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
          <select onchange="filtrarTablaD2()" id="fd2-curso"
            style="flex:1;min-width:150px;padding:8px 12px;background:rgba(255,255,255,0.06);border:1px solid var(--border);border-radius:10px;color:var(--text);font-family:inherit;font-size:13px;">
            <option value="">Todos los cursos</option>
            <?php foreach($cursos as $c): ?>
            <option value="<?= htmlspecialchars($c['nombre'], ENT_QUOTES) ?>"><?= htmlspecialchars($c['nombre']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Tabla -->
        <div class="table-wrap"><table id="tabla-diario2">
          <thead><tr>
            <th onclick="sortTablaD2(0)" style="cursor:pointer;user-select:none;">Alumno <span class="si-d2">↕</span></th>
            <th onclick="sortTablaD2(1)" style="cursor:pointer;user-select:none;">Curso <span class="si-d2">↕</span></th>
            <th onclick="sortTablaD2(2)" style="cursor:pointer;user-select:none;">XP hoy <span class="si-d2">↕</span></th>
            <th onclick="sortTablaD2(3)" style="cursor:pointer;user-select:none;">Lecciones hoy <span class="si-d2">↕</span></th>
            <th onclick="sortTablaD2(4)" style="cursor:pointer;user-select:none;">Vs día anterior <span class="si-d2">↕</span></th>

          </tr></thead>
          <tbody>
          <?php foreach($alumnosDia as $a):
            $av      = $avatares[$a['avatar']] ?? '🦊';
            $xpHoy   = (int)$a['xp_hoy'];
            $xpAnt   = (int)$a['xp_dia_ant'];
            $diff    = $xpHoy - $xpAnt;
            $trabajoHoy = $xpHoy > 0;

            // Tendencia
            if (!$trabajoHoy && !$xpAnt) {
                $tend = '<span style="color:var(--muted);">—</span>';
                $tendVal = 0;
            } elseif (!$trabajoHoy) {
                $tend = '<span style="color:var(--pink);">▼ No trabajó</span>';
                $tendVal = -1;
            } elseif ($xpAnt === 0) {
                $tend = '<span style="color:var(--green);">★ Primera vez</span>';
                $tendVal = 1;
            } elseif ($diff > 0) {
                $tend = '<span style="color:var(--green);">▲ +'.number_format($diff).' XP</span>';
                $tendVal = $diff;
            } elseif ($diff < 0) {
                $tend = '<span style="color:var(--pink);">▼ '.number_format($diff).' XP</span>';
                $tendVal = $diff;
            } else {
                $tend = '<span style="color:var(--muted);">= Igual ('.number_format($xpAnt).' XP)</span>';
                $tendVal = 0;
            }


          ?>
          <tr style="<?= $trabajoHoy ? '' : 'opacity:0.6;' ?>">
            <td>
              <span onclick="verDetalleAlumno(<?= $a['id'] ?>)" style="cursor:pointer;">
                <?= $av ?> <strong style="border-bottom:1px dashed rgba(255,255,255,0.3);"><?= htmlspecialchars(($a['apellido'] ?? '') ? ($a['apellido'] . ', ' . ($a['nombre_pila'] ?? '')) : ($a['nombre'] ?? '')) ?></strong>
              </span>
            </td>
            <td><span class="badge curso"><?= htmlspecialchars($a['curso']??'—') ?></span></td>
            <td>
              <?php if($trabajoHoy): ?>
              <span style="color:var(--yellow);font-weight:800;">⭐ <?= number_format($xpHoy) ?></span>
              <?php else: ?>
              <span style="color:var(--muted);">—</span>
              <?php endif; ?>
            </td>
            <td style="text-align:center;">
              <?= $a['lecs_hoy'] > 0 ? '<span style="font-weight:800;">'.$a['lecs_hoy'].'</span>' : '<span style="color:var(--muted);">—</span>' ?>
            </td>
            <td data-val="<?= $tendVal ?>"><?= $tend ?></td>

          </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>



    </div>

    <?php require __DIR__ . '/views/sections/plagio.php'; ?>
    <?php require __DIR__ . '/views/sections/desbloqueos.php'; ?>

  </div><!-- .content -->
</div><!-- .layout -->

<div class="preview-overlay" id="preview-overlay">
  <div class="preview-bar">
    <span>👁️ Vista previa</span>
    <button onclick="closePreview()">✕ Cerrar (Esc)</button>
  </div>
  <iframe id="preview-frame" title="Vista previa" sandbox="allow-scripts allow-forms"></iframe>
</div>
<iframe id="html-test-frame" class="test-frame" title="Test HTML" sandbox="allow-scripts"></iframe>

<!-- MODAL DETALLE ALUMNO -->
<div id="modal-alumno" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.75);z-index:500;
  overflow-y:auto;padding:20px;" onclick="if(event.target===this)cerrarDetalleAlumno()">
  <div style="max-width:800px;margin:0 auto;background:#0f172a;border:1px solid rgba(255,255,255,0.15);
    border-radius:20px;overflow:hidden;">

    <!-- Header -->
    <div style="padding:24px 28px;border-bottom:1px solid rgba(255,255,255,0.08);display:flex;align-items:center;gap:16px;">
      <div id="da-avatar" style="font-size:40px;"></div>
      <div style="flex:1;">
        <div id="da-nombre" style="font-size:20px;font-weight:900;color:#f1f5f9;"></div>
        <div id="da-sub" style="font-size:13px;color:#64748b;margin-top:4px;"></div>
      </div>
      <a id="da-edit-link" href="?sec=alumnos" class="btn edit" style="padding:8px 14px;font-size:13px;text-decoration:none;">✏️ Editar datos</a>
      <button onclick="cerrarDetalleAlumno()" style="background:rgba(255,255,255,0.06);border:1px solid rgba(255,255,255,0.1);
        border-radius:10px;padding:8px 14px;color:#94a3b8;cursor:pointer;font-family:inherit;font-size:13px;">✕ Cerrar</button>
    </div>

    <!-- Stats rápidas -->
    <div id="da-stats" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:12px;padding:20px 28px;border-bottom:1px solid rgba(255,255,255,0.08);"></div>

    <!-- Tabs internas -->
    <div style="display:flex;gap:4px;padding:12px 28px;border-bottom:1px solid rgba(255,255,255,0.08);">
      <button class="da-tab active" id="dat-progreso" onclick="switchDaTab('progreso')">📚 Progreso</button>
      <button class="da-tab" id="dat-actividad" onclick="switchDaTab('actividad')">📅 Actividad</button>
      <button class="da-tab" id="dat-logros" onclick="switchDaTab('logros')">🏅 Logros</button>
      <button class="da-tab" id="dat-pendientes" onclick="switchDaTab('pendientes')">⏳ Solicitudes</button>
    </div>

    <!-- Contenido tabs -->
    <div style="padding:20px 28px;max-height:420px;overflow-y:auto;">
      <div id="dap-progreso"></div>
      <div id="dap-actividad" style="display:none;"></div>
      <div id="dap-logros" style="display:none;"></div>
      <div id="dap-pendientes" style="display:none;"></div>
    </div>
  </div>
</div>

<script>
function openAdminProfile() {
  document.getElementById('admin-profile-modal')?.classList.add('show');
}

function closeAdminProfile() {
  document.getElementById('admin-profile-modal')?.classList.remove('show');
}

function openExportStudentsModal() {
  document.getElementById('export-students-modal')?.classList.add('show');
  updateStudentExportCount();
}

function closeExportStudentsModal() {
  document.getElementById('export-students-modal')?.classList.remove('show');
}

function updateStudentExportCount() {
  const checks = [...document.querySelectorAll('.export-course-check')];
  const selected = checks.filter(check => check.checked).length;
  const label = document.getElementById('export-students-count');
  if (label) label.textContent = selected + (selected === 1 ? ' curso seleccionado' : ' cursos seleccionados');
  const error = document.getElementById('export-students-error');
  if (error && selected > 0) error.style.display = 'none';
}

function toggleAllExportCourses() {
  const checks = [...document.querySelectorAll('.export-course-check')];
  const selectAll = checks.some(check => !check.checked);
  checks.forEach(check => { check.checked = selectAll; });
  updateStudentExportCount();
}

function validateStudentExport() {
  const valid = document.querySelectorAll('.export-course-check:checked').length > 0;
  const error = document.getElementById('export-students-error');
  if (error) error.style.display = valid ? 'none' : 'block';
  if (valid) window.setTimeout(closeExportStudentsModal, 0);
  return valid;
}

function toggleNuevoLogro() {
  const form = document.getElementById('nuevo-logro-form');
  const btn  = document.getElementById('btn-nuevo-logro');
  if (!form || !btn) return;
  const visible = form.style.display !== 'none';
  form.style.display = visible ? 'none' : '';
  btn.style.display = visible ? '' : 'none';
}

function selectAdminAvatar(id, btn) {
  document.getElementById('admin-avatar-input').value = id;
  const custom = document.getElementById('admin-avatar-custom');
  if (custom) custom.value = '';
  document.getElementById('admin-profile-icon').textContent = btn.textContent;
  document.querySelectorAll('.avatar-option').forEach(b => b.classList.remove('selected'));
  btn.classList.add('selected');
}

function selectAdminCustomAvatar(input) {
  const value = input.value.trim();
  if (value) {
    document.getElementById('admin-profile-icon').textContent = value;
    document.querySelectorAll('.avatar-option').forEach(b => b.classList.remove('selected'));
  }
}

document.addEventListener('keydown', (event) => {
  if (event.key === 'Escape') {
    closeAdminProfile();
    closeExportStudentsModal();
  }
});

// Detalle alumno
const avataresDa = ['','🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];

async function verDetalleAlumno(id) {
  document.getElementById('modal-alumno').style.display = 'block';
  document.getElementById('da-stats').innerHTML = '<div style="color:#64748b;font-size:13px;">Cargando...</div>';
  ['progreso','actividad','logros','pendientes'].forEach(t => document.getElementById('dap-'+t).innerHTML = '');

  const res  = await fetch('alumno_detalle.php?id=' + id);
  const data = await res.json();
  const a    = data.alumno;
  const av   = a.avatar_custom || avataresDa[a.avatar] || '🦊';

  // Header
  document.getElementById('da-avatar').textContent = av;
  document.getElementById('da-nombre').textContent = a.nombre;
  document.getElementById('da-sub').innerHTML =
    `${escapeHtml(a.curso_nombre||'Sin curso')} · ${escapeHtml(a.email||'')} · Nv ${Number(a.nivel)||1} · ⭐ ${Number(a.xp).toLocaleString()} XP`;
  document.getElementById('da-edit-link').href = '?sec=alumnos&editar_alumno=' + encodeURIComponent(a.id);

  // Stats
  const s = data.stats;
  document.getElementById('da-stats').innerHTML = [
    ['⭐', Number(a.xp).toLocaleString(), 'XP total', '#ffd740'],
    ['✅', s.completadas, 'Lecciones completadas', '#00e676'],
    ['👁️', s.lecciones_vistas, 'Vistas', '#448aff'],
    ['🔁', s.total_intentos, 'Intentos totales', '#e040fb'],
    ['📅', s.dias_activo, 'Días activo', '#ff6d00'],
    ['🔥', a.racha, 'Racha actual (sem)', '#ff6d00'],
    ['⏳', s.no_intentadas, 'Sin iniciar', '#ff4081'],
    ['🏅', data.logros.length, 'Logros obtenidos', '#ffd740'],
  ].map(([ico,val,lbl,col]) => `
    <div class="da-stat-card">
      <div class="da-stat-val" style="color:${col}">${ico} ${val}</div>
      <div class="da-stat-lbl">${lbl}</div>
    </div>`).join('');

  // Tab progreso
  document.getElementById('dap-progreso').innerHTML = data.progreso.length === 0
    ? '<p style="color:#64748b">Sin actividad registrada.</p>'
    : data.progreso.map(p => {
        const pct = p.xp_max > 0 ? Math.round((p.pts / p.xp_max) * 100) : 0;
        const col = pct >= 90 ? '#00e676' : pct >= 60 ? '#ffd740' : '#ff4081';
        const seg = p.segundos > 0 ? `${Math.floor(p.segundos/60)}m ${p.segundos%60}s` : '—';
        const fecha = p.fecha ? p.fecha.substring(0,10) : '—';
        return `<div class="da-row">
          <div style="font-size:20px;">${p.icono}</div>
          <div style="flex:1;min-width:0;">
            <div style="font-weight:800;font-size:13px;">${p.titulo}</div>
            <div style="font-size:11px;color:#64748b;">${p.unidad||''} · ${fecha} · ⏱️ ${seg} · ${p.intentos} intento(s)</div>
            <div class="pct-bar"><div class="pct-fill" style="width:${pct}%;background:${col};"></div></div>
          </div>
          <div style="text-align:right;flex-shrink:0;">
            <div style="font-weight:900;color:${col};">${pct}%</div>
            <div style="font-size:11px;color:#64748b;">${p.pts}/${p.xp_max} pts</div>
            ${p.completado ? '<span class="da-pill" style="background:rgba(0,230,118,0.15);color:#00e676;">✅</span>' : '<span class="da-pill" style="background:rgba(255,64,129,0.15);color:#ff4081;">⏳</span>'}
          </div>
        </div>`;
      }).join('');

  // Tab actividad
  document.getElementById('dap-actividad').innerHTML = data.actividad.length === 0
    ? '<p style="color:#64748b">Sin actividad registrada.</p>'
    : `<table style="width:100%;font-size:13px;border-collapse:collapse;">
        <thead><tr style="color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:.5px;">
          <th style="text-align:left;padding:6px 0;">Día</th>
          <th style="text-align:center;">Acciones</th>
          <th style="text-align:center;">Puntos</th>
          <th style="text-align:center;">XP</th>
        </tr></thead>
        <tbody>${data.actividad.map(d => `
          <tr style="border-top:1px solid rgba(255,255,255,0.06);">
            <td style="padding:8px 0;font-weight:800;">${d.dia}</td>
            <td style="text-align:center;color:#448aff;">${d.acciones}</td>
            <td style="text-align:center;color:#ffd740;">${d.pts_dia}</td>
            <td style="text-align:center;color:#00e676;">+${d.xp_dia}</td>
          </tr>`).join('')}
        </tbody>
      </table>`;

  // Tab logros
  document.getElementById('dap-logros').innerHTML = data.logros.length === 0
    ? '<p style="color:#64748b">Sin logros obtenidos aún.</p>'
    : data.logros.map(l => `
        <div class="da-row">
          <div style="font-size:26px;">${l.icono}</div>
          <div style="flex:1;">
            <div style="font-weight:800;font-size:13px;">${l.nombre}</div>
            <div style="font-size:11px;color:#64748b;">${l.descripcion||''} · Obtenido: ${(l.fecha||'').substring(0,10)}</div>
          </div>
          <span class="da-pill" style="background:rgba(255,215,64,0.15);color:#ffd740;">+${l.xp_bonus} XP</span>
        </div>`).join('');

  // Tab pendientes
  document.getElementById('dap-pendientes').innerHTML = data.no_intentadas.length === 0
    ? '<p style="color:#64748b">¡Completó todas las lecciones disponibles!</p>'
    : data.no_intentadas.map(l => `
        <div class="da-row">
          <div style="font-size:20px;">${l.icono}</div>
          <div style="flex:1;">
            <div style="font-weight:800;font-size:13px;">${l.titulo}</div>
            <div style="font-size:11px;color:#64748b;">${l.unidad}</div>
          </div>
          <span class="da-pill" style="background:rgba(255,64,129,0.12);color:#ff4081;">Sin iniciar</span>
        </div>`).join('');

  switchDaTab('progreso');
}

function cerrarDetalleAlumno() {
  document.getElementById('modal-alumno').style.display = 'none';
}

function switchDaTab(tab) {
  ['progreso','actividad','logros','pendientes'].forEach(t => {
    document.getElementById('dap-'+t).style.display = t === tab ? '' : 'none';
    document.getElementById('dat-'+t).classList.toggle('active', t === tab);
  });
}
</script>

<script>
// Sección activa
const rawSecParam = new URLSearchParams(location.search).get('sec') || 'dashboard';
const secParam = rawSecParam === 'profesores' ? 'alumnos' : rawSecParam;
<?php if($leccionEditar): ?>activateSection('lecciones');
<?php elseif($cursoAsignarData): ?>activateSection('cursos');
<?php elseif(isset($cursoAsignarTemas) && $cursoAsignarTemas): ?>activateSection('cursos');
<?php elseif($alumnoEditar): ?>activateSection('alumnos');
<?php elseif($logroEditar): ?>activateSection('logros');
<?php elseif($unidadEditar): ?>activateSection('unidades');
<?php else: ?>activateSection(secParam);<?php endif; ?>

function activateSection(id) {
  document.querySelectorAll('.section').forEach(s => s.classList.remove('active'));
  document.querySelectorAll('.slink').forEach(s => s.classList.remove('active'));
  document.getElementById('sec-' + id)?.classList.add('active');
  if (id === 'alumnos') {
    document.getElementById('sl-alumnos')?.classList.add('active');
  } else {
    document.getElementById('sl-' + id)?.classList.add('active');
  }
}
function showSection(id) {
  activateSection(id);
  // Cerrar modales y overlays abiertos
  document.getElementById('admin-profile-modal')?.classList.remove('show');
  document.getElementById('edit-course-modal')?.classList.remove('show');
  document.getElementById('new-course-modal')?.classList.remove('show');
  document.getElementById('modal-alumno')?.style && (document.getElementById('modal-alumno').style.display = 'none');
  // Resetear sub-paneles de reportes al cambiar de sección
  if (id === 'reportes') {
    const repTab = new URLSearchParams(location.search).get('rep_tab') || 'diario';
    switchRepTab(repTab);
  } else if (id === 'plantillas' && typeof showTemplateList === 'function') {
    showTemplateList();
  } else {
    ['diario','periodo','registro','unidades','diario2'].forEach(t => {
      const el = document.getElementById('rpanel-' + t);
      if (el) el.style.display = 'none';
    });
  }
  const msgEl = document.querySelector('.msg');
  if (msgEl) msgEl.style.display = 'none';
  const url = new URL(location.href);
  url.searchParams.set('sec', id);
  url.searchParams.delete('editar');
  url.searchParams.delete('asignar');
  if (id !== 'alumnos') url.searchParams.delete('editar_alumno');
  url.searchParams.delete('msg');
  url.searchParams.delete('tipo');
  history.replaceState({}, '', url.toString());
}
function switchRepTab(tab) {
  document.querySelectorAll('.rep-tab').forEach(t => t.classList.remove('active'));
  const tabBtn = document.getElementById('rtab-' + tab);
  if (tabBtn) tabBtn.classList.add('active');
  ['diario','periodo','registro','unidades','lecciones','diario2'].forEach(t => {
    const el = document.getElementById('rpanel-' + t);
    if (el) el.style.display = t === tab ? '' : 'none';
  });
  const url = new URL(location.href);
  url.searchParams.set('rep_tab', tab);
  history.replaceState({}, '', url.toString());
}
// Init report sub-tab
if (secParam === 'reportes') {
  const repTab = new URLSearchParams(location.search).get('rep_tab') || 'diario';
  switchRepTab(repTab);
}

// activateSection definida en <head>
// showSection definida en <head>

// Logros — mostrar/ocultar campo valor según condición
const condicionesInfo = <?php echo json_encode(array_map(fn($c)=>['usa_valor'=>$c['usa_valor'],'hint'=>$c['hint']], $condiciones)); ?>;

function updateValorNew() {
  const sel = document.getElementById('new-cond');
  const opt = sel.options[sel.selectedIndex];
  const usa = opt?.dataset?.usa === '1';
  const hint = opt?.dataset?.hint || '';
  document.getElementById('new-valor-wrap').style.display = usa ? '' : 'none';
  document.getElementById('new-hint').textContent = hint;
}

function updateValorEdit() {
  const sel = document.getElementById('edit-cond');
  if (!sel) return;
  const clave = sel.value;
  const info = condicionesInfo[clave];
  const usa = info?.usa_valor ?? true;
  document.getElementById('edit-valor-wrap').style.display = usa ? '' : 'none';
  document.getElementById('edit-hint').textContent = info?.hint || '';
  if (!usa) document.getElementById('edit-valor').value = 0;
}

// Inicializar en edición
document.addEventListener('DOMContentLoaded', () => {
  updateValorEdit();
  // Si hubo error al crear logro, mostrar el formulario automáticamente
  <?php if (!$logroEditar && ($_GET['tipo'] ?? '') === 'warn' && ($_GET['sec'] ?? '') === 'logros'): ?>
  toggleNuevoLogro();
  <?php endif; ?>
});

// Búsqueda alumnos
function filtrarAlumnosPorCurso(cursoId) {
  const url = new URL(location.href);
  url.searchParams.set('sec', 'alumnos');
  url.searchParams.delete('edit');
  url.searchParams.delete('nuevo');
  if (parseInt(cursoId, 10) > 0) url.searchParams.set('curso', cursoId);
  else url.searchParams.delete('curso');
  location.href = url.toString();
}
function filtrarAlumnos() {
  const q = (document.getElementById('buscar-alumno')?.value || '').toLowerCase();
  document.querySelectorAll('#tabla-alumnos tbody tr').forEach(row => {
    row.style.display = row.textContent.toLowerCase().includes(q) ? '' : 'none';
  });
}

let _sortAlumnosCol = -1, _sortAlumnosAsc = true;
function sortAlumnosTabla(col) {
  const table = document.getElementById('tabla-alumnos');
  if (!table) return;
  const tbody = table.querySelector('tbody');
  const rows = Array.from(tbody.querySelectorAll('tr')).filter(row => row.querySelectorAll('td').length > 1);

  if (_sortAlumnosCol === col) _sortAlumnosAsc = !_sortAlumnosAsc;
  else { _sortAlumnosCol = col; _sortAlumnosAsc = true; }

  table.querySelectorAll('.sort-icon-al').forEach((el, i) => {
    el.textContent = i === col ? (_sortAlumnosAsc ? '↑' : '↓') : '↕';
  });

  const getValue = row => {
    const cells = row.querySelectorAll('td');
    if (col === 1) return cells[1]?.querySelector('strong')?.textContent.trim() || cells[1]?.textContent.trim() || '';
    if (col === 10) {
      const value = cells[10]?.textContent.trim() || '';
      const m = value.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
      return m ? `${m[3]}-${m[2]}-${m[1]}` : value;
    }
    return cells[col]?.textContent.trim() || '';
  };

  rows.sort((a, b) => {
    const va = getValue(a);
    const vb = getValue(b);
    const na = parseFloat(va.replace(/[^0-9.-]/g, ''));
    const nb = parseFloat(vb.replace(/[^0-9.-]/g, ''));
    const bothNumeric = va !== '' && vb !== '' && !isNaN(na) && !isNaN(nb);
    const cmp = bothNumeric ? na - nb : va.localeCompare(vb, 'es', {sensitivity:'base'});
    return _sortAlumnosAsc ? cmp : -cmp;
  });

  rows.forEach((row, i) => {
    row.querySelector('td').textContent = i + 1;
    tbody.appendChild(row);
  });
  filtrarAlumnos();
}

// Períodos inline edit
function editPeriodoAdmin(id) {
  document.getElementById('pv-'+id).style.display = 'none';
  document.getElementById('pf-'+id).style.display = 'flex';
}
function cancelEditPeriodoAdmin(id) {
  document.getElementById('pv-'+id).style.display = 'flex';
  document.getElementById('pf-'+id).style.display = 'none';
}

// switchRepTab definida en <head>

// Reporte período — selección
// Filtrar tabla reporte
function filtrarRepTabla() {
  const fAlumno = (document.getElementById('f-alumno')?.value || '').toLowerCase();
  const fCurso  = (document.getElementById('f-curso')?.value  || '').toLowerCase();
  const tbody   = document.querySelector('#rep-tabla tbody');
  if (!tbody) return;
  let visible = 0;
  tbody.querySelectorAll('tr').forEach(row => {
    const cells = row.querySelectorAll('td');
    const alumno = (cells[1]?.textContent || '').toLowerCase();
    const curso  = (cells[2]?.textContent || '').toLowerCase();
    const show   = alumno.includes(fAlumno) && (!fCurso || curso === fCurso);
    row.style.display = show ? '' : 'none';
    if (show) visible++;
  });
  // Actualizar contador
  const cnt = document.getElementById('rep-visible-count');
  if (cnt) cnt.textContent = visible;
}

// Ordenar tabla reporte
let _sortCol = -1, _sortAsc = true;
function sortRepTabla(col) {
  const table = document.getElementById('rep-tabla');
  if (!table) return;
  const tbody = table.querySelector('tbody');
  const rows  = Array.from(tbody.querySelectorAll('tr'));

  if (_sortCol === col) { _sortAsc = !_sortAsc; }
  else { _sortCol = col; _sortAsc = true; }

  // Update sort icons
  table.querySelectorAll('.sort-icon').forEach((el,i) => {
    el.textContent = i === col ? (_sortAsc ? '↑' : '↓') : '↕';
  });

  rows.sort((a, b) => {
    const cells_a = a.querySelectorAll('td');
    const cells_b = b.querySelectorAll('td');
    // Para col=0 (Alumno) leer solo el <strong> para evitar que el emoji afecte el orden
    let ca, cb;
    if (col === 0) {
      ca = cells_a[1]?.querySelector('strong')?.textContent.trim() || cells_a[1]?.textContent.trim() || '';
      cb = cells_b[1]?.querySelector('strong')?.textContent.trim() || cells_b[1]?.textContent.trim() || '';
    } else {
      // +1 porque la col 0 es el checkbox
      ca = cells_a[col + 1]?.textContent.trim() || '';
      cb = cells_b[col + 1]?.textContent.trim() || '';
    }
    const na = parseFloat(ca.replace(/[^0-9.-]/g,''));
    const nb = parseFloat(cb.replace(/[^0-9.-]/g,''));
    let cmp = isNaN(na) || isNaN(nb) ? ca.localeCompare(cb, 'es', {sensitivity:'base'}) : na - nb;
    return _sortAsc ? cmp : -cmp;
  });

  rows.forEach(r => tbody.appendChild(r));
}

function repSelAll(state) {
  document.querySelectorAll('.rep-check').forEach(cb => cb.checked = state);
  repUpdateCount();
}
function repUpdateCount() {
  const n = document.querySelectorAll('.rep-check:checked').length;
  const el = document.getElementById('rep-sel-count');
  if (el) el.textContent = n;
  const all = document.querySelectorAll('.rep-check').length;
  const ca = document.getElementById('rep-check-all');
  if (ca) ca.checked = n === all && all > 0;
}
function aplicarRango() {
  const desde = document.getElementById('rep-desde').value;
  const hasta = document.getElementById('rep-hasta').value;
  if (!desde || !hasta) { alert('Seleccioná fecha de inicio y fin.'); return; }
  const curso = new URLSearchParams(location.search).get('rep_curso') || 0;
  location.href = '?sec=reportes&rep_tab=periodo&rep_desde='+desde+'&rep_hasta='+hasta+'&rep_curso='+curso;
}
// ── Tabla Por Unidades ──
function filtrarTablaU() {
  const fA = (document.getElementById('fu-alumno')?.value||'').toLowerCase();
  const fC = (document.getElementById('fu-curso')?.value||'').toLowerCase();
  const tbody = document.querySelector('#tabla-unidad tbody');
  if (!tbody) return;
  let vis = 0;
  tbody.querySelectorAll('tr').forEach(row => {
    const cells = row.querySelectorAll('td');
    const show = (cells[1]?.textContent||'').toLowerCase().includes(fA)
              && (!fC || (cells[2]?.textContent||'').toLowerCase() === fC);
    row.style.display = show ? '' : 'none';
    if (show) vis++;
  });
  const el = document.getElementById('fu-visible-count');
  if (el) el.textContent = vis;
}
function fuSelAll(state) {
  document.querySelectorAll('.fu-check').forEach(cb => cb.checked = state);
  fuUpdateCount();
}
function fuUpdateCount() {
  const n = document.querySelectorAll('.fu-check:checked').length;
  const el = document.getElementById('fu-sel-count');
  if (el) el.textContent = n;
  const all = document.querySelectorAll('.fu-check').length;
  const ca = document.getElementById('fu-check-all');
  if (ca) ca.checked = n === all && all > 0;
}
let _sortColU = -1, _sortAscU = true;
function sortTablaU(col) {
  const table = document.getElementById('tabla-unidad');
  if (!table) return;
  const tbody = table.querySelector('tbody');
  const rows  = Array.from(tbody.querySelectorAll('tr'));
  if (_sortColU === col) { _sortAscU = !_sortAscU; }
  else { _sortColU = col; _sortAscU = true; }
  table.querySelectorAll('.sort-icon-u').forEach((el,i) => {
    el.textContent = i === col ? (_sortAscU ? '↑' : '↓') : '↕';
  });
  rows.sort((a, b) => {
    // Para la columna Alumno (col=0) leer solo el <strong> para evitar que el emoji afecte el orden
    let ca, cb;
    if (col === 0) {
      ca = a.querySelectorAll('td')[1]?.querySelector('strong')?.textContent.trim() || '';
      cb = b.querySelectorAll('td')[1]?.querySelector('strong')?.textContent.trim() || '';
    } else {
      ca = a.querySelectorAll('td')[col+1]?.textContent.trim()||'';
      cb = b.querySelectorAll('td')[col+1]?.textContent.trim()||'';
    }
    const na = parseFloat(ca.replace(/[^0-9.-]/g,'')), nb = parseFloat(cb.replace(/[^0-9.-]/g,''));
    let cmp = isNaN(na)||isNaN(nb) ? ca.localeCompare(cb,'es',{sensitivity:'base'}) : na-nb;
    return _sortAscU ? cmp : -cmp;
  });
  rows.forEach(r => tbody.appendChild(r));
}
function exportarReporteU(tipo) {
  const ids = [...document.querySelectorAll('.fu-check:checked')].map(cb => cb.dataset.id);
  if (!ids.length) { alert('Seleccioná al menos un alumno.'); return; }
  const params = new URLSearchParams(location.search);
  let url = 'exportar.php?tipo='+tipo+'&unidad='+(params.get('rep_unidad')||0)+'&curso='+(params.get('rep_curso_u')||0);
  ids.forEach(id => url += '&alumnos[]='+id);
  if (tipo==='csv') window.location.href = url;
  else window.open(url, '_blank');
}

// ── Tabla Por Lecciones ──
function rlSelAll(state) {
  document.querySelectorAll('.rl-check').forEach(cb => { cb.checked = state; });
  rlUpdateCount();
}
function rlUpdateCount() {
  const n = document.querySelectorAll('.rl-check:checked').length;
  const el = document.getElementById('rl-sel-count');
  if (el) el.textContent = n;
}
function rlFiltrarAlumnos() {
  const filtro = (document.getElementById('rl-f-alumno')?.value || '').toLowerCase();
  const tbody = document.querySelector('#tabla-rep-lecciones tbody');
  if (!tbody) return;
  tbody.querySelectorAll('tr').forEach(row => {
    const alumno = (row.querySelector('td')?.textContent || '').toLowerCase();
    row.style.display = alumno.includes(filtro) ? '' : 'none';
  });
}

// ── Trabajo del día ──
function aplicarFechaD() {
  const f = document.getElementById('d2-fecha').value;
  if (!f) return;
  const url = new URL(location.href);
  url.searchParams.set('rep_tab','diario2');
  url.searchParams.set('rep_fecha_d', f);
  location.href = url.toString();
}
function fechaDHoy() {
  document.getElementById('d2-fecha').value = new Date().toISOString().split('T')[0];
  aplicarFechaD();
}
function fechaDAnterior(delta) {
  const input = document.getElementById('d2-fecha');
  if (!input) return;
  const d = new Date(input.value);
  d.setDate(d.getDate() + delta);
  input.value = d.toISOString().split('T')[0];
  aplicarFechaD();
}
function filtrarTablaD2() {
  const fA = (document.getElementById('fd2-alumno')?.value||'').toLowerCase();
  const fC = (document.getElementById('fd2-curso')?.value||'').toLowerCase();
  document.querySelectorAll('#tabla-diario2 tbody tr').forEach(row => {
    const cells = row.querySelectorAll('td');
    row.style.display =
      (cells[0]?.textContent||'').toLowerCase().includes(fA) &&
      (!fC || (cells[1]?.textContent||'').toLowerCase() === fC) ? '' : 'none';
  });
}
let _sortD2 = -1, _sortD2Asc = true;
function sortTablaD2(col) {
  const table = document.getElementById('tabla-diario2');
  if (!table) return;
  const tbody = table.querySelector('tbody');
  const rows  = Array.from(tbody.querySelectorAll('tr'));
  if (_sortD2 === col) { _sortD2Asc = !_sortD2Asc; }
  else { _sortD2 = col; _sortD2Asc = true; }
  table.querySelectorAll('.si-d2').forEach((el,i) => {
    el.textContent = i===col ? (_sortD2Asc?'↑':'↓') : '↕';
  });
  rows.sort((a,b) => {
    // Columna tendencia usa data-val
    if (col === 4) {
      const va = parseFloat(a.querySelectorAll('td')[4]?.dataset?.val||0);
      const vb = parseFloat(b.querySelectorAll('td')[4]?.dataset?.val||0);
      return _sortD2Asc ? va-vb : vb-va;
    }
    const ca = a.querySelectorAll('td')[col]?.textContent.trim()||'';
    const cb = b.querySelectorAll('td')[col]?.textContent.trim()||'';
    const na = parseFloat(ca.replace(/[^0-9.-]/g,'')), nb = parseFloat(cb.replace(/[^0-9.-]/g,''));
    let cmp = isNaN(na)||isNaN(nb) ? ca.localeCompare(cb,'es') : na-nb;
    return _sortD2Asc ? cmp : -cmp;
  });
  rows.forEach(r => tbody.appendChild(r));
}

function rangoHoy() {
  const hoy = new Date().toISOString().split('T')[0];
  document.getElementById('rep-desde').value = hoy;
  document.getElementById('rep-hasta').value = hoy;
  aplicarRango();
}
function rangoRapido(dias) {
  const hoy = new Date();
  const desde = new Date(hoy); desde.setDate(hoy.getDate() - dias);
  const fmt = d => d.toISOString().split('T')[0];
  document.getElementById('rep-desde').value = fmt(desde);
  document.getElementById('rep-hasta').value = fmt(hoy);
  aplicarRango();
}
function filtrarCurso(cursoId) {
  const url = new URL(location.href);
  url.searchParams.set('rep_curso', cursoId);
  location.href = url.toString();
}
function exportarReporte(tipo) {
  const ids = [...document.querySelectorAll('.rep-check:checked')].map(cb => cb.dataset.id);
  if (!ids.length) { alert('Seleccioná al menos un alumno.'); return; }
  const params = new URLSearchParams(location.search);
  let url = 'exportar.php?tipo=' + tipo + '&periodo=' + (params.get('rep_periodo')||0) + '&curso=' + (params.get('rep_curso')||0);
  ids.forEach(id => url += '&alumnos[]=' + id);
  if (tipo === 'csv') window.location.href = url;
  else window.open(url, '_blank');
}

// Init rep tab desde URL
const repTabParam = new URLSearchParams(location.search).get('rep_tab');
if (repTabParam) switchRepTab(repTabParam);

// Alumno editor tabs
function switchATab(tab) {
  const isDatos = tab === 'datos';
  document.getElementById('apanel-datos').style.display = isDatos ? '' : 'none';
  document.getElementById('apanel-pass').style.display  = isDatos ? 'none' : '';
  document.getElementById('atab-datos').classList.toggle('active', isDatos);
  document.getElementById('atab-pass').classList.toggle('active', !isDatos);
}
function checkPass(form) {
  const p1 = form?.querySelector('input[name="password"]')?.value;
  const p2 = form?.querySelector('input[name="password_confirm"]')?.value;
  const err = document.getElementById('pass-error');
  if (p1 !== p2) { if(err) err.style.display='block'; return false; }
  if(err) err.style.display='none';
  return true;
}

// Editor tabs lección
function switchTab(tab) {
  const isMeta = tab === 'meta';
  document.getElementById('epanel-meta').style.display = isMeta ? '' : 'none';
  document.getElementById('epanel-html').style.display = isMeta ? 'none' : '';
  document.getElementById('etab-meta').classList.toggle('active', isMeta);
  document.getElementById('etab-html').classList.toggle('active', !isMeta);
  if (!isMeta) updateCount();
}
function updateCount() {
  const ed = document.getElementById('html-editor');
  if (!ed) return;
  document.getElementById('char-count').textContent = ed.value.length.toLocaleString() + ' caracteres · ' + ed.value.split('\n').length + ' líneas';
}
updateCount();
const ed = document.getElementById('html-editor');
if (ed) {
  ed.addEventListener('keydown', e => {
    if (e.key === 'Tab') { e.preventDefault(); const s=ed.selectionStart,en=ed.selectionEnd; ed.value=ed.value.substring(0,s)+'  '+ed.value.substring(en); ed.selectionStart=ed.selectionEnd=s+2; updateCount(); }
  });
}
function formatearHtml() { const ed=document.getElementById('html-editor'); if(!ed)return; ed.value=ed.value.replace(/\n{3,}/g,'\n\n').trim(); updateCount(); }
function previewHtml() { const ed=document.getElementById('html-editor'); if(!ed)return; abrirPreview(ed.value); }
function closePreview() { document.getElementById('preview-overlay').classList.remove('show'); document.getElementById('preview-frame').src='about:blank'; }
document.addEventListener('keydown', e => { 
  if(e.key==='Escape') {
    closePreview();
    if(typeof closeEditCourseModal === 'function') closeEditCourseModal();
    if(typeof closeNewCourseModal === 'function') closeNewCourseModal();
  }
});
if (ed) { const orig=ed.value; window.addEventListener('beforeunload',e=>{if(ed.value!==orig){e.preventDefault();e.returnValue='';}}); document.getElementById('form-html')?.addEventListener('submit',()=>{window.onbeforeunload=null;});
  // Quitar warning en cualquier submit de la página
  document.querySelectorAll('form').forEach(f=>f.addEventListener('submit',()=>{window.onbeforeunload=null;})); }

// Nueva lección: método de carga
function setMetodo(m) {
  const pPegar = document.getElementById('panel-pegar');
  if (!pPegar) return; // solo aplica en la sección de nueva lección
  pPegar.style.display = m === 'pegar' ? '' : 'none';
  document.getElementById('panel-subir').style.display = m === 'subir' ? '' : 'none';
  const btnPrev = document.getElementById('btn-preview-bottom');
  if (btnPrev) btnPrev.style.display = m === 'pegar' ? '' : 'none';
  document.getElementById('opt-pegar')?.classList.toggle('selected', m === 'pegar');
  document.getElementById('opt-subir')?.classList.toggle('selected', m === 'subir');
  const inputArch = document.getElementById('input-archivo');
  if (inputArch) inputArch.required = m === 'subir';
}
function filtrarUnidadesPorTema(scope) {
  const temaSelect = document.getElementById(scope + '-tema-select');
  const unidadSelect = document.getElementById(scope + '-unidad-select');
  if (!temaSelect || !unidadSelect) return;
  const temaId = String(temaSelect.value || '0');
  const selectedStillVisible = unidadSelect.selectedOptions[0]?.dataset?.tema === temaId;
  [...unidadSelect.options].forEach(option => {
    if (!option.value) {
      option.hidden = false;
      return;
    }
    option.hidden = String(option.dataset.tema || '0') !== temaId;
  });
  if (!selectedStillVisible) {
    unidadSelect.value = '';
    const firstVisible = [...unidadSelect.options].find(option => option.value && !option.hidden);
    if (firstVisible) unidadSelect.value = firstVisible.value;
  }
}
function setTipoLeccion(tipo) {
  const esEvaluacion = tipo === 'evaluacion';
  const panelContenido = document.getElementById('panel-contenido-leccion');
  const panelEvaluacion = document.getElementById('panel-evaluacion-leccion');
  if (!panelContenido || !panelEvaluacion) return;
  panelContenido.style.display = esEvaluacion ? 'none' : '';
  panelEvaluacion.style.display = esEvaluacion ? '' : 'none';

  const inputHtml = document.getElementById('input-archivo');
  const inputOriginal = document.getElementById('input-original-xlsx');
  const inputModelo = document.getElementById('input-modelo-xlsx');
  if (inputHtml) inputHtml.required = !esEvaluacion && document.getElementById('panel-subir')?.style.display !== 'none';
  if (inputOriginal) inputOriginal.required = esEvaluacion;
  if (inputModelo) inputModelo.required = esEvaluacion;

  const previewBtn = document.getElementById('btn-preview-bottom');
  const testBtn = document.getElementById('btn-test-bottom');
  const helpCard = document.getElementById('content-help-card');
  if (previewBtn) previewBtn.style.display = esEvaluacion ? 'none' : '';
  if (testBtn) testBtn.style.display = esEvaluacion ? 'none' : '';
  if (helpCard) helpCard.style.display = esEvaluacion ? 'none' : '';
}
function setTipoEdicion(tipo) {
  const esEvaluacion = tipo === 'evaluacion';
  const htmlPanel = document.getElementById('edit-content-file-panel');
  const evalPanel = document.getElementById('edit-evaluation-file-panel');
  const htmlTab = document.getElementById('etab-html');
  if (htmlPanel) htmlPanel.style.display = esEvaluacion ? 'none' : '';
  if (evalPanel) evalPanel.style.display = esEvaluacion ? '' : 'none';
  if (htmlTab) htmlTab.style.display = esEvaluacion ? 'none' : '';
  if (esEvaluacion && document.getElementById('epanel-html')?.style.display !== 'none') {
    switchTab('meta');
  }
}
function updatePasteCount() {
  const ta = document.getElementById('html-pegado');
  if (!ta) return;
  const n = ta.value.length;
  const lineas = ta.value.split('\n').length;
  document.getElementById('paste-count').textContent = n > 0
    ? n.toLocaleString() + ' caracteres · ' + lineas + ' líneas' + (n > 10000 ? ' ✅ parece completo' : ' ⚠️ puede estar incompleto')
    : '';
}
function limpiarPegado() {
  if (confirm('¿Limpiar el código pegado?')) { document.getElementById('html-pegado').value = ''; updatePasteCount(); }
}
function abrirPreview(html) {
  const overlay = document.getElementById('preview-overlay');
  const frame = document.getElementById('preview-frame');
  if (!overlay || !frame) return;
  overlay.classList.add('show');
  frame.removeAttribute('src');
  frame.srcdoc = html;
}
function previewPegado() {
  const html = document.getElementById('html-pegado')?.value;
  if (!html || html.trim().length < 100) { alert('Pegá el código HTML primero.'); return; }
  abrirPreview(html);
}
setMetodo('pegar');
filtrarUnidadesPorTema('new');
filtrarUnidadesPorTema('edit');
setTipoLeccion(document.getElementById('lesson-type')?.value || 'contenido');
setTipoEdicion(document.getElementById('edit-lesson-type')?.value || 'contenido');

// Test de HTML de lecciones
function addTest(items, level, title, detail) {
  items.push({level, title, detail});
}
function getLessonXpMax(source) {
  if (source === 'editor') {
    return parseInt(document.querySelector('#epanel-meta input[name="xp_max"]')?.value || '0', 10) || 0;
  }
  return parseInt(document.querySelector('#form-nueva input[name="xp_max"]')?.value || '0', 10) || 0;
}
function stripHtmlComments(html) {
  return html.replace(/<!--[\s\S]*?-->/g, '');
}
function hasRegex(html, regex) {
  return regex.test(stripHtmlComments(html));
}
function countRegex(html, regex) {
  return (stripHtmlComments(html).match(regex) || []).length;
}
function detectLessonMaxPoints(clean) {
  let match = clean.match(/\b(?:const|let|var)\s+MAX_POINTS\s*=\s*(\d+)/i);
  if (match) return {points: parseInt(match[1], 10), source: 'MAX_POINTS'};
  match = clean.match(/\b(?:const|let|var)\s+total\s*=\s*(\d+)\s*;/i);
  if (match) return {points: parseInt(match[1], 10), source: 'total fijo'};
  match = clean.match(/\btotal\s*\/\s*(\d+)\s*\)\s*\*\s*100/i);
  if (match) return {points: parseInt(match[1], 10), source: 'porcentaje total'};
  const reportParts = [...clean.matchAll(/state\.ptsN\d+\}\s*\/\s*(\d+)/gi)].map(m => parseInt(m[1], 10));
  if (reportParts.length) return {points: reportParts.reduce((a, b) => a + b, 0), source: 'sumatoria de reporte por nivel'};
  return {points: 0, source: 'no detectado'};
}
function staticLessonChecks(html, xpMax) {
  const items = [];
  const clean = stripHtmlComments(html);
  const minPts = xpMax > 0 ? Math.ceil(xpMax * 0.9) : 0;
  const scoreModel = detectLessonMaxPoints(clean);
  addTest(items, /^<!doctype html>/i.test(clean.trim()), 'El archivo empieza con <!DOCTYPE html>.', 'El admin guarda lecciones como documentos HTML completos.');
  addTest(items, /<html[\s>]/i.test(clean) && /<\/html>/i.test(clean), 'Documento HTML completo.', 'Debe incluir <html> y </html>.');
  addTest(items, /<script[\s>]/i.test(clean), 'Incluye JavaScript.', 'El juego necesita JS para puntaje, navegación y evaluación.');
  addTest(items, /(?:window\.)?state\s*=|const\s+state\s*=|let\s+state\s*=|var\s+state\s*=/i.test(clean), 'Declara un estado global state.', 'El wrapper de la plataforma lee state.points o state.pts al guardar.');
  const usesLexicalState = /\b(?:const|let)\s+state\s*=/i.test(clean);
  const exposesState = /window\.state\s*=\s*state|window\.state\s*=\s*\{/i.test(clean);
  addTest(items, (!usesLexicalState || exposesState) ? 'ok' : 'warn', 'state visible para guardar.', 'Si usa const/let state, agregá window.state = state para que el guardado lea el puntaje.');
  addTest(items, /state\.(points|pts|score|puntaje|total)\b|\bptsN\d+\b/i.test(clean), 'Usa un puntaje compatible con la plataforma.', 'Puede usar state.points, state.pts, state.score o campos por nivel como ptsN1, ptsN2.');
  const showCompletionDefs = countRegex(clean, /function\s+showCompletion\s*\(|(?:window\.)?showCompletion\s*=/gi);
  const showCompletionCalls = countRegex(clean, /\bshowCompletion\s*\(/gi);
  addTest(items, showCompletionDefs > 0, 'Define showCompletion().', 'La plataforma intercepta esta función para guardar el progreso.');
  addTest(items, showCompletionCalls > showCompletionDefs, 'Llama showCompletion() al terminar.', 'Debe ejecutarse al finalizar la lección, no solo estar definida.');
  addTest(items, !/guardar_resultado\.php|api\/guardar_resultado|fetch\s*\(\s*['"][^'"]*guardar/i.test(clean), 'No guarda directamente en la API.', 'El guardado lo hace leccion.php; el HTML no debe hacer fetch propio.');
  addTest(items, !/(src|href)\s*=\s*['"]https?:\/\//i.test(clean), 'No depende de recursos externos.', 'Las lecciones deben funcionar aunque no haya internet o CDN.');
  addTest(items, !/<\?(?:php|=)?/i.test(clean), 'No contiene PHP.', 'Las lecciones deben ser HTML/CSS/JS estático.');
  addTest(items, !/\b(fetch|XMLHttpRequest|sendBeacon|WebSocket)\s*\(/i.test(clean), 'No hace llamadas de red propias.', 'La lección no debe comunicarse con APIs externas ni internas.');
  addTest(items, !/\b(localStorage|sessionStorage|indexedDB|cookie)\b/i.test(clean), 'No usa almacenamiento local.', 'Evitamos persistencia fuera de la plataforma.');
  addTest(items, !/<iframe\b|<object\b|<embed\b/i.test(clean), 'No incluye contenido embebido peligroso.', 'No uses iframe/object/embed dentro de lecciones.');
  addTest(items, /\.option-btn\b|class\s*=\s*['"][^'"]*(opcion-btn|sel-btn|n2-btn|n3-btn)/i.test(clean), 'Usa clases reconocibles para opciones.', 'Ayuda al modo prueba y a detectar respuestas en el panel docente.');
  const qArrays = countRegex(clean, /\b(?:const|let|var)\s+q\d+\s*=\s*\[/gi);
  addTest(items, qArrays > 0, 'Expone arrays de preguntas q1, q2, etc.', 'Permite auditar que cada pregunta tenga respuesta correcta.');
  const answerKeys = countRegex(clean, /\b(ans|correct|answer|target|correcta|respuesta)\s*:/gi);
  addTest(items, answerKeys > 0, 'Incluye claves de respuesta en las preguntas.', 'Sirve para verificar que las respuestas sean evaluables.');
  addTest(items, /correct|incorrect|bien|mal|feedback|retro/i.test(clean), 'Incluye retroalimentación.', 'Cada respuesta debería mostrar si fue correcta o incorrecta.');
  addTest(items, /disabled\s*=|\.disabled\s*=|respondid|answered|completed|done/i.test(clean), 'Tiene indicios de evitar doble puntaje.', 'Las respuestas correctas deben sumar una sola vez.');
  if (xpMax > 0) {
    const xpMentions = [...clean.matchAll(/\b(100|150|170|180|200|250|300|500)\b/g)].map(m => parseInt(m[1], 10));
    const mentionsXp = xpMentions.includes(xpMax);
    addTest(items, mentionsXp ? true : 'warn', 'Referencia el XP máximo configurado.', mentionsXp ? 'El valor aparece en el HTML.' : 'No se encontró el XP máximo dentro del HTML; revisá que el reporte y umbral usen el mismo total.');
    if (scoreModel.points > 0) {
      const platformMax = Math.min(scoreModel.points, xpMax);
      addTest(items, platformMax >= minPts ? 'ok' : 'fail', 'Ciclo completo aprueba en plataforma.', `Puntaje máximo detectable: ${scoreModel.points}. La API guardaría hasta ${platformMax}/${xpMax}; mínimo requerido: ${minPts}. Fuente: ${scoreModel.source}.`);
    } else {
      addTest(items, 'warn', 'Puntaje máximo no detectable.', 'No se pudo calcular automáticamente el puntaje máximo del ciclo completo.');
    }
  }
  return items.map(item => typeof item.level === 'boolean'
    ? {...item, level: item.level ? 'ok' : 'fail'}
    : item
  );
}
function buildTestSrcdoc(html, token) {
  const guard = `
<script>
(function(){
  var TEST_TOKEN = ${JSON.stringify(token)};
  window.__eqTest = {completed:false, fetches:[], errors:[]};
  window.fetch = function(){
    window.__eqTest.fetches.push(Array.from(arguments).map(String).join(' '));
    return Promise.resolve({ok:true,json:function(){return Promise.resolve({ok:true,xp_ganado:0,nivel:1,racha:0});}});
  };
  window.addEventListener('error', function(e){ window.__eqTest.errors.push(e.message || 'Error de script'); });
  window.addEventListener('unhandledrejection', function(e){ window.__eqTest.errors.push(String(e.reason || 'Promesa rechazada')); });
  var originalCompletion;
  function wrappedCompletion(){
    window.__eqTest.completed = true;
    window.__eqTest.completedAt = Date.now();
    if (typeof originalCompletion === 'function') {
      return originalCompletion.apply(this, arguments);
    }
  }
  try {
    Object.defineProperty(window, 'showCompletion', {
      configurable: true,
      get: function(){ return wrappedCompletion; },
      set: function(fn){ originalCompletion = fn; }
    });
  } catch(e) {}
  function collectTestData(){
    var stateObj = window.state || null;
    function readScore(src) {
      if (!src || typeof src !== 'object') return null;
      var keys = ['points', 'pts', 'score', 'puntaje', 'total'];
      for (var k = 0; k < keys.length; k++) {
        var val = Number(src[keys[k]]);
        if (Number.isFinite(val) && val > 0) return val;
      }
      var subtotal = 0;
      Object.keys(src).forEach(function(key){
        if (!/^pts/i.test(key) && !/^points/i.test(key)) return;
        var val = Number(src[key]);
        if (Number.isFinite(val)) subtotal += val;
      });
      return subtotal > 0 ? subtotal : 0;
    }
    var qTotal = 0;
    var qEvaluable = 0;
    for (var i = 1; i <= 6; i++) {
      var arr = window['q' + i];
      if (!Array.isArray(arr)) continue;
      qTotal += arr.length;
      arr.forEach(function(q){
        if (q && (q.ans !== undefined || q.correct !== undefined || q.answer !== undefined || q.target !== undefined || q.correcta !== undefined || q.respuesta !== undefined || q.tool !== undefined)) qEvaluable++;
      });
    }
    parent.postMessage({
      type: 'eq-html-test',
      token: TEST_TOKEN,
      data: {
        errors: window.__eqTest.errors || [],
        fetches: window.__eqTest.fetches || [],
        completed: !!window.__eqTest.completed,
        hasState: !!stateObj && typeof stateObj === 'object',
        score: readScore(stateObj),
        rawScore: stateObj && typeof stateObj === 'object' ? JSON.stringify(stateObj).slice(0, 180) : '',
        buttons: document.querySelectorAll('button,.option-btn,.opcion-btn,.sel-btn').length,
        inputs: document.querySelectorAll('input,textarea,select').length,
        optionButtons: document.querySelectorAll('.option-btn,.opcion-btn,.sel-btn,.n2-btn,.n3-btn').length,
        totalQuestions: qTotal,
        evaluableQuestions: qEvaluable
      }
    }, '*');
  }
  window.addEventListener('load', function(){ setTimeout(collectTestData, 500); });
  setTimeout(collectTestData, 1200);
})();
<\/script>`;
  return /<head[^>]*>/i.test(html) ? html.replace(/<head[^>]*>/i, match => match + guard) : (guard + html);
}
function wait(ms) {
  return new Promise(resolve => setTimeout(resolve, ms));
}
async function runtimeLessonChecks(html, xpMax) {
  const items = [];
  const frame = document.getElementById('html-test-frame');
  if (!frame) return items;
  const token = 'eq_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2);
  const data = await new Promise(resolve => {
    let done = false;
    const timeout = setTimeout(() => {
      if (done) return;
      done = true;
      window.removeEventListener('message', onMessage);
      resolve(null);
    }, 2600);
    function onMessage(event) {
      if (!event.data || event.data.type !== 'eq-html-test' || event.data.token !== token) return;
      if (done) return;
      done = true;
      clearTimeout(timeout);
      window.removeEventListener('message', onMessage);
      resolve(event.data.data || null);
    }
    window.addEventListener('message', onMessage);
    frame.srcdoc = buildTestSrcdoc(html, token);
  });
  if (!data) {
    addTest(items, 'fail', 'No se pudo completar el test aislado.', 'El HTML no respondió desde el iframe sandbox; revisá errores de script o bloqueos fuertes.');
    return items;
  }
  addTest(items, data.errors.length ? 'fail' : 'ok', 'Carga sin errores de JavaScript.', data.errors.length ? data.errors.slice(0, 3).join(' | ') : 'No se detectaron errores al abrir la lección.');
  addTest(items, data.hasState ? 'ok' : 'fail', 'state existe en ejecución.', 'Debe quedar accesible como variable global.');
  if (data.hasState) {
    const score = Number(data.score);
    addTest(items, Number.isFinite(score) ? 'ok' : 'fail', 'El puntaje es numérico.', 'Valor actual detectado: ' + data.rawScore);
    if (xpMax > 0) {
      addTest(items, score <= xpMax ? 'ok' : 'fail', 'El puntaje inicial no excede el XP máximo.', 'Puntaje actual: ' + score + ' / XP configurado: ' + xpMax);
    }
  }
  const buttons = data.buttons || 0;
  const inputs = data.inputs || 0;
  addTest(items, (buttons + inputs) > 0 ? 'ok' : 'fail', 'Tiene controles interactivos.', 'Detectados: ' + buttons + ' botones y ' + inputs + ' campos.');
  const optionButtons = data.optionButtons || 0;
  addTest(items, optionButtons > 0 ? 'ok' : 'warn', 'Tiene opciones auditables.', optionButtons > 0 ? 'Opciones detectadas: ' + optionButtons : 'No se encontraron clases estándar de opciones.');
  const totalQuestions = data.totalQuestions || 0;
  const evaluableQuestions = data.evaluableQuestions || 0;
  addTest(items, totalQuestions > 0 ? 'ok' : 'warn', 'Preguntas expuestas para auditoría.', totalQuestions > 0 ? totalQuestions + ' preguntas detectadas en q1..q6.' : 'No se encontraron arrays globales q1..q6.');
  if (totalQuestions > 0) {
    addTest(items, evaluableQuestions === totalQuestions ? 'ok' : 'warn', 'Todas las preguntas expuestas tienen clave de respuesta.', evaluableQuestions + ' de ' + totalQuestions + ' tienen ans/correct/answer/target u otra clave reconocida.');
  }
  addTest(items, data.fetches.length === 0 ? 'ok' : 'warn', 'No intenta guardar durante el test.', data.fetches.length ? 'Fetch bloqueados: ' + data.fetches.slice(0, 2).join(' | ') : 'No hizo llamadas de red al cargar.');
  return items;
}
function summarizeTest(items) {
  const fails = items.filter(i => i.level === 'fail').length;
  const warns = items.filter(i => i.level === 'warn').length;
  if (fails) return {label: fails + ' error(es)', cls: 'fail'};
  if (warns) return {label: warns + ' advertencia(s)', cls: 'warn'};
  return {label: 'Apto para guardar', cls: 'ok'};
}
function renderTestReport(targetId, items) {
  const target = document.getElementById(targetId);
  if (!target) return;
  const summary = summarizeTest(items);
  const icon = {ok:'✓', warn:'!', fail:'×'};
  target.innerHTML = `
    <div class="test-report-head">
      <div class="test-report-title">Resultado del test del HTML</div>
      <div class="test-score ${summary.cls}">${summary.label}</div>
    </div>
    <div class="test-list">
      ${items.map(item => `
        <div class="test-item ${item.level}">
          <span class="test-mark">${icon[item.level] || '•'}</span>
          <div><strong>${escapeHtml(item.title)}</strong><br>${escapeHtml(item.detail || '')}</div>
        </div>
      `).join('')}
    </div>
    <div class="test-note">Este test valida compatibilidad, puntaje y estructura evaluable. Para confirmar contenido pedagógico, revisá la vista previa y probá manualmente una respuesta correcta e incorrecta.</div>`;
  target.classList.add('show');
  target.scrollIntoView({behavior:'smooth', block:'nearest'});
}
async function runHtmlLessonTest(html, xpMax, targetId) {
  if (!html || html.trim().length < 100) { alert('Pegá o cargá un HTML primero.'); return; }
  const staticItems = staticLessonChecks(html, xpMax);
  renderTestReport(targetId, staticItems.concat([{level:'warn', title:'Ejecutando prueba aislada...', detail:'Cargando el HTML sin guardar progreso real.'}]));
  const runtimeItems = await runtimeLessonChecks(html, xpMax);
  renderTestReport(targetId, staticItems.concat(runtimeItems));
}
function readSelectedLessonFile() {
  const file = document.getElementById('input-archivo')?.files?.[0];
  if (!file) return Promise.resolve('');
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result || ''));
    reader.onerror = () => reject(reader.error || new Error('No se pudo leer el archivo.'));
    reader.readAsText(file);
  });
}
async function testHtmlPegado() {
  const usandoArchivo = document.getElementById('panel-subir')?.style.display !== 'none';
  let html = usandoArchivo ? '' : (document.getElementById('html-pegado')?.value || '');
  if (usandoArchivo || !html.trim()) {
    try { html = await readSelectedLessonFile(); }
    catch (e) { alert('No se pudo leer el archivo seleccionado.'); return; }
  }
  runHtmlLessonTest(html, getLessonXpMax('paste'), 'paste-test-report');
}
function testHtmlEditor() {
  runHtmlLessonTest(document.getElementById('html-editor')?.value || '', getLessonXpMax('editor'), 'html-test-report');
}

function toggleLessonAuditSelection(checked) {
  document.querySelectorAll('.lesson-audit-check').forEach(input => { input.checked = checked; });
}
function summarizeLessonAudit(checks) {
  const fails = checks.filter(item => item.level === 'fail').length;
  const warns = checks.filter(item => item.level === 'warn').length;
  if (fails) return {cls: 'fail', label: fails + ' error(es)'};
  if (warns) return {cls: 'warn', label: warns + ' advertencia(s)'};
  return {cls: 'ok', label: 'Lista'};
}
function runLessonAudit() {
  const data = Array.isArray(window.LESSON_AUDIT_DATA) ? window.LESSON_AUDIT_DATA : [];
  const selected = new Set([...document.querySelectorAll('.lesson-audit-check:checked')].map(input => parseInt(input.value, 10)));
  const target = document.getElementById('lesson-audit-results');
  if (!target) return;
  if (!selected.size) {
    alert('Seleccioná al menos una lección para probar.');
    return;
  }
  const rows = data.filter(item => selected.has(parseInt(item.id, 10)));
  const totals = rows.reduce((acc, item) => {
    item.checks.forEach(check => {
      if (check.level === 'fail') acc.fail++;
      else if (check.level === 'warn') acc.warn++;
      else acc.ok++;
    });
    return acc;
  }, {ok: 0, warn: 0, fail: 0});
  const overall = totals.fail ? 'fail' : (totals.warn ? 'warn' : 'ok');
  const overallLabel = totals.fail ? totals.fail + ' error(es) a corregir' : (totals.warn ? totals.warn + ' advertencia(s)' : 'Todas listas');
  const icon = {ok:'✓', warn:'!', fail:'×'};

  target.innerHTML = `
    <div class="test-report-head">
      <div>
        <div class="test-report-title">Resultado de Probar lecciones</div>
        <div style="font-size:12px;color:var(--muted);margin-top:3px;">${rows.length} lección(es) revisadas · ${totals.ok} ok · ${totals.warn} advertencias · ${totals.fail} errores</div>
      </div>
      <div class="test-score ${overall}">${overallLabel}</div>
    </div>
    <div style="display:flex;flex-direction:column;gap:12px;margin-top:14px;">
      ${rows.map(item => {
        const summary = summarizeLessonAudit(item.checks);
        return `
          <div style="border:1px solid var(--border);border-radius:14px;background:rgba(255,255,255,.035);overflow:hidden;">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;padding:12px 14px;border-bottom:1px solid var(--border);">
              <div>
                <strong>${escapeHtml(item.icono || '')} ${escapeHtml(item.titulo)}</strong>
                <div style="font-size:11px;color:var(--muted);margin-top:2px;">${escapeHtml(item.archivo)} · ${escapeHtml(item.unidades || 'Sin unidad')} · XP ${item.xp_max}</div>
              </div>
              <span class="test-score ${summary.cls}">${summary.label}</span>
            </div>
            <div class="test-list" style="padding:10px 12px;">
              ${item.checks.map(check => `
                <div class="test-item ${check.level}">
                  <span class="test-mark">${icon[check.level] || '•'}</span>
                  <div><strong>${escapeHtml(check.title)}</strong><br>${escapeHtml(check.detail || '')}</div>
                </div>
              `).join('')}
            </div>
          </div>
        `;
      }).join('')}
    </div>
    <div class="test-note">Para una prueba manual real, entrá al modo prueba del curso y completá una lección marcada. Esta auditoría no altera puntos ni progreso de estudiantes.</div>
  `;
  target.style.display = '';
  target.classList.add('show');
  target.scrollIntoView({behavior:'smooth', block:'start'});
}

// Plantillas de prompts
const basePromptTemplates = <?php echo json_encode($plantillasPrompt, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
let currentPromptTemplate = null;

function promptFileName(name) {
  const clean = (name || 'prompt_personalizado.txt')
    .toLowerCase()
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9._-]+/g, '_')
    .replace(/^_+|_+$/g, '');
  return clean.endsWith('.txt') ? clean : clean + '.txt';
}
function downloadTextFile(filename, text) {
  const blob = new Blob([text], {type: 'text/plain;charset=utf-8'});
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = promptFileName(filename);
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}
function downloadPrompt(id, filename) {
  const el = document.getElementById(id);
  if (!el) return;
  downloadTextFile(filename, el.value);
}
async function copyPrompt(id) {
  const el = document.getElementById(id);
  if (!el) return;
  try {
    await navigator.clipboard.writeText(el.value);
    alert('Prompt copiado.');
  } catch (e) {
    el.focus();
    el.select();
    document.execCommand('copy');
    alert('Prompt copiado.');
  }
}
async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
    alert('Prompt copiado.');
  } catch (e) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.focus();
    ta.select();
    document.execCommand('copy');
    ta.remove();
    alert('Prompt copiado.');
  }
}
function getCustomTemplates() {
  try { return JSON.parse(localStorage.getItem('eqPromptTemplates') || '[]'); }
  catch (e) { return []; }
}
function setCustomTemplates(items) {
  localStorage.setItem('eqPromptTemplates', JSON.stringify(items));
}
function getPromptTemplate(type, id) {
  if (type === 'base') {
    const item = basePromptTemplates[id];
    return item ? {
      id,
      type: 'base',
      title: item.titulo,
      file: item.archivo,
      desc: item.descripcion,
      body: item.contenido,
      icon: item.icono
    } : null;
  }
  const item = getCustomTemplates().find(t => t.id === id);
  return item ? {
    id: item.id,
    type: 'custom',
    title: item.title,
    file: item.file,
    desc: item.desc || '',
    body: item.body,
    icon: item.icon || 'propia',
    updatedAt: item.updatedAt
  } : null;
}
function showTemplateList() {
  document.getElementById('template-list-panel').style.display = '';
  document.getElementById('template-info-card').style.display = '';
  document.getElementById('template-view-panel').style.display = 'none';
  document.getElementById('template-form-panel').style.display = 'none';
  currentPromptTemplate = null;
}
function showTemplateForm(template = null) {
  document.getElementById('template-list-panel').style.display = 'none';
  document.getElementById('template-info-card').style.display = 'none';
  document.getElementById('template-view-panel').style.display = 'none';
  document.getElementById('template-form-panel').style.display = '';
  document.getElementById('template-form-title').textContent = template ? '✏️ Editar plantilla' : '➕ Nueva plantilla';
  document.getElementById('custom-template-id').value = template?.type === 'custom' ? template.id : '';
  document.getElementById('custom-template-title').value = template ? template.title : '';
  document.getElementById('custom-template-file').value = template ? template.file : '';
  document.getElementById('custom-template-desc').value = template ? (template.desc || '') : '';
  document.getElementById('custom-template-body').value = template ? template.body : '';
}
function saveCustomTemplate() {
  const id = document.getElementById('custom-template-id')?.value.trim();
  const title = document.getElementById('custom-template-title')?.value.trim();
  const file = document.getElementById('custom-template-file')?.value.trim();
  const desc = document.getElementById('custom-template-desc')?.value.trim();
  const body = document.getElementById('custom-template-body')?.value.trim();
  if (!title || !body) { alert('Completá nombre y prompt.'); return; }
  const items = getCustomTemplates();
  const payload = {
    id: id || Date.now().toString(36),
    title,
    file: promptFileName(file || title),
    desc,
    body,
    updatedAt: new Date().toISOString()
  };
  const existingIndex = items.findIndex(item => item.id === payload.id);
  if (existingIndex >= 0) items[existingIndex] = payload;
  else items.unshift(payload);
  setCustomTemplates(items.slice(0, 30));
  clearCustomTemplateForm();
  renderCustomTemplates();
  showTemplateList();
}
function clearCustomTemplateForm() {
  ['custom-template-id','custom-template-title','custom-template-file','custom-template-desc','custom-template-body'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.value = '';
  });
}
function deleteCustomTemplate(id) {
  if (!confirm('¿Eliminar esta plantilla guardada?')) return;
  setCustomTemplates(getCustomTemplates().filter(item => item.id !== id));
  renderCustomTemplates();
  showTemplateList();
}
function renderCustomTemplates() {
  const list = document.getElementById('custom-template-table');
  if (!list) return;
  const items = getCustomTemplates();
  if (!items.length) {
    list.innerHTML = '';
    return;
  }
  list.innerHTML = items.map(item => `
    <tr>
      <td>
        <strong>${escapeHtml(item.title)}</strong>
        <div style="font-size:11px;color:var(--muted);margin-top:2px;">${escapeHtml(item.desc || 'Plantilla personalizada')}</div>
      </td>
      <td><span class="badge off">${new Date(item.updatedAt).toLocaleDateString('es-PY')}</span></td>
      <td>
        <div class="actions">
          <button type="button" class="btn edit" onclick="viewPromptTemplate('custom','${escapeAttr(item.id)}')" title="Ver plantilla">👁️</button>
          <button type="button" class="btn secondary" onclick="copyPromptTemplate('custom','${escapeAttr(item.id)}')" title="Copiar prompt">📋</button>
          <button type="button" class="btn assign" onclick="editPromptTemplate('custom','${escapeAttr(item.id)}')" title="Editar plantilla">✏️</button>
          <button type="button" class="btn danger" onclick="deleteCustomTemplate('${escapeAttr(item.id)}')" title="Eliminar plantilla">🗑️</button>
        </div>
      </td>
    </tr>
  `).join('');
}
function viewPromptTemplate(type, id) {
  const template = getPromptTemplate(type, id);
  if (!template) return;
  currentPromptTemplate = template;
  document.getElementById('template-list-panel').style.display = 'none';
  document.getElementById('template-info-card').style.display = 'none';
  document.getElementById('template-form-panel').style.display = 'none';
  document.getElementById('template-view-panel').style.display = '';
  document.getElementById('template-view-title').textContent = template.title;
  document.getElementById('template-view-meta').textContent = template.type === 'base' ? 'Plantilla base' : 'Plantilla propia';
  document.getElementById('template-view-body').value = template.body;
}
function editPromptTemplate(type, id) {
  const template = getPromptTemplate(type, id);
  if (!template) return;
  if (template.type === 'base') {
    showTemplateForm({...template, type: 'custom', id: '', title: template.title + ' - copia'});
  } else {
    showTemplateForm(template);
  }
}
function editCurrentTemplate() {
  if (!currentPromptTemplate) return;
  editPromptTemplate(currentPromptTemplate.type, currentPromptTemplate.id);
}
function copyPromptTemplate(type, id) {
  const template = getPromptTemplate(type, id);
  if (template) copyText(template.body);
}
function copyCurrentTemplate() {
  if (currentPromptTemplate) copyText(currentPromptTemplate.body);
}
function escapeHtml(text) {
  return String(text).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
}
function escapeAttr(text) {
  return String(text).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
}
renderCustomTemplates();

// Modal Editar Curso
function abrirModalEditarCurso(c) {
  document.getElementById('modal-edit-id').value = c.id;
  document.getElementById('modal-edit-nombre').value = c.nombre;
  document.getElementById('modal-edit-capturas').value = c.politica_capturas || 'registrar';
  document.getElementById('modal-edit-pestanas').value = c.politica_pestanas || 'mensaje';
  document.getElementById('modal-edit-fondo').value = c.fondo_mapa || '';
  document.getElementById('modal-edit-permitir-fondo').checked = parseInt(c.permitir_fondo_alumno || 0) === 1;
  
  // Set matrícula button text and class
  const mat = c.matriculacion === null ? 1 : parseInt(c.matriculacion);
  const btnMat = document.getElementById('modal-btn-mat');
  if (mat) {
    btnMat.textContent = '🔒 Cerrar Matrícula';
    btnMat.className = 'btn warning';
  } else {
    btnMat.textContent = '🔓 Abrir Matrícula';
    btnMat.className = 'btn primary';
  }

  // Set active/inactive button text and class
  const activo = parseInt(c.activo);
  const btnAct = document.getElementById('modal-btn-act');
  if (activo) {
    btnAct.textContent = '🙈 Ocultar curso';
  } else {
    btnAct.textContent = '👁️ Mostrar curso';
  }

  document.getElementById('edit-course-modal').classList.add('show');
}
function closeEditCourseModal() {
  document.getElementById('edit-course-modal').classList.remove('show');
}
function openNewCourseModal() {
  document.getElementById('new-course-modal').classList.add('show');
}
function closeNewCourseModal() {
  document.getElementById('new-course-modal').classList.remove('show');
}
function submitToggle(type) {
  const id = document.getElementById('modal-edit-id').value;
  const form = document.createElement('form');
  form.method = 'POST';
  
  const inputAccion = document.createElement('input');
  inputAccion.type = 'hidden';
  inputAccion.name = 'accion';
  inputAccion.value = type === 'mat' ? 'toggle_matriculacion' : 'toggle_curso';
  form.appendChild(inputAccion);
  
  const inputId = document.createElement('input');
  inputId.type = 'hidden';
  inputId.name = 'id';
  inputId.value = id;
  form.appendChild(inputId);
  
  const inputSec = document.createElement('input');
  inputSec.type = 'hidden';
  inputSec.name = '_sec';
  inputSec.value = 'cursos';
  form.appendChild(inputSec);
  
  document.body.appendChild(form);
  form.submit();
}
function submitDelete() {
  if (!confirm('¿Eliminar este curso?')) return;
  const id = document.getElementById('modal-edit-id').value;
  const form = document.createElement('form');
  form.method = 'POST';
  
  const inputAccion = document.createElement('input');
  inputAccion.type = 'hidden';
  inputAccion.name = 'accion';
  inputAccion.value = 'eliminar_curso';
  form.appendChild(inputAccion);
  
  const inputId = document.createElement('input');
  inputId.type = 'hidden';
  inputId.name = 'id';
  inputId.value = id;
  form.appendChild(inputId);
  
  const inputSec = document.createElement('input');
  inputSec.type = 'hidden';
  inputSec.name = '_sec';
  inputSec.value = 'cursos';
  form.appendChild(inputSec);
  
  document.body.appendChild(form);
  form.submit();
}

// Asignación de lecciones: seleccionar/deseleccionar cards
function toggleCard(el, id) {
  const cb = el.querySelector('input[type="checkbox"]');
  if (!cb) return;
  cb.checked = !cb.checked;
  el.classList.toggle('selected', cb.checked);
  el.querySelector('.ac-check').textContent = cb.checked ? '✓' : '';
  updateAssignCounter();
}
function selAll(state) {
  const grid = document.getElementById('assign-grid');
  if (!grid) return;
  grid.querySelectorAll('.assign-card').forEach(card => {
    const cb = card.querySelector('input[type="checkbox"]');
    if (!cb) return;
    cb.checked = state;
    card.classList.toggle('selected', state);
    card.querySelector('.ac-check').textContent = state ? '✓' : '';
  });
  updateAssignCounter();
}
function updateAssignCounter() {
  const grid = document.getElementById('assign-grid');
  const counter = document.getElementById('sel-counter');
  if (!grid || !counter) return;
  const total = grid.querySelectorAll('.assign-card').length;
  const sel = grid.querySelectorAll('.assign-card.selected').length;
  counter.textContent = sel + ' seleccionadas de ' + total + ' visibles';
}
// Inicializar contador al cargar
document.addEventListener('DOMContentLoaded', function() {
  updateAssignCounter();
});
</script>
<?= csrf_inject_script() ?>
</body>
</html>
