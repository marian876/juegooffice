<?php
require_once __DIR__ . '/api/config.php';
require_once __DIR__ . '/api/edumeg.php';
require_once __DIR__ . '/admin/helpers.php';

// Dominios permitidos sin aprobación
define('DOMINIOS_AUTO', ['sil.edu.py', 'alumnos.sil.edu.py']);

function dominioPermitido(string $email): bool {
    $partes = explode('@', $email);
    if (count($partes) !== 2) return false;
    return in_array(strtolower($partes[1]), DOMINIOS_AUTO);
}

$error = '';
$info  = '';
$mostrarReenvio = false;   // botón "reenviar correo de confirmación"
if (($_GET['msg'] ?? '') === 'pendiente') {
    $info = '⏳ Tu cuenta todavía no está aprobada.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_valid()) {
        $error = 'Token CSRF inválido. Recargá la página e intentá de nuevo.';
    } else {
        $accion = $_POST['accion'] ?? 'login';

        // ── REGISTRO ──────────────────────────────────────────
        if ($accion === 'registro') {
        $nombre_pila = trim($_POST['nombre_reg'] ?? '');
        $apellido    = trim($_POST['apellido_reg'] ?? '');
        $nombre      = trim($nombre_pila . ' ' . $apellido);
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $curso_id = intval($_POST['curso_id'] ?? 0) ?: null;
        $avatar   = intval($_POST['avatar'] ?? 1);

        if (!$nombre_pila || !$apellido || !$email || !$password || !$curso_id) {
            $error = 'Completá todos los campos.';
        } elseif (!nombrePersonaValido($nombre_pila) || !nombrePersonaValido($apellido)) {
            $error = 'El nombre y el apellido solo pueden tener letras, espacios, puntos, apóstrofos y guiones.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'El correo electrónico no es válido.';
        } elseif (strlen($password) < PASSWORD_MIN_LEN) {
            $error = 'La contraseña debe tener al menos ' . PASSWORD_MIN_LEN . ' caracteres.';
        } elseif (!cursoAbiertoParaMatricula((int)$curso_id)) {
            $error = 'Elegí un curso válido de la lista.';
        } else {
            // Las cuentas del dominio de la escuela se aprueban solas, pero recién cuando la persona
            // confirma que el correo es suyo (enlace por correo). Las demás las aprueba el docente.
            $requiereVerificacion = dominioPermitido($email);
            $pdo = db();
            $existente = $pdo->prepare("
                SELECT id, aprobado, verificacion_token IS NOT NULL AS pendiente_verif,
                       (verificacion_expira IS NULL OR verificacion_expira < NOW()) AS vencido
                FROM eq_alumnos WHERE email=? LIMIT 1
            ");
            $existente->execute([$email]);
            $previo = $existente->fetch();
            if ($previo && !$previo['aprobado'] && $previo['pendiente_verif'] && $previo['vencido']) {
                // Registro anterior que nunca se confirmó y ya venció: se libera el correo.
                $pdo->prepare("DELETE FROM eq_alumnos WHERE id=? AND aprobado=0 AND verificacion_token IS NOT NULL")
                    ->execute([(int)$previo['id']]);
                $previo = null;
            }
            if ($previo && !$previo['aprobado'] && $previo['pendiente_verif']) {
                $error = 'Ya hay un registro esperando confirmación para ese correo. Revisá tu bandeja de entrada '
                       . '(y la carpeta de spam), o ingresá con ese correo y tu contraseña para pedir un enlace nuevo.';
            } elseif ($previo) {
                $error = 'Ese correo ya está registrado. ¿Querés ingresar en cambio?';
            } else {
                try {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $pdo->prepare("INSERT INTO eq_alumnos (nombre, nombre_pila, apellido, email, password_hash, avatar, curso_id, aprobado) VALUES (?,?,?,?,?,?,?,0)")
                        ->execute([$nombre, $nombre_pila, $apellido, $email, $hash, $avatar, $curso_id]);
                    $id = (int)$pdo->lastInsertId();

                    if ($requiereVerificacion) {
                        $token = verificacion_crear_token($pdo, $id);
                        if (verificacion_enviar_correo($email, $nombre_pila, $token)) {
                            $info = '📧 Te enviamos un correo a ' . $email . '. Abrí el enlace para activar tu cuenta '
                                  . '(vence en ' . VERIFICACION_HORAS . ' h). Si no lo ves, revisá la carpeta de spam.';
                        } else {
                            $info = '⚠️ Tu cuenta fue creada, pero no pudimos enviarte el correo de confirmación. '
                                  . 'Intentá ingresar más tarde para pedir otro, o pedile al docente que apruebe tu cuenta.';
                        }
                    } else {
                        $info = '⏳ Tu cuenta fue creada pero requiere aprobación del docente. Te avisarán cuando puedas ingresar.';
                    }
                } catch (PDOException $e) {
                    $error = 'Ese correo ya está registrado. ¿Querés ingresar en cambio?';
                }
            }
        }
    }

    // ── REENVIAR CORREO DE CONFIRMACIÓN ───────────────────
    // Solo para quien acaba de ingresar bien su contraseña (se recuerda en la sesión),
    // así nadie puede usarlo para mandarle correos a otra persona.
    elseif ($accion === 'reenviar_verificacion') {
        $pendienteId = (int)($_SESSION['_verificacion_pendiente_id'] ?? 0);
        if ($pendienteId <= 0) {
            $error = 'Ingresá de nuevo con tu correo y contraseña para pedir el enlace.';
        } elseif ($limitMsg = auth_rate_limit_check('verificacion', (string)$pendienteId, 3)) {
            $error = $limitMsg;
            $mostrarReenvio = true;
        } else {
            $pdo = db();
            $q = $pdo->prepare("SELECT id, nombre_pila, nombre, email FROM eq_alumnos WHERE id=? AND aprobado=0 AND verificacion_token IS NOT NULL");
            $q->execute([$pendienteId]);
            $cuenta = $q->fetch();
            if (!$cuenta) {
                unset($_SESSION['_verificacion_pendiente_id']);
                $info = 'Tu cuenta ya está activa. Ingresá con tu correo y contraseña.';
            } else {
                auth_rate_limit_register_failure('verificacion', (string)$pendienteId);
                $token = verificacion_crear_token($pdo, (int)$cuenta['id']);
                if (verificacion_enviar_correo($cuenta['email'], $cuenta['nombre_pila'] ?: $cuenta['nombre'], $token)) {
                    $info = '📧 Te enviamos un enlace nuevo a ' . $cuenta['email'] . '. Los enlaces anteriores ya no sirven.';
                } else {
                    $error = 'No pudimos enviar el correo. Intentá más tarde o pedile al docente que apruebe tu cuenta.';
                }
                $mostrarReenvio = true;
            }
        }
    }

    // ── LOGIN ─────────────────────────────────────────────
    elseif (isset($accion) && $accion === 'login') {
        $identificador = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        if ($limitMsg = auth_rate_limit_check('login', $identificador)) {
            $error = $limitMsg;
        } else {
            $stmt = db()->prepare("SELECT * FROM eq_alumnos WHERE email=? LIMIT 1");
            $stmt->execute([$identificador]);
            $alumno = $stmt->fetch();
            $claveOk = $alumno && password_verify($password, $alumno['password_hash']);
            $aviso = null;

            // No es la contraseña de este sitio: puede ser la de su cuenta de EduMeg (solo alumnos).
            if (!$claveOk && (!$alumno || ($alumno['rol'] ?? 'alumno') === 'alumno')) {
                $edumeg = edumeg_comprobar($identificador, $password);
                $aviso = $edumeg['aviso'];
                if ($edumeg['alumno']) {
                    $claveOk = true;
                    if (!$alumno) {
                        $cursoId = edumeg_curso($edumeg['alumno'], db()->query("SELECT id, nombre FROM eq_cursos WHERE activo=1 AND matriculacion=1")->fetchAll());
                        if ($cursoId && dominioPermitido($identificador)) {
                            [$nombre_pila, $apellido] = edumeg_nombre($edumeg['alumno']);
                            // La contraseña queda en EduMeg: acá se guarda una al azar que nadie conoce.
                            db()->prepare("INSERT INTO eq_alumnos (nombre, nombre_pila, apellido, email, password_hash, avatar, curso_id, aprobado) VALUES (?,?,?,?,?,1,?,1)")
                                ->execute([trim($nombre_pila . ' ' . $apellido), $nombre_pila, $apellido, $identificador, password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT), $cursoId]);
                            $stmt->execute([$identificador]);
                            $alumno = $stmt->fetch();
                        } else {
                            $aviso = 'Tu curso de EduMeg no está habilitado en este sitio. Pedí ayuda a tu docente.';
                        }
                    }
                }
            }

            if ($aviso !== null) {
                $error = $aviso;
            } elseif (!$claveOk) {
                // Mismo mensaje en ambos casos: no revelar qué correos están registrados.
                auth_rate_limit_register_failure('login', $identificador);
                $error = 'Correo o contraseña incorrectos.';
            } elseif (!$alumno['aprobado'] && !empty($alumno['verificacion_token'])) {
                $_SESSION['_verificacion_pendiente_id'] = (int)$alumno['id'];
                $mostrarReenvio = true;
                $error = 'Todavía no confirmaste tu correo. Abrí el enlace que te enviamos a ' . $alumno['email']
                       . ' o pedí uno nuevo.';
            } elseif (!$alumno['aprobado']) {
                $error = '⏳ Tu cuenta aún no fue aprobada por el docente. Intentá más tarde.';
            } else {
                unset($_SESSION['_verificacion_pendiente_id']);
                auth_rate_limit_clear('login', $identificador);
                sesion_iniciada_correctamente();
                if (in_array(($alumno['rol'] ?? 'alumno'), ['profesor', 'administrador'], true)) {
                    $_SESSION['admin'] = true;
                    $_SESSION['admin_nombre'] = $alumno['nombre'];
                    $_SESSION['admin_id'] = (int)$alumno['id'];
                    $_SESSION['admin_rol'] = $alumno['rol'];
                    // Antes los permisos configurados se ignoraban al entrar por acá.
                    $_SESSION['admin_permisos'] = admin_normalizar_permisos($alumno['admin_permisos'] ?? null, $alumno['rol']);
                    header('Location: admin/index.php'); exit;
                } else {
                    $_SESSION['alumno'] = alumno_para_sesion($alumno);
                    // Racha semanal
                    $hoy            = date('Y-m-d');
                    $semanaActual   = semanaClave();
                    $semanaAnterior = semanaClave(strtotime('-1 week'));
                    $ultimaSemana   = $alumno['ultima_semana'] ?? null;
                    if ($ultimaSemana !== $semanaActual) {
                        $racha = ($ultimaSemana === $semanaAnterior) ? $alumno['racha']+1 : 1;
                        db()->prepare("UPDATE eq_alumnos SET racha=?, ultimo_acceso=?, ultima_semana=? WHERE id=?")
                            ->execute([$racha, $hoy, $semanaActual, $alumno['id']]);
                        $_SESSION['alumno']['racha'] = $racha;
                    }
                    header('Location: index.php'); exit;
                }
            }
        }
    }
    }
}

$avatares = ['🦊','🐼','🦁','🐸','🐧','🦄','🐺','🤖','👾','🎮'];
$cursos   = db()->query("SELECT * FROM eq_cursos WHERE activo=1 AND matriculacion=1 ORDER BY nombre")->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Excel Quest — Ingresar</title>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800;900&display=swap" rel="stylesheet">
<style>
:root{--bg:#0d0d1a;--card:rgba(255,255,255,0.07);--border:rgba(255,255,255,0.1);
  --green:#00e676;--blue:#448aff;--yellow:#ffd740;--pink:#ff4081;--text:#f0f0ff;--muted:#8888aa;}
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'Nunito',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;
  display:flex;align-items:center;justify-content:center;padding:20px;
  background-image:radial-gradient(ellipse at 20% 50%,rgba(68,138,255,0.12) 0%,transparent 60%),
                   radial-gradient(ellipse at 80% 20%,rgba(224,64,251,0.1) 0%,transparent 50%);}
.stars{position:fixed;inset:0;pointer-events:none;overflow:hidden;}
.star{position:absolute;border-radius:50%;background:#fff;animation:twinkle 3s infinite;}
@keyframes twinkle{0%,100%{opacity:.2;transform:scale(1);}50%{opacity:.8;transform:scale(1.4);}}
.card{background:var(--card);border:1px solid var(--border);border-radius:28px;
  padding:36px;width:100%;max-width:440px;backdrop-filter:blur(20px);
  box-shadow:0 20px 60px rgba(0,0,0,0.5);}
.logo{text-align:center;margin-bottom:24px;}
.logo .icon{font-size:48px;display:block;animation:bounce 2s infinite;}
@keyframes bounce{0%,100%{transform:translateY(0);}50%{transform:translateY(-8px);}}
.logo h1{font-size:26px;font-weight:900;background:linear-gradient(135deg,var(--green),var(--blue));
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;}
.logo p{color:var(--muted);font-size:13px;margin-top:4px;}
.tabs{display:flex;background:rgba(0,0,0,0.3);border-radius:14px;padding:4px;margin-bottom:20px;gap:4px;}
.tab{flex:1;padding:10px;text-align:center;border-radius:10px;font-size:14px;font-weight:800;
  cursor:pointer;transition:all .2s;color:var(--muted);}
.tab.active{background:var(--green);color:#000;}
.field{margin-bottom:14px;}
.field label{display:block;font-size:12px;font-weight:800;color:var(--muted);
  text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px;}
.field input{width:100%;padding:12px 16px;background:rgba(255,255,255,0.06);
  border:1.5px solid var(--border);border-radius:12px;color:var(--text);
  font-size:14px;font-family:'Nunito',sans-serif;outline:none;transition:border-color .2s;}
.field input:focus{border-color:var(--green);}
.field input::placeholder{color:var(--muted);}

/* Dominio hint */
.email-wrap{position:relative;}
.email-wrap input{padding-right:140px;}
.dominio-badge{position:absolute;right:12px;top:50%;transform:translateY(-50%);
  font-size:11px;font-weight:800;padding:3px 8px;border-radius:10px;pointer-events:none;}
.dominio-badge.ok{background:rgba(0,230,118,0.15);color:var(--green);}
.dominio-badge.warn{background:rgba(255,215,64,0.15);color:var(--yellow);}
.dominio-badge.hidden{display:none;}

/* Cursos */
.cursos-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:8px;margin-top:6px;}
.curso-opt{padding:10px 8px;background:rgba(255,255,255,0.05);border:2px solid var(--border);
  border-radius:12px;font-size:13px;font-weight:800;text-align:center;cursor:pointer;
  transition:all .2s;color:var(--muted);}
.curso-opt:hover{border-color:rgba(0,230,118,0.4);color:var(--text);}
.curso-opt.selected{border-color:var(--green);background:rgba(0,230,118,0.12);color:var(--green);}

/* Avatares */
.avatars-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:8px;margin-top:6px;}
.avatar-opt{width:100%;aspect-ratio:1;background:rgba(255,255,255,0.06);border:2px solid var(--border);
  border-radius:12px;font-size:24px;display:flex;align-items:center;justify-content:center;
  cursor:pointer;transition:all .2s;}
.avatar-opt.selected{border-color:var(--green);background:rgba(0,230,118,0.15);transform:scale(1.1);}

.btn{width:100%;padding:13px;background:linear-gradient(135deg,var(--green),#00bfa5);
  border:none;border-radius:14px;color:#000;font-size:15px;font-weight:900;
  cursor:pointer;transition:all .2s;margin-top:8px;font-family:'Nunito',sans-serif;}
.btn:hover{transform:translateY(-2px);box-shadow:0 8px 24px rgba(0,230,118,0.35);}
.error{background:rgba(255,64,129,0.15);border:1px solid rgba(255,64,129,0.4);
  border-radius:10px;padding:10px 14px;font-size:13px;font-weight:700;color:var(--pink);
  margin-bottom:16px;text-align:center;}
.info{background:rgba(255,215,64,0.1);border:1px solid rgba(255,215,64,0.3);
  border-radius:10px;padding:14px;font-size:13px;font-weight:700;color:var(--yellow);
  margin-bottom:16px;text-align:center;line-height:1.5;}
.panel{display:none;} .panel.active{display:block;}
.warn-note{font-size:11px;color:var(--yellow);margin-top:6px;font-weight:700;}
</style>
</head>
<body>
<div class="stars" id="stars"></div>
<div class="card">
  <div class="logo">
    <span class="icon">📊</span>
    <h1>Excel Quest</h1>
    <p>Aprendé Excel jugando 🎮</p>
  </div>

  <?php if($error): ?>
  <div class="error">⚠️ <?= htmlspecialchars($error) ?></div>
  <?php endif; ?>
  <?php if($info): ?>
  <div class="info"><?= htmlspecialchars($info) ?></div>
  <?php endif; ?>
  <?php if($mostrarReenvio): ?>
  <form method="POST" style="margin:-6px 0 16px;">
    <?= csrf_field() ?>
    <input type="hidden" name="accion" value="reenviar_verificacion">
    <button class="btn" type="submit" style="margin-top:0;background:rgba(255,255,255,0.1);color:var(--text);">📨 Reenviar correo de confirmación</button>
  </form>
  <?php endif; ?>

  <div class="tabs">
    <div class="tab active" onclick="switchTab('login')">Ingresar</div>
    <div class="tab" onclick="switchTab('registro')">Registrarse</div>
  </div>

  <!-- ── LOGIN ── -->
  <div class="panel active" id="panel-login">
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="login">
      <div class="field">
        <label>Correo institucional o usuario</label>
        <input type="text" name="email" placeholder="tu@sil.edu.py o admin"
          autocomplete="username" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
      </div>
      <div class="field">
        <label>Contraseña</label>
        <input type="password" name="password" placeholder="••••••" autocomplete="current-password">
      </div>
      <button class="btn" type="submit">▶ Entrar al juego</button>
    </form>
  </div>

  <!-- ── REGISTRO ── -->
  <div class="panel" id="panel-registro">
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="accion" value="registro">
      <input type="hidden" name="avatar"   id="avatar-val"  value="1">
      <input type="hidden" name="curso_id" id="curso-val"   value="">

      <div class="field" style="display:flex;gap:12px;">
        <div style="flex:1;">
          <label>Nombre *</label>
          <input name="nombre_reg" placeholder="Ej: Sofía" required style="width:100%;">
        </div>
        <div style="flex:1;">
          <label>Apellido *</label>
          <input name="apellido_reg" placeholder="Ej: González" required style="width:100%;">
        </div>
      </div>

      <div class="field">
        <label>Correo institucional *</label>
        <div class="email-wrap">
          <input type="email" name="email" id="email-input"
            placeholder="tu@sil.edu.py" required oninput="checkDominio(this.value)">
          <span class="dominio-badge hidden" id="dominio-badge"></span>
        </div>
        <div class="warn-note" id="dominio-warn" style="display:none;">
          ⚠️ Este correo requiere aprobación del docente antes de poder ingresar.
        </div>
      </div>

      <div class="field">
        <label>Contraseña *</label>
        <input type="password" name="password" placeholder="mínimo 8 caracteres" required minlength="8">
      </div>

      <div class="field">
        <label>Tu curso *</label>
        <?php if(empty($cursos)): ?>
        <div style="font-size:13px;color:var(--muted);padding:12px;background:rgba(255,255,255,0.04);border-radius:10px;border:1px solid var(--border);">
          ⚠️ No hay cursos disponibles. Pedile a tu docente que los configure.
        </div>
        <?php else: ?>
        <div class="cursos-grid">
          <?php foreach($cursos as $c): ?>
          <div class="curso-opt" onclick="selectCurso(<?= $c['id'] ?>, this)">
            🎓 <?= htmlspecialchars($c['nombre']) ?>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <div class="field">
        <label>Elegí tu avatar</label>
        <div class="avatars-grid">
          <?php foreach($avatares as $i=>$av): ?>
          <div class="avatar-opt <?= $i===0?'selected':'' ?>"
            onclick="selectAvatar(<?= $i+1 ?>, this)"><?= $av ?></div>
          <?php endforeach; ?>
        </div>
      </div>

      <button class="btn" type="submit">🚀 Crear cuenta</button>
    </form>
  </div>
</div>

<script>
// Estrellas
const s = document.getElementById('stars');
for(let i=0;i<60;i++){
  const el=document.createElement('div'); el.className='star';
  const size=Math.random()*2+1;
  el.style.cssText=`width:${size}px;height:${size}px;left:${Math.random()*100}%;top:${Math.random()*100}%;animation-delay:${Math.random()*3}s;animation-duration:${2+Math.random()*3}s;`;
  s.appendChild(el);
}

function switchTab(t) {
  document.querySelectorAll('.tab').forEach((el,i)=>el.classList.toggle('active',i===(t==='login'?0:1)));
  document.querySelectorAll('.panel').forEach((el,i)=>el.classList.toggle('active',i===(t==='login'?0:1)));
}

function selectAvatar(n, el) {
  document.getElementById('avatar-val').value = n;
  document.querySelectorAll('.avatar-opt').forEach(e=>e.classList.remove('selected'));
  el.classList.add('selected');
}

function selectCurso(n, el) {
  document.getElementById('curso-val').value = n;
  document.querySelectorAll('.curso-opt').forEach(e=>e.classList.remove('selected'));
  el.classList.add('selected');
}

// Validación de dominio en tiempo real
const dominiosAuto = ['sil.edu.py', 'alumnos.sil.edu.py'];
function checkDominio(email) {
  const badge = document.getElementById('dominio-badge');
  const warn  = document.getElementById('dominio-warn');
  if (!email || !email.includes('@')) {
    badge.className = 'dominio-badge hidden'; warn.style.display = 'none'; return;
  }
  const dominio = email.split('@')[1]?.toLowerCase();
  if (dominiosAuto.includes(dominio)) {
    badge.className = 'dominio-badge ok'; badge.textContent = '✅ Acceso directo';
    warn.style.display = 'none';
  } else {
    badge.className = 'dominio-badge warn'; badge.textContent = '⏳ Requiere aprobación';
    warn.style.display = 'block';
  }
}

// Si venía un error de registro, mostrar esa pestaña
<?php if($error && ($_POST['accion'] ?? '') === 'registro'): ?>
switchTab('registro');
<?php endif; ?>
</script>
<?= csrf_inject_script() ?>
</body>
</html>
