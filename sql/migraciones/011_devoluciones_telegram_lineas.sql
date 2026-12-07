-- ============================================================================
-- Migración 011 · Devoluciones de ML, evidencias por Telegram y Líneas de marcas
--   1 · Devoluciones: la revisión ante Mercado Libre (OK o con falla, con el motivo y las fotos que pide ML)
--       queda separada de la decisión de la bodega (reingreso o merma). Se guarda lo que ML dice de la
--       devolución (subtipo, dinero, triage) y la caché de motivos de falla de cada reclamo.
--   2 · Evidencias por Telegram: 6 fotos por paquete (3 al bajar el pedido, 3 al empacar) y las de
--       las devoluciones. Solo se guarda el file_id de Telegram; la foto se descarga al abrirla.
--       Sesiones del bot, códigos de un solo uso (ligar cuenta / mandar evidencia) y chats desconocidos.
--   3 · Submarcas: cada marca puede tener submarcas (UMAREX → WALTHER, COLT…). catalogo acepta el grupo
--       'submarca', que apunta a su marca con padre_id, y el producto guarda su submarca (opcional) en
--       submarca_id. Las marcas y productos actuales no cambian: quedan sin submarca.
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

-- ---------- 2 · Evidencias por Telegram ----------
-- La bandeja de eventos recibe también las actualizaciones del bot.
SET @s = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'eventos_entrantes' AND COLUMN_NAME = 'origen') NOT LIKE '%telegram%',
  'ALTER TABLE eventos_entrantes MODIFY origen ENUM(''ml'',''woo'',''telegram'') NOT NULL', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

CREATE TABLE IF NOT EXISTS evidencias (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id BIGINT UNSIGNED NULL,               -- NULL si es de una devolución sin venta
  devolucion_id BIGINT UNSIGNED NULL,          -- devoluciones_ml.id (etapa devolución)
  etapa ENUM('bajada','empaque','devolucion') NOT NULL,
  paso ENUM('publicacion','descripcion','productos','otra') NOT NULL,
  usuario_id INT UNSIGNED NULL,
  telegram_file_id VARCHAR(255) NOT NULL,
  telegram_file_unique_id VARCHAR(64) NULL,
  ancho INT UNSIGNED NULL,
  alto INT UNSIGNED NULL,
  bytes INT UNSIGNED NULL,
  ruta_local VARCHAR(255) NULL,                -- copia en datos/evidencias (solo ventas con reclamo o devolución)
  tg_ruta VARCHAR(255) NULL,                   -- file_path de getFile (dura ~1 hora)
  tg_ruta_vence DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY venta_etapa_paso (venta_id, etapa, paso),   -- "Rehacer" reemplaza la anterior
  INDEX devolucion_id (devolucion_id),
  INDEX creado (creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_sesiones (
  chat_id VARCHAR(32) NOT NULL PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  venta_id BIGINT UNSIGNED NULL,
  devolucion_id BIGINT UNSIGNED NULL,
  etapa ENUM('bajada','empaque','devolucion') NULL,               -- NULL: esperando que elija la etapa
  paso ENUM('publicacion','descripcion','productos','otra') NULL,
  vence DATETIME NOT NULL                                         -- 30 minutos sin actividad
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_codigos (
  codigo VARCHAR(40) NOT NULL PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  tipo ENUM('ligar','evidencia') NOT NULL,
  datos TEXT NULL,                             -- JSON: venta, etapa…
  vence DATETIME NOT NULL,
  usado DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX vence (vence)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chats que escribieron al bot sin estar ligados: se les contesta una sola vez.
CREATE TABLE IF NOT EXISTS telegram_desconocidos (
  chat_id VARCHAR(32) NOT NULL PRIMARY KEY,
  intentos INT UNSIGNED NOT NULL DEFAULT 1,
  primero DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ultimo DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ajustes_app (clave, valor) VALUES
 ('evidencias_dias_locales', '90'),            -- días que se guardan las copias locales de las fotos
 ('exigir_evidencia_empaque', '0');            -- 1: no se marca entregado sin las 3 fotos de empaque

-- ---------- 3 · Submarcas ----------
SET @s = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'catalogo' AND COLUMN_NAME = 'grupo') NOT LIKE '%submarca%',
  'ALTER TABLE catalogo MODIFY grupo ENUM(''marca'',''color'',''tipo'',''submarca'') NOT NULL', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'catalogo' AND COLUMN_NAME = 'padre_id') = 0,
  'ALTER TABLE catalogo ADD COLUMN padre_id INT UNSIGNED NULL AFTER grupo', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'catalogo' AND INDEX_NAME = 'grupo_padre') = 0,
  'ALTER TABLE catalogo ADD INDEX grupo_padre (grupo, padre_id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'catalogo' AND CONSTRAINT_NAME = 'fk_catalogo_padre') = 0,
  'ALTER TABLE catalogo ADD CONSTRAINT fk_catalogo_padre FOREIGN KEY (padre_id) REFERENCES catalogo(id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
-- La llave única pasa de (grupo, valor) a (grupo, padre_id, valor): la misma submarca puede estar en dos marcas.
-- (Dos marcas con el mismo nombre, que tienen padre NULL, las impide el código: la llave acepta varios NULL.)
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'catalogo' AND INDEX_NAME = 'grupo_padre_valor') = 0,
  'ALTER TABLE catalogo ADD UNIQUE KEY grupo_padre_valor (grupo, padre_id, valor)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'catalogo' AND INDEX_NAME = 'grupo_valor') > 0,
  'ALTER TABLE catalogo DROP INDEX grupo_valor', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- Producto: submarca opcional (siempre de su marca; lo valida la app).
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'productos' AND COLUMN_NAME = 'submarca_id') = 0,
  'ALTER TABLE productos ADD COLUMN submarca_id INT UNSIGNED NULL AFTER marca_id, ADD INDEX submarca_id (submarca_id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'productos' AND CONSTRAINT_NAME = 'fk_productos_submarca') = 0,
  'ALTER TABLE productos ADD CONSTRAINT fk_productos_submarca FOREIGN KEY (submarca_id) REFERENCES catalogo(id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
