-- ============================================================================
-- Migración 011 · Devoluciones de ML, evidencias por Telegram y Líneas de marcas
--   1 · Devoluciones: la revisión ante Mercado Libre (OK o con falla, con el motivo y las fotos que pide ML)
--       queda separada de la decisión de la bodega (reingreso o merma). Se guarda lo que ML dice de la
--       devolución (subtipo, dinero, triage) y la caché de motivos de falla de cada reclamo.
--
-- Correr DESPUÉS de la 010. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

-- ---------- 1 · Devoluciones de Mercado Libre ----------
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'subtipo') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN subtipo VARCHAR(30) NULL AFTER estado_envio', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'estado_dinero') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN estado_dinero VARCHAR(30) NULL AFTER subtipo', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'entidades') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN entidades VARCHAR(120) NULL AFTER estado_dinero', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'ordenes_ml') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN ordenes_ml VARCHAR(255) NULL AFTER entidades', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'triage') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN triage TEXT NULL AFTER ordenes_ml', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'motivos_ml') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN motivos_ml TEXT NULL AFTER triage', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'motivos_leidos') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN motivos_leidos DATETIME NULL AFTER motivos_ml', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'motivo_ml_id') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN motivo_ml_id VARCHAR(40) NULL AFTER motivo_falla', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'motivo_ml_nombre') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN motivo_ml_nombre VARCHAR(40) NULL AFTER motivo_ml_id', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'motivo_ml_detalle') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN motivo_ml_detalle VARCHAR(255) NULL AFTER motivo_ml_nombre', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'mensaje_ml') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN mensaje_ml TEXT NULL AFTER motivo_ml_detalle', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'adjuntos') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN adjuntos TEXT NULL AFTER fotos', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'attachments_ml') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN attachments_ml TEXT NULL AFTER adjuntos', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'ordenes_revisadas') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN ordenes_revisadas VARCHAR(255) NULL AFTER attachments_ml', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'revisado_ml') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN revisado_ml DATETIME NULL AFTER revisado', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devoluciones_ml' AND COLUMN_NAME = 'revision_ml_por') = 0,
  'ALTER TABLE devoluciones_ml ADD COLUMN revision_ml_por INT UNSIGNED NULL AFTER revisado_ml', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
-- Revisiones de la 010 que ML ya aceptó (sin error): quedan como enviadas.
UPDATE devoluciones_ml SET revisado_ml = revisado WHERE revision <> 'pendiente' AND error_ml IS NULL AND revisado_ml IS NULL AND revisado IS NOT NULL;
