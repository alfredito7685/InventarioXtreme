-- Inventario Xtremechiwas · Estructura de la base de datos (MySQL 8 / MariaDB 10.6+)
-- Se importa una sola vez desde phpMyAdmin en Hostinger (pestaña "Importar").

SET NAMES utf8mb4;

CREATE TABLE usuarios (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL,
  usuario VARCHAR(50) NOT NULL UNIQUE,
  email VARCHAR(150) NULL,
  pass_hash VARCHAR(255) NOT NULL,
  rol ENUM('admin','compras','bodega','paqueteria') NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE intentos_login (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip VARCHAR(45) NOT NULL,
  usuario VARCHAR(50) NOT NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (ip, creado),
  INDEX (usuario, creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Un producto = un SKU. Stock y stock mínimo viven aquí.
CREATE TABLE productos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sku VARCHAR(80) NOT NULL UNIQUE,
  marca VARCHAR(100) NOT NULL DEFAULT '',
  modelo VARCHAR(255) NOT NULL DEFAULT '',
  stock INT NOT NULL DEFAULT 0,
  stock_min INT NOT NULL DEFAULT 0,
  es_kit TINYINT(1) NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX (marca),
  INDEX (modelo(60)),
  INDEX (stock)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Códigos que se pueden escanear. Un producto puede tener varios (UPC, código interno, otro)
-- y un mismo UPC puede estar en varios productos (variantes): al escanearlo la app pregunta cuál.
CREATE TABLE codigos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  producto_id INT UNSIGNED NOT NULL,
  codigo VARCHAR(64) NOT NULL,
  tipo ENUM('upc','interno','otro') NOT NULL DEFAULT 'upc',
  UNIQUE KEY prod_codigo (producto_id, codigo),
  INDEX (codigo),
  FOREIGN KEY (producto_id) REFERENCES productos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Piezas de un kit. El kit no tiene stock propio: al venderlo se descuenta cada pieza.
CREATE TABLE kit_piezas (
  kit_id INT UNSIGNED NOT NULL,
  pieza_id INT UNSIGNED NOT NULL,
  cantidad INT NOT NULL DEFAULT 1,
  PRIMARY KEY (kit_id, pieza_id),
  FOREIGN KEY (kit_id) REFERENCES productos(id) ON DELETE CASCADE,
  FOREIGN KEY (pieza_id) REFERENCES productos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada cambio de stock queda aquí. El stock nunca se edita a mano.
CREATE TABLE movimientos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  producto_id INT UNSIGNED NOT NULL,
  tipo ENUM('entrada','salida','devolucion','ajuste') NOT NULL,
  cantidad INT NOT NULL,              -- con signo: +entra, -sale
  stock_antes INT NOT NULL,
  stock_despues INT NOT NULL,
  referencia VARCHAR(120) NULL,       -- número de venta, guía, factura del proveedor...
  nota VARCHAR(255) NULL,
  kit_id INT UNSIGNED NULL,           -- si salió como parte de un kit
  revierte_id BIGINT UNSIGNED NULL,   -- si este movimiento deshace otro
  usuario_id INT UNSIGNED NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (producto_id, creado),
  INDEX (tipo, creado),
  INDEX (creado),
  INDEX (referencia),
  FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chequeos: solo se escanea para saber si está bien. No cambia el stock.
CREATE TABLE chequeos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  codigo VARCHAR(64) NOT NULL,
  producto_id INT UNSIGNED NULL,
  esperado_id INT UNSIGNED NULL,
  resultado ENUM('ok','no_coincide','no_encontrado') NOT NULL,
  referencia VARCHAR(120) NULL,
  usuario_id INT UNSIGNED NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reglas de alerta que crea el equipo.
CREATE TABLE reglas_alerta (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(120) NOT NULL,
  tipo ENUM('stock_minimo','agotado','stock_menor_a','ajuste_grande','baja_acelerada','sin_movimiento') NOT NULL,
  alcance ENUM('todos','marca','sku') NOT NULL DEFAULT 'todos',
  alcance_valor VARCHAR(120) NULL,
  umbral DECIMAL(10,2) NULL,
  roles VARCHAR(100) NOT NULL DEFAULT 'admin,compras',
  correos TEXT NULL,
  activa TINYINT(1) NOT NULL DEFAULT 1,
  creado_por INT UNSIGNED NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE alertas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  regla_id INT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NOT NULL,
  mensaje VARCHAR(500) NOT NULL,
  estado ENUM('abierta','resuelta') NOT NULL DEFAULT 'abierta',
  notificada TINYINT(1) NOT NULL DEFAULT 0,
  creada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resuelta DATETIME NULL,
  resuelta_por INT UNSIGNED NULL,
  INDEX (estado, creada),
  INDEX (regla_id, producto_id, estado),
  FOREIGN KEY (regla_id) REFERENCES reglas_alerta(id) ON DELETE CASCADE,
  FOREIGN KEY (producto_id) REFERENCES productos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE ajustes_app (
  clave VARCHAR(60) PRIMARY KEY,
  valor VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO ajustes_app (clave, valor) VALUES
 ('dias_reabasto', '30'),        -- días que tarda en llegar un pedido del proveedor
 ('dias_historial', '60'),       -- ventana para calcular la venta promedio
 ('factor_acelerada', '2'),      -- "baja acelerada" = la última semana vende X veces más que lo normal
 ('min_piezas_acelerada', '3');  -- y al menos estas piezas en la semana

-- Reglas que vienen listas. Se pueden editar o desactivar desde la app.
INSERT INTO reglas_alerta (nombre, tipo, alcance, umbral, roles) VALUES
 ('Llegó al stock mínimo', 'stock_minimo', 'todos', NULL, 'admin,compras'),
 ('Producto agotado', 'agotado', 'todos', NULL, 'admin,compras,bodega'),
 ('Ajuste grande en conteo', 'ajuste_grande', 'todos', 5, 'admin'),
 ('Baja acelerada: se acaba antes de reabastecer', 'baja_acelerada', 'todos', NULL, 'admin,compras');
