-- ============================================================================
-- Migración 002 · Fase 2, etapas 3 y 4
-- Listas de personas, canales y cuentas; ventas con folio, apartado (reservado),
-- validación en puerta por escaneo y salida ligada a la venta.
--
-- Requiere haber corrido antes 002_fase2_etapa1.sql y 002_fase2_etapa2.sql.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra ni cambia datos: solo agrega tablas y columnas.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

-- ---------- Personas, canales y cuentas (pantalla Listas) ----------
-- Quien vende y quien arma paquetes. Puede o no tener cuenta para entrar.
CREATE TABLE trabajadores (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL,
  email VARCHAR(150) NULL,
  usuario_id INT UNSIGNED NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY usuario_id (usuario_id),
  CONSTRAINT fk_trabajadores_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE canales_venta (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL,
  pide_cuenta_ml TINYINT(1) NOT NULL DEFAULT 0,
  pide_numero_venta TINYINT(1) NOT NULL DEFAULT 0,
  pide_telefono TINYINT(1) NOT NULL DEFAULT 0,
  orden SMALLINT NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO canales_venta (nombre, pide_cuenta_ml, pide_numero_venta, pide_telefono, orden) VALUES
  ('Mercado Libre', 1, 1, 0, 1),
  ('WhatsApp', 0, 0, 1, 2),
  ('Página', 0, 1, 0, 3);

-- Las 11 cuentas de Mercado Libre. ml_user_id se llena al conectarla (etapa 10).
CREATE TABLE cuentas_ml (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  alias VARCHAR(80) NOT NULL,
  ml_user_id BIGINT UNSIGNED NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY alias (alias),
  UNIQUE KEY ml_user_id (ml_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "A qué cuenta fue el pago"
CREATE TABLE cuentas_pago (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(80) NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Para "Marcar despachada"
CREATE TABLE paqueterias (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Apartado ----------
-- Piezas apartadas por ventas registradas que todavía no salen. Disponible = stock − reservado (se calcula).
ALTER TABLE productos ADD COLUMN reservado INT NOT NULL DEFAULT 0 AFTER stock;

-- ---------- Ventas ----------
CREATE TABLE folios (
  clave VARCHAR(20) PRIMARY KEY,
  ultimo BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO folios (clave, ultimo) VALUES ('venta', 0);

CREATE TABLE ventas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folio VARCHAR(20) NOT NULL,
  canal_id INT UNSIGNED NOT NULL,
  cuenta_ml_id INT UNSIGNED NULL,
  numero_venta VARCHAR(60) NULL,
  telefono VARCHAR(20) NULL,
  cuenta_pago_id INT UNSIGNED NULL,
  vendedor_id INT UNSIGNED NULL,               -- trabajador que vendió (obligatorio en manuales)
  surtidor_id INT UNSIGNED NULL,               -- trabajador que arma el paquete
  fecha_venta DATE NOT NULL,
  nota VARCHAR(255) NULL,
  estado ENUM('pendiente_surtir','surtida','empacada','despachada','cancelada') NOT NULL DEFAULT 'pendiente_surtir',
  origen ENUM('manual','api_ml','woo') NOT NULL DEFAULT 'manual',
  requiere_revision TINYINT(1) NOT NULL DEFAULT 0,
  rebasa_disponible TINYINT(1) NOT NULL DEFAULT 0, -- al registrarla, algún producto pedía más de lo disponible
  registrada_por INT UNSIGNED NOT NULL,
  validada_por INT UNSIGNED NULL,
  validada DATETIME NULL,
  surtida_incompleta TINYINT(1) NOT NULL DEFAULT 0,
  empacada_por INT UNSIGNED NULL,
  empacada DATETIME NULL,
  despachada_por INT UNSIGNED NULL,
  despachada DATETIME NULL,
  paqueteria_id INT UNSIGNED NULL,
  guia VARCHAR(80) NULL,
  cancelada_por INT UNSIGNED NULL,
  cancelada DATETIME NULL,
  motivo_cancelacion VARCHAR(255) NULL,
  id_cliente CHAR(36) NULL,                    -- UUID del formulario: el mismo envío dos veces no crea otra venta
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY folio (folio),
  UNIQUE KEY id_cliente (id_cliente),
  UNIQUE KEY canal_numero (canal_id, cuenta_ml_id, numero_venta),
  INDEX estado_creado (estado, creado),
  INDEX cuenta_ml_id (cuenta_ml_id),
  INDEX vendedor_id (vendedor_id),
  INDEX surtidor_id (surtidor_id),
  INDEX fecha_venta (fecha_venta),
  INDEX numero_venta (numero_venta),
  CONSTRAINT fk_ventas_canal FOREIGN KEY (canal_id) REFERENCES canales_venta(id),
  CONSTRAINT fk_ventas_cuenta_ml FOREIGN KEY (cuenta_ml_id) REFERENCES cuentas_ml(id),
  CONSTRAINT fk_ventas_cuenta_pago FOREIGN KEY (cuenta_pago_id) REFERENCES cuentas_pago(id),
  CONSTRAINT fk_ventas_vendedor FOREIGN KEY (vendedor_id) REFERENCES trabajadores(id),
  CONSTRAINT fk_ventas_surtidor FOREIGN KEY (surtidor_id) REFERENCES trabajadores(id),
  CONSTRAINT fk_ventas_paqueteria FOREIGN KEY (paqueteria_id) REFERENCES paqueterias(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE venta_partidas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id BIGINT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NULL,               -- puede ser kit; NULL solo si llegó por integración sin SKU conocido
  sku_externo VARCHAR(80) NULL,
  cantidad INT NOT NULL,
  escaneadas INT NOT NULL DEFAULT 0,           -- avance (en kits se lleva por pieza en venta_avance)
  UNIQUE KEY venta_producto (venta_id, producto_id),
  CONSTRAINT fk_partidas_venta FOREIGN KEY (venta_id) REFERENCES ventas(id),
  CONSTRAINT fk_partidas_producto FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Avance de la validación en puerta, por pieza física (los kits se abren en sus piezas).
-- requeridas = lo que se aparta; escaneadas = lo que ya pasó por el lector.
CREATE TABLE venta_avance (
  venta_id BIGINT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NOT NULL,
  requeridas INT NOT NULL,
  escaneadas INT NOT NULL DEFAULT 0,
  PRIMARY KEY (venta_id, producto_id),
  CONSTRAINT fk_avance_venta FOREIGN KEY (venta_id) REFERENCES ventas(id),
  CONSTRAINT fk_avance_producto FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Movimientos ligados a una venta ----------
ALTER TABLE movimientos
  ADD COLUMN venta_id BIGINT UNSIGNED NULL AFTER kit_id,
  ADD INDEX venta_id (venta_id),
  ADD CONSTRAINT fk_movimientos_venta FOREIGN KEY (venta_id) REFERENCES ventas(id);

-- Chequeos de la puerta ligados a la venta
ALTER TABLE chequeos
  ADD COLUMN venta_id BIGINT UNSIGNED NULL,
  ADD INDEX venta_id (venta_id);
