-- Inventario Xtremechiwas · Estructura de la base de datos (MySQL 8 / MariaDB 10.6+)
-- Solo para instalaciones NUEVAS: se importa una sola vez desde phpMyAdmin (pestaña "Importar").
-- Una base que ya existe NO usa este archivo: se actualiza con sql/migraciones/ en orden.
-- Estado equivalente a: schema original + 002_fase2_etapa1.sql + 002_fase2_etapa2.sql + 002_fase2_etapa3.sql + 002_fase2_etapa7.sql + 002_fase2_etapa8.sql + 003_integraciones.sql + 004_ventas_ml.sql + 005_full.sql + 006_api.sql + 007_notas_y_mayusculas.sql + 008_apartados_y_pagos.sql.
-- El texto capturado a mano va en MAYÚSCULAS (la app lo guarda así; ver CAMPOS_MAYUSCULAS en app/helpers.php).

SET NAMES utf8mb4;

CREATE TABLE usuarios (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL,
  usuario VARCHAR(50) NOT NULL UNIQUE,
  email VARCHAR(150) NULL,
  telefono VARCHAR(20) NULL,           -- para alertas por WhatsApp
  telegram_chat_id VARCHAR(32) NULL,   -- chat de Telegram para avisos (solo administradores; 008)
  pass_hash VARCHAR(255) NOT NULL,
  rol ENUM('admin','compras','bodega','paqueteria','full') NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  ultimo_acceso DATETIME NULL,
  actividad_vista_id BIGINT UNSIGNED NOT NULL DEFAULT 0, -- viñeta del admin principal: bitácora revisada hasta aquí (008)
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

-- Catálogos que se eligen de una lista (marca, submarca, color, tipo). No se borra lo que ya se usa: se desactiva.
CREATE TABLE catalogo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  grupo ENUM('marca','color','tipo','submarca') NOT NULL,
  padre_id INT UNSIGNED NULL,                  -- submarca: su marca (011). NULL en los demás grupos
  valor VARCHAR(100) NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY grupo_padre_valor (grupo, padre_id, valor),   -- el código impide repetir nombre con padre NULL
  INDEX grupo_padre (grupo, padre_id),
  CONSTRAINT fk_catalogo_padre FOREIGN KEY (padre_id) REFERENCES catalogo(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ubicaciones de la bodega: piso + anaquel o sección.
CREATE TABLE ubicaciones (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  piso VARCHAR(40) NOT NULL,
  seccion VARCHAR(40) NOT NULL DEFAULT '',
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY piso_seccion (piso, seccion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Proveedores (pantalla Listas). Cada producto puede tener uno principal.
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

-- Un producto = un renglón. El stock nunca se edita a mano: es la suma de sus movimientos.
CREATE TABLE productos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sku VARCHAR(80) NULL UNIQUE,              -- opcional; único cuando existe (conviene el mismo SKU que en Mercado Libre)
  nombre VARCHAR(255) NOT NULL DEFAULT '',
  marca_id INT UNSIGNED NULL,
  submarca_id INT UNSIGNED NULL,               -- opcional; siempre una submarca de su marca (011)
  color_id INT UNSIGNED NULL,
  tipo_id INT UNSIGNED NULL,
  ubicacion_id INT UNSIGNED NULL,
  proveedor_id INT UNSIGNED NULL,           -- proveedor principal
  marca_anterior VARCHAR(100) NOT NULL DEFAULT '',  -- solo en bases migradas; se quita en una migración posterior
  stock INT NOT NULL DEFAULT 0,
  reservado INT NOT NULL DEFAULT 0,   -- apartado por ventas que no han salido; disponible = stock − reservado
  colchon_global INT NOT NULL DEFAULT 0,    -- piezas que no se publican en ninguna vía
  stock_min INT NULL DEFAULT NULL,          -- NULL o 0 = sin aviso
  costo DECIMAL(10,2) NULL,                 -- solo admin y compras
  precio DECIMAL(10,2) NULL,                -- solo admin y compras
  es_kit TINYINT(1) NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX nombre (nombre(60)),
  INDEX (stock),
  INDEX marca_id (marca_id),
  INDEX submarca_id (submarca_id),
  INDEX color_id (color_id),
  INDEX tipo_id (tipo_id),
  INDEX ubicacion_id (ubicacion_id),
  INDEX proveedor_id (proveedor_id),
  CONSTRAINT fk_productos_marca FOREIGN KEY (marca_id) REFERENCES catalogo(id),
  CONSTRAINT fk_productos_submarca FOREIGN KEY (submarca_id) REFERENCES catalogo(id),
  CONSTRAINT fk_productos_color FOREIGN KEY (color_id) REFERENCES catalogo(id),
  CONSTRAINT fk_productos_tipo FOREIGN KEY (tipo_id) REFERENCES catalogo(id),
  CONSTRAINT fk_productos_ubicacion FOREIGN KEY (ubicacion_id) REFERENCES ubicaciones(id),
  CONSTRAINT fk_productos_proveedor FOREIGN KEY (proveedor_id) REFERENCES proveedores(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Códigos que se pueden escanear (UPC, código interno, otros). Un código es único en todo el sistema
-- (contra otros códigos y contra los SKU). Excepción: un administrador puede marcarlo como compartido
-- entre variantes; al escanearlo la app pregunta cuál es.
CREATE TABLE codigos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  producto_id INT UNSIGNED NOT NULL,
  codigo VARCHAR(64) NOT NULL,
  tipo ENUM('upc','interno','otro') NOT NULL DEFAULT 'upc',
  compartido TINYINT(1) NOT NULL DEFAULT 0,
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
  ('MERCADO LIBRE', 1, 1, 0, 1),
  ('WHATSAPP', 0, 0, 1, 2),
  ('PÁGINA', 0, 1, 0, 3);

-- Las 11 cuentas de Mercado Libre. ml_user_id se llena al conectarla (etapa 10).
CREATE TABLE cuentas_ml (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  alias VARCHAR(80) NOT NULL,
  ml_user_id BIGINT UNSIGNED NULL,
  nickname VARCHAR(80) NULL,
  site_id CHAR(3) NOT NULL DEFAULT 'MLM',
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY alias (alias),
  access_token_cifrado TEXT NULL,             -- cifrados con llave_cifrado de config.php
  refresh_token_cifrado TEXT NULL,
  token_expira DATETIME NULL,
  estado_conexion ENUM('sin_conectar','conectada','reautorizar','pausada') NOT NULL DEFAULT 'sin_conectar',
  modo_stock ENUM('items','user_products','multiorigen') NOT NULL DEFAULT 'items', -- 009: ver ml_modo_stock_de()
  tags_ml VARCHAR(500) NULL,                  -- etiquetas de la cuenta en ML (user_product_seller, multiwarehouse…)
  ml_store_id VARCHAR(40) NULL,               -- multiorigen: depósito de la bodega
  ml_network_node_id VARCHAR(60) NULL,
  ml_deposito VARCHAR(120) NULL,              -- nombre del depósito (para mostrarlo)
  reputacion TEXT NULL,                       -- 010: seller_reputation de ML (JSON)
  tiempo_respuesta TEXT NULL,                 -- 010: tiempo de respuesta a preguntas (JSON)
  metricas_actualizadas DATETIME NULL,
  sincronizar_stock TINYINT(1) NOT NULL DEFAULT 0,
  modo_ventas ENUM('sombra','real') NOT NULL DEFAULT 'sombra', -- sombra: las órdenes no crean ventas, solo se comparan
  ultimo_error VARCHAR(500) NULL,
  ultima_notificacion DATETIME NULL,
  ultima_reconciliacion DATETIME NULL,
  UNIQUE KEY ml_user_id (ml_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "A qué cuenta fue el pago"
CREATE TABLE cuentas_pago (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(80) NOT NULL,
  terminacion CHAR(4) NULL,                   -- últimos 4 dígitos de la tarjeta (007)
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


-- ---------- Tiendas WooCommerce (Integraciones) ----------
CREATE TABLE tiendas_woo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(80) NOT NULL,
  url_base VARCHAR(200) NOT NULL,
  canal_id INT UNSIGNED NOT NULL,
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

-- ---------- Ventas ----------
CREATE TABLE folios (
  clave VARCHAR(20) PRIMARY KEY,
  ultimo BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO folios (clave, ultimo) VALUES ('venta', 0), ('full', 0), ('nota', 0);

-- Teléfonos de la empresa donde se vende (007).
CREATE TABLE lineas_venta (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL,                 -- "WHATSAPP VENTAS 1"
  numero VARCHAR(20) NULL,                     -- el número del teléfono
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Clientes de las notas de venta (etapa 007).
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

CREATE TABLE ventas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folio VARCHAR(20) NOT NULL,
  canal_id INT UNSIGNED NOT NULL,
  cuenta_ml_id INT UNSIGNED NULL,
  tienda_woo_id INT UNSIGNED NULL,
  numero_venta VARCHAR(60) NULL,
  ml_pack_id BIGINT UNSIGNED NULL,
  ml_shipment_id BIGINT UNSIGNED NULL,
  logistica VARCHAR(30) NULL,
  fecha_limite_despacho DATETIME NULL,
  estado_externo VARCHAR(40) NULL,
  ml_envio_estado VARCHAR(30) NULL,            -- 010: status del envío en ML (ready_to_ship, shipped…)
  ml_envio_subestado VARCHAR(40) NULL,         -- ready_to_print, printed…
  guia_impresa DATETIME NULL,                  -- última vez que se imprimió su guía desde la app
  ml_atraso VARCHAR(255) NULL,                 -- lo que ML dice del atraso (/shipments/{id}/delays)
  comision_ml DECIMAL(10,2) NULL,              -- lo que cobró ML por vender (sale_fee)
  costo_envio_ml DECIMAL(10,2) NULL,           -- lo que pagó el vendedor por el envío (/shipments/{id}/costs)
  ml_split_desde DATETIME NULL,                -- 012: ML dividió el paquete; sigue "en división" hasta tener sus envíos nuevos
  ml_kit_titulo VARCHAR(255) NULL,             -- 012: venta de un kit virtual de ML (una orden por componente): título del kit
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
  sin_stock TINYINT(1) NOT NULL DEFAULT 0,      -- entró sin disponible (sobreventa)
  es_full TINYINT(1) NOT NULL DEFAULT 0,
  -- Nota de venta (007): una venta con folio N-, cliente, precios y totales para imprimir.
  -- Los datos del cliente se leen de `clientes` (si se corrigen, la nota sale corregida).
  es_nota TINYINT(1) NOT NULL DEFAULT 0,
  es_apartado TINYINT(1) NOT NULL DEFAULT 0,   -- apartado: se paga en varias fechas; no se surte hasta liquidar
  cliente_id INT UNSIGNED NULL,
  linea_venta_id INT UNSIGNED NULL,            -- teléfono donde se vendió
  condiciones VARCHAR(40) NULL,                -- CONTADO, CRÉDITO 15 DÍAS…
  envio_via VARCHAR(60) NULL,                  -- paquetería o "RECOGE EN TIENDA"
  costo_envio DECIMAL(10,2) NOT NULL DEFAULT 0,
  descuento DECIMAL(10,2) NOT NULL DEFAULT 0,
  iva_tasa DECIMAL(5,2) NOT NULL DEFAULT 0,    -- 0 o 16
  anticipo DECIMAL(10,2) NOT NULL DEFAULT 0,  -- pagado: suma de nota_pagos vigentes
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
  UNIQUE KEY cuenta_pack (cuenta_ml_id, ml_pack_id),
  UNIQUE KEY tienda_numero (tienda_woo_id, numero_venta),
  INDEX fecha_limite (estado, fecha_limite_despacho),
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
  CONSTRAINT fk_ventas_paqueteria FOREIGN KEY (paqueteria_id) REFERENCES paqueterias(id),
  INDEX es_nota (es_nota, id),
  INDEX cliente_id (cliente_id),
  INDEX linea_venta_id (linea_venta_id),
  CONSTRAINT fk_ventas_cliente FOREIGN KEY (cliente_id) REFERENCES clientes(id),
  CONSTRAINT fk_ventas_linea FOREIGN KEY (linea_venta_id) REFERENCES lineas_venta(id),
  CONSTRAINT fk_ventas_tienda FOREIGN KEY (tienda_woo_id) REFERENCES tiendas_woo(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pagos de cada nota de venta (007): anticipo, abonos y liquidación de los apartados.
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

CREATE TABLE venta_partidas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id BIGINT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NULL,               -- puede ser kit; NULL solo si llegó por integración sin SKU conocido
  sku_externo VARCHAR(80) NULL,
  publicacion_id BIGINT UNSIGNED NULL,         -- de qué publicación vino (integraciones)
  cantidad INT NOT NULL,
  precio_unitario DECIMAL(10,2) NULL,         -- lo que valía al registrar la venta
  costo_unitario DECIMAL(10,2) NULL,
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


-- Cada cambio de stock queda aquí. El stock nunca se edita a mano.
CREATE TABLE movimientos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  producto_id INT UNSIGNED NOT NULL,
  tipo ENUM('entrada','salida','devolucion','ajuste','danado','envio_full','retorno_full') NOT NULL,
  cantidad INT NOT NULL,              -- con signo: +entra, -sale
  stock_antes INT NOT NULL,
  stock_despues INT NOT NULL,
  referencia VARCHAR(120) NULL,       -- número de venta, guía, factura del proveedor...
  nota VARCHAR(255) NULL,
  motivo VARCHAR(255) NULL,           -- obligatorio en correcciones con diferencia y en dañados
  kit_id INT UNSIGNED NULL,           -- si salió como parte de un kit
  venta_id BIGINT UNSIGNED NULL,      -- salida por venta, o devolución por cancelación
  orden_compra_id INT UNSIGNED NULL,  -- entrada que recibe una orden de compra (y su reversa)
  conteo_id INT UNSIGNED NULL,        -- corrección que viene de un conteo físico aprobado
  envio_full_id BIGINT UNSIGNED NULL, -- envío a Full (salida envio_full)
  cuenta_ml_id INT UNSIGNED NULL,     -- cuenta de ML del envío o del retorno de Full
  proveedor_id INT UNSIGNED NULL,     -- opcional en entradas
  costo_unitario DECIMAL(10,2) NULL,  -- opcional en entradas
  revierte_id BIGINT UNSIGNED NULL,   -- si este movimiento deshace otro
  origen_id BIGINT UNSIGNED NULL,     -- dañado de una devolución, o entrada que recupera un dañado
  usuario_id INT UNSIGNED NULL,
  id_cliente CHAR(36) NULL,           -- UUID del navegador: un doble envío no duplica
  por_cancelacion TINYINT(1) NOT NULL DEFAULT 0, -- devolución generada al cancelar una venta
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY id_cliente (id_cliente),
  INDEX origen_id (origen_id),
  INDEX venta_id (venta_id),
  INDEX orden_compra_id (orden_compra_id),
  INDEX conteo_id (conteo_id),
  INDEX envio_full_id (envio_full_id),
  CONSTRAINT fk_movimientos_venta FOREIGN KEY (venta_id) REFERENCES ventas(id),
  INDEX (producto_id, creado),
  INDEX (tipo, creado),
  INDEX (creado),
  INDEX (referencia),
  INDEX revierte_id (revierte_id),
  FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bitácora: accesos, altas, cambios, correcciones y cancelaciones. Solo INSERT, nunca UPDATE ni DELETE.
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
  venta_id BIGINT UNSIGNED NULL,      -- chequeo de la puerta de una venta
  INDEX (creado),
  INDEX venta_id (venta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Reglas de alerta que crea el equipo.
CREATE TABLE reglas_alerta (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(120) NOT NULL,
  tipo ENUM('stock_minimo','agotado','stock_menor_a','ajuste_grande','baja_acelerada','sin_movimiento',
            'full_cobertura_baja','full_minimo','full_agotado','full_no_disponible','full_diferencia_recepcion','full_sin_stock_bodega') NOT NULL,
  alcance ENUM('todos','marca','sku') NOT NULL DEFAULT 'todos',
  alcance_valor VARCHAR(120) NULL,
  umbral DECIMAL(10,2) NULL,
  roles VARCHAR(100) NOT NULL DEFAULT 'admin,compras',
  correos TEXT NULL,
  canales VARCHAR(40) NOT NULL DEFAULT 'correo',  -- correo, whatsapp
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
 ('min_piezas_acelerada', '3'),  -- y al menos estas piezas en la semana
 ('empresa_nombre', 'Xtremechiwas'),
 ('sistema_nombre', 'Inventario'),
 ('logo_ruta', ''),
 ('color_principal', ''),
 ('color_texto_principal', ''),
 ('color_fondo', ''),
 ('sesion_inactividad_min', '720'),  -- minutos sin usar la pantalla
 ('sesion_max_horas', '0'),           -- horas desde que entró (0 = sin máximo)
 ('ml_llamadas_por_segundo', '5'),
 ('ml_pausa_hasta', '0'),                       -- 012: un 429 frena a toda la app hasta esta hora (Unix)
 ('ml_aviso_atraso_min', '60'),
 ('ml_app_id', ''),
 ('evidencias_dias_locales', '90'),     -- días que se guardan las copias locales de las fotos de evidencia (011)
 ('exigir_evidencia_empaque', '0'),     -- 1: no se marca entregado sin las 3 fotos de empaque (011)
 ('stock_lote', '50');

-- Reglas que vienen listas. Se pueden editar o desactivar desde la app.
INSERT INTO reglas_alerta (nombre, tipo, alcance, umbral, roles) VALUES
 ('LLEGÓ AL STOCK MÍNIMO', 'stock_minimo', 'todos', NULL, 'admin,compras'),
 ('PRODUCTO AGOTADO', 'agotado', 'todos', NULL, 'admin,compras,bodega'),
 ('AJUSTE GRANDE EN CONTEO', 'ajuste_grande', 'todos', 5, 'admin'),
 ('BAJA ACELERADA: SE ACABA ANTES DE REABASTECER', 'baja_acelerada', 'todos', NULL, 'admin,compras');

-- ---------- Etapa 7: sesiones registradas (pantalla Seguridad) ----------
-- El id es el hash SHA-256 del token que vive en la sesión de PHP.
CREATE TABLE sesiones (
  id CHAR(64) PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  ip VARCHAR(45) NOT NULL,
  agente VARCHAR(255) NOT NULL,
  creada DATETIME NOT NULL,
  ultimo_uso DATETIME NOT NULL,
  cerrada DATETIME NULL,
  cerrada_por INT UNSIGNED NULL,
  INDEX (usuario_id),
  INDEX cerrada_uso (cerrada, ultimo_uso),
  CONSTRAINT fk_sesiones_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Etapa 8: órdenes de compra y conteo físico ----------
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

-- ---------- 003: integraciones (Mercado Libre y WooCommerce) ----------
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
  user_product_id VARCHAR(40) NULL,            -- ML: publicaciones del mismo User Product comparten stock
  inventory_id VARCHAR(30) NULL,               -- ML Full
  sku_externo VARCHAR(80) NULL,
  producto_id INT UNSIGNED NULL,               -- NULL = sin ligar
  sugerido_id INT UNSIGNED NULL,               -- producto sugerido por código de barras (no se liga solo)
  titulo VARCHAR(255) NULL,
  estado_externo VARCHAR(30) NULL,             -- active, paused, closed… / publish, draft…
  logistica VARCHAR(30) NULL,                  -- ML: fulfillment (Full), cross_docking, drop_off…
  sincroniza TINYINT(1) NOT NULL DEFAULT 1,    -- se apaga en Full o a mano
  kit_ml TINYINT(1) NOT NULL DEFAULT 0,        -- kit virtual de ML: su stock lo calcula ML, nunca se manda
  colchon INT NOT NULL DEFAULT 0,              -- piezas que NO se publican aquí
  tope INT NULL,                               -- máximo a publicar aquí
  ultimo_enviado INT NULL,
  ultimo_envio DATETIME NULL,
  stock_externo INT NULL,                      -- lo que la plataforma dice tener (reconciliación)
  revisado DATETIME NULL,
  diferencias_seguidas TINYINT UNSIGNED NOT NULL DEFAULT 0, -- noches seguidas con stock publicado distinto
  visitas_30d INT NULL,                        -- 010: visitas de los últimos 30 días (ML)
  visitas_actualizadas DATETIME NULL,
  error VARCHAR(500) NULL,
  ligado_por INT UNSIGNED NULL,
  ligado DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY externo (origen, cuenta_ml_id, tienda_woo_id, externo_id, variacion_id),
  INDEX producto_id (producto_id),
  INDEX sku_externo (sku_externo),
  INDEX cuenta_ml_id (cuenta_ml_id),
  INDEX tienda_woo_id (tienda_woo_id),
  INDEX user_product (cuenta_ml_id, user_product_id),
  CONSTRAINT fk_publicaciones_producto FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Posventa, preguntas y reposición de Full de Mercado Libre (010) ----------
CREATE TABLE reclamos_ml (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  claim_id BIGINT UNSIGNED NOT NULL,
  venta_id BIGINT UNSIGNED NULL,
  recurso VARCHAR(40) NULL,                    -- order, shipment… (resource del reclamo)
  recurso_id VARCHAR(40) NULL,
  tipo VARCHAR(30) NULL,                       -- mediations, returns, cancel_purchase…
  etapa VARCHAR(30) NULL,                      -- claim, dispute, recontact…
  estado VARCHAR(30) NULL,                     -- opened, closed
  motivo VARCHAR(60) NULL,                     -- reason_id
  accion_pendiente VARCHAR(120) NULL,          -- lo que ML espera del vendedor
  creado_ml DATETIME NULL,
  actualizado_ml DATETIME NULL,
  leido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY cuenta_claim (cuenta_ml_id, claim_id),
  INDEX estado (estado, actualizado_ml),
  INDEX venta_id (venta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE devoluciones_ml (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  return_id BIGINT UNSIGNED NOT NULL,
  claim_id BIGINT UNSIGNED NULL,
  venta_id BIGINT UNSIGNED NULL,
  estado VARCHAR(40) NULL,                     -- status de la devolución en ML
  estado_envio VARCHAR(40) NULL,               -- status del envío de regreso
  subtipo VARCHAR(30) NULL,                    -- return_total, return_partial, low_cost (011)
  estado_dinero VARCHAR(30) NULL,              -- status_money (011)
  entidades VARCHAR(120) NULL,                 -- related_entities, separadas por coma (011)
  ordenes_ml VARCHAR(255) NULL,                -- órdenes de ML de la devolución, separadas por coma (011)
  triage TEXT NULL,                            -- JSON: lo que dijo la revisión de ML (product_condition, benefited, seller_status) (011)
  motivos_ml TEXT NULL,                        -- JSON: caché de motivos de falla que da ML para este reclamo (011)
  motivos_leidos DATETIME NULL,
  guia VARCHAR(80) NULL,
  costo DECIMAL(10,2) NULL,                    -- lo que costó el envío de regreso
  revision ENUM('pendiente','ok','falla') NOT NULL DEFAULT 'pendiente',   -- revisión ante ML (decide el dinero)
  decision ENUM('reingreso','merma') NULL,     -- decisión de la bodega: reingreso (vuelve al stock) o merma (dañado)
  motivo_falla VARCHAR(60) NULL,               -- (010) motivo propio, ya no se usa
  motivo_ml_id VARCHAR(40) NULL,               -- id del motivo de ML (lo que se manda) (011)
  motivo_ml_nombre VARCHAR(40) NULL,           -- código del motivo (SRF2…) (011)
  motivo_ml_detalle VARCHAR(255) NULL,         -- texto del motivo para mostrar (011)
  mensaje_ml TEXT NULL,                        -- mensaje del vendedor para ML (011)
  nota VARCHAR(255) NULL,
  fotos TEXT NULL,                             -- JSON con las rutas de las fotos subidas en la ficha
  adjuntos TEXT NULL,                          -- JSON: fotos elegidas para mandar a ML (de la ficha y de Telegram) (011)
  attachments_ml TEXT NULL,                    -- JSON: file_name que regresó ML al subir cada foto (011)
  ordenes_revisadas VARCHAR(255) NULL,         -- órdenes que ML ya aceptó (revisión por orden) (011)
  revisado_por INT UNSIGNED NULL,              -- quién hizo el registro de la bodega
  revisado DATETIME NULL,
  revisado_ml DATETIME NULL,                   -- cuándo ML aceptó la revisión (011)
  revision_ml_por INT UNSIGNED NULL,           -- (011)
  error_ml VARCHAR(500) NULL,                  -- si ML rechazó la revisión
  leido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY cuenta_return (cuenta_ml_id, return_id),
  INDEX revision (revision),
  INDEX venta_id (venta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE preguntas_ml (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  question_id BIGINT UNSIGNED NOT NULL,
  item_id VARCHAR(40) NULL,
  texto TEXT NOT NULL,
  estado VARCHAR(30) NOT NULL,                 -- UNANSWERED, ANSWERED, CLOSED_UNANSWERED, UNDER_REVIEW…
  creada DATETIME NULL,
  respuesta TEXT NULL,
  respondida DATETIME NULL,
  respondida_por INT UNSIGNED NULL,            -- NULL si se respondió desde ML
  error VARCHAR(500) NULL,
  UNIQUE KEY cuenta_pregunta (cuenta_ml_id, question_id),
  INDEX estado (estado, creada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE full_reposicion_ml (
  cuenta_ml_id INT UNSIGNED NOT NULL,
  user_product_id VARCHAR(40) NOT NULL,
  cantidad INT NOT NULL DEFAULT 0,             -- lo que ML sugiere mandar a Full
  urgencia VARCHAR(30) NULL,                   -- URGENT, THIS_WEEK…
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (cuenta_ml_id, user_product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Bandeja de entrada: todo lo que llega de afuera ----------
CREATE TABLE eventos_entrantes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  origen ENUM('ml','woo','telegram') NOT NULL,   -- telegram: actualizaciones del bot (011)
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
-- 012: freno de llamadas a ML para toda la app (ML cuenta el límite por aplicación): llamadas por segundo.
CREATE TABLE ml_cupo_llamadas (
  segundo INT UNSIGNED PRIMARY KEY,            -- marca de tiempo Unix en segundos
  llamadas INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
-- Un carrito de ML (pack) trae varias órdenes: cada una se registra aquí.
CREATE TABLE venta_ordenes_ml (
  venta_id BIGINT UNSIGNED NOT NULL,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  ml_order_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (venta_id, ml_order_id),
  UNIQUE KEY cuenta_orden (cuenta_ml_id, ml_order_id),
  CONSTRAINT fk_ordenes_ml_venta FOREIGN KEY (venta_id) REFERENCES ventas(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 012: envíos de una venta de ML con más de uno (split): una venta, varias guías.
CREATE TABLE ventas_envios_ml (
  venta_id BIGINT UNSIGNED NOT NULL,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  ml_shipment_id BIGINT UNSIGNED NOT NULL,
  ml_pack_id BIGINT UNSIGNED NULL,
  sibling_id BIGINT UNSIGNED NULL,             -- el envío del que salió (el original dividido)
  estado VARCHAR(30) NULL,                     -- status del envío en ML (ready_to_ship, shipped, cancelled…)
  subestado VARCHAR(40) NULL,                  -- ready_to_print, printed, pack_splitted…
  guia VARCHAR(80) NULL,                       -- número de rastreo
  fecha_limite_despacho DATETIME NULL,
  guia_impresa DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (venta_id, ml_shipment_id),
  UNIQUE KEY cuenta_envio (cuenta_ml_id, ml_shipment_id),
  CONSTRAINT fk_envios_ml_venta FOREIGN KEY (venta_id) REFERENCES ventas(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Etapa 11 (migración 004) ----------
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

-- ---------- Etapa 12b: Mercado Libre Full (migración 005) ----------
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

INSERT INTO ajustes_app (clave, valor) VALUES ('dias_reabasto_full', '10'), ('dias_objetivo_full', '30');

INSERT INTO reglas_alerta (nombre, tipo, roles, canales) VALUES
  ('FULL: COBERTURA BAJA', 'full_cobertura_baja', 'admin,compras', 'correo'),
  ('FULL: LLEGÓ A SU MÍNIMO', 'full_minimo', 'admin,compras', 'correo'),
  ('FULL: AGOTADO CON VENTAS', 'full_agotado', 'admin,compras', 'correo'),
  ('FULL: PIEZAS NO DISPONIBLES', 'full_no_disponible', 'admin', 'correo'),
  ('FULL: DIFERENCIA EN RECEPCIÓN', 'full_diferencia_recepcion', 'admin', 'correo'),
  ('FULL: BODEGA SIN PIEZAS PARA RESURTIR FULL', 'full_sin_stock_bodega', 'admin,compras', 'correo');

-- ---------- API interna (7.9) ----------
CREATE TABLE llaves_api (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL,
  prefijo CHAR(8) NOT NULL,                        -- primeros caracteres, para reconocerla sin mostrarla
  hash CHAR(64) NOT NULL,                          -- SHA-256 de la llave completa
  permisos VARCHAR(255) NOT NULL,                  -- lista separada por comas (ver PERMISOS_API)
  activa TINYINT(1) NOT NULL DEFAULT 1,
  ultimo_uso DATETIME NULL,
  ultima_ip VARCHAR(45) NULL,
  creada_por INT UNSIGNED NOT NULL,
  creada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revocada DATETIME NULL,
  revocada_por INT UNSIGNED NULL,
  UNIQUE KEY hash (hash),
  UNIQUE KEY nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE api_uso (
  llave_id INT UNSIGNED NOT NULL,
  minuto DATETIME NOT NULL,
  peticiones INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (llave_id, minuto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Evidencias por Telegram (011) ----------
CREATE TABLE evidencias (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id BIGINT UNSIGNED NULL,               -- NULL si es de una devolución sin venta
  devolucion_id BIGINT UNSIGNED NULL,          -- devoluciones_ml.id (etapa devolución)
  etapa ENUM('bajada','empaque','devolucion') NOT NULL,
  paso ENUM('publicacion','descripcion','productos','otra') NOT NULL,
  usuario_id INT UNSIGNED NULL,
  telegram_file_id VARCHAR(255) NOT NULL,
  telegram_file_unique_id VARCHAR(64) NULL,
  ancho INT UNSIGNED NULL,
  alto INT UNSIGNED NULL,
  bytes INT UNSIGNED NULL,
  ruta_local VARCHAR(255) NULL,                -- copia en datos/evidencias (solo ventas con reclamo o devolución)
  tg_ruta VARCHAR(255) NULL,                   -- file_path de getFile (dura ~1 hora)
  tg_ruta_vence DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY venta_etapa_paso (venta_id, etapa, paso),   -- "Rehacer" reemplaza la anterior
  INDEX devolucion_id (devolucion_id),
  INDEX creado (creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE telegram_sesiones (
  chat_id VARCHAR(32) NOT NULL PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  venta_id BIGINT UNSIGNED NULL,
  devolucion_id BIGINT UNSIGNED NULL,
  etapa ENUM('bajada','empaque','devolucion') NULL,               -- NULL: esperando que elija la etapa
  paso ENUM('publicacion','descripcion','productos','otra') NULL,
  vence DATETIME NOT NULL                                         -- 30 minutos sin actividad
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE telegram_codigos (
  codigo VARCHAR(40) NOT NULL PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  tipo ENUM('ligar','evidencia') NOT NULL,
  datos TEXT NULL,                             -- JSON: venta, etapa…
  vence DATETIME NOT NULL,
  usado DATETIME NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX vence (vence)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chats que escribieron al bot sin estar ligados: se les contesta una sola vez.
CREATE TABLE telegram_desconocidos (
  chat_id VARCHAR(32) NOT NULL PRIMARY KEY,
  intentos INT UNSIGNED NOT NULL DEFAULT 1,
  primero DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ultimo DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

