-- ============================================================================
-- Migración 012 · División de paquetes (split) y kits virtuales de Mercado Libre
--   1 · Split: cuando ML divide un envío en dos cajas, la venta NO se cancela: queda "en división"
--       (ml_split_desde) sin liberar lo apartado, y luego con varios envíos (ventas_envios_ml): una venta,
--       dos guías. Pedidos, Imprimir guías y la hora de despacho trabajan por envío.
--   2 · Kits virtuales: ML crea una orden por componente; todas caen en una sola venta (como un carrito)
--       y la venta guarda el título de la publicación del kit (ml_kit_titulo) para el distintivo "Kit de ML".
--   3 · Freno de llamadas compartido: ML cuenta el límite por aplicación, no por cuenta. ml_cupo_llamadas
--       lleva las llamadas de cada segundo para TODOS los procesos (crons y pantallas) a la vez.
--
-- Correr DESPUÉS de la 011. Se puede correr dos veces sin dañar nada.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

-- ---------- 1 · Split de envíos ----------
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'ml_split_desde') = 0,
  'ALTER TABLE ventas ADD COLUMN ml_split_desde DATETIME NULL AFTER costo_envio_ml', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- Envíos de una venta de ML cuando tiene más de uno (después de un split). El envío original queda
-- anotado como cancelado (pack_splitted) para el historial; los nuevos traen sibling_id.
CREATE TABLE IF NOT EXISTS ventas_envios_ml (
  venta_id BIGINT UNSIGNED NOT NULL,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  ml_shipment_id BIGINT UNSIGNED NOT NULL,
  ml_pack_id BIGINT UNSIGNED NULL,
  sibling_id BIGINT UNSIGNED NULL,             -- el envío del que salió (el original dividido)
  estado VARCHAR(30) NULL,                     -- status del envío en ML (ready_to_ship, shipped, cancelled…)
  subestado VARCHAR(40) NULL,                  -- ready_to_print, printed, pack_splitted…
  guia VARCHAR(80) NULL,                       -- número de rastreo
  fecha_limite_despacho DATETIME NULL,
  guia_impresa DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (venta_id, ml_shipment_id),
  UNIQUE KEY cuenta_envio (cuenta_ml_id, ml_shipment_id),
  CONSTRAINT fk_envios_ml_venta FOREIGN KEY (venta_id) REFERENCES ventas(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- 2 · Kits virtuales ----------
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'ml_kit_titulo') = 0,
  'ALTER TABLE ventas ADD COLUMN ml_kit_titulo VARCHAR(255) NULL AFTER ml_split_desde', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- ---------- 3 · Freno de llamadas a ML compartido entre procesos ----------
-- Una fila por segundo (marca de tiempo Unix) con las llamadas hechas en ese segundo. Se borra lo de más de 1 hora.
CREATE TABLE IF NOT EXISTS ml_cupo_llamadas (
  segundo INT UNSIGNED PRIMARY KEY,
  llamadas INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO ajustes_app (clave, valor) VALUES ('ml_pausa_hasta', '0');   -- un 429 frena a toda la app hasta esta hora (Unix)
