-- ============================================================
--  Excel Quest — esquema de base de datos RECONSTRUIDO desde el código
--
--  El archivo original excelquest.sql no estaba en el proyecto.
--  Este esquema se armó leyendo las consultas del código y se usó para
--  probar el sitio en local. Puede diferir del de producción en tipos,
--  largos o índices: lo ideal es reemplazarlo por una exportación real
--  desde phpMyAdmin (Exportar → solo estructura).
--
--  Usa CREATE TABLE IF NOT EXISTS: no borra ni modifica tablas existentes.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS eq_cursos (
  id INT NOT NULL AUTO_INCREMENT,
  nombre VARCHAR(120) NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  matriculacion TINYINT(1) NOT NULL DEFAULT 1,
  politica_capturas ENUM('bloquear','registrar','permitir') NOT NULL DEFAULT 'registrar',
  politica_pestanas ENUM('permitir','mensaje','bloquear','ocultar') NOT NULL DEFAULT 'mensaje',
  fondo_mapa VARCHAR(255) NULL DEFAULT NULL,
  permitir_fondo_alumno TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eq_alumnos (
  id INT NOT NULL AUTO_INCREMENT,
  nombre VARCHAR(160) NOT NULL,
  nombre_pila VARCHAR(80) NULL DEFAULT NULL,
  apellido VARCHAR(80) NULL DEFAULT NULL,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  avatar INT NOT NULL DEFAULT 1,
  avatar_custom VARCHAR(16) NULL DEFAULT NULL,
  curso_id INT NULL DEFAULT NULL,
  aprobado TINYINT(1) NOT NULL DEFAULT 0,
  email_verificado TINYINT(1) NOT NULL DEFAULT 0,
  verificacion_token CHAR(64) NULL DEFAULT NULL,
  verificacion_expira DATETIME NULL DEFAULT NULL,
  rol ENUM('alumno','profesor','administrador') NOT NULL DEFAULT 'alumno',
  admin_permisos TEXT NULL DEFAULT NULL,
  xp INT NOT NULL DEFAULT 0,
  nivel INT NOT NULL DEFAULT 1,
  racha INT NOT NULL DEFAULT 0,
  ultimo_acceso DATE NULL DEFAULT NULL,
  ultima_semana VARCHAR(8) NULL DEFAULT NULL,
  fondo_mapa VARCHAR(255) NULL DEFAULT NULL,
  fondo_mapa_archivo VARCHAR(255) NULL DEFAULT NULL,
  fondo_mapa_nombre VARCHAR(160) NULL DEFAULT NULL,
  captura_bloqueado TINYINT(1) NOT NULL DEFAULT 0,
  captura_bloqueado_fecha DATETIME NULL DEFAULT NULL,
  captura_bloqueado_motivo VARCHAR(120) NULL DEFAULT NULL,
  creado TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_email (email),
  KEY idx_verificacion_token (verificacion_token),
  KEY idx_curso_xp (curso_id, xp)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eq_temas (
  id INT NOT NULL AUTO_INCREMENT,
  titulo VARCHAR(160) NOT NULL,
  descripcion TEXT NULL,
  icono VARCHAR(16) NULL DEFAULT '📘',
  color VARCHAR(16) NULL DEFAULT '#448aff',
  orden INT NOT NULL DEFAULT 1,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eq_unidades (
  id INT NOT NULL AUTO_INCREMENT,
  titulo VARCHAR(160) NOT NULL,
  descripcion TEXT NULL,
  icono VARCHAR(16) NULL DEFAULT '📦',
  orden INT NOT NULL DEFAULT 1,
  tema_id INT NULL DEFAULT NULL,
  activa TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eq_lecciones (
  id INT NOT NULL AUTO_INCREMENT,
  titulo VARCHAR(160) NOT NULL,
  descripcion TEXT NULL,
  tipo ENUM('contenido','evaluacion') NOT NULL DEFAULT 'contenido',
  icono VARCHAR(16) NULL DEFAULT '📗',
  color VARCHAR(16) NULL DEFAULT '#217346',
  archivo VARCHAR(190) NOT NULL DEFAULT '',
  orden INT NOT NULL DEFAULT 99,
  xp_max INT NOT NULL DEFAULT 100,
  activa TINYINT(1) NOT NULL DEFAULT 1,
  unidad_id INT NULL DEFAULT NULL,
  obligatoria TINYINT(1) NOT NULL DEFAULT 1,
  pct_aprobacion INT NOT NULL DEFAULT 90,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eq_leccion_unidades (
  leccion_id INT NOT NULL,
  unidad_id INT NOT NULL,
  PRIMARY KEY (leccion_id, unidad_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eq_curso_lecciones (
  curso_id INT NOT NULL,
  leccion_id INT NOT NULL,
  activa TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (curso_id, leccion_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eq_curso_temas (
  curso_id INT NOT NULL,
  tema_id INT NOT NULL,
  orden INT NOT NULL DEFAULT 1,
  activa TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (curso_id, tema_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eq_curso_unidades (
  curso_id INT NOT NULL,
  unidad_id INT NOT NULL,
  activa TINYINT(1) NOT NULL DEFAULT 1,
  cerrada TINYINT(1) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (curso_id, unidad_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eq_progreso (
  id INT NOT NULL AUTO_INCREMENT,
  alumno_id INT NOT NULL,
  leccion_id INT NOT NULL,
  pts INT NOT NULL DEFAULT 0,
  xp_ganado INT NOT NULL DEFAULT 0,
  completado TINYINT(1) NOT NULL DEFAULT 0,
  intentos INT NOT NULL DEFAULT 0,
  segundos INT NOT NULL DEFAULT 0,
  fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_alumno_leccion (alumno_id, leccion_id),
  KEY idx_alumno_completado (alumno_id, completado),
  KEY idx_leccion_alumno_completado (leccion_id, alumno_id, completado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eq_logros (
  id INT NOT NULL AUTO_INCREMENT,
  clave VARCHAR(80) NOT NULL,
  nombre VARCHAR(120) NOT NULL,
  descripcion TEXT NULL,
  icono VARCHAR(16) NULL DEFAULT '🏅',
  condicion VARCHAR(40) NOT NULL DEFAULT 'lecciones_completadas',
  valor INT NOT NULL DEFAULT 1,
  xp_bonus INT NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_clave (clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS eq_logros_alumno (
  alumno_id INT NOT NULL,
  logro_id INT NOT NULL,
  fecha DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (alumno_id, logro_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS eq_periodos (
  id INT NOT NULL AUTO_INCREMENT,
  nombre VARCHAR(120) NOT NULL,
  fecha_desde DATE NOT NULL,
  fecha_hasta DATE NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Posición de cada alumno en la Ciudad 3D (una fila por alumno).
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
