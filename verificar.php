<?php
// Confirmación de correo de una cuenta nueva (enlace que llega por correo).
// Al abrir el enlace (GET) solo se muestra un botón; la cuenta se activa al tocarlo (POST).
// Así, los antivirus de correo que abren los enlaces automáticamente no la activan solos.
require_once __DIR__ . '/api/config.php';

$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$tokenValido = (bool)preg_match('/^[a-f0-9]{64}$/', $token);
$estado = 'confirmar'; // confirmar | ok | invalido

if (!$tokenValido) {
    $estado = 'invalido';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_valid()) {
        $estado = 'confirmar';
        $error = 'La página venció. Tocá el botón otra vez.';
    } else {
        $up = db()->prepare("
            UPDATE eq_alumnos
            SET aprobado=1, email_verificado=1, verificacion_token=NULL, verificacion_expira=NULL
            WHERE verificacion_token=? AND verificacion_expira > NOW() AND aprobado=0
        ");
        $up->execute([hash('sha256', $token)]);
        $estado = $up->rowCount() === 1 ? 'ok' : 'invalido';
    }
} else {
    // GET: comprobar que el enlace sirve antes de mostrar el botón.
    $q = db()->prepare("SELECT 1 FROM eq_alumnos WHERE verificacion_token=? AND verificacion_expira > NOW() AND aprobado=0");
    $q->execute([hash('sha256', $token)]);
    if (!$q->fetchColumn()) {
        $estado = 'invalido';
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="referrer" content="no-referrer">
<title>Confirmar correo — <?= htmlspecialchars(SITE_NAME) ?></title>
<style>
body{font-family:'Nunito','Segoe UI',sans-serif;background:#0d0d1a;color:#f0f0ff;min-height:100vh;margin:0;
  display:flex;align-items:center;justify-content:center;padding:20px;box-sizing:border-box;}
.card{background:rgba(255,255,255,0.07);border:1px solid rgba(255,255,255,0.1);border-radius:24px;
  padding:32px;max-width:420px;width:100%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.5);}
.icon{font-size:48px;margin-bottom:8px;}
h1{font-size:22px;margin:0 0 10px;}
p{color:#b0b0cc;font-size:14px;line-height:1.55;margin:0 0 18px;}
.btn{display:inline-block;padding:13px 22px;border:none;border-radius:14px;font-size:15px;font-weight:800;
  cursor:pointer;text-decoration:none;background:linear-gradient(135deg,#00e676,#00bfa5);color:#000;}
.err{color:#ff4081;font-size:13px;font-weight:700;margin-bottom:12px;}
</style>
</head>
<body>
<div class="card">
<?php if ($estado === 'ok'): ?>
  <div class="icon">✅</div>
  <h1>¡Correo confirmado!</h1>
  <p>Tu cuenta ya está activa. Ingresá con tu correo y tu contraseña.</p>
  <a class="btn" href="login.php">▶ Ir a ingresar</a>
<?php elseif ($estado === 'invalido'): ?>
  <div class="icon">⌛</div>
  <h1>El enlace no sirve</h1>
  <p>Puede que haya vencido, que ya lo hayas usado o que pediste uno más nuevo.
     Ingresá con tu correo y tu contraseña: si tu cuenta todavía no está confirmada, vas a poder pedir un enlace nuevo.</p>
  <a class="btn" href="login.php">Ir a ingresar</a>
<?php else: ?>
  <div class="icon">📧</div>
  <h1>Confirmá tu correo</h1>
  <p>Tocá el botón para activar tu cuenta de <?= htmlspecialchars(SITE_NAME) ?>.</p>
  <?php if (!empty($error)): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="POST" action="verificar.php">
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
    <button class="btn" type="submit">✅ Confirmar mi correo</button>
  </form>
<?php endif; ?>
</div>
</body>
</html>
