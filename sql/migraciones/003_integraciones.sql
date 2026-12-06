-- ============================================================================
-- Migración 003 · Integraciones (fase 2, etapa 9)
-- Base para conectar las 11 cuentas de Mercado Libre y de 1 a 3 tiendas WooCommerce
-- sobre un solo inventario: tokens cifrados, publicaciones ligadas a productos,
-- bandeja de entrada de eventos, cola de stock y registro de llamadas.
-- Todavía no conecta nada real: las cuentas nacen "sin conectar" y con la
-- sincronización de stock APAGADA.
--
-- Requiere haber corrido antes todas las 002_fase2_*.sql.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos: solo agrega tablas y columnas.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

-- ---------- Cuentas de Mercado Libre: conexión (OAuth) ----------
-- Los tokens van cifrados con la llave_cifrado de config.php (nunca en claro, nunca en logs).
ALTER TABLE cuentas_ml
  ADD COLUMN nickname VARCHAR(80) NULL AFTER ml_user_id,
  ADD COLUMN site_id CHAR(3) NOT NULL DEFAULT 'MLM' AFTER nickname,
  ADD COLUMN access_token_cifrado TEXT NULL,
  ADD COLUMN refresh_token_cifrado TEXT NULL,
  ADD COLUMN token_expira DATETIME NULL,
  ADD COLUMN estado_conexion ENUM('sin_conectar','conectada','reautorizar','pausada') NOT NULL DEFAULT 'sin_conectar',
  ADD COLUMN modo_stock ENUM('items','user_products') NOT NULL DEFAULT 'items',
  ADD COLUMN sincronizar_stock TINYINT(1) NOT NULL DEFAULT 0,   -- se enciende a mano cuando el mapeo está revisado
  ADD COLUMN ultimo_error VARCHAR(500) NULL,
  ADD COLUMN ultima_notificacion DATETIME NULL,
  ADD COLUMN ultima_reconciliacion DATETIME NULL;

-- ---------- Tiendas WooCommerce ----------
CREATE TABLE tiendas_woo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(80) NOT NULL,
  url_base VARCHAR(200) NOT NULL,              -- https://tienda.com (sin diagonal final)
  canal_id INT UNSIGNED NOT NULL,              -- cada tienda es su propio canal de venta
  consumer_key_cifrado TEXT NOT NULL,
  consumer_secret_cifrado TEXT NOT NULL,
  webhook_secret_cifrado TEXT NOT NULL,
  estados_que_crean_venta VARCHAR(100) NOT NULL DEFAULT 'processing',
  sincronizar_stock TINYINT(1) NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  ultimo_error VARCHAR(500) NULL,
  ultimo_webhook DATETIME NULL,
  ultima_reconciliacion DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY nombre (nombre),
  CONSTRAINT fk_tiendas_canal FOREIGN KEY (canal_id) REFERENCES canales_venta(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Publicaciones externas ligadas a productos ----------
-- Un producto puede estar en muchas publicaciones (11 cuentas × varias + hasta 3 tiendas).
-- cuenta_ml_id y tienda_woo_id usan 0 (no NULL) cuando no aplican, para que el UNIQUE funcione.
CREATE TABLE publicaciones (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  origen ENUM('ml','woo') NOT NULL,
  cuenta_ml_id INT UNSIGNED NOT NULL DEFAULT 0,
  tienda_woo_id INT UNSIGNED NOT NULL DEFAULT 0,
  externo_id VARCHAR(40) NOT NULL,             -- ML: item_id (MLM123…); Woo: product_id
  variacion_id VARCHAR(40) NOT NULL DEFAULT '',-- '' si no tiene variaciones
  user_product_id VARCHAR(40) NULL,            -- ML, cuentas en modo user_products
  inventory_id VARCHAR(30) NULL,               -- ML Full
  sku_externo VARCHAR(80) NULL,
  producto_id INT UNSIGNED NULL,               -- NULL = sin ligar
  sugerido_id INT UNSIGNED NULL,               -- producto sugerido por código de barras (no se liga solo)
  titulo VARCHAR(255) NULL,
  estado_externo VARCHAR(30) NULL,             -- active, paused, closed… / publish, draft…
  logistica VARCHAR(30) NULL,                  -- ML: fulfillment (Full), cross_docking, drop_off…
  sincroniza TINYINT(1) NOT NULL DEFAULT 1,    -- se apaga en Full o a mano
  colchon INT NOT NULL DEFAULT 0,              -- piezas que NO se publican aquí
  tope INT NULL,                               -- máximo a publicar aquí
  ultimo_enviado INT NULL,
  ultimo_envio DATETIME NULL,
  stock_externo INT NULL,                      -- lo que la plataforma dice tener (reconciliación)
  revisado DATETIME NULL,
  diferencias_seguidas TINYINT UNSIGNED NOT NULL DEFAULT 0, -- noches seguidas con stock publicado distinto
  error VARCHAR(500) NULL,
  ligado_por INT UNSIGNED NULL,
  ligado DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY externo (origen, cuenta_ml_id, tienda_woo_id, externo_id, variacion_id),
  INDEX producto_id (producto_id),
  INDEX sku_externo (sku_externo),
  INDEX cuenta_ml_id (cuenta_ml_id),
  INDEX tienda_woo_id (tienda_woo_id),
  CONSTRAINT fk_publicaciones_producto FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Bandeja de entrada: todo lo que llega de afuera ----------
CREATE TABLE eventos_entrantes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  origen ENUM('ml','woo') NOT NULL,
  cuenta_ml_id INT UNSIGNED NULL,
  tienda_woo_id INT UNSIGNED NULL,
  tema VARCHAR(40) NOT NULL,                   -- orders_v2, items, shipments / order.created…
  recurso VARCHAR(120) NOT NULL,               -- /orders/2000… o el id del pedido Woo
  clave_unica CHAR(64) NOT NULL,               -- sha256: el mismo aviso dos veces no se duplica
  cuerpo MEDIUMTEXT NOT NULL,                  -- JSON crudo, para auditoría
  estado ENUM('pendiente','procesando','hecho','error','ignorado') NOT NULL DEFAULT 'pendiente',
  intentos TINYINT UNSIGNED NOT NULL DEFAULT 0,
  siguiente_intento DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  error VARCHAR(500) NULL,
  recibido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  procesado DATETIME NULL,
  UNIQUE KEY clave_unica (clave_unica),
  INDEX estado_intento (estado, siguiente_intento),
  INDEX recurso (recurso)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Cola de salida: "hay que avisar el disponible de este producto" ----------
-- Una fila por producto: si cambia 30 veces en un minuto, se manda una sola vez el valor final.
CREATE TABLE cola_stock (
  producto_id INT UNSIGNED PRIMARY KEY,
  prioridad TINYINT NOT NULL DEFAULT 0,        -- 1 = llegó a 0 disponible: se manda primero
  solicitado DATETIME(6) NOT NULL,            -- con microsegundos: un cambio durante el envío no se pierde
  intentos TINYINT UNSIGNED NOT NULL DEFAULT 0,
  siguiente_intento DATETIME NOT NULL,
  error VARCHAR(500) NULL,
  INDEX turno (prioridad, siguiente_intento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Registro de llamadas a las APIs externas (sin tokens ni llaves) ----------
CREATE TABLE log_integracion (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  origen ENUM('ml','woo') NOT NULL,
  cuenta_ml_id INT UNSIGNED NULL,
  tienda_woo_id INT UNSIGNED NULL,
  metodo VARCHAR(7) NOT NULL,
  ruta VARCHAR(255) NOT NULL,
  http INT NULL,
  ms INT NULL,
  error VARCHAR(500) NULL,
  INDEX (creado),
  INDEX origen_cuenta (origen, cuenta_ml_id, creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Ventas que llegan solas ----------
ALTER TABLE ventas
  ADD COLUMN tienda_woo_id INT UNSIGNED NULL AFTER cuenta_ml_id,
  ADD COLUMN ml_pack_id BIGINT UNSIGNED NULL AFTER numero_venta,
  ADD COLUMN ml_shipment_id BIGINT UNSIGNED NULL AFTER ml_pack_id,
  ADD COLUMN logistica VARCHAR(30) NULL AFTER ml_shipment_id,
  ADD COLUMN fecha_limite_despacho DATETIME NULL AFTER logistica,
  ADD COLUMN estado_externo VARCHAR(40) NULL AFTER fecha_limite_despacho,
  ADD COLUMN sin_stock TINYINT(1) NOT NULL DEFAULT 0 AFTER rebasa_disponible,  -- entró sin disponible (sobreventa)
  ADD COLUMN es_full TINYINT(1) NOT NULL DEFAULT 0 AFTER sin_stock,
  ADD UNIQUE KEY cuenta_pack (cuenta_ml_id, ml_pack_id),
  ADD UNIQUE KEY tienda_numero (tienda_woo_id, numero_venta),
  ADD INDEX fecha_limite (estado, fecha_limite_despacho),
  ADD CONSTRAINT fk_ventas_tienda FOREIGN KEY (tienda_woo_id) REFERENCES tiendas_woo(id);

-- Un carrito de ML (pack) trae varias órdenes: cada una se registra aquí.
CREATE TABLE venta_ordenes_ml (
  venta_id BIGINT UNSIGNED NOT NULL,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  ml_order_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (venta_id, ml_order_id),
  UNIQUE KEY cuenta_orden (cuenta_ml_id, ml_order_id),
  CONSTRAINT fk_ordenes_ml_venta FOREIGN KEY (venta_id) REFERENCES ventas(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE venta_partidas ADD COLUMN publicacion_id BIGINT UNSIGNED NULL AFTER sku_externo;

-- Colchón general del producto: piezas que no se publican en ninguna vía (contra sobreventa).
ALTER TABLE productos ADD COLUMN colchon_global INT NOT NULL DEFAULT 0 AFTER reservado;

-- Ajustes de la sincronización.
INSERT IGNORE INTO ajustes_app (clave, valor) VALUES
 ('ml_llamadas_por_segundo', '5'),   -- límite propio por cuenta
 ('stock_lote', '50');               -- productos por vuelta del trabajador de stock
