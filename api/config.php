<?php
// ============================================================
//  EXCEL QUEST — Configuración
//  ⚠️  Guardá las credenciales sensibles en un archivo .env local o en
//     variables de entorno del servidor. Nunca commitées `.env`.
// ============================================================

function load_env_file(string $path): void
{
  if (!file_exists($path) || !is_readable($path)) {
    return;
  }
  $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
  if ($lines === false) {
    return;
  }
  foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) {
      continue;
    }
    if (!str_contains($line, '=')) {
      continue;
    }
    [$name, $value] = explode('=', $line, 2);
    $name = trim($name);
    $value = trim($value);
    if ($name === '') {
      continue;
    }
    if (getenv($name) === false) {
      putenv(sprintf('%s=%s', $name, $value));
      $_ENV[$name] = $value;
      $_SERVER[$name] = $value;
    }
  }
}

function env(string $key, $default = null): ?string
{
  $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
  if ($value === false || $value === null) {
    return $default;
  }
  return $value;
}

function env_required(string $key): string
{
  $value = env($key);
  if ($value === null || $value === '') {
    http_response_code(500);
    die(json_encode([
      'error' => 'Configuración incompleta: falta ' . $key . '. Subí el archivo .env al servidor o configurá la variable en Hostinger.'
    ], JSON_UNESCAPED_UNICODE));
  }
  return $value;
}

load_env_file(dirname(__DIR__, 2) . '/.env');
load_env_file(__DIR__ . '/../.env');

define('DB_HOST', env('DB_HOST', 'localhost'));
define('DB_NAME', env_required('DB_NAME'));
define('DB_USER', env_required('DB_USER'));
define('DB_PASS', env_required('DB_PASS'));
define('DB_CHARSET', env('DB_CHARSET', 'utf8mb4'));

define('APP_SECRET', env('APP_SECRET', DB_PASS));

define('SITE_URL', rtrim((string) env('SITE_URL', 'http://localhost'), '/'));
define('SITE_NAME', env('SITE_NAME', 'Excel Quest'));

function app_env(): string
{
  return strtolower((string) env('APP_ENV', 'production'));
}

function app_is_production(): bool
{
  return !in_array(app_env(), ['local', 'dev', 'development', 'test'], true);
}

function security_headers(): void
{
  if (headers_sent()) {
    return;
  }

  header('X-Content-Type-Options: nosniff');
  header('X-Frame-Options: SAMEORIGIN');
  header('Referrer-Policy: strict-origin-when-cross-origin');
  header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');

  $csp = [
    "default-src 'self'",
    "script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com",
    "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
    "font-src 'self' https://fonts.gstatic.com data:",
    "img-src 'self' data: blob:",
    "connect-src 'self'",
    "frame-src 'self' blob:",
    "frame-ancestors 'self'",
    "form-action 'self'",
    "base-uri 'self'",
    "object-src 'none'",
  ];
  header('Content-Security-Policy: ' . implode('; ', $csp));
}

security_headers();

// Sesión
if (session_status() === PHP_SESSION_NONE) {
  ini_set('session.use_strict_mode', '1');
  ini_set('session.use_only_cookies', '1');
  ini_set('session.use_trans_sid', '0');

  $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

  // Cookie "host-only" (sin domain): no depende del header Host que manda el cliente.
  session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
  ]);

  session_start();
  if (empty($_SESSION['_session_initialized'])) {
    session_regenerate_id(true);
    $_SESSION['_session_initialized'] = true;
  }
}

if (empty($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
  $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
}

function no_cache_headers(): void
{
  if (headers_sent()) {
    return;
  }
  header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
  header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
  header('Pragma: no-cache');
}

no_cache_headers();

function csrf_regenerate_token(): string
{
  $history = $_SESSION['_csrf_token_history'] ?? [];
  if (!is_array($history)) {
    $history = [];
  }
  if (!empty($_SESSION['_csrf_token']) && is_string($_SESSION['_csrf_token'])) {
    $_SESSION['_csrf_previous_token'] = $_SESSION['_csrf_token'];
    array_unshift($history, $_SESSION['_csrf_token']);
  }
  $_SESSION['_csrf_token_history'] = array_slice(array_values(array_unique(array_filter($history, 'is_string'))), 0, 8);
  $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
  return $_SESSION['_csrf_token'];
}

/**
 * Llamar justo después de un login correcto: cambia el id de sesión (evita fijación de sesión)
 * y renueva el token CSRF.
 */
function sesion_iniciada_correctamente(): void
{
  session_regenerate_id(true);
  csrf_regenerate_token();
}

/** Fila de eq_alumnos lista para guardar en $_SESSION: sin hash de contraseña ni permisos internos. */
function alumno_para_sesion(array $row): array
{
  unset($row['password_hash'], $row['admin_permisos'], $row['verificacion_token'], $row['verificacion_expira']);
  return $row;
}

const PASSWORD_MIN_LEN = 8;

function csrf_token(): string
{
  return $_SESSION['_csrf_token'] ?? '';
}

function cerrar_sesion(string $redirect = 'login.php'): void
{
  $_SESSION = [];

  if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    $cookie = [
      'expires' => time() - 42000,
      'path' => $params['path'] ?? '/',
      'secure' => (bool)($params['secure'] ?? false),
      'httponly' => (bool)($params['httponly'] ?? true),
      'samesite' => $params['samesite'] ?? 'Lax',
    ];
    $domain = $params['domain'] ?? '';
    if ($domain !== '') {
      setcookie(session_name(), '', $cookie + ['domain' => $domain]);
    }
    setcookie(session_name(), '', $cookie);
  }

  session_destroy();
  no_cache_headers();
  header('Location: ' . $redirect);
  exit;
}

function csrf_field(): string
{
  return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function csrf_token_valid(): bool
{
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    return true;
  }
  $token = $_POST['csrf_token'] ?? '';
  if (!is_string($token) || $token === '') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
  }
  if (!is_string($token) || $token === '') {
    return false;
  }
  if (hash_equals((string) csrf_token(), $token)) {
    return true;
  }
  $previous = $_SESSION['_csrf_previous_token'] ?? '';
  if (is_string($previous) && $previous !== '' && hash_equals($previous, $token)) {
    return true;
  }
  $history = $_SESSION['_csrf_token_history'] ?? [];
  if (!is_array($history)) {
    return false;
  }
  foreach ($history as $oldToken) {
    if (is_string($oldToken) && $oldToken !== '' && hash_equals($oldToken, $token)) {
      return true;
    }
  }
  return false;
}

function request_same_origin_valid(): bool
{
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    return true;
  }

  $host = $_SERVER['HTTP_HOST'] ?? '';
  $host = preg_replace('/:\d+$/', '', strtolower((string)$host));
  if ($host === '') {
    return false;
  }

  foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
    $value = $_SERVER[$header] ?? '';
    if (!is_string($value) || trim($value) === '') {
      continue;
    }
    $originHost = parse_url($value, PHP_URL_HOST);
    if (!is_string($originHost) || strtolower($originHost) !== $host) {
      return false;
    }
  }

  return true;
}

function require_csrf(bool $requireSameOrigin = false): void
{
  if (!csrf_token_valid()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Token CSRF inválido']);
    exit;
  }
  if ($requireSameOrigin && !request_same_origin_valid()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Origen de solicitud inválido']);
    exit;
  }
}

// ── Límite de intentos de login ─────────────────────────────
// Se guarda en la base de datos (no en la sesión), así borrar la cookie no reinicia el contador.
// Dos límites: por cuenta+IP (8 fallos / 15 min) y por IP sola (40 fallos / 15 min).

function auth_rate_limit_ip(): string
{
  return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

function auth_rate_limit_key(string $scope, string $identifier): string
{
  return $scope . ':' . hash('sha256', strtolower(trim($identifier)) . '|' . auth_rate_limit_ip());
}

function auth_rate_limit_check(string $scope, string $identifier, int $maxAttempts = 8, int $windowSeconds = 900): ?string
{
  try {
    $pdo = db();
    // Todo se calcula con el reloj de MySQL (NOW()): PHP y MySQL pueden estar en zonas horarias distintas.
    $q = $pdo->prepare("
      SELECT COUNT(*), COALESCE(MAX(TIMESTAMPDIFF(SECOND, fecha, NOW())), 0)
      FROM eq_login_intentos WHERE clave=? AND fecha >= NOW() - INTERVAL ? SECOND
    ");
    $q->execute([auth_rate_limit_key($scope, $identifier), $windowSeconds]);
    [$porCuenta, $segundosDesdePrimero] = $q->fetch(PDO::FETCH_NUM);
    $q = $pdo->prepare("SELECT COUNT(*) FROM eq_login_intentos WHERE ip=? AND fecha >= NOW() - INTERVAL ? SECOND");
    $q->execute([auth_rate_limit_ip(), $windowSeconds]);
    $porIp = (int) $q->fetchColumn();
  } catch (Throwable $e) {
    error_log('[ExcelQuest][rate-limit] ' . $e->getMessage());
    return null;
  }
  if ((int) $porCuenta >= $maxAttempts || $porIp >= $maxAttempts * 5) {
    $retry = max(1, (int) ceil(($windowSeconds - (int) $segundosDesdePrimero) / 60));
    return 'Demasiados intentos fallidos. Esperá ' . $retry . ' min e intentá de nuevo.';
  }
  return null;
}

function auth_rate_limit_register_failure(string $scope, string $identifier): void
{
  try {
    $pdo = db();
    $pdo->prepare("INSERT INTO eq_login_intentos (clave, ip) VALUES (?, ?)")
      ->execute([auth_rate_limit_key($scope, $identifier), auth_rate_limit_ip()]);
    // Limpieza ocasional de registros viejos.
    if (random_int(1, 50) === 1) {
      $pdo->exec("DELETE FROM eq_login_intentos WHERE fecha < (NOW() - INTERVAL 1 DAY)");
    }
  } catch (Throwable $e) {
    error_log('[ExcelQuest][rate-limit] ' . $e->getMessage());
  }
}

function auth_rate_limit_clear(string $scope, string $identifier): void
{
  try {
    db()->prepare("DELETE FROM eq_login_intentos WHERE clave=?")->execute([auth_rate_limit_key($scope, $identifier)]);
  } catch (Throwable $e) {
  }
}

function lesson_attempt_signature(string $attemptId, array $attempt): string
{
  $secret = APP_SECRET . '|' . csrf_token();
  $payload = implode('|', [
    $attemptId,
    (int) ($attempt['alumno_id'] ?? 0),
    (int) ($attempt['leccion_id'] ?? 0),
    (int) ($attempt['xp_max'] ?? 0),
    (int) ($attempt['issued_at'] ?? 0),
  ]);
  return hash_hmac('sha256', $payload, $secret);
}

function lesson_attempt_issue(int $alumnoId, int $leccionId, int $xpMax): array
{
  $now = time();
  $attempts = $_SESSION['_lesson_attempts'] ?? [];
  if (!is_array($attempts)) {
    $attempts = [];
  }
  foreach ($attempts as $id => $attempt) {
    if (!is_array($attempt) || (int) ($attempt['expires_at'] ?? 0) < $now) {
      unset($attempts[$id]);
    }
  }

  $attemptId = bin2hex(random_bytes(16));
  $attempt = [
    'alumno_id' => $alumnoId,
    'leccion_id' => $leccionId,
    'xp_max' => max(0, $xpMax),
    'issued_at' => $now,
    'expires_at' => $now + 7200,
    'min_seconds' => max(8, min(45, (int) ceil(max(1, $xpMax) / 20))),
    'used' => false,
  ];
  $attempts[$attemptId] = $attempt;
  $_SESSION['_lesson_attempts'] = $attempts;

  return [
    'id' => $attemptId,
    'token' => lesson_attempt_signature($attemptId, $attempt),
    'min_seconds' => $attempt['min_seconds'],
  ];
}

function lesson_attempt_validate(int $alumnoId, int $leccionId, int $xpMax, string $attemptId, string $token, int $segundos, int $interacciones): array
{
  $attempts = $_SESSION['_lesson_attempts'] ?? [];
  $attempt = is_array($attempts) ? ($attempts[$attemptId] ?? null) : null;
  if (!is_array($attempt)) {
    return ['ok' => false, 'error' => 'Intento inválido o vencido'];
  }
  if (!empty($attempt['used'])) {
    return ['ok' => false, 'error' => 'Este intento ya fue guardado'];
  }
  if ((int) ($attempt['expires_at'] ?? 0) < time()) {
    return ['ok' => false, 'error' => 'Intento vencido'];
  }
  if ((int) $attempt['alumno_id'] !== $alumnoId || (int) $attempt['leccion_id'] !== $leccionId || (int) $attempt['xp_max'] !== $xpMax) {
    return ['ok' => false, 'error' => 'Intento no corresponde a esta lección'];
  }
  if (!hash_equals(lesson_attempt_signature($attemptId, $attempt), $token)) {
    return ['ok' => false, 'error' => 'Firma de intento inválida'];
  }
  if ($segundos < (int) ($attempt['min_seconds'] ?? 8)) {
    return ['ok' => false, 'error' => 'Intento demasiado rápido'];
  }
  if ($interacciones < 2) {
    return ['ok' => false, 'error' => 'Intento sin actividad suficiente'];
  }
  return ['ok' => true, 'attempt' => $attempt];
}

function lesson_attempt_mark_used(string $attemptId): void
{
  if (!isset($_SESSION['_lesson_attempts']) || !is_array($_SESSION['_lesson_attempts'])) {
    return;
  }
  if (isset($_SESSION['_lesson_attempts'][$attemptId]) && is_array($_SESSION['_lesson_attempts'][$attemptId])) {
    $_SESSION['_lesson_attempts'][$attemptId]['used'] = true;
  }
}

function csrf_inject_script(): string
{
  $token = json_encode(csrf_token());
  return '<script>(function(){
    var token = ' . $token . ';
    function ensureToken(form) {
      if (!form || String(form.method || "").toLowerCase() !== "post") return;
      var input = form.querySelector("input[name=csrf_token]");
      if (!input) {
        input = document.createElement("input");
        input.type = "hidden";
        input.name = "csrf_token";
        form.appendChild(input);
      }
      input.value = token;
    }
    function injectCsrf() {
      document.querySelectorAll("form").forEach(ensureToken);
    }
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", injectCsrf);
    } else {
      injectCsrf();
    }
    document.addEventListener("submit", function(event) {
      ensureToken(event.target);
    }, true);
    new MutationObserver(function() { injectCsrf(); }).observe(document.documentElement, { childList: true, subtree: true });
  })();</script>';
}

function cache_get(string $key, int $ttl = 30): ?array
{
  $safeKey = preg_replace('/[^a-z0-9_\-]/i', '_', $key);
  $cacheFile = sys_get_temp_dir() . '/eq_cache_' . $safeKey . '.json';
  if (!file_exists($cacheFile)) {
    return null;
  }
  $data = json_decode(@file_get_contents($cacheFile), true);
  if (!is_array($data) || !isset($data['expires']) || !isset($data['payload'])) {
    @unlink($cacheFile);
    return null;
  }
  if (time() > (int) $data['expires']) {
    @unlink($cacheFile);
    return null;
  }
  return $data['payload'];
}

function cache_set(string $key, array $value, int $ttl = 30): void
{
  $safeKey = preg_replace('/[^a-z0-9_\-]/i', '_', $key);
  $cacheFile = sys_get_temp_dir() . '/eq_cache_' . $safeKey . '.json';
  $payload = ['expires' => time() + $ttl, 'payload' => $value];
  @file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function ensureRankingIndexes(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked) {
    return;
  }
  $checked = true;
  try {
    $hasCursoXp = $pdo->query("SHOW INDEX FROM eq_alumnos WHERE Key_name='idx_curso_xp'")->fetchAll();
    if (!$hasCursoXp) {
      $pdo->exec('ALTER TABLE eq_alumnos ADD INDEX idx_curso_xp (curso_id, xp)');
    }
  } catch (Throwable $e) {
  }
  try {
    $hasAlumnoCompletado = $pdo->query("SHOW INDEX FROM eq_progreso WHERE Key_name='idx_alumno_completado'")->fetchAll();
    if (!$hasAlumnoCompletado) {
      $pdo->exec('ALTER TABLE eq_progreso ADD INDEX idx_alumno_completado (alumno_id, completado)');
    }
  } catch (Throwable $e) {
  }
  try {
    $hasLeccionAlumnoCompletado = $pdo->query("SHOW INDEX FROM eq_progreso WHERE Key_name='idx_leccion_alumno_completado'")->fetchAll();
    if (!$hasLeccionAlumnoCompletado) {
      $pdo->exec('ALTER TABLE eq_progreso ADD INDEX idx_leccion_alumno_completado (leccion_id, alumno_id, completado)');
    }
  } catch (Throwable $e) {
  }
}

// ── Esquema de la base ───────────────────────────────────────
// Las funciones ensure*() agregan columnas/tablas que faltan. Antes corrían en cada visita
// (decenas de SHOW COLUMNS por página). Ahora corren una sola vez y se deja un archivo marcador;
// para forzar otra revisión, subí EQ_SCHEMA_VERSION o borrá el marcador.
const EQ_SCHEMA_VERSION = 4;

function eq_schema_marker_file(): string
{
  return sys_get_temp_dir() . '/eq_schema_' . md5(DB_HOST . '|' . DB_NAME) . '_v' . EQ_SCHEMA_VERSION;
}

function eq_schema_ready(?bool $set = null): bool
{
  static $ready = false;
  if ($set !== null)
    $ready = $set;
  return $ready;
}

function ensureSchema(PDO $pdo): void
{
  eq_schema_ready(false);
  ensureRankingIndexes($pdo);
  ensureAdminRoleEnum($pdo);
  ensureAdminPermisosColumn($pdo);
  ensureAvatarCustomColumn($pdo);
  ensureMapBackgroundSettings($pdo);
  ensureCourseContentControls($pdo);
  ensureLessonTypeColumn($pdo);
  ensureCapturaIntentosTable($pdo);
  ensureCapturaPoliticas($pdo);
  ensureLoginIntentosTable($pdo);
  ensureEmailVerificacionColumns($pdo);
  ensurePresenciaTable($pdo);
  eq_schema_ready(true);
  @file_put_contents(eq_schema_marker_file(), date('c'));
}

function db(): PDO
{
  static $pdo = null;
  if ($pdo)
    return $pdo;
  $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
  try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if (is_file(eq_schema_marker_file())) {
      eq_schema_ready(true);
    } else {
      ensureSchema($pdo);
    }
  } catch (PDOException $e) {
    error_log('[ExcelQuest][DB] ' . $e->getMessage());
    http_response_code(500);
    if (!headers_sent()) {
      header('Content-Type: application/json; charset=utf-8');
    }
    $message = app_is_production()
      ? 'No se pudo conectar con la base de datos. Intentá nuevamente en unos minutos.'
      : 'Error de BD: ' . $e->getMessage();
    die(json_encode(['error' => $message], JSON_UNESCAPED_UNICODE));
  }
  return $pdo;
}

function ensureAvatarCustomColumn(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked)
    return;
  $checked = true;
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'avatar_custom'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN avatar_custom VARCHAR(16) NULL DEFAULT NULL AFTER avatar");
    }
  } catch (Throwable $e) {
    // Si el usuario de BD no puede alterar la tabla, el sistema sigue usando avatares predefinidos.
  }
}

function ensureMapBackgroundSettings(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked)
    return;
  $checked = true;
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_cursos LIKE 'fondo_mapa'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_cursos ADD COLUMN fondo_mapa VARCHAR(255) NULL DEFAULT NULL");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_cursos LIKE 'permitir_fondo_alumno'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_cursos ADD COLUMN permitir_fondo_alumno TINYINT(1) NOT NULL DEFAULT 0");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'fondo_mapa'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN fondo_mapa VARCHAR(255) NULL DEFAULT NULL");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'fondo_mapa_archivo'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN fondo_mapa_archivo VARCHAR(255) NULL DEFAULT NULL");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'fondo_mapa_nombre'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN fondo_mapa_nombre VARCHAR(160) NULL DEFAULT NULL");
    }
  } catch (Throwable $e) {
  }
}

function ensureCourseContentControls(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked)
    return;
  $checked = true;
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_curso_temas LIKE 'activa'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_curso_temas ADD COLUMN activa TINYINT(1) NOT NULL DEFAULT 1");
    }
  } catch (Throwable $e) {
  }
  try {
    $pdo->exec("
      CREATE TABLE IF NOT EXISTS eq_curso_unidades (
        curso_id INT NOT NULL,
        unidad_id INT NOT NULL,
        activa TINYINT(1) NOT NULL DEFAULT 1,
        cerrada TINYINT(1) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (curso_id, unidad_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
  } catch (Throwable $e) {
  }
}

function ensureLessonTypeColumn(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked)
    return;
  $checked = true;
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_lecciones LIKE 'tipo'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_lecciones ADD COLUMN tipo ENUM('contenido','evaluacion') NOT NULL DEFAULT 'contenido' AFTER descripcion");
    }
  } catch (Throwable $e) {
  }
}

function ensureAdminRoleEnum(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'rol'")->fetch();
        $type = $col['Type'] ?? '';
        if (is_string($type) && !str_contains($type, "'administrador'")) {
            $pdo->exec("ALTER TABLE eq_alumnos MODIFY rol ENUM('alumno','profesor','administrador') NOT NULL DEFAULT 'alumno'");
        }
    } catch (Throwable $e) {}
}

function ensureAdminPermisosColumn(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'admin_permisos'")->fetchAll();
        if (!$cols) {
            $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN admin_permisos TEXT NULL DEFAULT NULL AFTER rol");
        }
    } catch (Throwable $e) {}
}

function courseUnitStates(PDO $pdo, int $cursoId): array
{
  ensureCourseContentControls($pdo);
  if ($cursoId <= 0)
    return [];
  try {
    $q = $pdo->prepare("SELECT unidad_id, activa, cerrada FROM eq_curso_unidades WHERE curso_id=?");
    $q->execute([$cursoId]);
    $rows = [];
    foreach ($q->fetchAll() as $row) {
      $rows[(int) $row['unidad_id']] = [
        'activa' => (int) ($row['activa'] ?? 1),
        'cerrada' => (int) ($row['cerrada'] ?? 0),
      ];
    }
    return $rows;
  } catch (Throwable $e) {
    return [];
  }
}

function courseUnitState(array $states, int $unidadId): array
{
  return $states[$unidadId] ?? ['activa' => 1, 'cerrada' => 0];
}

function courseLessonCanWork(PDO $pdo, int $cursoId, int $leccionId): bool
{
  ensureCourseContentControls($pdo);
  if ($cursoId <= 0 || $leccionId <= 0)
    return false;
  try {
    $q = $pdo->prepare("
      SELECT l.unidad_id, COALESCE(cu.activa,1) AS unidad_activa, COALESCE(cu.cerrada,0) AS unidad_cerrada,
             COALESCE(ct.activa,1) AS tema_activo
      FROM eq_lecciones l
      JOIN eq_curso_lecciones cl ON cl.leccion_id=l.id AND cl.curso_id=? AND cl.activa=1
      LEFT JOIN eq_unidades u ON u.id=l.unidad_id
      LEFT JOIN eq_curso_unidades cu ON cu.unidad_id=u.id AND cu.curso_id=?
      LEFT JOIN eq_curso_temas ct ON ct.tema_id=u.tema_id AND ct.curso_id=?
      WHERE l.id=? AND l.activa=1
      LIMIT 1
    ");
    $q->execute([$cursoId, $cursoId, $cursoId, $leccionId]);
    $row = $q->fetch();
    if (!$row)
      return false;
    if ((int) ($row['tema_activo'] ?? 1) !== 1)
      return false;
    if ((int) ($row['unidad_activa'] ?? 1) !== 1)
      return false;
    if ((int) ($row['unidad_cerrada'] ?? 0) === 1)
      return false;
    return true;
  } catch (Throwable $e) {
    // Ante un error de BD, no habilitar la lección (fallar cerrado).
    error_log('[ExcelQuest][courseLessonCanWork] ' . $e->getMessage());
    return false;
  }
}

function defaultMapBackground(): string
{
  $root = dirname(__DIR__);
  // fondo.jpg es la versión liviana (~0,9 MB) de fondo.png (8,8 MB).
  if (is_file($root . '/assets/img/fondo.jpg')) {
    return 'assets/img/fondo.jpg';
  }
  if (is_file($root . '/assets/img/fondo.png')) {
    return 'assets/img/fondo.png';
  }
  if (is_file($root . '/assets/img/office-campus-map.png')) {
    return 'assets/img/office-campus-map.png';
  }
  return 'assets/img/office-campus-map.png';
}

function mapBackgroundChoices(): array
{
  $root = dirname(__DIR__);
  $choices = [];
  $default = defaultMapBackground();
  if (is_file($root . '/' . $default)) {
    $choices[$default] = basename($default);
  }
  $dir = $root . '/assets/img/backgrounds';
  if (is_dir($dir)) {
    foreach (scandir($dir) ?: [] as $file) {
      if ($file === '.' || $file === '..')
        continue;
      if (!preg_match('/\.(png|jpe?g|webp)$/i', $file))
        continue;
      $rel = 'assets/img/backgrounds/' . $file;
      $label = $file;
      $choices[$rel] = $label;
    }
  }
  return $choices;
}

function normalizeMapBackground(?string $path): ?string
{
  $path = trim((string) $path);
  if ($path === '__none')
    return '__none';
  if ($path === '')
    return null;
  $path = str_replace('\\', '/', $path);
  if (!preg_match('#^assets/img/(?:backgrounds/)?[a-zA-Z0-9._/-]+\.(?:png|jpe?g|webp)$#', $path))
    return null;
  if (str_contains($path, '..'))
    return null;
  $root = dirname(__DIR__);
  // Cursos guardados con el fondo original pesado: servir la versión liviana si existe.
  if ($path === 'assets/img/fondo.png' && is_file($root . '/assets/img/fondo.jpg'))
    $path = 'assets/img/fondo.jpg';
  if (!is_file($root . '/' . $path))
    return null;
  return $path;
}

function saveMapBackgroundUpload(array $file, string $namePrefix = ''): array
{
  if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    return ['ok' => false, 'empty' => true, 'error' => 'No se subió ninguna imagen.'];
  }
  if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    return ['ok' => false, 'error' => 'No se pudo subir la imagen.'];
  }
  if ((int) ($file['size'] ?? 0) > 6 * 1024 * 1024) {
    return ['ok' => false, 'error' => 'La imagen supera 6 MB.'];
  }
  $info = @getimagesize((string) $file['tmp_name']);
  if (!$info || empty($info['mime'])) {
    return ['ok' => false, 'error' => 'El archivo no parece ser una imagen válida.'];
  }
  $extByMime = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
  $ext = $extByMime[$info['mime']] ?? null;
  if (!$ext) {
    return ['ok' => false, 'error' => 'Solo se permiten imágenes PNG, JPG o WEBP.'];
  }
  $dir = dirname(__DIR__) . '/assets/img/backgrounds';
  if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
    return ['ok' => false, 'error' => 'No se pudo crear la carpeta de fondos.'];
  }
  $base = strtolower(pathinfo((string) ($file['name'] ?? 'fondo'), PATHINFO_FILENAME));
  $base = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ñ'], ['a', 'e', 'i', 'o', 'u', 'n'], $base);
  $base = trim(preg_replace('/[^a-z0-9]+/', '-', $base), '-') ?: 'fondo-mapa';
  $prefix = trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower($namePrefix)), '-');
  $name = ($prefix ? $prefix . '-' : '') . $base . '-' . date('Ymd-His') . '.' . $ext;
  $dest = $dir . '/' . $name;
  if (!move_uploaded_file((string) $file['tmp_name'], $dest)) {
    return ['ok' => false, 'error' => 'No se pudo guardar la imagen subida.'];
  }
  @chmod($dest, 0644);
  return ['ok' => true, 'path' => 'assets/img/backgrounds/' . $name, 'label' => (string) ($file['name'] ?? $name)];
}

function deleteMapBackgroundFile(?string $path): void
{
  $path = normalizeMapBackground($path);
  if (!$path || $path === '__none' || !str_starts_with($path, 'assets/img/backgrounds/')) {
    return;
  }
  $file = dirname(__DIR__) . '/' . $path;
  if (is_file($file)) {
    @unlink($file);
  }
}

function cleanupStudentMapBackgroundUploads(int $alumnoId, ?string $keepPath = null, ?string $extraPreviousPath = null): void
{
  $keepPath = normalizeMapBackground($keepPath);
  $dir = dirname(__DIR__) . '/assets/img/backgrounds';
  $prefix = 'alumno-' . $alumnoId . '-';
  if (is_dir($dir)) {
    foreach (scandir($dir) ?: [] as $file) {
      if (!str_starts_with($file, $prefix)) {
        continue;
      }
      $rel = 'assets/img/backgrounds/' . $file;
      if ($keepPath && $rel === $keepPath) {
        continue;
      }
      deleteMapBackgroundFile($rel);
    }
  }
  $previous = normalizeMapBackground($extraPreviousPath);
  if ($previous && $previous !== $keepPath && str_starts_with($previous, 'assets/img/backgrounds/alumno-' . $alumnoId . '-')) {
    deleteMapBackgroundFile($previous);
  }
}

function saveStudentMapBackgroundUpload(array $file, int $alumnoId, ?string $previousPath = null): array
{
  $upload = saveMapBackgroundUpload($file, 'alumno-' . $alumnoId);
  if (!empty($upload['ok'])) {
    cleanupStudentMapBackgroundUploads($alumnoId, $upload['path'], $previousPath);
  }
  return $upload;
}

function studentOwnedMapBackground(array $alumno): ?string
{
  $alumnoId = (int) ($alumno['id'] ?? 0);
  $owned = normalizeMapBackground($alumno['fondo_mapa_archivo'] ?? null);
  if ($owned) {
    return $owned;
  }
  $active = normalizeMapBackground($alumno['fondo_mapa'] ?? null);
  if ($alumnoId > 0 && $active && str_starts_with($active, 'assets/img/backgrounds/alumno-' . $alumnoId . '-')) {
    return $active;
  }
  return null;
}

function studentMapBackgroundChoices(array $alumno): array
{
  $owned = studentOwnedMapBackground($alumno);
  if (!$owned) {
    return [];
  }
  $label = trim((string) ($alumno['fondo_mapa_nombre'] ?? ''));
  return [$owned => $label !== '' ? $label : basename($owned)];
}

function normalizeStudentMapBackgroundChoice(?string $path, array $alumno): ?string
{
  $path = normalizeMapBackground($path);
  if (!$path || $path === '__none') {
    return null;
  }
  return $path === studentOwnedMapBackground($alumno) ? $path : null;
}

function mapBackgroundInfo(PDO $pdo, array $alumno): array
{
  ensureMapBackgroundSettings($pdo);
  $default = defaultMapBackground();
  $cursoFondo = null;
  $permiteAlumno = false;
  $cursoId = (int) ($alumno['curso_id'] ?? 0);
  if ($cursoId > 0) {
    try {
      $q = $pdo->prepare("SELECT fondo_mapa, permitir_fondo_alumno FROM eq_cursos WHERE id=?");
      $q->execute([$cursoId]);
      $curso = $q->fetch() ?: [];
      $cursoFondo = normalizeMapBackground($curso['fondo_mapa'] ?? null);
      $permiteAlumno = !empty($curso['permitir_fondo_alumno']);
    } catch (Throwable $e) {
    }
  }
  $alumnoFondo = $cursoFondo === '__none' ? null : ($permiteAlumno ? normalizeStudentMapBackgroundChoice($alumno['fondo_mapa'] ?? null, $alumno) : null);
  $selected = $cursoFondo === '__none' ? '__none' : ($alumnoFondo ?: ($cursoFondo ?: $default));
  $sinImagen = $selected === '__none';
  return [
    'url' => $sinImagen ? null : $selected,
    'sin_imagen' => $sinImagen,
    'curso_fondo' => $cursoFondo,
    'alumno_fondo' => $alumnoFondo,
    'permite_alumno' => $permiteAlumno,
    'choices' => mapBackgroundChoices(),
    'student_choices' => studentMapBackgroundChoices($alumno),
  ];
}

function ensureCapturaIntentosTable(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked)
    return;
  $checked = true;
  try {
    $pdo->exec("
            CREATE TABLE IF NOT EXISTS eq_captura_intentos (
                id INT NOT NULL AUTO_INCREMENT,
                alumno_id INT NULL,
                leccion_id INT NULL,
                tipo VARCHAR(40) NOT NULL DEFAULT 'captura',
                atajo VARCHAR(80) DEFAULT NULL,
                contexto VARCHAR(80) DEFAULT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_captura_alumno (alumno_id),
                KEY idx_captura_fecha (fecha),
                KEY idx_captura_leccion (leccion_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
  } catch (Throwable $e) {
    // El reporte de plagio queda inactivo si la BD no permite crear la tabla.
  }
}

function ensureLoginIntentosTable(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked)
    return;
  $checked = true;
  try {
    $pdo->exec("
      CREATE TABLE IF NOT EXISTS eq_login_intentos (
        id INT NOT NULL AUTO_INCREMENT,
        clave VARCHAR(120) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_login_clave_fecha (clave, fecha),
        KEY idx_login_ip_fecha (ip, fecha)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
  } catch (Throwable $e) {
  }
}

// Dónde está cada alumno en la Ciudad 3D (una fila por alumno, se pisa en cada latido).
function ensurePresenciaTable(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  try {
    $pdo->exec("
            CREATE TABLE IF NOT EXISTS eq_presencia (
                alumno_id INT NOT NULL,
                curso_id INT NOT NULL,
                zona VARCHAR(24) NOT NULL,
                x FLOAT NOT NULL DEFAULT 0,
                z FLOAT NOT NULL DEFAULT 0,
                yaw FLOAT NOT NULL DEFAULT 0,
                actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (alumno_id),
                KEY idx_presencia_curso (curso_id, zona, actualizado)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
  } catch (Throwable $e) {
  }
}

function ensureEmailVerificacionColumns(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  $columnas = [
    'email_verificado' => "TINYINT(1) NOT NULL DEFAULT 0",
    'verificacion_token' => "CHAR(64) NULL DEFAULT NULL",
    'verificacion_expira' => "DATETIME NULL DEFAULT NULL",
  ];
  foreach ($columnas as $col => $def) {
    try {
      if (!$pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE '$col'")->fetchAll()) {
        $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN $col $def");
      }
    } catch (Throwable $e) {
    }
  }
  try {
    if (!$pdo->query("SHOW INDEX FROM eq_alumnos WHERE Key_name='idx_verificacion_token'")->fetchAll()) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD INDEX idx_verificacion_token (verificacion_token)");
    }
  } catch (Throwable $e) {
  }
}

function ensureCapturaPoliticas(PDO $pdo): void
{
  if (eq_schema_ready())
    return;
  static $checked = false;
  if ($checked)
    return;
  $checked = true;
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_cursos LIKE 'politica_capturas'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_cursos ADD COLUMN politica_capturas ENUM('bloquear','registrar','permitir') NOT NULL DEFAULT 'registrar'");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_cursos LIKE 'politica_pestanas'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_cursos ADD COLUMN politica_pestanas ENUM('permitir','mensaje','bloquear','ocultar') NOT NULL DEFAULT 'mensaje'");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'captura_bloqueado'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN captura_bloqueado TINYINT(1) NOT NULL DEFAULT 0");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'captura_bloqueado_fecha'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN captura_bloqueado_fecha DATETIME NULL DEFAULT NULL");
    }
  } catch (Throwable $e) {
  }
  try {
    $cols = $pdo->query("SHOW COLUMNS FROM eq_alumnos LIKE 'captura_bloqueado_motivo'")->fetchAll();
    if (!$cols) {
      $pdo->exec("ALTER TABLE eq_alumnos ADD COLUMN captura_bloqueado_motivo VARCHAR(120) NULL DEFAULT NULL");
    }
  } catch (Throwable $e) {
  }
}

function politicaCapturasAlumno(PDO $pdo, array $alumno): array
{
  ensureCapturaPoliticas($pdo);
  $cursoId = (int) ($alumno['curso_id'] ?? 0);
  $policy = 'registrar';
  $tabPolicy = 'mensaje';
  if ($cursoId > 0) {
    try {
      $q = $pdo->prepare("SELECT politica_capturas, politica_pestanas FROM eq_cursos WHERE id=?");
      $q->execute([$cursoId]);
      $row = $q->fetch() ?: [];
      $policy = (string) ($row['politica_capturas'] ?? 'registrar');
      $tabPolicy = (string) ($row['politica_pestanas'] ?? 'mensaje');
    } catch (Throwable $e) {
    }
  }
  if (!in_array($policy, ['bloquear', 'registrar', 'permitir'], true))
    $policy = 'registrar';
  if (!in_array($tabPolicy, ['permitir', 'mensaje', 'bloquear', 'ocultar'], true))
    $tabPolicy = 'mensaje';
  return [
    'politica' => $policy,
    'politica_pestanas' => $tabPolicy,
    'bloqueado' => !empty($alumno['captura_bloqueado']),
    'bloqueado_fecha' => $alumno['captura_bloqueado_fecha'] ?? null,
    'bloqueado_motivo' => $alumno['captura_bloqueado_motivo'] ?? null,
  ];
}

function normalizarAvatarCustom(string $avatar): string
{
  $avatar = trim($avatar);
  if ($avatar === '')
    return '';
  if (!preg_match('/^\X$/u', $avatar))
    return '';
  if (preg_match('/[\p{L}\p{N}<>&"\'`\\\\]/u', $avatar))
    return '';
  return $avatar;
}

/**
 * Nombre o apellido de una persona: letras (con tildes), espacios, punto, apóstrofo y guion.
 * Evita que alguien guarde HTML o código como "nombre".
 */
function nombrePersonaValido(string $texto): bool
{
  return (bool) preg_match("/^\\p{L}[\\p{L}\\p{M} .'’-]{0,59}$/u", $texto);
}

function avatarEmoji(?array $usuario, array $avatares): string
{
  $custom = trim((string) ($usuario['avatar_custom'] ?? ''));
  if ($custom !== '')
    return $custom;
  return $avatares[(int) ($usuario['avatar'] ?? 1)] ?? '🦊';
}

function gameProtectionAssets(): string
{
  $html = <<<'HTML'
<style id="eq-game-protection-style">
html.eq-game-protected, html.eq-game-protected body{
  -webkit-user-select:none!important;
  user-select:none!important;
  -webkit-touch-callout:none!important;
}
html.eq-game-protected input,
html.eq-game-protected textarea,
html.eq-game-protected [contenteditable="true"]{
  -webkit-user-select:text!important;
  user-select:text!important;
}
.eq-privacy-overlay{
  position:fixed;inset:0;z-index:2147483647;display:none;align-items:center;justify-content:center;
  background:#070714;color:#f0f0ff;font-family:'Nunito','Segoe UI',sans-serif;text-align:center;padding:24px;
}
.eq-privacy-overlay.show{display:flex;}
.eq-privacy-overlay .box{
  max-width:440px;background:#12122a;border:1px solid rgba(255,255,255,0.14);border-radius:18px;
  padding:28px;box-shadow:0 24px 80px rgba(0,0,0,0.55);
}
.eq-privacy-overlay .icon{font-size:42px;margin-bottom:10px;}
.eq-privacy-overlay .title{font-size:18px;font-weight:900;margin-bottom:8px;}
.eq-privacy-overlay .text{font-size:13px;color:#8888aa;line-height:1.5;}
@media print{
  body>*{display:none!important;}
  body:before{content:'Contenido protegido';display:block!important;padding:40px;font:700 18px sans-serif;color:#000;}
}
</style>
<script id="eq-game-protection-script">
(function(){
  if (window.__EQ_GAME_PROTECTION__) return;
  window.__EQ_GAME_PROTECTION__ = true;
  var capturePolicy = 'registrar';
  var tabPolicy = 'mensaje';
  var privacyLocked = false;
  var csrfToken = %CSRF_TOKEN%;
  document.documentElement.classList.add('eq-game-protected');

  function ensureOverlay() {
    var overlay = document.getElementById('eq-privacy-overlay');
    if (overlay) return overlay;
    overlay = document.createElement('div');
    overlay.id = 'eq-privacy-overlay';
    overlay.className = 'eq-privacy-overlay';
    overlay.innerHTML = '<div class="box"><div class="icon">🔒</div><div class="title">Contenido protegido</div><div class="text">No está permitido copiar texto ni capturar esta pantalla del juego.</div></div>';
    document.body.appendChild(overlay);
    return overlay;
  }

  function setOverlayMessage(title, text, icon) {
    var overlay = ensureOverlay();
    overlay.querySelector('.icon').textContent = icon || '🔒';
    overlay.querySelector('.title').textContent = title;
    overlay.querySelector('.text').textContent = text;
  }

  function showPrivacyOverlay(ms) {
    var overlay = ensureOverlay();
    overlay.classList.add('show');
    if (ms) setTimeout(function(){ overlay.classList.remove('show'); }, ms);
  }

  function hidePrivacyOverlay() {
    if (privacyLocked) return;
    var overlay = document.getElementById('eq-privacy-overlay');
    if (overlay) overlay.classList.remove('show');
  }

  function lockPrivacyScreen(message) {
    privacyLocked = true;
    setOverlayMessage('Alumno bloqueado', message || 'La cuenta quedó bloqueada por intento de captura o copia. El docente debe desbloquearla desde el panel admin.', '⛔');
    showPrivacyOverlay();
  }

  function showTabOverlay(ms) {
    setOverlayMessage('Pestaña fuera del juego', 'Pausamos el contenido porque saliste de la pestaña del juego.', '⏸');
    showPrivacyOverlay(ms);
  }

  function showTabReturnMessage() {
    setOverlayMessage('Volviste al juego', 'El cambio de pestaña quedó detectado. Continuá trabajando en esta ventana.', '↩');
    showPrivacyOverlay(1700);
  }

  function showCaptureOverlay(ms) {
    setOverlayMessage('Contenido protegido', 'No está permitido copiar texto ni capturar esta pantalla del juego.', '🔒');
    showPrivacyOverlay(ms);
  }

  function lockTabScreen() {
    lockPrivacyScreen('La cuenta quedó bloqueada por cambiar de pestaña. El docente debe desbloquearla desde el panel admin.');
  }

  function blockEvent(event) {
    event.preventDefault();
    event.stopPropagation();
    return false;
  }

  function applyPolicy(policy, locked, message, nextTabPolicy) {
    capturePolicy = ['bloquear','registrar','permitir'].includes(policy) ? policy : 'registrar';
    tabPolicy = ['permitir','mensaje','bloquear','ocultar'].includes(nextTabPolicy) ? nextTabPolicy : tabPolicy;
    if (capturePolicy === 'permitir') {
      document.documentElement.classList.remove('eq-game-protected');
      hidePrivacyOverlay();
      return;
    }
    document.documentElement.classList.add('eq-game-protected');
    if (locked) lockPrivacyScreen(message);
  }

  fetch('api/estado_captura.php', {cache:'no-store'})
    .then(function(res){ return res.json(); })
    .then(function(data){ applyPolicy(data.politica, data.bloqueado, data.mensaje, data.politica_pestanas); })
    .catch(function(){});

  var lastLoggedAt = 0;
  var captureHoldLogged = false;
  function logCaptureAttempt(kind, event) {
    if (capturePolicy === 'permitir' && kind !== 'cambio_pestana') return Promise.resolve({ok:true, allowed:true});
    var now = Date.now();
    if (now - lastLoggedAt < 1200) return Promise.resolve({ok:true, throttled:true});
    lastLoggedAt = now;
    var payload = {
      tipo: kind || 'captura',
      atajo: [
        event && event.metaKey ? 'Meta' : '',
        event && event.ctrlKey ? 'Ctrl' : '',
        event && event.altKey ? 'Alt' : '',
        event && event.shiftKey ? 'Shift' : '',
        event && (event.key || event.code) ? (event.key || event.code) : ''
      ].filter(Boolean).join('+'),
      contexto: location.pathname,
      leccion_id: window.EQ_LECCION_ID || null
    };
    var body = JSON.stringify(payload);
    return fetch('api/registrar_captura.php', {
      method:'POST',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrfToken},
      body: body,
      keepalive:true
    })
      .then(function(res){ return res.json(); })
      .then(function(data){
        if (data && data.bloqueado && kind === 'cambio_pestana') lockTabScreen();
        else if (data && data.bloqueado) lockPrivacyScreen(data.mensaje);
        if (data && data.politica) applyPolicy(data.politica, data.bloqueado, data.mensaje, data.politica_pestanas);
        return data || {};
      })
      .catch(function(){ return {}; });
  }

  ['copy','cut','contextmenu','dragstart','selectstart'].forEach(function(type){
    document.addEventListener(type, function(event){
      if (capturePolicy === 'permitir') return true;
      logCaptureAttempt(type === 'copy' || type === 'cut' ? 'copia' : type, event);
      showCaptureOverlay(1400);
      return blockEvent(event);
    }, true);
  });

  var hideTimer = null;
  function holdPrivacyOverlay() {
    if (hideTimer) clearTimeout(hideTimer);
    showPrivacyOverlay();
  }

  function releasePrivacyOverlaySoon() {
    if (hideTimer) clearTimeout(hideTimer);
    hideTimer = setTimeout(function(){
      if (!document.hidden && document.hasFocus()) hidePrivacyOverlay();
    }, 1800);
  }

  document.addEventListener('keydown', function(event) {
    var key = String(event.key || '').toLowerCase();
    var code = String(event.code || '').toLowerCase();
    var keyNum = event.keyCode || event.which || 0;
    if (privacyLocked) return blockEvent(event);
    if (capturePolicy === 'permitir') return true;
    var meta = event.ctrlKey || event.metaKey;
    var preScreenshotCombo = (event.metaKey && event.shiftKey) || (event.ctrlKey && event.shiftKey);
    var blockedCombo = meta && ['c','x','a','s','p','u'].includes(key);
    var devtoolsCombo = key === 'f12' || code === 'f12' || key === 'f11' || code === 'f11'
      || keyNum === 122 || keyNum === 123
      || (event.metaKey && event.altKey && [73,74,67,85].includes(keyNum))
      || (event.ctrlKey && event.shiftKey && [73,74,67].includes(keyNum))
      || (event.ctrlKey && event.shiftKey && ['i','j','c'].includes(key))
      || (event.metaKey && event.altKey && ['i','j','c','u'].includes(key));
    var screenshotCombo = key === 'printscreen' || code === 'printscreen'
      || ((event.altKey || event.ctrlKey || event.metaKey) && (key === 'printscreen' || code === 'printscreen'))
      || (event.metaKey && event.shiftKey && ['3','4','5'].includes(key))
      || (event.metaKey && event.shiftKey && key === 's')
      || (event.ctrlKey && event.shiftKey && ['s','i','j','c'].includes(key));
    if (devtoolsCombo) {
      logCaptureAttempt('devtools', event);
      setOverlayMessage('Contenido protegido', 'No está permitido abrir herramientas de desarrollador durante el juego.', '🔒');
      showPrivacyOverlay(1800);
      return blockEvent(event);
    }
    if (preScreenshotCombo) {
      holdPrivacyOverlay();
      setOverlayMessage('Contenido protegido', 'No está permitido copiar texto ni capturar esta pantalla del juego.', '🔒');
      if (!captureHoldLogged) {
        captureHoldLogged = true;
        logCaptureAttempt('pre-captura', event);
      }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText('').catch(function(){});
      }
      return blockEvent(event);
    }
    if (blockedCombo || screenshotCombo) {
      logCaptureAttempt(screenshotCombo ? 'captura' : 'copia', event);
      showCaptureOverlay(1400);
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText('').catch(function(){});
      }
      return blockEvent(event);
    }
  }, true);

  document.addEventListener('keyup', function(event) {
    if (capturePolicy === 'permitir') return true;
    var key = String(event.key || '').toLowerCase();
    if (!event.metaKey && !event.ctrlKey && !event.shiftKey) {
      captureHoldLogged = false;
      releasePrivacyOverlaySoon();
    }
    if (key === 'printscreen') {
      logCaptureAttempt('captura', event);
      showCaptureOverlay(1400);
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText('').catch(function(){});
      }
    }
  }, true);

  // Cambio de pestaña. Solo cuenta como "salir del juego" cuando la pestaña queda OCULTA
  // (visibilitychange) durante más de TAB_GRACE_MS. Perder el foco (clic en la barra de direcciones,
  // una notificación del sistema, un alert()) ya no bloquea la cuenta: solo muestra el aviso.
  var TAB_GRACE_MS = 2500;
  var tabLogged = false;
  var tabLockTimer = null;
  function handleTabHidden() {
    if (privacyLocked || tabPolicy === 'permitir') return;
    if (tabPolicy === 'mensaje' || tabPolicy === 'ocultar') { showTabOverlay(); return; }
    if (tabPolicy === 'bloquear') {
      showTabOverlay();
      if (tabLockTimer) clearTimeout(tabLockTimer);
      tabLockTimer = setTimeout(function(){
        tabLockTimer = null;
        if (!document.hidden) return;
        if (!tabLogged) {
          tabLogged = true;
          logCaptureAttempt('cambio_pestana', {key:'visibilitychange'});
        }
        lockTabScreen();
      }, TAB_GRACE_MS);
    }
  }
  function handleTabVisible() {
    if (tabLockTimer) { clearTimeout(tabLockTimer); tabLockTimer = null; }
    if (privacyLocked) return;
    if (tabPolicy === 'mensaje') showTabReturnMessage();
    else hidePrivacyOverlay();
    tabLogged = false;
  }

  window.addEventListener('blur', function(){
    if (privacyLocked || tabPolicy === 'permitir') return;
    if (tabPolicy === 'ocultar') showTabOverlay();
  });
  window.addEventListener('focus', function(){
    if (!document.hidden) handleTabVisible();
  });
  document.addEventListener('visibilitychange', function(){
    if (document.hidden) handleTabHidden();
    else handleTabVisible();
  });
})();
</script>
HTML;
  return str_replace('%CSRF_TOKEN%', json_encode(csrf_token()), $html);
}

/** El curso existe, está activo y tiene la matriculación abierta. */
function cursoAbiertoParaMatricula(int $cursoId): bool
{
  if ($cursoId <= 0)
    return false;
  $q = db()->prepare("SELECT 1 FROM eq_cursos WHERE id=? AND activo=1 AND matriculacion=1");
  $q->execute([$cursoId]);
  return (bool) $q->fetchColumn();
}

// ── Correo y verificación de cuenta ─────────────────────────

const VERIFICACION_HORAS = 24;

/**
 * Envía un correo de texto plano. En Hostinger usa mail() de PHP; el remitente (MAIL_FROM) tiene
 * que ser una casilla del mismo dominio del sitio o el correo puede ir a spam.
 * Con MAIL_TRANSPORT=log no envía nada: lo escribe en un archivo (para pruebas en local).
 */
function enviarCorreo(string $para, string $asunto, string $texto): bool
{
  $host = parse_url(SITE_URL, PHP_URL_HOST) ?: 'localhost';
  $from = (string) env('MAIL_FROM', 'no-reply@' . $host);
  $fromNombre = (string) env('MAIL_FROM_NAME', SITE_NAME);
  if (!filter_var($para, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
    return false;
  }
  if (strtolower((string) env('MAIL_TRANSPORT', 'mail')) === 'log') {
    $linea = date('c') . " | Para: $para | Asunto: $asunto\n$texto\n----\n";
    return @file_put_contents(sys_get_temp_dir() . '/eq_mail.log', $linea, FILE_APPEND | LOCK_EX) !== false;
  }
  $headers = [
    'From: ' . mb_encode_mimeheader($fromNombre, 'UTF-8') . ' <' . $from . '>',
    'Reply-To: ' . $from,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
  ];
  $ok = @mail($para, mb_encode_mimeheader($asunto, 'UTF-8'), $texto, implode("\r\n", $headers), '-f' . $from);
  if (!$ok) {
    error_log('[ExcelQuest][mail] No se pudo enviar el correo a ' . $para);
  }
  return $ok;
}

/**
 * Genera un token de verificación nuevo para la cuenta (invalida el anterior) y devuelve el token
 * en claro para el enlace. En la BD solo se guarda su hash SHA-256.
 */
function verificacion_crear_token(PDO $pdo, int $alumnoId): string
{
  $token = bin2hex(random_bytes(32));
  $pdo->prepare("UPDATE eq_alumnos SET verificacion_token=?, verificacion_expira=NOW() + INTERVAL " . VERIFICACION_HORAS . " HOUR WHERE id=?")
    ->execute([hash('sha256', $token), $alumnoId]);
  return $token;
}

function verificacion_enviar_correo(string $email, string $nombre, string $token): bool
{
  $enlace = SITE_URL . '/verificar.php?token=' . $token;
  $texto = "Hola " . $nombre . ":\n\n"
    . "Para activar tu cuenta de " . SITE_NAME . ", abrí este enlace y tocá \"Confirmar mi correo\":\n\n"
    . $enlace . "\n\n"
    . "El enlace vence en " . VERIFICACION_HORAS . " horas. Si vence, ingresá con tu correo y contraseña "
    . "y vas a poder pedir uno nuevo.\n\n"
    . "Si no creaste esta cuenta, ignorá este mensaje.\n";
  return enviarCorreo($email, 'Confirmá tu correo — ' . SITE_NAME, $texto);
}

function alumnoLogueado(): ?array
{
  return $_SESSION['alumno'] ?? null;
}

function requireLogin(): void
{
  $alumno = alumnoLogueado();
  if (!$alumno) {
    header('Location: login.php');
    exit;
  }
  if (!($alumno['aprobado'] ?? 1)) {
    cerrar_sesion('login.php?msg=pendiente');
  }
}

/**
 * Clave de semana ISO para la racha, p. ej. "2026-01".
 * Usa el año ISO ("o"), no el calendario ("Y"): el 29/12/2025 pertenece a la semana 2026-01.
 */
function semanaClave(?int $timestamp = null): string
{
  return date('o-W', $timestamp ?? time());
}

/** Recalcula xp y nivel de un alumno desde su progreso y sus logros (p. ej. después de borrar una lección). */
function recalcularXpAlumno(PDO $pdo, int $alumnoId): void
{
  $q = $pdo->prepare("
    SELECT COALESCE(SUM(LEAST(p.xp_ganado, l.xp_max)),0)
    FROM eq_progreso p JOIN eq_lecciones l ON l.id=p.leccion_id
    WHERE p.alumno_id=?
  ");
  $q->execute([$alumnoId]);
  $xp = (int) $q->fetchColumn();
  $q = $pdo->prepare("SELECT COALESCE(SUM(l.xp_bonus),0) FROM eq_logros_alumno la JOIN eq_logros l ON l.id=la.logro_id WHERE la.alumno_id=?");
  $q->execute([$alumnoId]);
  $xp += (int) $q->fetchColumn();
  $pdo->prepare("UPDATE eq_alumnos SET xp=?, nivel=? WHERE id=?")->execute([$xp, nivelDesdeXp($xp), $alumnoId]);
}

function xpParaNivel(int $nivel): int
{
  return $nivel * 200;
}

function nivelDesdeXp(int $xp): int
{
  $nivel = 1;
  while ($xp >= xpParaNivel($nivel)) {
    $xp -= xpParaNivel($nivel);
    $nivel++;
  }
  return $nivel;
}
