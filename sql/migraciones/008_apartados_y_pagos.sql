-- ============================================================================
-- Migración 008 · Apartados y pagos de notas (y lo que le falte a la 007)
--   - ventas.es_apartado: notas que se pagan en varias fechas (producto sobre pedido). Sus piezas
--     quedan apartadas y no se surten hasta que el saldo llega a 0.
--   - nota_pagos: cada pago de una nota (anticipo, abonos, liquidación) con día y tarjeta.
--     ventas.anticipo = suma de los pagos vigentes (los anulados no cuentan; nunca se borran).
--   - Las notas que ya existen con anticipo y tarjeta reciben ese anticipo como su primer pago.
--   - Repite el paso a MAYÚSCULAS de la 007 (si ya se hizo, no cambia nada).
--   - usuarios.rol acepta 'full': la persona del área de Mercado Libre Full.
--   - usuarios.telegram_chat_id: el chat de Telegram de cada administrador (antes en ajustes_app).
--   - usuarios.actividad_vista_id: hasta qué renglón de la bitácora revisó el administrador principal
--     lo que hizo el equipo (la viñeta de arriba cuenta lo que sigue).
--
-- SE PUEDE CORRER AUNQUE LA 007 HAYA QUEDADO A MEDIAS O SE HAYA MODIFICADO: antes de crear cada
-- tabla, columna, índice o llave revisa si ya existe y, si existe, la deja como está. También se
-- puede correr dos veces sin dañar nada.
--
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

-- ---------- Tablas (si la 007 no las creó) ----------
CREATE TABLE IF NOT EXISTS clientes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(150) NOT NULL,
  rfc VARCHAR(13) NULL,
  telefono VARCHAR(20) NULL,
  email VARCHAR(150) NULL,
  direccion VARCHAR(255) NULL,
  direccion_envio VARCHAR(255) NULL,
  notas VARCHAR(255) NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lineas_venta (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL,
  numero VARCHAR(20) NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO folios (clave, ultimo) VALUES ('nota', 0);

-- ---------- Columnas: cada una solo si falta ----------
-- Patrón: arma el ALTER si la columna no existe; si existe, corre "DO 0" (no hace nada).
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_pago' AND COLUMN_NAME = 'terminacion') = 0,
  'ALTER TABLE cuentas_pago ADD COLUMN terminacion CHAR(4) NULL AFTER nombre', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'es_nota') = 0,
  'ALTER TABLE ventas ADD COLUMN es_nota TINYINT(1) NOT NULL DEFAULT 0 AFTER es_full', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'es_apartado') = 0,
  'ALTER TABLE ventas ADD COLUMN es_apartado TINYINT(1) NOT NULL DEFAULT 0 AFTER es_nota', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'cliente_id') = 0,
  'ALTER TABLE ventas ADD COLUMN cliente_id INT UNSIGNED NULL AFTER es_apartado', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'linea_venta_id') = 0,
  'ALTER TABLE ventas ADD COLUMN linea_venta_id INT UNSIGNED NULL AFTER cliente_id', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'condiciones') = 0,
  'ALTER TABLE ventas ADD COLUMN condiciones VARCHAR(40) NULL AFTER linea_venta_id', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'envio_via') = 0,
  'ALTER TABLE ventas ADD COLUMN envio_via VARCHAR(60) NULL AFTER condiciones', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'costo_envio') = 0,
  'ALTER TABLE ventas ADD COLUMN costo_envio DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER envio_via', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'descuento') = 0,
  'ALTER TABLE ventas ADD COLUMN descuento DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER costo_envio', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'iva_tasa') = 0,
  'ALTER TABLE ventas ADD COLUMN iva_tasa DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER descuento', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'anticipo') = 0,
  'ALTER TABLE ventas ADD COLUMN anticipo DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER iva_tasa', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- ---------- Índices y llaves de ventas: cada uno solo si falta ----------
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND INDEX_NAME = 'es_nota') = 0,
  'ALTER TABLE ventas ADD INDEX es_nota (es_nota, id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'cliente_id') = 0,
  'ALTER TABLE ventas ADD INDEX cliente_id (cliente_id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'linea_venta_id') = 0,
  'ALTER TABLE ventas ADD INDEX linea_venta_id (linea_venta_id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- Las llaves a clientes y teléfonos solo se crean si no hay ninguna ya sobre esa columna.
SET @s = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'cliente_id' AND REFERENCED_TABLE_NAME IS NOT NULL) = 0,
  'ALTER TABLE ventas ADD CONSTRAINT fk_ventas_cliente FOREIGN KEY (cliente_id) REFERENCES clientes(id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'linea_venta_id' AND REFERENCED_TABLE_NAME IS NOT NULL) = 0,
  'ALTER TABLE ventas ADD CONSTRAINT fk_ventas_linea FOREIGN KEY (linea_venta_id) REFERENCES lineas_venta(id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- ---------- Pagos de cada nota ----------
CREATE TABLE IF NOT EXISTS nota_pagos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id BIGINT UNSIGNED NOT NULL,
  fecha DATE NOT NULL,                         -- día en que se recibió el pago
  importe DECIMAL(10,2) NOT NULL,
  cuenta_pago_id INT UNSIGNED NOT NULL,        -- tarjeta donde se recibió
  nota VARCHAR(255) NULL,                      -- ANTICIPO, ABONO, LIQUIDACIÓN…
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

-- Notas que ya existen: su anticipo pasa a ser su primer pago (si tiene tarjeta y aún no tiene pagos).
INSERT INTO nota_pagos (venta_id, fecha, importe, cuenta_pago_id, nota, registrado_por, creado)
SELECT v.id, v.fecha_venta, v.anticipo, v.cuenta_pago_id, 'ANTICIPO', v.registrada_por, v.creado
  FROM ventas v
 WHERE v.es_nota = 1 AND v.anticipo > 0 AND v.cuenta_pago_id IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM nota_pagos np WHERE np.venta_id = v.id);

-- ---------- Mayúsculas (por si la 007 se detuvo antes de llegar aquí; repetirlo no cambia nada) ----------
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

-- ---------- Usuarios: rol Full, Telegram y la viñeta de actividad ----------
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'rol'
               AND COLUMN_TYPE LIKE '%''full''%') = 0,
  'ALTER TABLE usuarios MODIFY rol ENUM(''admin'',''compras'',''bodega'',''paqueteria'',''full'') NOT NULL', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'telegram_chat_id') = 0,
  'ALTER TABLE usuarios ADD COLUMN telegram_chat_id VARCHAR(32) NULL AFTER telefono', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'actividad_vista_id') = 0,
  'ALTER TABLE usuarios ADD COLUMN actividad_vista_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER ultimo_acceso', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- Los chats y la última revisión que ya estaban guardados como ajustes pasan a su columna (y se quitan de ajustes).
UPDATE usuarios u JOIN ajustes_app a ON a.clave = CONCAT('telegram_chat_', u.id)
   SET u.telegram_chat_id = a.valor WHERE u.telegram_chat_id IS NULL AND a.valor <> '';
DELETE FROM ajustes_app WHERE clave LIKE 'telegram\_chat\_%';
UPDATE usuarios u JOIN ajustes_app a ON a.clave = CONCAT('actividad_vista_', u.id)
   SET u.actividad_vista_id = GREATEST(u.actividad_vista_id, CAST(a.valor AS UNSIGNED));
DELETE FROM ajustes_app WHERE clave LIKE 'actividad\_vista\_%';

-- Para revisar después (no cambia nada): notas con anticipo pero sin tarjeta, que no tienen pago.
-- Si sale alguna, regístrenle el pago desde su ficha o díganme cuáles son.
SELECT v.folio, v.anticipo FROM ventas v
 WHERE v.es_nota = 1 AND v.anticipo > 0 AND NOT EXISTS (SELECT 1 FROM nota_pagos np WHERE np.venta_id = v.id);
