-- ============================================================================
-- Migración 007 · Notas de venta, clientes y mayúsculas
--   - clientes: catálogo de clientes para las notas de venta (vendido a / enviar a).
--   - ventas: una nota de venta ES una venta (aparta piezas y sigue validar → surtir → despachar)
--     con su propio folio N-00001 (folios.clave = 'nota'). Estas columnas guardan lo que la nota
--     imprime: cliente, condiciones, envío, descuento, IVA y anticipo. Los datos del cliente se
--     leen de `clientes` al mostrar la nota: si se corrigen, la nota sale corregida.
--     El precio de cada producto ya vive en venta_partidas.
--   - lineas_venta: los teléfonos (WhatsApp) de la empresa donde se hacen las ventas.
--   - cuentas_pago.terminacion: últimos 4 dígitos de la tarjeta donde se recibe el pago.
--     Cada nota guarda quién vendió (vendedor_id), en qué teléfono (linea_venta_id) y a qué
--     tarjeta se pagó (cuenta_pago_id), para el resumen de ventas y pagos por vendedor.
--   - Apartados (ventas.es_apartado): notas que se pagan en varias fechas; el producto puede ser
--     sobre pedido. Sus piezas quedan apartadas y no se surten hasta que el saldo llega a 0.
--   - nota_pagos: cada pago de una nota (anticipo, abonos, liquidación) con fecha y tarjeta.
--     ventas.anticipo guarda la suma de los pagos vigentes (no anulados).
--   - Todo el texto capturado a mano pasa a MAYÚSCULAS (desde ahora la app lo guarda así).
--     No se tocan correos, usuarios de acceso, contraseñas, llaves, URLs, la bitácora (es historia)
--     ni lo que llega de Mercado Libre o WooCommerce (títulos y números externos).
--     Las comparaciones de la base no distinguen mayúsculas (utf8mb4_unicode_ci), así que no
--     aparecen duplicados nuevos.
--   - Proveedores: ya no se usan en la app. La tabla y las columnas proveedor_id se conservan con
--     lo que tenían (nada se borra).
--
-- Requiere haber corrido antes la 006_api.sql.
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra datos; sí cambia a mayúsculas el texto listado abajo.
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

CREATE TABLE clientes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(150) NOT NULL,
  rfc VARCHAR(13) NULL,
  telefono VARCHAR(20) NULL,
  email VARCHAR(150) NULL,
  direccion VARCHAR(255) NULL,                 -- de facturación ("Vendido a")
  direccion_envio VARCHAR(255) NULL,           -- si se envía a otra dirección ("Enviar a")
  notas VARCHAR(255) NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Teléfonos de la empresa donde se vende (Listas → Teléfonos de venta).
CREATE TABLE lineas_venta (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL,                 -- "WHATSAPP VENTAS 1"
  numero VARCHAR(20) NULL,                     -- el número del teléfono
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Terminación de la tarjeta de cada cuenta de pago (Listas → Cuentas de pago).
ALTER TABLE cuentas_pago ADD COLUMN terminacion CHAR(4) NULL AFTER nombre;

ALTER TABLE ventas
  ADD COLUMN es_nota TINYINT(1) NOT NULL DEFAULT 0 AFTER es_full,
  ADD COLUMN es_apartado TINYINT(1) NOT NULL DEFAULT 0 AFTER es_nota,
  ADD COLUMN cliente_id INT UNSIGNED NULL AFTER es_apartado,
  ADD COLUMN linea_venta_id INT UNSIGNED NULL AFTER cliente_id,     -- teléfono donde se vendió
  ADD COLUMN condiciones VARCHAR(40) NULL AFTER linea_venta_id,          -- CONTADO, CRÉDITO 15 DÍAS…
  ADD COLUMN envio_via VARCHAR(60) NULL AFTER condiciones,           -- paquetería o "RECOGE EN TIENDA"
  ADD COLUMN costo_envio DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER envio_via,
  ADD COLUMN descuento DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER costo_envio,
  ADD COLUMN iva_tasa DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER descuento, -- 0 o 16
  ADD COLUMN anticipo DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER iva_tasa,  -- pagado: suma de nota_pagos vigentes
  ADD INDEX es_nota (es_nota, id),
  ADD INDEX cliente_id (cliente_id),
  ADD INDEX linea_venta_id (linea_venta_id),
  ADD CONSTRAINT fk_ventas_cliente FOREIGN KEY (cliente_id) REFERENCES clientes(id),
  ADD CONSTRAINT fk_ventas_linea FOREIGN KEY (linea_venta_id) REFERENCES lineas_venta(id);

-- Pagos de cada nota (anticipo, abonos y liquidación de los apartados).
CREATE TABLE nota_pagos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id BIGINT UNSIGNED NOT NULL,
  fecha DATE NOT NULL,                         -- día en que se recibió el pago
  importe DECIMAL(10,2) NOT NULL,
  cuenta_pago_id INT UNSIGNED NOT NULL,        -- tarjeta donde se recibió
  nota VARCHAR(255) NULL,                      -- ANTICIPO, LIQUIDACIÓN…
  registrado_por INT UNSIGNED NOT NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  anulado DATETIME NULL,                       -- un pago capturado por error se anula (nunca se borra)
  anulado_por INT UNSIGNED NULL,
  motivo_anulado VARCHAR(255) NULL,
  id_cliente CHAR(36) NULL,                    -- UUID del formulario contra dobles envíos
  UNIQUE KEY id_cliente (id_cliente),
  INDEX venta_id (venta_id),
  INDEX fecha (fecha),
  INDEX cuenta_fecha (cuenta_pago_id, fecha),
  CONSTRAINT fk_pagos_venta FOREIGN KEY (venta_id) REFERENCES ventas(id),
  CONSTRAINT fk_pagos_cuenta FOREIGN KEY (cuenta_pago_id) REFERENCES cuentas_pago(id),
  CONSTRAINT fk_pagos_usuario FOREIGN KEY (registrado_por) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Folio propio de las notas: N-00001, N-00002… (las demás ventas siguen con V-).
INSERT INTO folios (clave, ultimo) VALUES ('nota', 0);

-- ---------- Mayúsculas en lo ya guardado ----------
UPDATE usuarios SET nombre = UPPER(nombre);
UPDATE catalogo SET valor = UPPER(valor);
UPDATE ubicaciones SET piso = UPPER(piso), seccion = UPPER(seccion);
UPDATE productos SET nombre = UPPER(nombre), sku = UPPER(sku);
UPDATE codigos SET codigo = UPPER(codigo);
UPDATE trabajadores SET nombre = UPPER(nombre);
UPDATE canales_venta SET nombre = UPPER(nombre);
UPDATE cuentas_ml SET alias = UPPER(alias);
UPDATE cuentas_pago SET nombre = UPPER(nombre);
UPDATE paqueterias SET nombre = UPPER(nombre);
UPDATE tiendas_woo SET nombre = UPPER(nombre);
UPDATE ventas SET numero_venta = UPPER(numero_venta), nota = UPPER(nota), guia = UPPER(guia), motivo_cancelacion = UPPER(motivo_cancelacion);
UPDATE movimientos SET referencia = UPPER(referencia), nota = UPPER(nota), motivo = UPPER(motivo);
UPDATE reglas_alerta SET nombre = UPPER(nombre), alcance_valor = UPPER(alcance_valor);
UPDATE ordenes_compra SET nota = UPPER(nota);
UPDATE conteos SET nota = UPPER(nota);
UPDATE envios_full SET nota = UPPER(nota), inbound_ml = UPPER(inbound_ml), motivo_cierre = UPPER(motivo_cierre);
UPDATE avisos_integracion SET nota = UPPER(nota);
UPDATE llaves_api SET nombre = UPPER(nombre);
