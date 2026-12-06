-- ============================================================================
-- Migración 002 · Fase 2, etapa 1
-- Catálogos (marca, color, tipo), ubicaciones, campos nuevos de producto,
-- códigos compartidos entre variantes y bitácora.
--
-- Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
--   3. Corre una sola vez. No borra datos: la marca anterior queda en `marca_anterior`.
--   4. Al final vienen tres consultas de REPORTE. Si phpMyAdmin no muestra sus
--      resultados, cópialas y córrelas en la pestaña SQL. El reporte de códigos
--      también se ve en la app: Productos → chip "Códigos compartidos".
-- Compatible con MySQL 8 y MariaDB 10.6+.
-- ============================================================================

SET NAMES utf8mb4;

-- ---------- Catálogos para los selects ----------
CREATE TABLE catalogo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  grupo ENUM('marca','color','tipo') NOT NULL,
  valor VARCHAR(100) NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY grupo_valor (grupo, valor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Piso + anaquel o sección
CREATE TABLE ubicaciones (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  piso VARCHAR(40) NOT NULL,
  seccion VARCHAR(40) NOT NULL DEFAULT '',
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY piso_seccion (piso, seccion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bitácora: solo INSERT, nunca UPDATE ni DELETE. La pantalla Seguridad llega en la etapa 7.
CREATE TABLE bitacora (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  tipo VARCHAR(40) NOT NULL,
  usuario_id INT UNSIGNED NULL,
  ip VARCHAR(45) NULL,
  entidad VARCHAR(30) NULL,
  entidad_id BIGINT UNSIGNED NULL,
  detalle VARCHAR(500) NOT NULL,
  INDEX (creado),
  INDEX tipo_creado (tipo, creado),
  INDEX usuario_creado (usuario_id, creado),
  INDEX entidad (entidad, entidad_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Productos ----------
-- modelo → nombre (dato principal). marca de texto → marca_anterior (respaldo; se quita en una migración posterior).
ALTER TABLE productos
  CHANGE modelo nombre VARCHAR(255) NOT NULL DEFAULT '',
  CHANGE marca marca_anterior VARCHAR(100) NOT NULL DEFAULT '',
  MODIFY sku VARCHAR(80) NULL,
  MODIFY stock_min INT NULL DEFAULT NULL;

ALTER TABLE productos DROP INDEX modelo;
ALTER TABLE productos DROP INDEX marca;

ALTER TABLE productos
  ADD COLUMN marca_id INT UNSIGNED NULL AFTER nombre,
  ADD COLUMN color_id INT UNSIGNED NULL AFTER marca_id,
  ADD COLUMN tipo_id INT UNSIGNED NULL AFTER color_id,
  ADD COLUMN ubicacion_id INT UNSIGNED NULL AFTER tipo_id,
  ADD INDEX nombre (nombre(60)),
  ADD INDEX marca_id (marca_id),
  ADD INDEX color_id (color_id),
  ADD INDEX tipo_id (tipo_id),
  ADD INDEX ubicacion_id (ubicacion_id),
  ADD CONSTRAINT fk_productos_marca FOREIGN KEY (marca_id) REFERENCES catalogo(id),
  ADD CONSTRAINT fk_productos_color FOREIGN KEY (color_id) REFERENCES catalogo(id),
  ADD CONSTRAINT fk_productos_tipo FOREIGN KEY (tipo_id) REFERENCES catalogo(id),
  ADD CONSTRAINT fk_productos_ubicacion FOREIGN KEY (ubicacion_id) REFERENCES ubicaciones(id);

-- SKU opcional pero único cuando existe: los vacíos pasan a NULL (MySQL permite varios NULL en un UNIQUE).
UPDATE productos SET sku = NULL WHERE sku IS NOT NULL AND TRIM(sku) = '';
-- Mínimo: 0 y NULL significan "sin aviso"; se deja NULL.
UPDATE productos SET stock_min = NULL WHERE stock_min IS NOT NULL AND stock_min <= 0;
-- Productos sin nombre: se pone el SKU (o el id) para que no queden en blanco. Salen en el reporte 3.
UPDATE productos SET nombre = COALESCE(sku, CONCAT('Producto #', id)) WHERE TRIM(nombre) = '';

-- Las marcas de texto pasan al catálogo y se ligan.
-- La comparación no distingue mayúsculas: "SONY" y "Sony" quedan como una sola marca.
INSERT IGNORE INTO catalogo (grupo, valor)
  SELECT DISTINCT 'marca', TRIM(marca_anterior) FROM productos WHERE TRIM(marca_anterior) <> '';
UPDATE productos p JOIN catalogo c ON c.grupo = 'marca' AND c.valor = TRIM(p.marca_anterior)
   SET p.marca_id = c.id;

-- ---------- Códigos compartidos ----------
-- Regla nueva: un código es único en todo el sistema (UPC, otros códigos y SKU).
-- Los repetidos que YA existen se marcan como compartidos (variantes); los nuevos se rechazan.
ALTER TABLE codigos ADD COLUMN compartido TINYINT(1) NOT NULL DEFAULT 0 AFTER tipo;

CREATE TEMPORARY TABLE tmp_codigos_repetidos (codigo VARCHAR(64) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- El mismo código en varios productos
INSERT INTO tmp_codigos_repetidos (codigo)
  SELECT codigo FROM codigos GROUP BY codigo HAVING COUNT(DISTINCT producto_id) > 1;
-- Un código que es el SKU de otro producto
INSERT INTO tmp_codigos_repetidos (codigo)
  SELECT c.codigo FROM codigos c JOIN productos p ON p.sku = c.codigo AND p.id <> c.producto_id;
UPDATE codigos c JOIN tmp_codigos_repetidos t ON t.codigo = c.codigo SET c.compartido = 1;
DROP TEMPORARY TABLE tmp_codigos_repetidos;

-- ---------- Movimientos ----------
-- Para saber rápido qué movimientos ya se deshicieron.
ALTER TABLE movimientos ADD INDEX revierte_id (revierte_id);

-- ============================================================================
-- REPORTES (solo lectura). Revisen cada renglón.
-- ============================================================================

-- REPORTE 1 · Códigos compartidos: el mismo código está en varios productos.
-- Si NO son variantes del mismo artículo, quiten el código del producto equivocado en la app.
SELECT c.codigo,
       COUNT(DISTINCT c.producto_id) AS productos,
       GROUP_CONCAT(DISTINCT CONCAT('#', p.id, ' ', COALESCE(p.sku, '(sin SKU)'), ' · ', p.nombre) ORDER BY p.id SEPARATOR ' | ') AS cuales
  FROM codigos c JOIN productos p ON p.id = c.producto_id
 WHERE c.compartido = 1
 GROUP BY c.codigo
 ORDER BY productos DESC, c.codigo;

-- REPORTE 2 · Códigos que son el SKU de otro producto.
SELECT c.codigo,
       CONCAT('#', pc.id, ' ', pc.nombre) AS lo_tiene_como_codigo,
       CONCAT('#', ps.id, ' ', ps.nombre) AS lo_tiene_como_sku
  FROM codigos c
  JOIN productos pc ON pc.id = c.producto_id
  JOIN productos ps ON ps.sku = c.codigo AND ps.id <> c.producto_id
 ORDER BY c.codigo;

-- REPORTE 3 · Productos a los que se les puso nombre provisional (no tenían modelo).
SELECT id, sku, nombre, marca_anterior
  FROM productos
 WHERE nombre = sku OR nombre LIKE 'Producto #%'
 ORDER BY id;
