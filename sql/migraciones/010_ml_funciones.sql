-- ============================================================================
-- Migración 010 · Funciones nuevas de Mercado Libre (Fases B a F)
--   B · Despacho: estado y subestado del envío de ML, guía impresa y atraso en cada venta.
--   C · Posventa: reclamos_ml y devoluciones_ml (revisión OK o con falla, reingreso o merma, fotos).
--   D · Dinero: comisión de ML y costo del envío que paga el vendedor, por venta.
--   E · Full y métricas: sugerencia de reposición de ML (full_reposicion_ml), reputación y tiempo de
--       respuesta por cuenta, preguntas_ml y visitas de 30 días por publicación.
--   F · Robustez: no necesita tablas (missed_feeds usa la bandeja de eventos).
--
-- Correr DESPUÉS de la 009. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'ml_envio_estado') = 0,
  'ALTER TABLE ventas ADD COLUMN ml_envio_estado VARCHAR(30) NULL AFTER estado_externo', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'ml_envio_subestado') = 0,
  'ALTER TABLE ventas ADD COLUMN ml_envio_subestado VARCHAR(40) NULL AFTER ml_envio_estado', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'guia_impresa') = 0,
  'ALTER TABLE ventas ADD COLUMN guia_impresa DATETIME NULL AFTER ml_envio_subestado', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'ml_atraso') = 0,
  'ALTER TABLE ventas ADD COLUMN ml_atraso VARCHAR(255) NULL AFTER guia_impresa', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'comision_ml') = 0,
  'ALTER TABLE ventas ADD COLUMN comision_ml DECIMAL(10,2) NULL AFTER ml_atraso', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'costo_envio_ml') = 0,
  'ALTER TABLE ventas ADD COLUMN costo_envio_ml DECIMAL(10,2) NULL AFTER comision_ml', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'reputacion') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN reputacion TEXT NULL AFTER ml_deposito', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'tiempo_respuesta') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN tiempo_respuesta TEXT NULL AFTER reputacion', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'metricas_actualizadas') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN metricas_actualizadas DATETIME NULL AFTER tiempo_respuesta', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'publicaciones' AND COLUMN_NAME = 'visitas_30d') = 0,
  'ALTER TABLE publicaciones ADD COLUMN visitas_30d INT NULL AFTER diferencias_seguidas', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'publicaciones' AND COLUMN_NAME = 'visitas_actualizadas') = 0,
  'ALTER TABLE publicaciones ADD COLUMN visitas_actualizadas DATETIME NULL AFTER visitas_30d', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

CREATE TABLE IF NOT EXISTS reclamos_ml (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  claim_id BIGINT UNSIGNED NOT NULL,
  venta_id BIGINT UNSIGNED NULL,
  recurso VARCHAR(40) NULL,                    -- order, shipment… (resource del reclamo)
  recurso_id VARCHAR(40) NULL,
  tipo VARCHAR(30) NULL,                       -- mediations, returns, cancel_purchase…
  etapa VARCHAR(30) NULL,                      -- claim, dispute, recontact…
  estado VARCHAR(30) NULL,                     -- opened, closed
  motivo VARCHAR(60) NULL,                     -- reason_id
  accion_pendiente VARCHAR(120) NULL,          -- lo que ML espera del vendedor
  creado_ml DATETIME NULL,
  actualizado_ml DATETIME NULL,
  leido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY cuenta_claim (cuenta_ml_id, claim_id),
  INDEX estado (estado, actualizado_ml),
  INDEX venta_id (venta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS devoluciones_ml (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  return_id BIGINT UNSIGNED NOT NULL,
  claim_id BIGINT UNSIGNED NULL,
  venta_id BIGINT UNSIGNED NULL,
  estado VARCHAR(40) NULL,                     -- status de la devolución en ML
  estado_envio VARCHAR(40) NULL,               -- status del envío de regreso
  guia VARCHAR(80) NULL,
  costo DECIMAL(10,2) NULL,                    -- lo que costó el envío de regreso
  revision ENUM('pendiente','ok','falla') NOT NULL DEFAULT 'pendiente',
  decision ENUM('reingreso','merma') NULL,     -- reingreso: vuelve al stock; merma: dañado
  motivo_falla VARCHAR(60) NULL,
  nota VARCHAR(255) NULL,
  fotos TEXT NULL,                             -- JSON con las rutas de las fotos de evidencia
  revisado_por INT UNSIGNED NULL,
  revisado DATETIME NULL,
  error_ml VARCHAR(500) NULL,                  -- si ML rechazó la revisión
  leido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY cuenta_return (cuenta_ml_id, return_id),
  INDEX revision (revision),
  INDEX venta_id (venta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS preguntas_ml (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  question_id BIGINT UNSIGNED NOT NULL,
  item_id VARCHAR(40) NULL,
  texto TEXT NOT NULL,
  estado VARCHAR(30) NOT NULL,                 -- UNANSWERED, ANSWERED, CLOSED_UNANSWERED, UNDER_REVIEW…
  creada DATETIME NULL,
  respuesta TEXT NULL,
  respondida DATETIME NULL,
  respondida_por INT UNSIGNED NULL,            -- NULL si se respondió desde ML
  error VARCHAR(500) NULL,
  UNIQUE KEY cuenta_pregunta (cuenta_ml_id, question_id),
  INDEX estado (estado, creada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS full_reposicion_ml (
  cuenta_ml_id INT UNSIGNED NOT NULL,
  user_product_id VARCHAR(40) NOT NULL,
  cantidad INT NOT NULL DEFAULT 0,             -- lo que ML sugiere mandar a Full
  urgencia VARCHAR(30) NULL,                   -- URGENT, THIS_WEEK…
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (cuenta_ml_id, user_product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ajustes nuevos (si ya existen no se cambian).
INSERT IGNORE INTO ajustes_app (clave, valor) VALUES
 ('ml_aviso_atraso_min', '60'),                -- avisar cuando a un pedido le falten estos minutos para su hora de despacho
 ('ml_app_id', '');                            -- Client ID de la app de ML para missed_feeds (si está vacío se usa ml_client_id de config.php)
