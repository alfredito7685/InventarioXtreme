-- ============================================================================
-- Migración 002 · Fase 2, etapa 7
-- Sesiones registradas (pantalla Seguridad), último acceso de cada cuenta y
-- configuración de la empresa (nombre, logo, colores, duración de la sesión).
--
-- Requiere haber corrido antes 002_fase2_etapa1.sql, etapa2 y etapa3.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos: solo agrega una tabla, una columna y ajustes.
-- Al correrla, quien tenga la app abierta tendrá que volver a entrar (una sola vez).
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

-- Cada entrada al sistema. El id es el hash SHA-256 del token que vive en la sesión de PHP:
-- con la base sola no se puede suplantar una sesión.
CREATE TABLE sesiones (
  id CHAR(64) PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  ip VARCHAR(45) NOT NULL,
  agente VARCHAR(255) NOT NULL,
  creada DATETIME NOT NULL,
  ultimo_uso DATETIME NOT NULL,
  cerrada DATETIME NULL,
  cerrada_por INT UNSIGNED NULL,           -- quién la cerró desde Seguridad (NULL = salió solo o expiró)
  INDEX (usuario_id),
  INDEX cerrada_uso (cerrada, ultimo_uso),
  CONSTRAINT fk_sesiones_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Último acceso, para la tabla de Cuentas
ALTER TABLE usuarios ADD COLUMN ultimo_acceso DATETIME NULL AFTER activo;

-- Configuración de la empresa y de las sesiones (pantalla Configuración).
-- Los valores de sesión conservan el comportamiento actual (12 horas sin uso, sin máximo)
-- hasta que se decidan otros desde Configuración.
INSERT IGNORE INTO ajustes_app (clave, valor) VALUES
 ('empresa_nombre', 'Xtremechiwas'),
 ('sistema_nombre', 'Inventario'),
 ('logo_ruta', ''),
 ('color_principal', ''),
 ('color_texto_principal', ''),
 ('color_fondo', ''),
 ('sesion_inactividad_min', '720'),
 ('sesion_max_horas', '0');
