-- ============================================================================
-- Migración 005 · Mercado Libre Full (fase 2, etapa 12b)
-- Tres bolsas que nunca se mezclan: Bodega (productos.stock), En tránsito a Full
-- (envíos enviados menos lo que ML confirma recibido) y En Full (lo que dice ML, solo lectura).
--   - Movimientos nuevos: envio_full (−N, sale de bodega) y retorno_full (+N, ML regresa mercancía).
--   - Envíos a Full con partidas, escaneo y lo recibido por ML.
--   - stock_full: lo que ML dice tener por publicación Full.
--   - full_operaciones: operaciones de recepción ya contadas (no se cuentan dos veces).
--   - Reglas de alerta de Full.
--
-- Requiere haber corrido antes la 004_ventas_ml.sql.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos existentes.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

ALTER TABLE movimientos
  MODIFY tipo ENUM('entrada','salida','devolucion','ajuste','danado','envio_full','retorno_full') NOT NULL,
  ADD COLUMN envio_full_id BIGINT UNSIGNED NULL AFTER conteo_id,
  ADD COLUMN cuenta_ml_id INT UNSIGNED NULL AFTER envio_full_id,   -- cuenta de ML del envío o del retorno de Full
  ADD INDEX envio_full_id (envio_full_id);

INSERT IGNORE INTO folios (clave, ultimo) VALUES ('full', 0);

CREATE TABLE envios_full (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folio VARCHAR(20) NOT NULL,                      -- F-00001
  cuenta_ml_id INT UNSIGNED NOT NULL,              -- cada cuenta tiene su propio stock en Full
  inbound_ml VARCHAR(40) NULL,                     -- número del envío en ML (Seller Center)
  fecha_cita DATETIME NULL,                        -- cita de entrega en el centro de ML
  estado ENUM('borrador','preparando','enviado','recibido_parcial','recibido','con_diferencias','cancelado') NOT NULL DEFAULT 'borrador',
  nota VARCHAR(255) NULL,
  creado_por INT UNSIGNED NOT NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  enviado_por INT UNSIGNED NULL,
  enviado DATETIME NULL,
  cerrado DATETIME NULL,
  cerrado_por INT UNSIGNED NULL,
  motivo_cierre VARCHAR(255) NULL,
  UNIQUE KEY folio (folio),
  INDEX cuenta_estado (cuenta_ml_id, estado),
  CONSTRAINT fk_envios_full_cuenta FOREIGN KEY (cuenta_ml_id) REFERENCES cuentas_ml(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE envio_full_partidas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  envio_full_id BIGINT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NOT NULL,
  publicacion_id BIGINT UNSIGNED NOT NULL,         -- la publicación Full de esa cuenta (trae inventory_id)
  cantidad INT NOT NULL,                           -- planeada
  escaneadas INT NOT NULL DEFAULT 0,               -- validación al empacar
  recibidas_ml INT NOT NULL DEFAULT 0,             -- lo que ML confirma recibido
  no_disponibles_ml INT NOT NULL DEFAULT 0,        -- recibido pero no disponible (dañado, sin etiqueta…)
  UNIQUE KEY envio_producto (envio_full_id, producto_id),
  INDEX publicacion_id (publicacion_id),
  CONSTRAINT fk_envio_partidas_envio FOREIGN KEY (envio_full_id) REFERENCES envios_full(id),
  CONSTRAINT fk_envio_partidas_producto FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lo que ML dice tener en Full, por publicación (una fila por inventory_id). Solo se lee de ML.
CREATE TABLE stock_full (
  publicacion_id BIGINT UNSIGNED PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NULL,
  inventory_id VARCHAR(30) NOT NULL,
  disponible INT NOT NULL DEFAULT 0,
  no_disponible INT NOT NULL DEFAULT 0,
  detalle_no_disponible JSON NULL,
  minimo_full INT NULL,                            -- mínimo propio de esa publicación Full (opcional)
  actualizado DATETIME NOT NULL,
  INDEX producto_id (producto_id),
  INDEX cuenta_ml_id (cuenta_ml_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Operaciones de recepción de ML ya asignadas a envíos (una operación nunca se cuenta dos veces).
CREATE TABLE full_operaciones (
  operacion_id VARCHAR(40) PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  inventory_id VARCHAR(30) NOT NULL,
  tipo VARCHAR(40) NOT NULL,
  disponibles INT NOT NULL DEFAULT 0,
  no_disponibles INT NOT NULL DEFAULT 0,
  inbound_ml VARCHAR(40) NULL,
  fecha DATETIME NULL,
  sin_asignar INT NOT NULL DEFAULT 0,              -- piezas recibidas que no cuadraron con ningún envío en tránsito
  registrado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX inventory_id (inventory_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ajustes_app (clave, valor) VALUES ('dias_reabasto_full', '10'), ('dias_objetivo_full', '30');

ALTER TABLE reglas_alerta
  MODIFY tipo ENUM('stock_minimo','agotado','stock_menor_a','ajuste_grande','baja_acelerada','sin_movimiento',
                   'full_cobertura_baja','full_minimo','full_agotado','full_no_disponible','full_diferencia_recepcion','full_sin_stock_bodega') NOT NULL;

INSERT INTO reglas_alerta (nombre, tipo, roles, canales) VALUES
  ('Full: cobertura baja', 'full_cobertura_baja', 'admin,compras', 'correo'),
  ('Full: llegó a su mínimo', 'full_minimo', 'admin,compras', 'correo'),
  ('Full: agotado con ventas', 'full_agotado', 'admin,compras', 'correo'),
  ('Full: piezas no disponibles', 'full_no_disponible', 'admin', 'correo'),
  ('Full: diferencia en recepción', 'full_diferencia_recepcion', 'admin', 'correo'),
  ('Full: bodega sin piezas para resurtir Full', 'full_sin_stock_bodega', 'admin,compras', 'correo');
