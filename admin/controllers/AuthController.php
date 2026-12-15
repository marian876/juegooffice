<?php

function admin_handle_trial_exit(): void
{
    if (!isset($_GET['salir_modo_prueba'])) {
        return;
    }
    unset($_SESSION['modo_prueba'], $_SESSION['alumno']);
    header('Location: index.php');
    exit;
}

function admin_require_login(): void
{
    if (isset($_SESSION['admin'])) {
        if (!admin_refrescar_sesion(db())) {
            cerrar_sesion('index.php');
        }
        return;
    }

    $loginError = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['au'])) {
        if (!csrf_token_valid()) {
            $loginError = 'Token CSRF inválido. Recargá la página e intentá de nuevo.';
        } else {
            $au = trim($_POST['au'] ?? '');
            $ap = $_POST['ap'] ?? '';

            if ($limitMsg = auth_rate_limit_check('admin_login', $au)) {
                $loginError = $limitMsg;
            } else {
                try {
                    $stmt = db()->prepare("SELECT * FROM eq_alumnos WHERE (email=? OR nombre=?) AND rol IN ('profesor','administrador') AND aprobado=1 LIMIT 1");
                    $stmt->execute([$au, $au]);
                    $prof = $stmt->fetch();
                    if ($prof && password_verify($ap, $prof['password_hash'])) {
                        auth_rate_limit_clear('admin_login', $au);
                        $_SESSION['admin'] = true;
                        $_SESSION['admin_nombre'] = $prof['nombre'];
                        $_SESSION['admin_id'] = (int)$prof['id'];
                        $_SESSION['admin_rol'] = $prof['rol'] ?? 'profesor';
                        $_SESSION['admin_permisos'] = admin_normalizar_permisos($prof['admin_permisos'] ?? null, $_SESSION['admin_rol']);
                        sesion_iniciada_correctamente();
                    } else {
                        auth_rate_limit_register_failure('admin_login', $au);
                        $loginError = 'Credenciales incorrectas.';
                    }
                } catch (Exception $e) {
                    auth_rate_limit_register_failure('admin_login', $au);
                    $loginError = 'Credenciales incorrectas.';
                }
            }
        }
    }

    if (!isset($_SESSION['admin'])) {
        admin_render_login($loginError);
        exit;
    }
}

function admin_render_login(string $err): void
{
    ?>
<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Admin — Excel Quest</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@700;800;900&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../assets/css/admin-login.css">
</head><body>
<div class="card">
  <div class="icon">📊</div>
  <h1>Excel Quest</h1>
  <div class="sub">Panel Docente</div>
  <?php if($err): ?><div class="err">⚠️ <?= htmlspecialchars($err) ?></div><?php endif; ?>
  <form method="POST">
    <?= csrf_field() ?>
    <label>Correo o usuario</label>
    <input name="au" placeholder="tu@sil.edu.py o admin" type="text" autocomplete="username">
    <label>Contraseña</label>
    <input type="password" name="ap" placeholder="••••••" autocomplete="current-password">
    <button type="submit">▶ Ingresar</button>
  </form>
</div>
</body></html>
    <?php
}

function admin_handle_trial_mode(PDO $pdo): void
{
    // Solo por POST con token CSRF: un enlace externo no puede meter al docente en modo prueba.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['activar_modo_prueba'])) {
        return;
    }
    if (!csrf_token_valid()) {
        header('Location: index.php?msg=' . urlencode('⚠️ Token CSRF inválido. Recargá la página.') . '&tipo=warn');
        exit;
    }

    $cursoPruebaId = intval($_POST['curso_prueba'] ?? 0);
    $cursoPrueba = $cursoPruebaId ? admin_curso_activo_por_id($pdo, $cursoPruebaId) : null;
    if (!$cursoPrueba) {
        header('Location: index.php?msg=' . urlencode('⚠️ Elegí un curso para entrar al modo prueba.') . '&tipo=warn');
        exit;
    }

    $_SESSION['modo_prueba'] = true;
    $_SESSION['alumno'] = [
        'id' => 0,
        'nombre' => ($_SESSION['admin_nombre'] ?? 'Administrador') . ' - Prueba ' . $cursoPrueba['nombre'],
        'email' => 'admin@prueba.com',
        'avatar' => 1,
        'curso_id' => (int)$cursoPrueba['id'],
        'curso_nombre' => $cursoPrueba['nombre'],
        'xp' => 0,
        'nivel' => 1,
        'racha' => 0,
        'aprobado' => 1,
        'is_admin' => true
    ];
    header('Location: ../index.php');
    exit;
}
