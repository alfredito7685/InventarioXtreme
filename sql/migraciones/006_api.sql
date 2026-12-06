-- ============================================================================
-- Migración 006 · API interna con llaves (fase 2, etapa 14, sección 7.9)
--   - llaves_api: cada sistema externo tiene su llave. Solo se guarda el hash (SHA-256): la llave
--     se muestra una sola vez al crearla. Permisos por llave. Se revoca, nunca se borra.
--   - api_uso: cuántas peticiones hizo cada llave en cada minuto (límite de 60 por minuto).
--
-- Requiere haber corrido antes la 005_full.sql.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos existentes.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE llaves_api (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL,
  prefijo CHAR(8) NOT NULL,                        -- primeros caracteres, para reconocerla sin mostrarla
  hash CHAR(64) NOT NULL,                          -- SHA-256 de la llave completa
  permisos VARCHAR(255) NOT NULL,                  -- lista separada por comas (ver PERMISOS_API)
  activa TINYINT(1) NOT NULL DEFAULT 1,
  ultimo_uso DATETIME NULL,
  ultima_ip VARCHAR(45) NULL,
  creada_por INT UNSIGNED NOT NULL,
  creada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revocada DATETIME NULL,
  revocada_por INT UNSIGNED NULL,
  UNIQUE KEY hash (hash),
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE api_uso (
  llave_id INT UNSIGNED NOT NULL,
  minuto DATETIME NOT NULL,
  peticiones INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (llave_id, minuto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
