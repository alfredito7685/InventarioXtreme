-- ============================================================================
-- Migración 002 · Fase 2, etapa 8
-- Proveedores y órdenes de compra, conteo físico por anaquel, costo y precio de
-- los productos (y lo que valía cada venta) y canal WhatsApp en las alertas.
--
-- Requiere haber corrido antes 002_fase2_etapa1.sql, etapa2, etapa3 y etapa7.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos: solo agrega tablas y columnas.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

-- ---------- Proveedores (pantalla Listas) ----------
CREATE TABLE proveedores (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL,
  contacto VARCHAR(100) NULL,
  telefono VARCHAR(20) NULL,
  email VARCHAR(150) NULL,
  notas VARCHAR(255) NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Productos: costo, precio y proveedor principal ----------
-- Solo los ven y editan admin y compras. NULL = no capturado.
ALTER TABLE productos
  ADD COLUMN costo DECIMAL(10,2) NULL AFTER stock_min,
  ADD COLUMN precio DECIMAL(10,2) NULL AFTER costo,
  ADD COLUMN proveedor_id INT UNSIGNED NULL AFTER ubicacion_id,
  ADD INDEX proveedor_id (proveedor_id),
  ADD CONSTRAINT fk_productos_proveedor FOREIGN KEY (proveedor_id) REFERENCES proveedores(id);

-- Lo que valía cada partida al registrar la venta: si después cambia el precio, el panel no se mueve.
ALTER TABLE venta_partidas
  ADD COLUMN precio_unitario DECIMAL(10,2) NULL AFTER cantidad,
  ADD COLUMN costo_unitario DECIMAL(10,2) NULL AFTER precio_unitario;

-- ---------- Órdenes de compra ----------
CREATE TABLE ordenes_compra (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  proveedor_id INT UNSIGNED NULL,              -- NULL = sin proveedor asignado
  estado ENUM('borrador','enviada','recibida_parcial','recibida','cancelada') NOT NULL DEFAULT 'borrador',
  nota VARCHAR(255) NULL,
  creada_por INT UNSIGNED NOT NULL,
  creada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  enviada DATETIME NULL,
  recibida DATETIME NULL,                      -- cuando llegó completa
  cancelada DATETIME NULL,
  cancelada_por INT UNSIGNED NULL,
  INDEX estado_creada (estado, creada),
  INDEX proveedor_id (proveedor_id),
  CONSTRAINT fk_ordenes_proveedor FOREIGN KEY (proveedor_id) REFERENCES proveedores(id),
  CONSTRAINT fk_ordenes_creada_por FOREIGN KEY (creada_por) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lo recibido NO se guarda aquí: es la suma de las entradas ligadas a la orden (movimientos.orden_compra_id).
CREATE TABLE orden_compra_partidas (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  orden_id INT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NOT NULL,
  cantidad INT NOT NULL,
  costo_unitario DECIMAL(10,2) NULL,
  UNIQUE KEY orden_producto (orden_id, producto_id),
  CONSTRAINT fk_oc_partidas_orden FOREIGN KEY (orden_id) REFERENCES ordenes_compra(id),
  CONSTRAINT fk_oc_partidas_producto FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Conteo físico por anaquel ----------
CREATE TABLE conteos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ubicacion_id INT UNSIGNED NOT NULL,
  estado ENUM('abierto','enviado','aprobado','rechazado') NOT NULL DEFAULT 'abierto',
  creado_por INT UNSIGNED NOT NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  enviado DATETIME NULL,
  ultimo_mov_id BIGINT UNSIGNED NULL,         -- último movimiento al enviar: lo posterior se suma al aprobar
  aprobado_por INT UNSIGNED NULL,              -- quien lo aprobó o lo rechazó
  aprobado DATETIME NULL,
  nota VARCHAR(255) NULL,
  INDEX estado_creado (estado, creado),
  INDEX ubicacion_id (ubicacion_id),
  CONSTRAINT fk_conteos_ubicacion FOREIGN KEY (ubicacion_id) REFERENCES ubicaciones(id),
  CONSTRAINT fk_conteos_creado_por FOREIGN KEY (creado_por) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- sistema = existencia al enviar el conteo. estado por renglón: el admin puede rechazar renglones sueltos.
CREATE TABLE conteo_partidas (
  conteo_id INT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NOT NULL,
  sistema INT NULL,
  contado INT NOT NULL DEFAULT 0,
  estado ENUM('pendiente','aplicada','sin_diferencia','rechazada') NOT NULL DEFAULT 'pendiente',
  movimiento_id BIGINT UNSIGNED NULL,          -- la corrección que creó al aprobarse
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (conteo_id, producto_id),
  CONSTRAINT fk_conteo_partidas_conteo FOREIGN KEY (conteo_id) REFERENCES conteos(id),
  CONSTRAINT fk_conteo_partidas_producto FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Movimientos: orden de compra, conteo, proveedor y costo ----------
ALTER TABLE movimientos
  ADD COLUMN orden_compra_id INT UNSIGNED NULL AFTER venta_id,
  ADD COLUMN conteo_id INT UNSIGNED NULL AFTER orden_compra_id,
  ADD COLUMN proveedor_id INT UNSIGNED NULL AFTER conteo_id,
  ADD COLUMN costo_unitario DECIMAL(10,2) NULL AFTER proveedor_id,
  ADD INDEX orden_compra_id (orden_compra_id),
  ADD INDEX conteo_id (conteo_id);

-- ---------- Alertas por WhatsApp (solo el adaptador; hoy escribe en el log) ----------
ALTER TABLE reglas_alerta ADD COLUMN canales VARCHAR(40) NOT NULL DEFAULT 'correo' AFTER correos;
ALTER TABLE usuarios ADD COLUMN telefono VARCHAR(20) NULL AFTER email;
