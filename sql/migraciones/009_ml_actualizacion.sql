-- ============================================================================
-- Migración 009 · Mercado Libre al día con la documentación vigente (Fase A)
--   - cuentas_ml.modo_stock acepta 'multiorigen'. Los tres modos:
--       items          → cuenta sin User Products: PUT /items (como siempre).
--       user_products  → cuenta con User Products SIN multiorigen: PUT /items a UNA publicación del
--                        User Product; Mercado Libre copia el stock a las demás del mismo User Product.
--       multiorigen    → cuenta con varios depósitos: PUT /user-products/{UP}/stock/type/seller_warehouse
--                        al depósito de la bodega (store_id + network_node_id).
--     Lo que antes se guardaba como 'user_products' era el caso multiorigen: pasa a 'multiorigen'.
--   - cuentas_ml.tags_ml: las etiquetas de la cuenta en ML (user_product_seller, warehouse_management,
--     multiwarehouse…), para ver de dónde salió el modo.
--   - cuentas_ml.ml_store_id / ml_network_node_id / ml_deposito: el depósito de la bodega en cuentas multiorigen.
--   - publicaciones.kit_ml: kits virtuales de Mercado Libre. Su stock lo calcula ML con los componentes:
--     la app nunca les manda stock.
--
-- Se puede correr dos veces sin dañar nada. Cómo correrla en Hostinger:
--   1. phpMyAdmin → Exportar: descarga un respaldo completo ANTES de correrla.
--   2. phpMyAdmin → elige la base → pestaña Importar → sube este archivo.
-- Compatible con MySQL 8 y MariaDB 10.6+ (no usa DELIMITER ni procedimientos).
-- ============================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'modo_stock'
               AND COLUMN_TYPE LIKE '%''multiorigen''%') = 0,
  'ALTER TABLE cuentas_ml MODIFY modo_stock ENUM(''items'',''user_products'',''multiorigen'') NOT NULL DEFAULT ''items''', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'tags_ml') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN tags_ml VARCHAR(500) NULL AFTER modo_stock', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- Solo la primera vez (antes de que exista tags_ml con datos): el 'user_products' viejo era multiorigen.
UPDATE cuentas_ml SET modo_stock = 'multiorigen' WHERE modo_stock = 'user_products' AND tags_ml IS NULL;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'ml_store_id') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN ml_store_id VARCHAR(40) NULL AFTER tags_ml', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'ml_network_node_id') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN ml_network_node_id VARCHAR(60) NULL AFTER ml_store_id', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cuentas_ml' AND COLUMN_NAME = 'ml_deposito') = 0,
  'ALTER TABLE cuentas_ml ADD COLUMN ml_deposito VARCHAR(120) NULL AFTER ml_network_node_id', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

-- Marca para que una segunda corrida no vuelva a convertir 'user_products' en 'multiorigen'.
UPDATE cuentas_ml SET tags_ml = '' WHERE tags_ml IS NULL;

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'publicaciones' AND COLUMN_NAME = 'kit_ml') = 0,
  'ALTER TABLE publicaciones ADD COLUMN kit_ml TINYINT(1) NOT NULL DEFAULT 0 AFTER sincroniza', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'publicaciones' AND INDEX_NAME = 'user_product') = 0,
  'ALTER TABLE publicaciones ADD INDEX user_product (cuenta_ml_id, user_product_id)', 'DO 0');
PREPARE m FROM @s; EXECUTE m; DEALLOCATE PREPARE m;

