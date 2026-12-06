# PROMPT · InventarioXtreme fase 2: ventas, validación en puerta, bodega y administración

> Versión final (5 dic 2026): junta el análisis de las capturas de la app de referencia con el documento "Lógica del sistema de inventario (sin diseño)". Las decisiones donde los dos no coincidían están en la sección 0.2. Agrega la integración completa con **11 cuentas de Mercado Libre y de 1 a 3 tiendas WooCommerce** (sección 7), que es el objetivo final del sistema, y el manejo completo de **Mercado Libre Full** (7.11).
>
> **Para qué es todo esto:** un solo stock físico se vende en 11 cuentas de Mercado Libre, de 1 a 3 páginas WooCommerce, WhatsApp y mostrador. La app debe recibir todas las ventas solas, apartar las piezas al instante, validar en puerta lo que sale y publicar en cada canal el disponible correcto en segundos, sin perder ni duplicar ninguna venta. Cada decisión de diseño de este documento se evalúa contra ese objetivo.
>
> **Cómo arrancar (recomendado):** abre la carpeta `InventarioXtreme` en Visual Studio Code, abre tu asistente de código en modo agente (Claude Code, o Copilot/Cursor en modo agente) con el modelo más capaz que tengas, y escríbele:
> *"Lee completo `docs/PROMPT-fase-2-ventas-y-bodega.md`. Es tu especificación. Empieza por la etapa 0 y detente al terminarla."*
> Es mejor pedirle que lo lea del archivo que pegarlo en el chat: es largo, y así lo puede volver a consultar en cada etapa. Al inicio de cada etapa nueva, pídele que vuelva a leer la sección que le toca.
>
> Cómo usarlo: abre la carpeta `InventarioXtreme` en Visual Studio Code y pega este documento completo en tu asistente de código (Claude Code, Copilot Chat en modo agente, Cursor, etc.). Está escrito para que el asistente trabaje por etapas, sin romper lo que ya existe, y se detenga a confirmar al final de cada etapa.

---

## 0. Tu papel y las reglas del trabajo

Eres un desarrollador senior de PHP y MySQL. Vas a ampliar **InventarioXtreme**, la app de inventario de la bodega de Xtreme Chiwas. Tomamos como referencia **solo la funcionalidad** de otra app de bodega: qué botones hay, qué hace cada uno, qué datos guarda y qué reglas sigue. **No copies nada de su diseño.** Ni colores, ni tipografías, ni acomodo visual, ni textos de marketing, ni logos. Toda pantalla nueva usa el estilo que ya tiene este repo (`assets/app.css`, las vistas de `app/views/` y la plantilla `_plantilla.php`).

Reglas obligatorias:

1. **Antes de escribir código, lee todo el repo**: `index.php`, `app/bootstrap.php`, `app/db.php`, `app/helpers.php`, `app/permisos.php`, `app/inventario.php`, `app/alertas.php`, `app/controladores.php`, todas las vistas, `assets/escaner.js`, `assets/app.js`, `sql/schema.sql`, `cron/alertas.php` y `LEEME.md`. Después escríbeme un resumen de 10 líneas de cómo está armado, para confirmar que lo entendiste.
2. **Respeta la arquitectura actual.** PHP 8.1+ sin framework, PDO con consultas preparadas (`q`, `fila`, `filas`, `valor`), rutas `index.php?p=<pagina>` resueltas a funciones `pagina_<nombre>(string $metodo)`, vistas con `vista()`, CSRF en todo POST (`campo_csrf()` / `validar_csrf()`), escape de salida con `e()`, permisos con `puede()` / `exigir()` y respuestas JSON con `json_respuesta()`. Nada de Composer, Laravel, React ni npm. JS puro.
3. **Nombres en español**, como ya está el código: tablas, columnas, funciones, variables y mensajes.
4. **La regla de oro no se rompe: el stock nunca se edita a mano.** Todo cambio de existencia es un renglón en `movimientos`, hecho dentro de una transacción con `SELECT … FOR UPDATE`. Nada se borra: deshacer = movimiento contrario. Cancelar = estado + movimiento contrario si hubo descuento.
5. **Migraciones, no reescrituras.** No modifiques `sql/schema.sql` para producción. Crea `sql/migraciones/002_fase2.sql` (y las que sigan) con `ALTER TABLE` y `CREATE TABLE` que se puedan correr sobre la base que ya está en Hostinger sin perder datos. Actualiza `schema.sql` **además**, para instalaciones nuevas, y deja los dos en el mismo estado final.
6. **Seguridad**: consultas siempre preparadas; validar y acotar toda entrada (`entero()`, `mb_substr`, listas blancas para filtros y ordenamientos); permisos revisados en el servidor, no solo escondiendo botones; subida de archivos con validación de tipo real (finfo), tamaño y nombre aleatorio; nada de rutas o datos sensibles en la URL.
7. **Trabaja por etapas** (sección 9). Al terminar cada una, enséñame: archivos tocados, la migración, cómo probarlo y qué falta. No sigas a la siguiente etapa hasta que te diga "sigue".
8. **Secretos**: el client_id y el client_secret de la app de ML y la `llave_cifrado` (32 bytes aleatorios en base64) van en `config.php`. Agrégalos a `config.example.php` con valores de ejemplo. Los tokens de ML y las llaves de Woo se guardan cifrados en la base. Nunca imprimas ni registres un secreto.
9. **Commits pequeños** por etapa, con mensajes en español que digan qué y por qué. Nunca subas `config.php`.
10. Si algo de este documento choca con el código existente o es ambiguo, **pregúntame antes de decidir**. No inventes reglas de negocio.

---

## 0.1 Las seis reglas de oro (no se negocian)

1. **La existencia se calcula, no se escribe.** Ningún formulario cambia el número de piezas directo. Solo se crean movimientos. `productos.stock` es una **copia** de la suma de movimientos y se actualiza en la misma transacción que crea el movimiento.
2. **Los movimientos no se borran ni se editan.** Un error se arregla con otro movimiento: una Corrección o el movimiento contrario. Por ejemplo, si se capturó +50 y eran +5, se registra una corrección de −45 con su motivo.
3. **Cada movimiento guarda cuánto quedó** (`stock_despues`, que en pantalla se llama "Quedaron"). Eso da el kardex por producto sin recalcular nada.
4. **Nada sale sin escanearse.** Una venta registrada **no descuenta** piezas, solo las aparta. Las descuenta hasta que quien arma el paquete escanea cada pieza y cuadra con lo vendido. La única excepción son las ventas de publicaciones en **Full** de Mercado Libre, que no salen de nuestra bodega (ver 7.4).
5. **Todo se elige de listas; nada se teclea dos veces.** Trabajadores, canales, cuentas, marcas, colores, tipos y ubicaciones son catálogos. Así los reportes agrupan bien.
6. **Todo queda en bitácora.** Accesos, altas, cambios, correcciones y cancelaciones guardan usuario, fecha, entidad y detalle.

Agrega también una prueba de consistencia (`herramientas/verificar_existencias.php`, solo línea de comandos). Debe comprobar que `productos.stock` = `SUM(movimientos.cantidad)` para cada producto y reportar cualquier diferencia. Nunca la corrige sola.

## 0.2 Decisiones donde los dos análisis no coincidían

Este documento junta dos análisis: el de las capturas de la app de referencia y un documento de lógica pura ("Lógica del sistema de inventario sin diseño"). Donde chocaban, se decidió así:

| Tema | Decisión | Por qué |
|---|---|---|
| Cuándo baja la existencia en una venta | **Solo al confirmar el surtido**, con todo escaneado. Al registrar la venta solo se aparta. | Los dos análisis coinciden; queda cerrado. |
| Hasta cuándo se cancela | Desde `pendiente_surtir`, `surtida` o `empacada`. **Una venta despachada ya no se cancela**: si el cliente regresa el producto, se registra una devolución ligada a esa venta. | Lo que ya se entregó a paquetería no se puede "deshacer"; solo puede regresar. |
| Existencia negativa | **Prohibida.** Si `quedaron < 0`, la transacción se cancela con el error "No hay suficientes piezas". Si la bodega tiene piezas que el sistema no conoce, primero se hace una Corrección. | El código actual sí permite negativos; esto se cambia. |
| Corrección | Se captura la **existencia contada** y la app calcula la diferencia (como el `ajuste` actual). Solo un administrador la hace, y el motivo es obligatorio. Si la diferencia es 0, se guarda como **conteo sin diferencia**: no mueve stock, pero deja constancia de que se contó (para conteos cíclicos). | Se toma la regla del análisis de lógica y se conserva el registro de conteos que ya existe. |
| Códigos repetidos | Por defecto, **un código es único en todo el sistema** (UPC, códigos extra y SKU, comparados entre sí). La excepción que ya existe (un mismo UPC para varias variantes) se mantiene solo si un administrador la confirma al dar de alta. En ese caso, al escanear en una venta, el escaneo cuenta para la variante que esté en la venta, y si hay varias, la app pregunta cuál. | Sin esta regla, la validación en puerta no puede distinguir variantes. |
| Roles | Se conservan los 4 roles actuales (admin, compras, bodega, paquetería). El "Trabajador" del otro análisis corresponde a bodega y paquetería. Ver sección 4. | Ya existen y están en producción. |
| Contraseña | Mínimo **10** caracteres (regla actual), no 8. Bloqueo tras 5 intentos fallidos, usando `intentos_login`, que ya existe. | Más seguro y ya implementado. |
| Datos del canal en la venta | Columnas propias (`cuenta_ml_id`, `numero_venta`, `telefono`) en lugar de un solo campo `datos_canal`. | Se pueden filtrar, indexar y hacer únicas. |
| Stock que se publica | Lo que se manda a ML y a Woo es el **disponible** (existencia − apartado − colchones), nunca la existencia. | Así no se vende dos veces lo que ya está apartado en otra cuenta. |
| Ventas de Full | Cuentan como ventas, pero no apartan, no descuentan y no pasan por la puerta. | Ese stock vive en las bodegas de ML, no en la nuestra. |
| Envíos a Full | Sí descuentan de la bodega (movimiento `envio_full`), pasan por escaneo como una venta y luego se siguen como "en tránsito" y "en Full" (ver 7.11). | La mercancía sí sale físicamente de nuestra bodega. |
| Sesión | Por defecto, 30 minutos sin uso y 3 horas máximo (como la app de referencia), **configurable** en `ajustes_app`. Confírmamelo antes de aplicarlo. | Hoy dura 12 horas. |

---

## 1. Lo que ya existe y se conserva

| Pieza | Dónde | Se conserva / cambia |
|---|---|---|
| Usuarios con roles `admin`, `compras`, `bodega`, `paqueteria`, login con freno a fuerza bruta | `usuarios`, `intentos_login`, `pagina_login` | Se conserva. Se agregan sesiones registradas y bitácora (etapa 7). |
| Productos (1 renglón = 1 SKU), varios códigos por producto, kits | `productos`, `codigos`, `kit_piezas` | Se amplía (etapa 1). |
| Movimientos `entrada`, `salida`, `devolucion`, `ajuste` con stock antes/después, `revierte_id` | `movimientos`, `registrar_movimiento()`, `deshacer_movimiento()` | Se amplía con `danado` y liga a ventas. |
| Chequeos de escaneo | `chequeos`, `pagina_api_chequeo` | Se reutiliza en la validación en puerta. |
| Alertas configurables + cron + correos | `reglas_alerta`, `alertas`, `app/alertas.php` | Se conserva; "Por resurtir" se apoya en ella. |
| Mínimos sugeridos por ritmo de venta | `ritmo_venta()`, `pagina_sugeridos` | Se conserva. |
| Escáner con lector HID + Enter y cámara (ZXing) | `assets/escaner.js` | Se convierte en componente reutilizable (etapa 0). |
| Importar CSV, etiquetas, historial, usuarios | varias | Se conservan; historial y usuarios se amplían. |

---

## 2. Mapa funcional de la app de referencia (lo que hay que replicar y mejorar)

Menú lateral, en este orden: **Dashboard, Productos, Entradas, Salidas, Devoluciones, Dañados, Por resurtir (con contador), Historial, Listas, Cuentas, Seguridad, Configuración**. Arriba: botón para abrir y cerrar el menú, logo/nombre de la empresa y el usuario con su inicial (menú de cuenta y salir). Cada sección se muestra solo si el rol tiene permiso.

Elementos que se repiten en casi todas las pantallas y que deben ser **componentes únicos**, no copias:

- **Buscador con escaneo**: campo de texto ("Busca por nombre, marca o código") más botón de cámara. Acepta lector HID (código + Enter) y cámara. Usa `buscar_por_codigo()` para códigos exactos y una búsqueda por texto (`LIKE` en nombre, marca, SKU y códigos) para lo demás.
- **Panel de filtros plegable** (botón "Filtros"; se resalta cuando hay filtros activos): selects con "Todos" como valor por defecto. Los filtros viven en la URL (GET) para que se puedan compartir y sobrevivan a recargar.
- **Paginación**: "Mostrando A–B de N", selector "Por página" (15, 25, 50, 100; recuerda la elección por pantalla en la sesión) y navegación « ‹ número › » con "Página X de Y".
- **Estado vacío** con explicación de cuándo aparecerán datos ("Sin movimientos. Todavía no hay registros.").
- **Etiqueta de tipo de movimiento** (Entrada, Salida por venta, Devolución, Dañado, Corrección), un solo mapeo central.

---

## 3. Cambios a la base de datos (migración `002_fase2.sql`)

Diseña la migración con esto como mínimo. Ajusta los tipos y agrega los índices necesarios para los filtros que se describen después.

### 3.1 Catálogos para los selects ("lo que se elige sin teclear")

```sql
CREATE TABLE catalogo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  grupo ENUM('marca','color','tipo') NOT NULL,
  valor VARCHAR(100) NOT NULL,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY grupo_valor (grupo, valor)
);

CREATE TABLE ubicaciones (           -- Piso + anaquel o sección
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  piso VARCHAR(40) NOT NULL,          -- "Piso 1"
  seccion VARCHAR(40) NOT NULL DEFAULT '',  -- "A1"
  activo TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY piso_seccion (piso, seccion)
);
```

En los formularios, marca, color y tipo son selects **con opción "Agregar nueva…"** (crea el valor en `catalogo` por AJAX, solo para roles con permiso `listas`).

### 3.2 Productos

- `nombre VARCHAR(255) NOT NULL` es el dato principal. Migra `modelo` → `nombre` sin perder datos. Puedes dejar `modelo` como alias de compatibilidad o renombrarlo, pero actualiza **todo** el código que lo use.
- `marca_id`, `color_id`, `tipo_id` → `catalogo.id` (NULL permitido). Migra las marcas de texto actuales a `catalogo` y liga los productos.
- `ubicacion_id` → `ubicaciones.id` (NULL permitido).
- `sku` pasa a **opcional pero único cuando existe** (`NULL` permitido; MySQL permite varios NULL en un UNIQUE). Convierte los SKU vacíos a NULL. El texto de ayuda del formulario dice que conviene usar **el mismo SKU que en la publicación de Mercado Libre**, porque así cada venta se liga sola con el producto.
- `stock_min` admite NULL = "Sin aviso". 0 y NULL significan lo mismo: sin aviso. "Avisa cuando queden estas piezas o menos."
- `costo DECIMAL(10,2) NULL` y `precio DECIMAL(10,2) NULL` (mejora). Sirven para las ventas en dinero y la utilidad por periodo. Solo los ven y editan admin y compras.
- Un producto con movimientos **no se borra**: se desactiva (`activo = 0`). Deja de salir en búsquedas y ventas, pero conserva su historial.
- Unicidad de códigos según 0.2: crea la función `codigo_libre(string $codigo, ?int $ignorar_producto_id): bool`, que revisa `productos.sku` y `codigos.codigo`. La usan el alta, la edición y "agregar otro código".
- Nueva columna `reservado INT NOT NULL DEFAULT 0` (ver 5.4). **Disponible = stock − reservado**, siempre calculado y nunca guardado.
- La columna "Código" de las listas muestra el código principal: el primer UPC; si no hay, el interno; si no hay ninguno, "Sin código".

### 3.3 Movimientos

- Agrega `'danado'` al ENUM `tipo`.
- `venta_id BIGINT UNSIGNED NULL` (FK a `ventas`) más su índice.
- `motivo VARCHAR(255) NULL`, obligatorio en correcciones y en dañados.
- `id_cliente CHAR(36) NULL UNIQUE`: UUID que manda el navegador para que un doble envío no duplique el movimiento (ver 5.3).
- `por_cancelacion TINYINT(1) NOT NULL DEFAULT 0`: marca las devoluciones que se generan al cancelar una venta. Esas devoluciones **no cuentan** en la métrica "Devoluciones" del panel.
- Regla en `registrar_movimiento()`: después de `SELECT … FOR UPDATE`, calcula `quedaron`. Si es menor a 0, lanza "No hay suficientes piezas de {producto}: hay X, se piden Y". El rollback es automático.
- Nuevo kardex por producto: `?p=producto&id=…` muestra los movimientos de ese producto con fecha, tipo, cantidad, quedaron, venta y quién.
- Etiquetas visibles, en un solo arreglo en `permisos.php` (o en un `catalogos.php` nuevo):
  - `entrada` → "Entrada"
  - `salida` con `venta_id` → "Salida por venta"; sin venta → "Salida"
  - `devolucion` → "Devolución"
  - `danado` → "Dañado"
  - `ajuste` → "Corrección"
  - `envio_full` → "Envío a Full"; `retorno_full` → "Retorno de Full" (ver 7.11)
- La tabla de movimientos que se muestra en Entradas, Devoluciones, Dañados e Historial tiene estas columnas: **Fecha, Movimiento, Producto (nombre + marca · color · tipo), Cantidad con signo (+10 / −30), Quedaron (stock_despues), Venta (folio con liga o "—"), Quién ("Registró: nombre"; en salidas "Sacó: nombre")**.

### 3.4 Personas, canales y cuentas (pantalla "Listas")

```sql
CREATE TABLE trabajadores (           -- quien vende y quien arma paquetes
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(100) NOT NULL,
  email VARCHAR(150) NULL,
  usuario_id INT UNSIGNED NULL UNIQUE,   -- si además tiene cuenta para entrar
  activo TINYINT(1) NOT NULL DEFAULT 1,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE canales_venta (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(60) NOT NULL UNIQUE,     -- Mercado Libre, WhatsApp, Página
  pide_cuenta_ml TINYINT(1) NOT NULL DEFAULT 0,
  pide_numero_venta TINYINT(1) NOT NULL DEFAULT 0,
  pide_telefono TINYINT(1) NOT NULL DEFAULT 0,
  orden SMALLINT NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1
);
-- Semillas: Mercado Libre (pide cuenta ML + número de venta), WhatsApp (pide teléfono), Página (pide número de venta)

CREATE TABLE cuentas_ml (              -- las 11 cuentas de Mercado Libre
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  alias VARCHAR(80) NOT NULL UNIQUE,
  ml_user_id BIGINT UNSIGNED NULL UNIQUE,  -- se llena al conectar la cuenta por OAuth (ver 7.3)
  activo TINYINT(1) NOT NULL DEFAULT 1
);

CREATE TABLE cuentas_pago (            -- "A qué cuenta fue el pago"
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(80) NOT NULL UNIQUE,
  activo TINYINT(1) NOT NULL DEFAULT 1
);
```

Nunca se borra un trabajador, canal o cuenta que ya tenga ventas: se **desactiva**. Desactivado = no aparece en los selects de captura, pero sigue en filtros e historial.

### 3.5 Ventas (Salidas)

```sql
CREATE TABLE ventas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folio VARCHAR(20) NOT NULL UNIQUE,          -- V-00029
  canal_id INT UNSIGNED NOT NULL,
  cuenta_ml_id INT UNSIGNED NULL,
  numero_venta VARCHAR(60) NULL,              -- núm. de orden del canal
  telefono VARCHAR(20) NULL,
  cuenta_pago_id INT UNSIGNED NULL,
  vendedor_id INT UNSIGNED NULL,              -- trabajador: "Quién hizo la venta" (obligatorio en ventas manuales; NULL en automáticas)
  surtidor_id INT UNSIGNED NULL,              -- trabajador: "Quién va a hacer el paquete" (en automáticas se asigna con "Tomar pedido")
  fecha_venta DATE NOT NULL,
  nota VARCHAR(255) NULL,
  estado ENUM('pendiente_surtir','surtida','empacada','despachada','cancelada') NOT NULL DEFAULT 'pendiente_surtir',
  origen ENUM('manual','api_ml','woo') NOT NULL DEFAULT 'manual',   -- más columnas de integración en 7.2
  requiere_revision TINYINT(1) NOT NULL DEFAULT 0,  -- llegó por integración con algún SKU desconocido
  registrada_por INT UNSIGNED NOT NULL,       -- usuario
  validada_por INT UNSIGNED NULL,  validada DATETIME NULL,
  surtida_incompleta TINYINT(1) NOT NULL DEFAULT 0,  -- un admin confirmó con faltantes
  empacada_por INT UNSIGNED NULL,  empacada DATETIME NULL,
  despachada_por INT UNSIGNED NULL, despachada DATETIME NULL,
  paqueteria VARCHAR(60) NULL, guia VARCHAR(80) NULL,   -- (mejora) al despachar
  cancelada_por INT UNSIGNED NULL, cancelada DATETIME NULL, motivo_cancelacion VARCHAR(255) NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (estado, creado), INDEX (canal_id), INDEX (cuenta_ml_id), INDEX (vendedor_id),
  INDEX (surtidor_id), INDEX (fecha_venta), INDEX (numero_venta),
  UNIQUE KEY canal_numero (canal_id, cuenta_ml_id, numero_venta)  -- no registrar dos veces la misma venta
);

CREATE TABLE venta_partidas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id BIGINT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NULL,           -- puede ser kit; NULL solo si llegó por integración sin SKU conocido
  sku_externo VARCHAR(80) NULL,            -- el SKU que mandó la página o ML, para ligarlo después
  cantidad INT NOT NULL,                   -- ≥ 1; un producto una sola vez por venta (se suma la cantidad)
  escaneadas INT NOT NULL DEFAULT 0,       -- avance de la validación en puerta
  UNIQUE KEY (venta_id, producto_id)
);

CREATE TABLE folios (clave VARCHAR(20) PRIMARY KEY, ultimo BIGINT UNSIGNED NOT NULL);
-- El folio se genera con UPDATE folios SET ultimo = LAST_INSERT_ID(ultimo + 1) WHERE clave = 'venta'
-- dentro de la misma transacción que la venta: nunca con MAX(id)+1.
```

Para los kits: la partida guarda el kit. Al validar, cada pieza escaneada cuenta contra las piezas del kit (`kit_piezas`), y el descuento de stock se hace por pieza, como ya hace `registrar_movimiento()`.

### 3.6 Sesiones y bitácora (Seguridad)

```sql
CREATE TABLE sesiones (
  id CHAR(64) PRIMARY KEY,                 -- hash SHA-256 de un token aleatorio guardado en $_SESSION
  usuario_id INT UNSIGNED NOT NULL,
  ip VARCHAR(45) NOT NULL,
  agente VARCHAR(255) NOT NULL,            -- se muestra como "Safari en iPhone"
  creada DATETIME NOT NULL,
  ultimo_uso DATETIME NOT NULL,
  cerrada DATETIME NULL, cerrada_por INT UNSIGNED NULL,
  INDEX (usuario_id), INDEX (cerrada, ultimo_uso)
);

CREATE TABLE bitacora (                   -- solo INSERT, nunca UPDATE ni DELETE
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  tipo VARCHAR(40) NOT NULL,   -- acceso, acceso_fallido, salida, sesion_cerrada_remota, sesion_expirada,
                               -- usuario_alta, usuario_cambio, producto_alta, producto_cambio,
                               -- venta_alta, venta_cancelada, correccion, configuracion, listas
  usuario_id INT UNSIGNED NULL,
  ip VARCHAR(45) NULL,
  entidad VARCHAR(30) NULL,                -- producto, venta, usuario, canal, configuracion…
  entidad_id BIGINT UNSIGNED NULL,
  detalle VARCHAR(500) NOT NULL,          -- texto legible: "Victoria cambió el mínimo de Audífonos de 5 a 10"
  INDEX (creado), INDEX (tipo, creado), INDEX (usuario_id, creado), INDEX (entidad, entidad_id)
);
```

### 3.7 Configuración de la empresa

Guárdala en `ajustes_app`: `empresa_nombre`, `sistema_nombre` (ej. "Inventario"), `logo_ruta`, `color_principal`, `color_texto_principal`, `color_fondo`, `sesion_inactividad_min` (30), `sesion_max_horas` (3). La sesión actual dura 12 horas: **pregúntame qué valores dejar** antes de cambiarlos, porque en bodega los turnos son largos.

---

## 4. Permisos nuevos

Agrégalos a `PERMISOS` en `app/permisos.php` y propón la matriz. La matriz de abajo es mi propuesta; confírmala conmigo:

| Permiso | admin | compras | bodega | paquetería |
|---|---|---|---|---|
| `dashboard` | ✔ | ✔ | ✔ | — |
| `ventas_registrar` (Registrar venta) | ✔ | ✔ | ✔ | — |
| `ventas_validar` (escanear en puerta) | ✔ | — | ✔ | ✔ |
| `ventas_empacar_despachar` | ✔ | — | ✔ | ✔ |
| `ventas_cancelar` | ✔ | — | — | — |
| `danado` | ✔ | — | ✔ | — |
| `listas` | ✔ | ✔ | — | — |
| `cuentas` (usuarios) | ✔ | — | — | — |
| `seguridad` | ✔ | — | — | — |
| `configuracion` | ✔ | — | — | — |
| `integraciones` (conectar cuentas, ligar publicaciones, pausar sincronización, reintentar eventos) | ✔ | — | — | — |
| `ligar_publicaciones` (solo ligar publicaciones sin ligar) | ✔ | ✔ | — | — |
| `full_planear` (crear envíos a Full, armar sugerido) | ✔ | ✔ | — | — |
| `full_preparar` (escanear y confirmar salida a Full, retorno de Full) | ✔ | — | ✔ | — |

`entrada`, `devolucion`, `editar_producto` e `historial` se quedan como están.

Cambios a los permisos actuales:
- **`ajuste` (Corrección) pasa a ser solo de admin.** Hoy bodega lo tiene; se le quita. Para los conteos cíclicos, bodega usará "Conteo físico" (5.13), que propone correcciones y las deja pendientes de que un admin las apruebe.
- **Panel según rol:** admin y compras ven el panel completo. Bodega y paquetería ven solo las tarjetas de estado (por validar, por empacar, por despachar) y **sus propios números** (lo que vendieron y surtieron). No ven el ranking de los demás.
- **`costo` y `precio`:** solo admin y compras.

---

## 5. Especificación pantalla por pantalla

En cada pantalla implementa: el controlador `pagina_*`, la vista, los endpoints `api_*` que necesite, los permisos y el registro en bitácora cuando aplique.

### 5.1 Dashboard ("Panel de la bodega"), ruta `?p=inicio`

- **Saludo** según la hora local (America/Chihuahua): "Buenos días" antes de 12:00, "Buenas tardes" hasta 19:00 y "Buenas noches" después, más el nombre del usuario.
- **Chips de resumen** (siempre al momento, sin depender del periodo): número de productos activos, piezas en bodega (`SUM(stock)` sin kits) y pedidos en proceso (ventas en `pendiente_surtir`, `surtida` y `empacada`).
- **Aviso "N productos por resurtir"**, con liga a Por resurtir. Solo aparece si N > 0.
- **Selector de periodo**: Día / Semana / Mes, con flechas ‹ › para ir al periodo anterior o siguiente y la etiqueta "Diciembre de 2026", "Semana del 1 al 7 dic" o "5 dic 2026". Va por GET (`periodo=mes&ref=2026-12-01`). La semana empieza en lunes. No se puede avanzar más allá del periodo actual.
- **Tarjetas de estado** (al momento):
  - **Por validar**: ventas `pendiente_surtir` ("pedidos que falta escanear").
  - **Por empacar**: ventas `surtida` ("ya salieron de bodega").
  - **Por despachar**: ventas `empacada` ("empacados, falta entregarlos").
  - **Por resurtir**: productos en su mínimo.
  
  Cada tarjeta abre la lista filtrada que le corresponde.
- **Tarjetas del periodo**, con comparación contra el periodo anterior ("+20% vs mes anterior" o "sin actividad el mes anterior" si el anterior fue 0):
  - Piezas vendidas: suma de `venta_partidas.cantidad` de las ventas no canceladas del periodo, con las de Full aparte (ver 7.4). Se muestra junto a "piezas que salieron de bodega" (`−SUM(cantidad)` de salidas con `venta_id`). Si las dos cifras no cuadran (sin contar Full), hay ventas atrasadas por surtir.
  - Piezas que entraron.
  - Devoluciones.
  - Piezas dañadas.
- **Gráfica "Movimiento del periodo"**: piezas vendidas contra piezas que entraron, por día (o por hora en la vista Día). Al pasar el cursor o tocar un punto se ve el detalle. Debajo va el texto "N ventas en el periodo" y una liga "Ver historial" con el mismo rango. La gráfica se dibuja en SVG con JS puro o con una librería local en `assets/vendor/`; nada de CDN.
- **Pedidos por etapa** (al momento): Pendientes de surtir, Surtidos y validados y Empacados, cada uno con su barra proporcional. Además: "Empacados hoy" y "Cancelados en el periodo". Liga "Ver pedidos".
- **Productividad por empleado** (periodo): una fila por trabajador con **Vendió** (ventas donde fue vendedor) y **Surtió** (ventas que validó o surtió). Un guion "—" cuando es 0.
- **Ventas por canal** (periodo): dona más leyenda "Mercado Libre · 56 pz · 3 ventas".
- **Vendedores del periodo**: ranking con número de ventas, piezas y barra relativa al primero.
- **Productos más vendidos** (periodo): top 5 con piezas y barra. Liga "Ver productos".
- **Reglas de conteo**:
  - Las ventas **canceladas no cuentan** en ventas, piezas vendidas, ventas por canal, vendedores ni productos más vendidos.
  - "Devoluciones" excluye los movimientos con `por_cancelacion = 1`.
  - Cada número del periodo se compara contra el periodo anterior **del mismo tamaño**.
  - Si costo y precio existen, agrega las tarjetas **Ventas en dinero** y **Utilidad** (precio − costo × piezas), visibles solo para admin y compras.
- **Rendimiento**: todas las métricas salen de agregados con índices (`movimientos(tipo, creado)`, `ventas(estado, creado)`). Mide la pantalla con 100,000 movimientos de prueba: debe cargar en menos de 1 s. Si no, agrega una tabla de resumen diario.

### 5.2 Productos, ruta `?p=inventario` (renómbrala en el menú a "Productos")

- Encabezado "N productos en el catálogo".
- Buscador con escaneo, Filtros (**Piso, Anaquel o sección, Marca, Color, Tipo**, más los filtros que ya existen: en mínimo, agotado, sin código y kits) y botón **Nuevo producto**.
- Tabla: **Producto** (nombre + "marca · color · tipo"), **Código**, **Ubicación** ("Piso 1 · A1"), **Existencia**, **Disponible** (si hay reservado), **Mínimo** (en rojo si llegó) y **Editar**. Paginación.
- Si escaneas un código que existe, abre directo ese producto. Si no existe y tienes permiso, ofrece "Dar de alta con este código".
- **Modal o página "Nuevo producto"**, con estos campos en orden:
  1. **Nombre** (obligatorio).
  2. **Marca**, **Color** y **Tipo**: selects opcionales de `catalogo`, con "Agregar nueva…".
  3. **Código de barras** (opcional) con botón de cámara. Ayuda: "El que trae de fábrica. Escanéalo con el lector o déjalo vacío si el producto no tiene."
  4. **Otros códigos del mismo producto** (opcional): escaneas o escribes y presionas Enter, y se agregan como chips que se pueden quitar. Ayuda: "Para cuando el mismo producto llega con distintos códigos (otra presentación u otro lote). Cualquiera sirve al escanear."
  5. **SKU** (opcional), con la ayuda de Mercado Libre de 3.2. Valida que sea único.
  6. **Piso** (preseleccionado: el último usado por ese usuario) y **Anaquel o sección**.
  7. **Aviso de mínimo** (opcional, placeholder "Sin aviso"). Ayuda: "Avisa cuando queden estas piezas o menos."
  8. Botones **Dar de alta** y **Cancelar**.
- **Reglas al dar de alta**:
  - El producto nace con stock 0. La existencia solo entra por Entradas.
  - Si un código ya existe en otro producto, **se rechaza** con el nombre del producto que lo tiene. Solo un admin puede marcarlo como "código compartido entre variantes" (ver 0.2).
  - Si no hay ningún código, ofrece generar el código interno (`asignar_codigo_interno()`) e imprimir su etiqueta.
  - Todo se guarda en una sola transacción y se registra en la bitácora (`producto_alta`).
- La edición usa la pantalla de producto que ya existe (`pagina_producto`), con los campos nuevos. Cada cambio de mínimo, nombre o códigos queda en la bitácora con el antes y el después.

### 5.3 Entradas, ruta `?p=entradas`

- Propósito: "Registra la mercancía que llega a la bodega; la existencia aumenta sola."
- **Escanear o buscar → producto encontrado → cantidad** (por defecto 1; con "mantener cantidad" para escanear muchas piezas iguales seguidas) **→ referencia opcional** (factura o remisión del proveedor) **→ registrar**. Se reutiliza `registrar_movimiento($id, 'entrada', …)`. Suena el beep de éxito y vuelve el foco al campo.
- Modo **"pieza por pieza"**: cada escaneo suma 1. Los escaneos del mismo producto dentro de 3 segundos se agrupan en un solo movimiento con la cantidad acumulada, para no llenar el historial de renglones de +1.
- Si un UPC es de varias variantes, pregunta cuál. Si no existe, ofrece **"Dar de alta producto nuevo"** con el código ya puesto y, al guardar, sigue con la entrada.
- Un kit no recibe entradas (regla existente): explícalo y ofrece registrar sus piezas.
- Debajo va la tabla de las entradas recientes, con las columnas de 3.3, filtros de fecha y paginación de 15. Mientras se cumpla la regla de 15 minutos que ya existe, aparece un botón "Deshacer" en las entradas del propio usuario.
- **Idempotencia**: cada envío lleva un `id_cliente` (UUID generado en JS). Si llega repetido, por doble toque o mala señal, el servidor regresa el resultado anterior y no duplica. Guárdalo en `movimientos.id_cliente` con un UNIQUE.

### 5.4 Salidas y ventas, ruta `?p=salidas`

Propósito: "Revisa en la puerta que salga únicamente lo que está en la venta."

**Lista**:
- Botón **Registrar venta**.
- Pestañas **Pendientes de surtir** y **Surtidas**, cada una con su contador. Agrega también **Empacadas**, **Despachadas** y **Canceladas** como filtro de estado.
- Buscador por **folio, número de venta o producto**.
- Filtros: **Canal**, **Cuenta de Mercado Libre**, **Vendedor**, **Quién saca** y rango de fechas.
- Cada tarjeta de venta muestra: folio, canal · cuenta ML · número de venta, total de piezas, estado, renglones "30 × Audífonos", "Saca: nombre" y fecha y hora.
- Estado vacío: "Sin ventas pendientes de surtir. Cuando se registre una venta aparecerá aquí para validarla por escaneo."

**Registrar venta** (página propia con "← Volver a salidas"). Ayuda: "La venta queda registrada y se revisa en la puerta antes de salir."
1. **Quién hizo la venta**: select de trabajadores activos. Preselecciona al trabajador ligado al usuario, si existe.
2. **Día de la venta**: fecha; por defecto hoy; no puede ser futura.
3. **Quién va a hacer el paquete**: select de trabajadores. Ayuda: "Es quien saca los productos de la bodega."
4. **Canal de la venta**: botones de un solo valor con los canales activos. Según las banderas del canal elegido se muestran y vuelven **obligatorios**:
   - `pide_cuenta_ml` → select **Cuenta de Mercado Libre**
   - `pide_numero_venta` → **Número de venta**
   - `pide_telefono` → **Teléfono** (10 dígitos)
5. **A qué cuenta fue el pago**: select de `cuentas_pago`.
6. **Productos de la venta**: buscador con escaneo. Cada producto agregado queda como renglón con cantidad editable y botón para quitarlo; escanear de nuevo el mismo producto suma 1. Muestra el disponible de cada producto y **avisa si la cantidad lo rebasa**. No lo bloquea, porque puede haber stock sin registrar, pero lo resalta y queda anotado.
7. **Nota** (opcional).
8. Botón **Registrar venta**, deshabilitado hasta que todo sea válido. La razón se muestra arriba del botón: "Agrega al menos un producto a la venta."

**Al registrar**, en una sola transacción:
- Genera el folio `V-00001` con la tabla `folios`.
- Inserta la venta y sus partidas.
- **Reserva** las piezas: `productos.reservado += cantidad`, por pieza en caso de kits.
- Valida que no exista ya la misma combinación canal + cuenta + número de venta.
- Registra en bitácora (`venta_alta`).
- Al terminar, abre la venta registrada.

**Validación en puerta** (botón "Validar" en la venta pendiente; permiso `ventas_validar`):
- La pantalla muestra cada partida con su avance "escaneadas / pedidas".
- Cada escaneo llama `api_venta_escanear`:
  - Si el código **pertenece a la venta** y falta, suma 1 (beep de éxito).
  - Si el código **no está en la venta**, suena el sonido de error, vibra, muestra "Este producto no va en la venta" y **no suma**. Se guarda en `chequeos` con `no_coincide` y la referencia del folio.
  - Si ya está **completa esa partida**, error "Ya se escanearon todas las piezas de este producto".
  - Si el código no existe: error y registro en `chequeos` como `no_encontrado`.
- Cuando todas las partidas están completas, se habilita **"Confirmar salida"**. Al confirmar, en una sola transacción:
  - Crea los movimientos `salida` con `venta_id`; para kits, uno por pieza.
  - Libera lo reservado.
  - Cambia la venta a `surtida`, con `validada_por` y `validada`.
- Un administrador puede **forzar** la confirmación con faltantes, pero debe escribir el motivo. Se descuenta **solo lo escaneado** (regla de oro 4), se libera lo reservado de lo que faltó, la venta queda marcada "surtida incompleta" y el motivo va a la bitácora.
- El avance (`escaneadas`) se guarda en el servidor después de cada escaneo, para poder seguir desde otro celular si se corta.

**Editar venta** (solo en `pendiente_surtir`, con permiso `ventas_registrar`):
- Se pueden cambiar los mismos datos que al registrar, con las mismas validaciones.
- Si cambian los productos o las cantidades, se ajusta lo reservado en la misma transacción.
- Si ya había piezas escaneadas de un producto y se baja su cantidad por debajo de lo escaneado, el escaneo de ese producto se reinicia y se avisa.
- Bitácora con el antes y el después.

**Estados siguientes** (el ciclo avanza en un solo sentido: pendiente_surtir → surtida → empacada → despachada):
- **Marcar empacada**: guarda la fecha y quién. Botón en la venta y acción masiva en la lista.
- **Marcar despachada** (mejora): pide **paquetería** (de una lista) y **número de guía** (opcional). Guarda la fecha y quién.
- **Cancelar** (solo admin, con motivo obligatorio; solo desde `pendiente_surtir`, `surtida` o `empacada`):
  - Si estaba `pendiente_surtir`, libera lo reservado.
  - Si ya había salido (`surtida` o `empacada`), crea por cada producto un movimiento de **devolución** con `por_cancelacion = 1`, `venta_id` y el motivo "Cancelación V-000XX".
  - Una venta `despachada` **no se cancela**. El botón no aparece, y el servidor lo rechaza si se intenta por URL.
  - Nada se borra.
- **Registrar venta** también valida que el vendedor y el surtidor estén activos, y que el número de venta de ML no se repita en esa cuenta.
- Las transiciones válidas se definen **en un solo lugar** (`app/ventas.php`, función `cambiar_estado_venta()`) con una tabla de transiciones permitidas. Cualquier otra transición se rechaza.

**Nota de venta imprimible** (`?p=nota_venta&id=`): nombre y logo de la empresa, folio, fecha, canal, número de venta, productos y cantidades. Lleva CSS de impresión y nada de precios, a menos que te diga lo contrario.

### 5.5 Devoluciones, ruta `?p=devoluciones`

- Propósito: "Producto que regresa un cliente: vuelve al inventario y queda en el historial como devolución."
- Escanear o buscar → cantidad → **folio o número de venta de origen** (opcional pero recomendado; busca la venta y muestra lo que se vendió; no deja devolver más de lo que salió en esa venta) → **¿En qué estado llegó?**
  - **Bueno**: movimiento `devolucion` (+N al stock).
  - **Dañado**: movimiento `devolucion` (+N) seguido de `danado` (−N), con motivo. Así queda la trazabilidad completa y no se infla el disponible.
- Tabla de devoluciones con las columnas de 3.3 y estado vacío "Sin movimientos. Todavía no hay registros."

### 5.6 Dañados, ruta `?p=danados`

- Propósito: "Las piezas dañadas se descuentan de lo disponible y quedan listadas aquí."
- Escanear o buscar → cantidad (≥ 1 y **≤ existencia**) → **motivo obligatorio** (golpeado, incompleto, defecto de fábrica u otro, con texto) → movimiento `danado` (−N).
- La lista muestra los dañados con su motivo. Hay una acción **"Recuperar"** (reparado o cambio con el proveedor): crea un movimiento `entrada` con nota "Recuperado del dañado #id".
- El total de piezas dañadas del periodo alimenta el dashboard.

### 5.7 Por resurtir, ruta `?p=resurtir`

- Propósito: "Productos que llegaron a su cantidad mínima: hay que comprar más."
- Condición: `es_kit = 0 AND stock_min > 0 AND stock <= stock_min` (incluye agotados).
- Ordena primero por agotados y luego por el porcentaje que queda contra el mínimo.
- Buscador con escaneo y los mismos filtros que Productos.
- Tabla: Producto, Código, Ubicación, **Existencia** (en rojo), **Mínimo** (chip "Mín. 10"), **Sugerido** (de `ritmo_venta()`) y **Editar**. Editar abre un mini formulario para cambiar el mínimo ahí mismo; el cambio queda en la bitácora.
- El **contador del menú** sale de la misma consulta; usa el endpoint ligero `api_contadores`, que ya existe como `api_alertas`, y amplíalo.
- Botón **Exportar CSV** para mandar a compras.

### 5.8 Historial, ruta `?p=historial`

- Propósito: "Quién sacó qué, cuándo y para qué venta. Los movimientos no se borran."
- Filtros:
  - **Desde** y **Hasta**.
  - **Movimiento**: Todos, Entrada, Devolución, Dañado, Salida por venta, Corrección, Envío a Full, Retorno de Full.
  - **Canal**.
  - **Vendedor**.
  - **Quién sacó**.
  - **Producto**: buscador con escaneo, placeholder "Todos — escanea o busca".
- Tabla con las columnas de 3.3. El folio liga a la venta.
- Exportar CSV con los mismos filtros. Conserva lo que ya hace `pagina_historial` y `filtros_historial()`.

### 5.9 Listas, ruta `?p=listas`

- Propósito: "Lo que se elige al registrar una venta, sin tener que teclearlo."
- Pestañas:
  1. **Trabajadores**: "Agregar trabajador" (nombre y correo opcional) y editar con el lápiz (nombre, correo, activo y "ligar a una cuenta de acceso").
  2. **Canales de venta**: "Agregar canal de venta" con las casillas **Pide cuenta de Mercado Libre**, **Pide número de venta** y **Pide teléfono**. Cada canal muestra sus banderas como etiquetas. Editar y desactivar.
  3. **Cuentas de Mercado Libre** (las 11): alias, activo y el botón **Conectar** / **Reconectar** por OAuth (ver 7.3).
  4. **Cuentas de pago**.
  5. **Marcas, colores y tipos**.
  6. **Ubicaciones** (piso + sección).
  7. **Paqueterías** (para "Marcar despachada").
  8. **Proveedores**: nombre, contacto, teléfono, correo y días de entrega (ver 5.14).
- Todo cambio queda en la bitácora (`listas`). No se puede borrar algo que ya se usa; solo desactivar.

### 5.10 Cuentas, ruta `?p=usuarios` (renómbrala en el menú a "Cuentas")

- "N cuentas". Buscador por nombre o correo, Filtros (rol y activo) y **Nueva cuenta**.
- Tabla: Nombre (con "(tú)" en la propia), Correo, Rol, Estado y último acceso.
- Al crear o editar: nombre, usuario, correo, rol, activo y contraseña (mínimo 10 caracteres, regla que ya existe), con la opción **"Crear también como trabajador"**.
- Un administrador no puede desactivarse a sí mismo ni quitarse el rol de admin si es el último admin activo.
- Al desactivar una cuenta, **se cierran sus sesiones al instante** (ver 5.11).
- Todo cambio queda en la bitácora.

### 5.11 Seguridad, ruta `?p=seguridad`

- Propósito: "Quién tiene el sistema abierto ahora y el registro de accesos y cambios."
- **Pestaña Sesiones abiertas**:
  - Texto: "Cada sesión se cierra sola tras X minutos sin usar la pantalla, y a las Y horas de haber entrado aunque se esté usando. Al cerrar una sesión desde aquí, esa pantalla regresa a la entrada en unos segundos."
  - Tabla: **Quién** (nombre, correo; "esta pantalla" en la actual), **Tipo** (rol), **Dispositivo** (navegador y sistema leídos del user agent, por ejemplo "Safari en iPhone", más la dirección IP), **Entró**, **Último uso** ("hace un momento", "hace 5 min") y el botón **Cerrar sesión**.
- **Cómo funciona**:
  - Al entrar se crea el renglón en `sesiones`.
  - En cada petición, `iniciar_sesion()`:
    - valida que el token exista y no esté cerrado;
    - aplica la inactividad y el máximo (si se pasa, cierra con la bitácora `sesion_expirada`);
    - actualiza `ultimo_uso`, como máximo una vez por minuto para no escribir de más.
  - Un `fetch` ligero cada 20 segundos (`api_contadores`, que también trae los contadores del menú) recibe `{"sesion":"cerrada"}` cuando la sesión fue cerrada y entonces manda a la entrada.
  - Al entrar, regenera el ID de sesión.
- **Pestaña Bitácora**: filtros Desde, Hasta, **Tipo de registro** y **Buscar** (nombre o texto). Tabla: Fecha y hora, Tipo, Quién y Detalle. Paginación. Exportar CSV.
- Registra los accesos fallidos con el usuario intentado y la IP, sin la contraseña.

### 5.12 Configuración, ruta `?p=configuracion`

- **Empresa**:
  - **Nombre de la empresa**: aparece en la barra de arriba, en la pantalla de entrada y en las notas de venta.
  - **Nombre del sistema**: por ejemplo "Inventario".
  - **Logo**:
    - "Cambiar logo": PNG, JPG o WEBP de hasta 1 MB. Valida el tipo con `finfo`, guarda con un nombre aleatorio en `assets/subidas/` (con un `.htaccess` que impida ejecutar PHP ahí) y borra el anterior.
    - "Usar el logo original".
    - El logo se usa en la barra, en la entrada y como ícono de la pestaña.
- **Apariencia**: color de botones, color del texto de los botones y color de fondo.
  - Cada uno con opciones sugeridas y un campo hexadecimal (valida `^#[0-9A-Fa-f]{6}$`).
  - Vista previa en vivo con variables CSS.
  - Mensaje "No has cambiado nada todavía" mientras no haya cambios.
  - Botones **Restablecer originales** y **Guardar apariencia**.
  - Esto solo sobrescribe **variables CSS** del diseño actual del repo; no cambia el diseño.
  - Revisa el contraste del texto contra el botón (mínimo 4.5:1) y avisa si es ilegible.
- Todo cambio queda en la bitácora (`configuracion`).

### 5.13 Conteo físico por anaquel (mejora), ruta `?p=conteo`

- Se elige una ubicación (piso + anaquel) y se escanea **todo** lo que hay físicamente. Cada escaneo suma 1 al conteo de ese producto, y se puede teclear la cantidad para cajas cerradas.
- Al terminar, la app compara contra la existencia de **los productos de esa ubicación** y de los que se escanearon ahí. Muestra una tabla con: producto, sistema, contado y diferencia. Los productos que se esperaban y no se escanearon salen con contado 0, para revisar.
- Bodega **guarda el conteo**, que queda pendiente. Un admin lo **aprueba**, y entonces se crean las correcciones con el motivo "Conteo físico #id". El admin también puede rechazar renglones sueltos.
- Si hubo movimientos de esos productos entre el conteo y la aprobación, la diferencia se recalcula y se avisa.
- Tablas: `conteos` (id, ubicacion_id, estado `abierto | enviado | aprobado | rechazado`, creado_por, aprobado_por y fechas) y `conteo_partidas` (conteo_id, producto_id, sistema, contado).
- La regla de alerta `ajuste_grande`, que ya existe, se dispara con estas correcciones.

### 5.14 Proveedores y orden de compra (mejora), ruta `?p=compras`

- Cada producto puede tener un **proveedor principal** (`productos.proveedor_id`).
- Botón **"Armar orden de compra"** en Por resurtir:
  - Agrupa los productos por proveedor.
  - Propone la cantidad = `max(sugerido de ritmo_venta(), mínimo × 2) − existencia`, que se puede editar.
  - Genera la orden (`ordenes_compra` + `orden_compra_partidas`) con estado `borrador | enviada | recibida_parcial | recibida | cancelada`.
- Exportar e imprimir la orden.
- **Recibir la orden** desde Entradas: se elige la orden, se escanea lo que llegó, y cada partida crea su movimiento `entrada` ligado a la orden (`movimientos.orden_compra_id`). La orden cambia sola a recibida parcial o recibida.
- La entrada manual sigue funcionando sin orden de compra. En ella se pueden capturar proveedor y costo como opcionales.

### 5.15 Avisos fuera del panel (mejora)

- Las alertas existentes ya mandan correo (`notificar_alertas_pendientes()`). Agrega el canal **WhatsApp** como opción por regla (`reglas_alerta.canales` = correo, whatsapp), con un adaptador `enviar_whatsapp($telefono, $texto)` que por ahora solo escriba en log. La conexión real (WhatsApp Cloud API u otro proveedor) se decide después; no la programes sin preguntarme.

### 5.16 Exportar a Excel

- Historial, Por resurtir, Productos, ventas y bitácora exportan a **CSV en UTF-8 con BOM y separador de coma**, para que Excel lo abra bien con acentos. No agregues librerías para generar .xlsx.
- El panel exporta sus tablas del periodo (vendedores, canales, productos más vendidos) en un solo CSV con secciones.

---

## 6. Organización del código

- `app/ventas.php`: `registrar_venta()`, `escanear_en_venta()`, `confirmar_salida_venta()`, `cambiar_estado_venta()`, `cancelar_venta()`, `siguiente_folio()`.
- `app/catalogos.php`: lectura y alta de catálogo, ubicaciones, trabajadores, canales y cuentas.
- `app/seguridad.php`: sesiones, `bitacora(string $tipo, string $detalle)`, `describir_agente()`.
- `app/dashboard.php`: rangos de periodo (`rango_periodo($periodo, $ref)` regresa inicio, fin, anterior y etiqueta) y todas las métricas.
- `app/paginacion.php`: `paginar(string $sql_conteo, string $sql_datos, array $params, int $por_pagina)` más la vista parcial `views/_paginacion.php`.
- Vistas parciales reutilizables: `_buscador_escaneo.php`, `_filtros.php`, `_tabla_movimientos.php` y `_vacio.php`.
- `assets/escaner.js`: sepáralo en un módulo `Escaner` que cualquier pantalla pueda montar sobre un `input` con `onCodigo(codigo)`. La pantalla Escanear actual debe seguir funcionando igual.
- `api.php` + `app/api/` (rutas, autenticación por llave, formato de errores).
- `app/integraciones/`:
  - `cifrado.php`: `cifrar()` y `descifrar()` con sodium.
  - `ml_cliente.php`: `ml_token()` y `ml_api()`, con renovación, candado, reintentos y log.
  - `ml_publicaciones.php`: importar y ligar publicaciones.
  - `ml_ventas.php`: orden/pack → venta, cancelaciones, envíos.
  - `woo_cliente.php`, `woo_pedidos.php` y `woo_productos.php`.
  - `stock_publicado.php`: `disponible_para()`, la cola y el envío por lotes.
  - `eventos.php`: la bandeja de entrada y los reintentos.
- `integraciones/ml_notificaciones.php`, `integraciones/woo_webhook.php` y `?p=ml_callback`: puntos públicos, mínimos, sin lógica de negocio.
- `cron/procesar_eventos.php`, `cron/sincronizar_stock.php`, `cron/renovar_tokens_ml.php`, `cron/reconciliar_ordenes.php`, `cron/reconciliar_stock.php` y `cron/purgar_logs.php`.
- `app/compras.php` (proveedores, órdenes de compra) y `app/conteos.php` (conteo físico).
- Toda llamada a ML o a Woo pasa por una **interfaz de transporte** que en las pruebas se reemplaza por un **simulador** (`tests/simuladores/ml_falso.php`, `woo_falso.php`). Así se prueba todo sin tocar las cuentas reales.
- Los controladores nuevos pueden ir en archivos por área (`app/controladores/ventas.php`, etc.), cargados desde `controladores.php`, para que no crezca un solo archivo de miles de líneas.

---

## 7. Integraciones: 11 cuentas de Mercado Libre y de 1 a 3 tiendas WooCommerce sobre un solo inventario

**Este es el objetivo final de todo el sistema.** La bodega tiene **un solo stock físico** que se vende al mismo tiempo en 11 cuentas de Mercado Libre, en 1 a 3 páginas WooCommerce, por WhatsApp y en mostrador. La app debe:

1. Recibir **todas** las ventas sin que nadie las teclee.
2. Apartar las piezas al instante.
3. Mandar a **cada** publicación y a **cada** tienda el disponible correcto, en segundos.
4. No perder ni duplicar una sola venta, aunque falle internet, se caiga un webhook o expire un token.

Todo lo anterior (ventas, apartado, validación en puerta, folios, bitácora) existe para que esto funcione con datos correctos.

> Los datos técnicos de Mercado Libre y WooCommerce de esta sección se verificaron en la documentación oficial vigente en diciembre de 2026. Aun así, **antes de programar cada llamada, abre la documentación oficial y confirma el endpoint, los parámetros y la respuesta**. Si algo cambió, avísame. No inventes endpoints.

### 7.1 Principios de la integración

- **Una sola lógica.** La venta de ML, la de la página, la de WhatsApp y la de mostrador pasan por las mismas funciones de `app/ventas.php` y `app/inventario.php`. Los conectores solo **traducen** (pedido externo → `registrar_venta()`; disponible → llamada a la API externa). Ninguna regla de negocio vive dentro de un conector.
- **Responder rápido, procesar después.** Todo lo que llega de afuera (notificaciones de ML, webhooks de Woo) se **guarda tal cual** en una tabla de entrada y se responde 200 de inmediato. Un trabajador en segundo plano lo procesa con reintentos. Mercado Libre exige responder en menos de 500 ms; si no, puede desactivar los tópicos de notificaciones.
- **Nunca confiar en el contenido de una notificación.** La notificación de ML solo dice "cambió el recurso X": siempre se consulta el recurso con el token de esa cuenta. El webhook de Woo se acepta solo con una firma válida.
- **Idempotencia en todo.** Cada pedido externo se identifica de forma única (`cuenta + pack/orden` en ML, `tienda + número de pedido` en Woo). Procesarlo 1 o 20 veces deja el mismo resultado.
- **Mandar el valor final, no el cambio.** A ML y a Woo nunca se les manda "resta 1". Siempre se manda "el disponible ahora es N". Así, un mensaje que se repite o llega tarde no descuadra nada.
- **Reconciliación.** Las notificaciones pueden perderse. Un proceso periódico revisa las órdenes recientes y compara el stock publicado contra el disponible. Todo lo que no cuadre se corrige o se alerta.
- **Se ve todo.** Hay una pantalla de **Integraciones** con la salud de cada cuenta y tienda (ver 7.8). Nada falla en silencio.

### 7.2 Tablas de integración (migración `003_integraciones.sql`)

```sql
-- Secretos cifrados: tokens de ML y llaves de Woo. Cifrado con sodium_crypto_secretbox
-- usando una llave maestra que vive SOLO en config.php ('llave_cifrado', 32 bytes en base64).
-- Nunca en la base, nunca en GitHub, nunca en logs.

ALTER TABLE cuentas_ml
  ADD COLUMN nickname VARCHAR(80) NULL,
  ADD COLUMN site_id CHAR(3) NOT NULL DEFAULT 'MLM',
  ADD COLUMN access_token_cifrado TEXT NULL,
  ADD COLUMN refresh_token_cifrado TEXT NULL,
  ADD COLUMN token_expira DATETIME NULL,
  ADD COLUMN estado_conexion ENUM('sin_conectar','conectada','reautorizar','pausada') NOT NULL DEFAULT 'sin_conectar',
  ADD COLUMN modo_stock ENUM('items','user_products') NOT NULL DEFAULT 'items', -- se detecta al conectar (ver 7.4)
  ADD COLUMN sincronizar_stock TINYINT(1) NOT NULL DEFAULT 0,  -- se enciende a mano cuando el mapeo esté revisado
  ADD COLUMN ultimo_error VARCHAR(500) NULL,
  ADD COLUMN ultima_notificacion DATETIME NULL,
  ADD COLUMN ultima_reconciliacion DATETIME NULL;

CREATE TABLE tiendas_woo (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(80) NOT NULL UNIQUE,
  url_base VARCHAR(200) NOT NULL,            -- https://tienda.com (sin diagonal final)
  canal_id INT UNSIGNED NOT NULL,            -- cada tienda es su propio canal de venta
  consumer_key_cifrado TEXT NOT NULL,
  consumer_secret_cifrado TEXT NOT NULL,
  webhook_secret_cifrado TEXT NOT NULL,
  estados_que_crean_venta VARCHAR(100) NOT NULL DEFAULT 'processing',   -- configurable: processing,on-hold
  sincronizar_stock TINYINT(1) NOT NULL DEFAULT 0,
  activo TINYINT(1) NOT NULL DEFAULT 1,
  ultimo_error VARCHAR(500) NULL, ultimo_webhook DATETIME NULL, ultima_reconciliacion DATETIME NULL
);

-- Cada publicación externa ligada a un producto del inventario.
-- Un producto puede estar en muchas publicaciones (11 cuentas × varias publicaciones + 3 tiendas).
CREATE TABLE publicaciones (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  origen ENUM('ml','woo') NOT NULL,
  cuenta_ml_id INT UNSIGNED NULL,
  tienda_woo_id INT UNSIGNED NULL,
  externo_id VARCHAR(40) NOT NULL,           -- ML: item_id (MLM123…); Woo: product_id
  variacion_id VARCHAR(40) NOT NULL DEFAULT '',  -- ML: variation id; Woo: variation id; '' si no tiene
  user_product_id VARCHAR(40) NULL,          -- ML, para cuentas en modo user_products
  sku_externo VARCHAR(80) NULL,              -- lo que trae la publicación (SELLER_SKU / sku de Woo)
  producto_id INT UNSIGNED NULL,             -- NULL = sin ligar (aparece en "Publicaciones sin ligar")
  titulo VARCHAR(255) NULL,
  estado_externo VARCHAR(30) NULL,           -- active, paused, closed… / publish, draft…
  logistica VARCHAR(30) NULL,                -- ML: fulfillment (Full), cross_docking, drop_off, self_service…
  sincroniza TINYINT(1) NOT NULL DEFAULT 1,  -- se apaga en Full o a mano
  colchon INT NOT NULL DEFAULT 0,            -- piezas que NO se publican aquí (protección contra sobreventa)
  tope INT NULL,                             -- máximo a publicar aquí aunque haya más
  ultimo_enviado INT NULL, ultimo_envio DATETIME NULL,
  stock_externo INT NULL, revisado DATETIME NULL,    -- lo que la plataforma dice tener (reconciliación)
  error VARCHAR(500) NULL,
  UNIQUE KEY externo (origen, cuenta_ml_id, tienda_woo_id, externo_id, variacion_id),
  INDEX (producto_id), INDEX (sku_externo)
);

-- Bandeja de entrada: TODO lo que llega de afuera se guarda aquí antes de procesarse.
CREATE TABLE eventos_entrantes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  origen ENUM('ml','woo') NOT NULL,
  cuenta_ml_id INT UNSIGNED NULL, tienda_woo_id INT UNSIGNED NULL,
  tema VARCHAR(40) NOT NULL,                 -- orders_v2, items, shipments / order.created, order.updated…
  recurso VARCHAR(120) NOT NULL,             -- /orders/2000… o el id del pedido Woo
  clave_unica CHAR(64) NOT NULL UNIQUE,      -- sha256(origen|cuenta|tema|recurso|fecha de envío) para no duplicar
  cuerpo MEDIUMTEXT NOT NULL,                -- JSON crudo, para auditoría
  estado ENUM('pendiente','procesando','hecho','error','ignorado') NOT NULL DEFAULT 'pendiente',
  intentos TINYINT UNSIGNED NOT NULL DEFAULT 0,
  siguiente_intento DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  error VARCHAR(500) NULL,
  recibido DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, procesado DATETIME NULL,
  INDEX (estado, siguiente_intento), INDEX (recurso)
);

-- Cola de salida: "hay que avisar el disponible de este producto".
-- UNA fila por producto: si cambia 30 veces en un minuto, se manda una sola vez el valor final.
CREATE TABLE cola_stock (
  producto_id INT UNSIGNED PRIMARY KEY,
  prioridad TINYINT NOT NULL DEFAULT 0,      -- 1 = llegó a 0 disponible: se manda primero
  solicitado DATETIME NOT NULL,
  intentos TINYINT UNSIGNED NOT NULL DEFAULT 0,
  siguiente_intento DATETIME NOT NULL,
  error VARCHAR(500) NULL
);
-- Se llena con INSERT … ON DUPLICATE KEY UPDATE solicitado = NOW(), dentro de la MISMA transacción
-- que el movimiento o el cambio de reservado. Se llena para el producto y, si es pieza de kits,
-- para cada kit que la usa (el disponible del kit cambia).

-- Registro de cada llamada a las APIs externas (para depurar y medir).
CREATE TABLE log_integracion (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  origen ENUM('ml','woo') NOT NULL, cuenta_ml_id INT UNSIGNED NULL, tienda_woo_id INT UNSIGNED NULL,
  metodo VARCHAR(7) NOT NULL, ruta VARCHAR(255) NOT NULL,   -- SIN tokens ni llaves
  http INT NULL, ms INT NULL, error VARCHAR(500) NULL,
  INDEX (creado), INDEX (origen, cuenta_ml_id, creado)
);
-- Se purga a los 30 días con el cron.
```

**Cambios a `ventas` para las integraciones:**
- `vendedor_id` y `surtidor_id` pasan a **NULL permitido**:
  - Una venta automática no tiene vendedor humano. En pantalla muestra "Mercado Libre · cuenta X" o el nombre de la tienda.
  - El surtidor se asigna después con un botón **"Tomar pedido"** o lo asigna un admin. Las ventas manuales siguen exigiendo ambos.
- Columnas nuevas:
  - `tienda_woo_id`.
  - `ml_pack_id BIGINT NULL`.
  - `ml_shipment_id BIGINT NULL`.
  - `logistica VARCHAR(30) NULL`.
  - `fecha_limite_despacho DATETIME NULL`.
  - `estado_externo VARCHAR(40) NULL`.
  - `sin_stock TINYINT(1) NOT NULL DEFAULT 0`: entró sin disponible (sobreventa, ver 7.7).
  - `es_full TINYINT(1) NOT NULL DEFAULT 0`.
  - `UNIQUE (cuenta_ml_id, ml_pack_id)`.
  - `UNIQUE (tienda_woo_id, numero_venta)`.
  - `ml_order_id` deja de ser UNIQUE en `ventas` y pasa a la tabla nueva `venta_ordenes_ml` (venta_id, cuenta_ml_id, ml_order_id, UNIQUE (cuenta_ml_id, ml_order_id)), porque un carrito de ML trae varias órdenes.
- `venta_partidas`: agrega `publicacion_id` (de qué publicación vino) y `precio_unitario`.
- `origen` admite `'manual','api_ml','woo'`.
- `productos`: agrega `colchon_global INT NOT NULL DEFAULT 0` (ver 7.7).

### 7.3 Mercado Libre: conexión de las 11 cuentas (OAuth)

- **Una sola aplicación de ML** (client_id y client_secret en `config.php`) conecta las 11 cuentas. Cada cuenta autoriza la app una vez.
  - Desde el 30/08/2026, ML exige que la aplicación de Mercado Libre esté separada de la de Mercado Pago y que no tenga permisos de Mercado Pago.
  - Verifícalo y anótalo en el LEEME.
- **Conectar**: en Listas → Cuentas de Mercado Libre → botón **Conectar**.
  1. Se arma la URL de autorización de ML (flujo *authorization code*, del lado del servidor) con un `state` aleatorio guardado en la sesión, junto con el id de la cuenta y la fecha. Esto evita el CSRF.
  2. El callback (`?p=ml_callback`):
     - valida el `state`;
     - cambia el `code` por los tokens;
     - consulta `/users/me` para obtener `user_id` y `nickname`;
     - **comprueba que ese `user_id` no esté ya ligado a otra cuenta**;
     - guarda los tokens cifrados;
     - marca la cuenta como `conectada`.
- **Tokens**:
  - El access token dura 6 horas.
  - El refresh token es **de un solo uso**: cada renovación entrega uno nuevo y solo vale el último. Esto obliga a lo siguiente:
    - Renovar **antes** de que expire (a las 5 horas, por ejemplo), con un cron cada 10 minutos que renueva las cuentas cuyo token vence en menos de 60 minutos.
    - **Candado por cuenta**: usar `SELECT … FOR UPDATE` sobre la fila de la cuenta, o `GET_LOCK('ml_token_<id>')`. Así, dos procesos nunca renuevan la misma cuenta al mismo tiempo; si lo hacen, uno gasta el refresh token y la cuenta queda desconectada.
    - Guardar el nuevo access token y el nuevo refresh token **en la misma transacción**. Si se guarda uno sin el otro, se pierde la conexión.
    - Si la renovación falla con `invalid_grant`, la cuenta pasa a `reautorizar`, se manda una alerta por correo al admin y aparece en rojo en Integraciones. Las demás cuentas siguen funcionando.
  - Función única `ml_token(int $cuenta_id): string`, que regresa un token válido y renueva si hace falta. Ningún otro código lee tokens directo.
- **Cliente HTTP único** `ml_api(int $cuenta_id, string $metodo, string $ruta, ?array $cuerpo)`:
  - Usa cURL con un timeout de 15 s.
  - Si recibe 401, renueva el token una vez y reintenta.
  - Si recibe 429 o un error 5xx, aplica espera exponencial con variación aleatoria (1 s, 2 s, 4 s… hasta 5 intentos) y respeta `Retry-After` si viene.
  - Limita a N llamadas por segundo por cuenta (configurable).
  - Escribe cada llamada en `log_integracion` **sin el token**.

### 7.4 Mercado Libre: publicaciones y mapeo con el inventario

- **Importar publicaciones** de cada cuenta (botón y cron diario):
  - Recorre todas las publicaciones del vendedor con `/users/{user_id}/items/search` usando `search_type=scan`, que permite pasar de 1000 resultados.
  - Pide el detalle por lotes con el multiget `/items?ids=…`, solicitando solo los atributos que se necesitan.
  - Guarda en `publicaciones` una fila por publicación sin variaciones y **una por variación** en las que tienen variaciones.
- **SKU**: ML indica que el SKU va en el atributo **`SELLER_SKU`** (también en cada variación), y que `seller_custom_field` es de uso interno y no tiene relación con el SKU. Se lee primero `SELLER_SKU` y, solo si no hay, `seller_custom_field`.
- **Ligar automáticamente**: si el SKU de la publicación coincide con el SKU de un producto, se liga. Si coincide con un código de barras, se **sugiere** pero no se liga solo. Si no coincide nada, la publicación queda en **"Publicaciones sin ligar"**.
- **Pantalla "Publicaciones sin ligar"** (Integraciones → pestaña):
  - Filtros por cuenta y estado.
  - Buscador de producto con escaneo para ligar a mano.
  - Botón para crear el producto a partir de la publicación (con el SKU ya puesto).
  - Acción masiva "ligar por SKU sugerido".
  - Cada ligado queda en la bitácora.
  - **Ninguna cuenta puede encender `sincronizar_stock` mientras tenga publicaciones activas sin ligar.** Se muestra cuántas faltan.
- **Full (fulfillment)**: el stock de las publicaciones en Full vive en las bodegas de Mercado Libre y solo aumenta enviando productos a esos depósitos desde el panel de ML.
  - A esas publicaciones **no se les manda stock** (`sincroniza = 0`, `logistica = 'fulfillment'`).
  - Sus ventas **no pasan por la bodega**: se registran como venta con estado `despachada` directamente, sin apartar ni descontar, marcadas "Full". Así cuentan en los reportes de ventas pero no tocan el stock físico.
  - Sí se manda mercancía a Full: los envíos, el stock en Full y sus alertas están en **7.11**.
  - En el panel, las ventas Full se cuentan en **ventas y piezas vendidas por canal y cuenta**, pero se muestran aparte ("de Full") y **no** en "piezas que salieron de bodega". Por eso las métricas de ventas del panel se calculan desde `venta_partidas` de ventas no canceladas, y las de bodega desde `movimientos`.
- **Cuentas multiorigen**: en cuentas con stock por depósitos (multi-warehouse), ML ignora `available_quantity` en `/items`, o lo rechaza. En esas cuentas el stock se actualiza por User Products, en el depósito del vendedor.
  - Al conectar cada cuenta, detecta qué modo usa y guárdalo en `cuentas_ml.modo_stock`.
  - El conector usa el endpoint que le corresponde.
  - Confirma la detección en la documentación vigente antes de programarla.

### 7.5 Mercado Libre: ventas entrando solas

- **Notificaciones**:
  - En la app de ML se configura **una sola URL**: `https://inventario.xtremechiwas.com/integraciones/ml_notificaciones.php`.
  - Tópicos: **`orders_v2`** (el recomendado por ML, que avisa al crear y modificar ventas confirmadas), **`shipments`**, **`items`** y el de **operaciones de stock de Full** (ver 7.11; confirma su nombre exacto en el panel de la app de ML).
  - **No** se usa `created_orders` junto con `orders_v2`, porque duplica eventos.
  - Cada notificación trae `user_id` (identifica cuál de las 11 cuentas es), `topic` y `resource`.
- **Receptor** (`ml_notificaciones.php`):
  1. Lee el JSON.
  2. Busca la cuenta por `user_id`. Si no existe, responde 200 y la ignora.
  3. Inserta en `eventos_entrantes`. Si la `clave_unica` ya existe, no pasa nada.
  4. Responde **200 de inmediato**. Con PHP-FPM usa `fastcgi_finish_request()` y luego, opcionalmente, procesa ese evento al momento. El cron lo procesa de todos modos si algo falla.
  5. Sin sesión, sin CSRF, sin consultas pesadas. Si algo falla antes de insertar, responde 500 para que ML reintente.
- **Procesador** (`cron/procesar_eventos.php`, cada minuto, con candado global para que no corran dos a la vez):
  - **`orders_v2`**:
    1. `GET /orders/{id}` con el token de la cuenta.
    2. Si la orden tiene `pack_id`, consulta el pack y **agrupa todas sus órdenes en una sola venta** (un pack = un envío = un paquete). Si `pack_id` es null, una orden = una venta.
    3. Según el estado:
       - **Pagada / confirmada** y no existe venta para ese pack u orden: `registrar_venta()` con origen `api_ml`, canal Mercado Libre, la cuenta, `numero_venta` = pack_id o order_id, las partidas ligadas por publicación → producto (por `item.id` + `variation_id` en `publicaciones`; si no hay liga, por `seller_sku`), el precio unitario y `fecha_venta` = fecha de la orden convertida de UTC a America/Chihuahua.
       - Si algún renglón no se puede ligar: la venta se crea igual con `requiere_revision = 1` y el renglón con `producto_id = NULL` + `sku_externo`. Se alerta. **Nunca se pierde una venta.**
       - Si la venta es Full: ver 7.4.
       - **Cancelada en ML**: se llama `cancelar_venta()` con el motivo "Cancelada en Mercado Libre".
         - Si estaba `pendiente_surtir`, se libera lo apartado.
         - Si ya estaba `surtida` o `empacada`, se regresa el stock con devolución `por_cancelacion` **y** se crea una alerta urgente: **"Venta cancelada en ML pero ya se armó: detener el paquete"**.
         - Si ya estaba `despachada`, no se cancela; se alerta para gestionar la devolución.
       - **Cambios menores** (estado de pago o notas): se actualiza `estado_externo`.
  - **`shipments`**:
    - Guarda `ml_shipment_id`, `logistica` y la **fecha límite de despacho** (para ordenar la lista de Salidas por urgencia).
    - Si ML marca el envío como enviado (`shipped`):
      - Si la venta estaba `empacada`, pasa a `despachada` sola.
      - Si estaba en `pendiente_surtir` o en `surtida`, se crea una alerta: **"ML dice que salió, pero en bodega no se completó el proceso"**. Esto detecta paquetes que salieron sin escanear.
  - **`items`**: se vuelve a leer la publicación (estado, SKU, variaciones, logística) y se actualiza `publicaciones`. Si cambió el SKU, se revisa la liga. Si ML pausó la publicación, se refleja.
  - Errores:
    - Reintentos con espera creciente: 1 min, 5 min, 15 min, 1 h y 6 h.
    - Después de 6 intentos, el evento queda en `error` y aparece en Integraciones con el botón **Reintentar**.
- **Reconciliación de órdenes** (cron cada 15 minutos por cuenta):
  - Busca las órdenes de las últimas 48 horas del vendedor con el recurso de búsqueda de órdenes de ML (confírmalo en la documentación).
  - Crea un evento por cada orden que no tenga venta.
  - Así, una notificación perdida no se convierte en una venta perdida.

### 7.6 WooCommerce: 1 a 3 tiendas

- **Alta de tienda** (Integraciones → Tiendas):
  - Datos: nombre, URL, consumer key y consumer secret de la API REST de Woo (permisos de lectura y escritura) y el secreto del webhook. Todo se guarda cifrado.
  - Botón **Probar conexión**: hace un GET a `/wp-json/wc/v3/system_status` o a productos, y muestra el resultado.
  - Cada tienda crea su propio **canal de venta** ("Página: nombre"), para que los reportes las separen.
- **Webhooks**: en cada tienda Woo se crean `order.created`, `order.updated` y `order.deleted`, todos apuntando a `https://inventario.xtremechiwas.com/integraciones/woo_webhook.php?tienda=<id>`. El id de la tienda en la URL **no es secreto**: la seguridad la da la firma.
- **Receptor** (`woo_webhook.php`):
  1. Lee el **cuerpo crudo** (`php://input`).
  2. Calcula `base64_encode(hash_hmac('sha256', $crudo, $secreto, true))` y lo compara con el encabezado `X-WC-Webhook-Signature` usando `hash_equals()`. Woo firma con HMAC-SHA256 del cuerpo crudo codificado en base64, **no en hexadecimal**.
  3. Si la firma no coincide, responde 401 y lo registra en la bitácora. El "ping" que manda Woo al activar el webhook no viene firmado: responde 200 sin procesarlo.
  4. Inserta en `eventos_entrantes` (`clave_unica` incluye `X-WC-Webhook-Delivery-ID`) y responde 200.
- **Procesar pedido Woo**:
  - Por seguridad, vuelve a leer el pedido con `GET /wp-json/wc/v3/orders/{id}`.
  - Según el estado:
    - Estado dentro de `estados_que_crean_venta` (por defecto `processing`, es decir, pagado; configurable para aceptar `on-hold` en pagos por transferencia): `registrar_venta()` con canal de la tienda, `numero_venta` = número del pedido, partidas por SKU (`line_items[].sku`; si viene una variación, se usa el SKU de la variación), precio y fecha convertida a la zona local.
    - `cancelled`, `refunded` o `failed`: `cancelar_venta()` con las mismas reglas de 7.5.
    - Un pedido ya registrado que vuelve a llegar con otro estado: solo se actualiza `estado_externo`.
- **Stock en Woo**:
  - Cada producto o variación de Woo con SKU se liga en `publicaciones` (importación con `GET /products` y `/products/{id}/variations`, paginada).
  - En Woo, "Gestionar inventario" debe estar activo en esos productos.
  - Para mandar el stock, usa el endpoint **batch** (`POST /products/batch` y `/products/{id}/variations/batch`) para actualizar muchos `stock_quantity` en una sola llamada.
- **Woo también descuenta su propio stock** cuando entra un pedido. No pasa nada: el valor que mandamos después lo sobrescribe con el disponible real, que ya incluye ese apartado.

### 7.7 Envío del disponible a las 14 vías (11 cuentas + hasta 3 tiendas)

- **Cálculo** (una sola función `disponible_para(publicacion)`):
  - Producto normal: `max(0, stock − reservado − colchon_publicacion − colchon_global_producto)`, con el `tope` de la publicación si existe.
  - **Kit**: `min(floor(disponible_pieza / cantidad_pieza))` entre todas sus piezas.
  - Producto inactivo, publicación pausada a mano o `sincroniza = 0`: no se manda.
- **Riesgo de sobreventa**:
  - El mismo stock se muestra en 11 cuentas y 3 tiendas a la vez. Si quedan 2 piezas y entran 3 ventas en el mismo minuto en cuentas distintas, alguna se sobrevende.
  - Para controlarlo:
    1. Un `colchon_global` por producto (por defecto 0, configurable). Por ejemplo, con 1 pieza de colchón, la última pieza no se publica.
    2. Un `colchon` y un `tope` por publicación.
    3. Cuando un producto llega a 0 disponible, su envío **se adelanta en la cola** (prioridad alta).
    4. Si de todos modos se sobrevende (una venta entra sin disponible), la venta **se registra igual** marcada **"Sin stock"**, y se crea una alerta urgente para resolverla (conseguir la pieza o cancelar con el comprador). Nunca se rechaza una venta que ya ocurrió.
- **Trabajador de stock** (`cron/sincronizar_stock.php`, cada minuto; además, el procesador de eventos lo dispara al terminar):
  1. Toma hasta N productos de `cola_stock` con `siguiente_intento <= NOW()`, primero los de prioridad alta.
  2. Para cada producto calcula el disponible de **cada** publicación ligada.
  3. **Si el valor es igual a `ultimo_enviado`, no llama** a la API. Esto reduce muchísimo el número de llamadas.
  4. Agrupa por destino:
     - Woo: un batch por tienda.
     - ML: una llamada por publicación; si la publicación tiene varias variaciones, se mandan juntas en una sola llamada.
  5. Si funcionó, actualiza `ultimo_enviado` y `ultimo_envio` y borra la fila de la cola. Si falló, aumenta `intentos`, programa `siguiente_intento` con espera creciente y guarda el error en la publicación.
  6. Pausa por cuenta para no rebasar los límites de llamadas.
- **Mandar 0** en ML pausa la publicación por falta de stock, y mandar más de 0 la reactiva. Ese es el comportamiento que queremos: no se tiene que pausar a mano.
- **Interruptor por cuenta y por tienda** (`sincronizar_stock`): empieza **apagado**. Se enciende cuenta por cuenta cuando su mapeo está revisado. Un admin puede **pausar** una cuenta (por ejemplo, durante un conteo) sin perder la cola. Al reanudar, se reencola todo lo de esa cuenta.
- **Reconciliación de stock** (cron cada noche y botón manual por cuenta):
  - Lee el stock publicado de cada publicación ligada (multiget de ML; Woo paginado).
  - Si difiere de `disponible_para()`, reencola el producto y lo anota en el reporte **"Diferencias de stock publicado"**. Si una misma publicación difiere 3 noches seguidas, se alerta, porque probablemente algo la cambia a mano en ML.

### 7.8 Pantalla "Integraciones" (`?p=integraciones`, solo admin)

- **Tarjeta por cuenta de ML y por tienda** con:
  - Estado (conectada, reautorizar o pausada).
  - Vencimiento del token.
  - Última notificación recibida (alerta si hay más de 2 horas sin notificaciones en horario de ventas).
  - Ventas importadas hoy.
  - Publicaciones ligadas, sin ligar y en Full.
  - Envíos de stock pendientes y con error.
  - Último error.
  - Botones: Conectar/Reconectar, Importar publicaciones, Reconciliar ahora, Pausar/Reanudar sincronización.
- **Pestañas**:
  - **Publicaciones sin ligar**.
  - **Eventos con error**, con el JSON crudo y el botón Reintentar.
  - **Diferencias de stock**.
  - **Ventas que requieren revisión**.
  - **Log de llamadas**, con filtros.
- En el **panel principal**: "Ventas por canal" desglosa por **cuenta de ML** y por tienda. Agrega un filtro de cuenta, el tiempo promedio entre la venta y el surtido, y las ventas por vencer su fecha límite de despacho.
- **Salidas**: ordena "Pendientes de surtir" por **fecha límite de despacho** (las más urgentes arriba) y muestra la cuenta de ML y el número de pack de cada venta.

### 7.9 API interna para otros sistemas

Además de los conectores, deja una API JSON (`api.php`) con llaves de integración (tabla `llaves_api`: nombre, hash de la llave, permisos, activa, último uso; la llave se muestra una sola vez y se manda en `Authorization: Bearer`, nunca en la URL). Sirve para conectar sistemas futuros sin tocar las reglas de negocio:

| Método | Ruta | Acción |
|---|---|---|
| GET | /productos, /productos/buscar?codigo=, /productos/por-resurtir, /productos/{id}/movimientos, /productos/{id}/disponible | Consultas |
| POST, PATCH | /productos, /productos/{id}, /productos/{id}/codigos | Alta y edición |
| GET, POST | /movimientos | Historial; entrada, devolución, dañado o corrección |
| GET, POST, PATCH | /ventas, /ventas/{id} | Registrar (idempotente por canal + número), listar, editar pendiente |
| POST | /ventas/{id}/escaneos, /surtir, /empacar, /despachar, /cancelar | Ciclo de la venta |
| GET | /panel, /bitacora, /integraciones/estado | Reportes y salud |

Formato de error: `{"error":{"codigo":"…","mensaje":"…"}}`. Códigos HTTP: 400, 403, 404, 409 (duplicado o estado inválido) y 422 (regla de negocio). Límite de 60 peticiones por minuto por llave. Toda escritura queda en la bitácora con el nombre de la integración.

### 7.10 Hostinger: lo que hay que confirmar

- Los cron de hPanel: `procesar_eventos` y `sincronizar_stock` cada minuto, `renovar_tokens_ml` cada 10 minutos, `reconciliar_ordenes` cada 15 minutos, `reconciliar_stock` y `purgar_logs` cada noche.
  - **Confirmado (5 dic 2026): el hPanel de Xtreme Chiwas sí permite programar tareas cada minuto.** Aun así, el receptor procesa en cuanto recibe (después de `fastcgi_finish_request()`), para que las ventas entren en segundos, y el cron funciona como respaldo y como trabajador de la cola.
  - Los cron de Hostinger corren en **horario UTC**. Las tareas nocturnas se programan con +6 horas respecto a Chihuahua (2:00 a.m. local = 8:00 UTC). Dentro de PHP, todo usa `America/Chihuahua`, como ya está en `config.php`.
  - En el LEEME, deja la lista de cron lista para copiar: tipo PHP, ruta desde la carpeta principal (por ejemplo `domains/inventario.xtremechiwas.com/public_html/cron/procesar_eventos.php`) y horario. Escalónalos para que no arranquen todos en el mismo segundo; por ejemplo, el de stock con `sleep(20)` al inicio.
  - Cada cron escribe una línea de "latido" en `ajustes_app` (`cron_<nombre>_ultimo`). La pantalla Integraciones muestra en rojo cualquier cron que lleve más de 5 minutos sin correr.
- Cada script de cron:
  - se niega a correr desde la web, salvo con la `cron_llave` que ya existe;
  - toma un candado (`GET_LOCK`) para no encimarse con otra ejecución;
  - termina antes de 50 segundos para no traslaparse con la siguiente.
- Extensiones de PHP necesarias: `curl`, `sodium`, `pdo_mysql` y `mbstring`. Verifícalas en el arranque y muestra un error claro si falta alguna.
- La URL de notificaciones debe ser **https** y pública. ML puede mandar notificaciones desde varias IP; no filtres por IP salvo que la documentación vigente lo recomiende.

### 7.11 Mercado Libre Full: envíos, stock en las bodegas de ML y alertas

Sí se manda mercancía a Full. Por eso el inventario lleva **tres bolsas separadas** de cada producto, y nunca se mezclan:

| Bolsa | Qué es | Quién manda el número |
|---|---|---|
| **Bodega** | Lo que está físicamente con nosotros (`productos.stock`, el de siempre). | Nuestros movimientos. |
| **En tránsito a Full** | Lo que ya salió de la bodega rumbo a un centro de ML y todavía no se recibe allá. | Nuestros envíos a Full menos lo que ML confirma recibido. |
| **En Full** | Lo que ML tiene en sus centros, por cuenta. | **Mercado Libre** (solo se lee; nunca se escribe). |

Qué permite la API de ML (confírmalo en la documentación vigente antes de programar):
- En Full, las mercancías están en los centros de ML y toda la logística la hace ML.
- El envío a los centros se arma desde el Seller Center. Por API, ML documenta que **solo se consultan el stock de Full y sus operaciones**.
- Hay una API pública de *inbounds* (Inbound FBM) que ML documenta para crear envíos por programa. **Verifica si está disponible para México** antes de usarla. Si no lo está, el envío se crea en el Seller Center y en la app solo se registra su número.
- Cada publicación en Full tiene un `inventory_id`, que se obtiene del recurso `/items`.
- El stock en Full se consulta en `/inventories/{inventory_id}/stock/fulfillment` y trae el total, lo disponible para venta y lo no disponible, con su detalle (por ejemplo, dañado).
- Las operaciones de stock se consultan en `/stock/fulfillment/operations/search`, con filtro por tipo; por ejemplo, `INBOUND_RECEPTION` para las recepciones.
- Hay un tópico de notificaciones para las operaciones de stock de Full.

**Tablas** (en la migración `003` o en una `004_full.sql`):

```sql
ALTER TABLE movimientos MODIFY tipo ENUM('entrada','salida','devolucion','ajuste','danado','envio_full','retorno_full') NOT NULL;
ALTER TABLE movimientos ADD COLUMN envio_full_id BIGINT UNSIGNED NULL, ADD INDEX (envio_full_id);

CREATE TABLE envios_full (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  folio VARCHAR(20) NOT NULL UNIQUE,              -- F-00001 (usa la tabla folios, clave 'full')
  cuenta_ml_id INT UNSIGNED NOT NULL,             -- a qué cuenta va (cada cuenta tiene su propio stock en Full)
  inbound_ml VARCHAR(40) NULL,                    -- número del envío en ML (Seller Center o API)
  fecha_cita DATETIME NULL,                       -- cita de entrega en el centro de ML
  estado ENUM('borrador','preparando','enviado','recibido_parcial','recibido','con_diferencias','cancelado') NOT NULL DEFAULT 'borrador',
  nota VARCHAR(255) NULL,
  creado_por INT UNSIGNED NOT NULL, creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  enviado_por INT UNSIGNED NULL, enviado DATETIME NULL,
  cerrado DATETIME NULL,
  INDEX (cuenta_ml_id, estado)
);

CREATE TABLE envio_full_partidas (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  envio_full_id BIGINT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NOT NULL,
  publicacion_id BIGINT UNSIGNED NOT NULL,        -- la publicación Full de esa cuenta (trae inventory_id)
  cantidad INT NOT NULL,                          -- planeada
  escaneadas INT NOT NULL DEFAULT 0,              -- validación al empacar (regla de oro 4)
  recibidas_ml INT NOT NULL DEFAULT 0,            -- lo que ML confirma recibido
  no_disponibles_ml INT NOT NULL DEFAULT 0,       -- recibido pero marcado no disponible (dañado, sin etiqueta…)
  UNIQUE KEY (envio_full_id, producto_id)
);

-- Lo que ML dice tener en Full, por publicación (una fila por inventory_id).
CREATE TABLE stock_full (
  publicacion_id BIGINT UNSIGNED PRIMARY KEY,
  cuenta_ml_id INT UNSIGNED NOT NULL,
  producto_id INT UNSIGNED NULL,
  inventory_id VARCHAR(30) NOT NULL,
  disponible INT NOT NULL DEFAULT 0,
  no_disponible INT NOT NULL DEFAULT 0,
  detalle_no_disponible JSON NULL,                -- motivos que manda ML (dañado, etc.)
  minimo_full INT NULL,                           -- aviso de mínimo propio de esa publicación Full
  actualizado DATETIME NOT NULL,
  INDEX (producto_id), INDEX (cuenta_ml_id)
);
```

- `publicaciones` agrega `inventory_id VARCHAR(30) NULL`.
- `ajustes_app` agrega `dias_reabasto_full` (por defecto 10: cuánto tarda en llegar un envío y quedar disponible en Full) y `dias_objetivo_full` (por defecto 30: para cuántos días de venta se arma un envío).
- `verificar_existencias.php` sigue igual: solo revisa la **bodega**. Full nunca suma ni resta en `productos.stock`, salvo por los movimientos `envio_full` y `retorno_full`.

**Pantalla "Envíos a Full"** (`?p=full`; menú propio debajo de Salidas; permisos nuevos `full_preparar` (admin y bodega) y `full_planear` (admin y compras)):

1. **Nuevo envío**: se elige la cuenta de ML, se agregan productos con el buscador con escaneo (solo productos que tengan publicación Full ligada en esa cuenta) o con **"Armar sugerido"** (ver alertas abajo), y se capturan la cantidad, el número de envío de ML y la fecha de cita.
   - Al guardar como `preparando`, **se aparta** la cantidad en `productos.reservado`, igual que una venta. Así no se vende en las otras 10 cuentas ni en las tiendas lo que ya va para Full, y el disponible publicado baja en segundos.
2. **Preparar**: es la misma validación en puerta que una venta.
   - Se escanea pieza por pieza con el avance "escaneadas / planeadas". Un producto que no va en el envío suena error y no suma.
   - Al terminar, **"Confirmar salida a Full"**, en una sola transacción:
     - crea un movimiento `envio_full` (−N) por producto, con `envio_full_id` y la cuenta;
     - libera lo apartado;
     - pasa el envío a `enviado`.
   - Desde ese momento esas piezas cuentan como **en tránsito**.
3. **Recepción en ML**: la app lo actualiza sola.
   - Con la notificación de operaciones de stock de Full, y con un cron cada hora de respaldo, lee las operaciones de recepción de cada `inventory_id` que tenga envíos en tránsito y llena `recibidas_ml` y `no_disponibles_ml`.
   - El envío pasa a `recibido_parcial` o `recibido`.
   - Si después de `dias_reabasto_full` + 5 días lo recibido no cuadra con lo enviado, pasa a **`con_diferencias`** y se crea una alerta: "Envío F-00012 a cuenta X: se mandaron 50, ML recibió 46". Un admin lo cierra a mano con un motivo; las piezas faltantes quedan registradas en la bitácora como pérdida en tránsito.
   - Si se puede ligar la recepción con un envío, por número de inbound, úsalo. Si no, asigna las recepciones a los envíos en tránsito de esa cuenta y ese producto, del más viejo al más nuevo.
4. **Retiro de Full**: cuando ML regresa mercancía a la bodega, se registra con **"Retorno de Full"**. Es una entrada por escaneo que crea un movimiento `retorno_full` (+N) ligado a la cuenta, con motivo: retiro solicitado, devolución de ML o producto no apto.
5. **Cancelar envío**: solo antes de `enviado`. Libera lo apartado.

**Stock en Full: lectura y alertas**

- `cron/stock_full.php` (cada hora, y también al llegar la notificación de stock de Full) actualiza `stock_full` desde ML para todas las publicaciones Full de las 11 cuentas.
- **Ritmo de venta en Full** por publicación: se calcula con las ventas `es_full = 1` de esa cuenta y ese producto en los últimos 7 y 30 días, igual que `ritmo_venta()`. Reutiliza esa función con un filtro de origen.
- **Días de cobertura en Full** = `disponible_en_full / ritmo_diario` (se usa el ritmo mayor entre 7 y 30 días, como ya hace la app).
- **Reglas de alerta nuevas** (se agregan a `reglas_alerta.tipo`; son configurables y llegan por correo o WhatsApp como las demás):
  - `full_cobertura_baja`: los días de cobertura son menores a `dias_reabasto_full` + 3. **"A Audífonos Sony en cuenta X le quedan 6 días en Full; un envío tarda 10."**
  - `full_minimo`: `disponible_en_full <= minimo_full`, si la publicación tiene mínimo propio.
  - `full_agotado`: disponible en Full = 0 con ventas en los últimos 30 días ("se está perdiendo venta").
  - `full_no_disponible`: aparecen piezas no disponibles en Full (dañadas, por ejemplo) que antes no estaban.
  - `full_diferencia_recepcion`: ver el punto 3.
  - `full_sin_stock_bodega`: Full necesita resurtir, pero la bodega no tiene disponible suficiente. Esta alerta encadena con Por resurtir y con la orden de compra.
- **"Armar sugerido"**: por cuenta, propone para cada publicación Full con alerta la cantidad = `ritmo_diario × dias_objetivo_full − (disponible_en_full + en_transito)`, redondeada hacia arriba y con tope en el **disponible de bodega**. Si a varias cuentas les falta el mismo producto y no alcanza, reparte proporcional a su ritmo y lo avisa.

**Dónde se ve**
- **Productos** y el kardex de cada producto muestran: Bodega · Apartado · Disponible · En tránsito a Full · En Full (suma de las 11 cuentas, con desglose por cuenta). El **total de la empresa** es bodega + tránsito + Full.
- **Por resurtir** agrega la pestaña **"Full"**, con las publicaciones que tienen alerta, ordenadas por días de cobertura, y el botón "Armar envío a Full".
- **Panel**:
  - tarjeta "En Full" (piezas y valor si hay costo);
  - tarjeta "En tránsito";
  - "Publicaciones Full por agotarse";
  - ventas Full separadas por cuenta.
- **Historial**: el filtro Movimiento agrega "Envío a Full" y "Retorno de Full", y la columna Venta muestra el folio F-000XX.
- **Integraciones**: la tarjeta de cada cuenta muestra publicaciones Full, piezas en Full, en tránsito y envíos con diferencias.


## 8. Pruebas y calidad

- Monta un entorno local con `php -S localhost:8000` y MySQL o MariaDB (puede ser Docker), con `config.php` local en `depurar => true`. Escribe los pasos en `LEEME.md`.
- Crea `herramientas/datos_prueba.php` (solo se ejecuta desde la línea de comandos; si se llama por web, se niega). Debe generar: 4 trabajadores, los 3 canales, 2 cuentas ML, 2 cuentas de pago, 200 productos con códigos y ubicaciones, 1,000 movimientos y 50 ventas en todos los estados.
- Pruebas mínimas en `tests/` (scripts PHP sin dependencias que regresen código de salida distinto de 0 si fallan):
  1. Registrar una venta reserva el stock y genera un folio consecutivo sin huecos, aunque haya 2 ventas al mismo tiempo.
  2. Escanear un producto que no va en la venta no suma y queda en `chequeos`.
  3. Confirmar la salida descuenta el stock exacto (y por pieza en un kit) y libera lo reservado.
  4. Cancelar una venta surtida regresa el stock con movimientos de devolución.
  5. Una devolución en mal estado deja el disponible sin cambio y crea los dos movimientos.
  6. Un `id_cliente` repetido no duplica movimientos.
  7. Una sesión cerrada desde Seguridad deja de funcionar en la siguiente petición.
  8. Un rol sin permiso recibe 403 en cada endpoint nuevo, probado directo por URL y no solo escondiendo el botón.
  9. Las métricas del dashboard cuadran con el historial del mismo periodo, y las ventas canceladas y las devoluciones por cancelación no se cuentan.
  10. Una salida o un dañado que dejaría la existencia en negativo se rechaza y no deja rastro parcial.
  11. Una venta despachada no se puede cancelar, ni por pantalla ni por API.
  12. El mismo pedido de la página enviado dos veces regresa la misma venta (200) y no crea otra.
  13. `verificar_existencias.php` da 0 diferencias después de correr todos los datos de prueba.
  14. Aprobar un conteo físico crea exactamente las correcciones de las diferencias.
- **Pruebas de integración con el simulador** (nunca contra cuentas reales):
  15. La misma notificación de ML recibida 5 veces crea una sola venta.
  16. Un pack con 3 órdenes crea una sola venta con todas sus partidas.
  17. Una orden cancelada en ML antes de surtir libera lo apartado; cancelada después de surtir regresa el stock y crea la alerta urgente.
  18. Una orden con un SKU sin ligar crea la venta con `requiere_revision` y no se pierde.
  19. Dos procesos que intentan renovar el token de la misma cuenta al mismo tiempo: solo uno renueva y el otro usa el token nuevo. La cuenta sigue conectada.
  20. Un 429 de ML provoca reintento con espera, sin perder el envío.
  21. 30 movimientos del mismo producto en un minuto producen **un solo** envío de stock por publicación, con el valor final correcto.
  22. Un kit publicado se actualiza cuando se mueve cualquiera de sus piezas.
  23. Un webhook de Woo con firma inválida se rechaza (401) y no crea nada.
  24. Una publicación en Full nunca recibe envío de stock y su venta no toca la bodega.
  25. Si la reconciliación encuentra una orden sin venta, la crea; si encuentra stock publicado distinto, lo corrige.
  26. Un envío a Full en `preparando` aparta las piezas y baja el disponible publicado en las otras cuentas y en las tiendas. Al confirmar la salida, descuenta la bodega una sola vez y las piezas pasan a "en tránsito".
  27. Una recepción de ML menor a lo enviado deja el envío `con_diferencias` y crea la alerta, después del plazo.
  28. Una publicación Full con 5 días de cobertura y 10 días de reabasto dispara `full_cobertura_baja`. "Armar sugerido" propone la cantidad correcta y nunca más que el disponible de bodega.
  29. Prueba de carga: 500 ventas repartidas en 11 cuentas y 3 tiendas en 10 minutos simulados, con existencias limitadas. Al final, `verificar_existencias.php` da 0 diferencias, el disponible publicado en todas las vías es igual al calculado, no hay ventas duplicadas y todas las sobreventas quedaron marcadas "Sin stock".
- Todas las pantallas deben funcionar en un celular, porque la bodega trabaja con el teléfono y el lector.

---

## 9. Orden de trabajo (detente al final de cada etapa)

| Etapa | Entregable |
|---|---|
| 0 | Leer el repo y escribir el resumen. Crear componentes reutilizables: paginación, buscador con escaneo, filtros y tabla de movimientos. Montar el entorno local. |
| 1 | Migración de catálogos, ubicaciones y campos nuevos de producto. Pantalla Productos con alta y edición nuevas. Pantalla Listas con marcas, colores, tipos y ubicaciones. |
| 2 | Pantallas Entradas, Devoluciones y Dañados, con tipo `danado`, `motivo` e `id_cliente`. |
| 3 | Trabajadores, canales, cuentas ML y cuentas de pago en Listas. Ventas: registrar, reservar, folios. |
| 4 | Validación en puerta, confirmación de salida, empacar, despachar, cancelar, nota de venta. |
| 5 | Por resurtir e Historial ampliados, contadores del menú y exportaciones CSV. |
| 6 | Dashboard completo con periodos y comparaciones. |
| 7 | Seguridad (sesiones y bitácora en todas las acciones), Cuentas ampliadas y Configuración. |
| 8 | Conteo físico por anaquel, proveedores y orden de compra, costo/precio y métricas en dinero, exportaciones a Excel (CSV) y aviso por WhatsApp (solo el adaptador). |
| 9 | Base de integraciones: migración `003`, cifrado, bandeja de entrada, cola de stock, `disponible_para()`, simuladores y pantalla Integraciones (sin conectar nada real). |
| 10 | Mercado Libre: OAuth de las 11 cuentas, renovación de tokens, importación y mapeo de publicaciones, pantalla "Publicaciones sin ligar". **Prueba primero con una sola cuenta** y con la sincronización de stock apagada. |
| 11 | Mercado Libre: notificaciones, orden/pack → venta, cancelaciones, envíos, Full y reconciliación de órdenes. Una semana en **modo sombra**: las ventas entran y se comparan contra lo que la bodega hace a mano, pero todavía no se manda stock. |
| 12 | Mercado Libre: envío del disponible, colchones, reconciliación de stock. Se enciende **cuenta por cuenta**, empezando por la de menos ventas. |
| 12b | **Full**: envíos a Full con escaneo, en tránsito, lectura del stock en Full, recepción y diferencias, retorno de Full, alertas de cobertura y "Armar sugerido" (7.11). |
| 13 | WooCommerce: tiendas, webhooks con firma, pedidos → ventas, stock por batch. Primero una tienda y luego las demás. |
| 14 | API `api.php` con llaves, pruebas completas (incluida la de carga), `verificar_existencias.php`, rendimiento y `LEEME.md` con: cómo crear la app en ML, cómo conectar cada cuenta, cómo crear los webhooks en Woo, los cron de Hostinger y la migración paso a paso. |

En cada etapa entrega: lista de archivos, la migración SQL, cómo probarlo paso a paso y los riesgos o pendientes. Al final de todo, entrega un resumen con la matriz de permisos final y las decisiones que tomaste y por qué.
