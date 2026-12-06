-- ============================================================================
-- Migración 004 · Ventas de Mercado Libre que entran solas (fase 2, etapa 11)
--   - cuentas_ml.modo_ventas: 'sombra' (por defecto) = las órdenes de ML NO crean ventas; solo se
--     comparan contra las que la bodega captura a mano (tabla ml_sombra). 'real' = crean la venta.
--     Se pasa a 'real' cuenta por cuenta desde Integraciones, después de la semana de prueba.
--   - avisos_integracion: avisos que alguien tiene que atender (venta cancelada en ML que ya se armó,
--     ML dice que salió pero en bodega no se completó, carrito cancelado en parte…).
--
-- Requiere haber corrido antes la 003_integraciones.sql.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos: solo agrega tablas y una columna.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

ALTER TABLE cuentas_ml
  ADD COLUMN modo_ventas ENUM('sombra','real') NOT NULL DEFAULT 'sombra' AFTER sincronizar_stock;

-- Modo sombra: cada orden (o carrito) pagada de ML y si la bodega ya la capturó a mano.
CREATE TABLE ml_sombra (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  numero_venta VARCHAR(60) NOT NULL,           -- pack_id o, si no hay carrito, order_id
  ml_order_ids VARCHAR(255) NOT NULL,
  fecha_venta DATETIME NOT NULL,
  estado_externo VARCHAR(40) NULL,
  es_full TINYINT(1) NOT NULL DEFAULT 0,
  resumen VARCHAR(500) NOT NULL,                -- "2 × SKU123 (Audífonos…), 1 × ¿sin ligar? MLM55"
  piezas INT NOT NULL DEFAULT 0,
  sin_ligar INT NOT NULL DEFAULT 0,             -- renglones que no se pudieron ligar a un producto
  venta_id BIGINT UNSIGNED NULL,                -- la venta manual que coincide (canal ML + cuenta + número)
  diferencia VARCHAR(255) NULL,                 -- piezas distintas entre la orden y la venta manual
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revisado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY cuenta_numero (cuenta_ml_id, numero_venta),
  INDEX venta_id (venta_id),
  INDEX fecha (fecha_venta)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Avisos de integraciones. clave evita repetir el mismo aviso (tipo + venta, por ejemplo).
CREATE TABLE avisos_integracion (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clave CHAR(64) NOT NULL,
  tipo VARCHAR(40) NOT NULL,
  urgente TINYINT(1) NOT NULL DEFAULT 0,
  mensaje VARCHAR(500) NOT NULL,
  venta_id BIGINT UNSIGNED NULL,
  cuenta_ml_id INT UNSIGNED NULL,
  tienda_woo_id INT UNSIGNED NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  atendido DATETIME NULL,
  atendido_por INT UNSIGNED NULL,
  nota VARCHAR(255) NULL,
  UNIQUE KEY clave (clave),
  INDEX pendientes (atendido, urgente, creado),
  INDEX venta_id (venta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
