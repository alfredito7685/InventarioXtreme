-- ============================================================================
-- Migración 002 · Fase 2, etapa 2
-- Entradas, Devoluciones y Dañados: tipo 'danado', motivo, id_cliente
-- (contra dobles envíos), devoluciones por cancelación y movimiento de origen.
--
-- Requiere haber corrido antes 002_fase2_etapa1.sql.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos: solo agrega columnas.
--   4. Al final viene un REPORTE de productos con existencia negativa. Desde esta
--      etapa la app ya no deja que la existencia baje de 0: esos productos
--      necesitan una Corrección (conteo) antes de que se les pueda sacar algo.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

ALTER TABLE movimientos
  MODIFY tipo ENUM('entrada','salida','devolucion','ajuste','danado') NOT NULL,
  -- Obligatorio en correcciones con diferencia y en dañados.
  ADD COLUMN motivo VARCHAR(255) NULL AFTER nota,
  -- UUID que manda el navegador: si el mismo envío llega dos veces no se duplica.
  ADD COLUMN id_cliente CHAR(36) NULL AFTER usuario_id,
  -- Devoluciones que genera la cancelación de una venta (etapa 4): no cuentan como devoluciones en el panel.
  ADD COLUMN por_cancelacion TINYINT(1) NOT NULL DEFAULT 0 AFTER id_cliente,
  -- Movimiento del que sale este: el dañado de una devolución en mal estado,
  -- o la entrada que recupera un dañado.
  ADD COLUMN origen_id BIGINT UNSIGNED NULL AFTER revierte_id,
  ADD UNIQUE KEY id_cliente (id_cliente),
  ADD INDEX origen_id (origen_id);

-- ---------- REPORTE: productos con existencia negativa ----------
SELECT p.id, p.sku, p.nombre, p.stock
  FROM productos p
 WHERE p.stock < 0
 ORDER BY p.stock;
