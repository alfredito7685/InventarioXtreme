# Instrucciones para el asistente de VS Code — Devoluciones ML, evidencias por Telegram y Líneas/Marcas

Proyecto: InventarioXtreme (PHP 8.0 en Hostinger, MariaDB). Rama: `fase-2-ventas-y-bodega`.
Trabaja en tres bloques, en este orden, con **un commit por bloque** y todas las pruebas en verde
(`INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php`) antes de pasar al siguiente.

## Reglas generales (aplican a los tres bloques)

- Compatible con **PHP 8.0**: nada de `readonly`, `never`, `enum`, `new` en inicializadores ni `foo(...)`.
- Cambios de base en **una sola migración nueva `sql/migraciones/011_devoluciones_telegram_lineas.sql`**,
  idempotente (se puede correr dos veces), con el mismo estilo de la 009/010 (`information_schema` +
  `PREPARE`, sin `DELIMITER`). Actualiza también `sql/schema.sql` para que una base nueva quede igual.
- **No toques `config.php`**. Lo nuevo va en `config.example.php` con valor vacío y la app debe funcionar
  igual si falta la clave (usar `config('clave', '')`).
- Todo lo que dependa de un token o API que aún no existe **debe quedar listo pero apagado**: si falta el
  token, se ocultan los botones y se muestra "Sin configurar" en Ajustes. Nada debe romper ni llamar a la API.
- Cada llamada a Mercado Libre pasa por `ml_api()`; cada llamada a Telegram por `telegram_api()`.
- Los textos de la app en español y en el estilo actual (MAYÚSCULAS donde la 007 ya lo aplica).
- Donde la documentación no muestre la forma exacta de una respuesta, léela con tolerancia y deja un
  comentario `CONFIRMAR` (como ya se hace en el código).
- Agrega pruebas en `tests/` para cada bloque, con las APIs simuladas (sin red).
- Actualiza `LEEME.md` con lo nuevo (pasos de configuración incluidos).

---

## Bloque 1 — Corregir la revisión de devoluciones de Mercado Libre

**Problema actual** (`app/integraciones/ml_posventa.php`, función `revisar_devolucion_ml`): manda
`POST /post-purchase/v1/returns/{return_id}/return-review` con el cuerpo `[{status, reason_id, message}]`
y usa una lista de motivos propia (`MOTIVOS_FALLA_DEVOLUCION`). Las fotos se guardan en el servidor pero
**nunca se mandan a Mercado Libre**. Eso no coincide con la documentación vigente y fallaría con una cuenta real.

**Cómo debe quedar, según la guía "Devoluciones" de developers.mercadolibre.com.mx:**

1. **Leer la devolución**: `GET /post-purchase/v2/claims/{claim_id}/returns`. El `id` de la respuesta es el
   `return_id`. Guardar también `status`, `subtype` (`return_total`, `return_partial`, `low_cost`),
   `status_money`, `shipments[].status` y `related_entities`. Si `related_entities` contiene `"reviews"`,
   leer `GET /post-purchase/v1/returns/{return_id}/reviews` y mostrar el resultado del triage
   (`product_condition`, `benefited`, `seller_status`) en la ficha de la devolución.
2. **¿Se puede revisar?** `GET /post-purchase/v1/claims/{claim_id}` → en `players`, el de `"type": "seller"`
   debe traer en sus acciones disponibles `return_review_ok` y/o `return_review_fail`. Si no están, la
   ficha muestra "Mercado Libre no permite revisar esta devolución todavía" y deshabilita el envío
   (el registro interno de reingreso/merma sí se puede hacer).
3. **Revisión OK** (el producto llegó bien): `POST /post-purchase/v1/returns/{return_id}/return-review`
   con **cuerpo vacío**. CONFIRMAR si ML espera sin cuerpo o `{}`; probar primero sin cuerpo.
4. **Revisión con falla**:
   - Motivos: **ya no usar la lista propia**. Pedirlos a ML:
     `GET /post-purchase/v1/returns/reasons?flow=seller_return_failed&claim_id={claim_id}`
     (CONFIRMAR la ruta exacta; el único `flow` válido es `seller_return_failed`). Cada motivo trae `id`
     (es lo que se manda), `name` (código tipo `SRF2`), `detail` (texto para mostrar), `position` (orden)
     y `apply` (`package` = toda la devolución, `order` = una orden del carrito). Guardar en caché por
     reclamo (tabla nueva `devoluciones_ml_motivos` o JSON en `devoluciones_ml`) y mostrarlos ordenados
     por `position` con su `detail`.
   - Fotos: **cada foto** se sube antes con `POST` (form-data, campo `file`) a
     `/post-purchase/v1/claims/{claim_id}/returns/attachments` (CONFIRMAR el prefijo exacto). La respuesta
     trae `file_name`; ese nombre es lo que va en `attachments`. Usar las fotos que el usuario sube en la
     ficha **y/o** las evidencias de Telegram del Bloque 2 ligadas a esa devolución.
   - Cuerpo:
     ```json
     { "reason": "<id del motivo>", "message": "<texto del vendedor>", "attachments": ["<file_name>", "…"] }
     ```
     `attachments` es **obligatorio para los motivos SRF2 y SRF4** (validar antes de mandar y pedir
     fotos en la pantalla). En **carritos** con varias órdenes, si el motivo es de `apply: order`, se manda
     una revisión por orden con `"order_id": <id>`; si es de `apply: package`, una sola sin `order_id`.
5. **Separar dos decisiones** que hoy están mezcladas:
   - La **revisión ante ML** (OK / con falla + motivo de ML), que decide el dinero y la reputación.
   - La **decisión de inventario** de la bodega (reingreso al stock o merma), que sigue igual que hoy
     (movimientos `devolucion` / `danado`). Sugerencia por defecto: OK → reingreso, falla → merma, pero
     editable.
6. Guardar en `devoluciones_ml`: `motivo_ml_id`, `motivo_ml_nombre`, `attachments_ml` (JSON con los
   `file_name`), `revisado_ml` (fecha) y `error_ml`. Si ML responde error, mostrarlo en la ficha con botón
   **Reintentar envío a ML**, sin repetir los movimientos de inventario.
7. Pruebas: revisión OK sin cuerpo; falla con motivo que exige fotos sin fotos → error claro; falla con
   fotos → sube adjuntos y manda `attachments`; carrito con `apply: order` → una llamada por orden;
   reintento no duplica movimientos.

---

## Bloque 2 — Evidencias por Telegram (listo para cuando exista el bot)

**Objetivo:** cada paquete lleva 6 fotos: 3 de quien **baja** el pedido (foto de la publicación, de la
descripción y de los productos) y 3 de quien **empaca** (mismas 3). Llegan por el bot de Telegram,
quedan ligadas a la venta y sirven como prueba en reclamos y devoluciones. Volumen esperado: unas 400
ventas y 2,400 fotos al día.

**Decisión de almacenamiento (importante):** **no descargar todas las fotos al servidor.** Telegram las
guarda; la app guarda solo el `file_id`. La foto se descarga **solo cuando alguien la abre**, y se
guarda una copia local solo para ventas con reclamo o devolución, para mandarla a ML.

### 2.1 Configuración

- `config.example.php`: `'telegram_bot_token' => ''` (ya existe) y nueva `'telegram_webhook_secret' => ''`.
- Ajustes → Telegram: muestra el estado del bot (`getMe`, `getWebhookInfo`) y dos botones:
  **Conectar webhook** (`setWebhook` con `url = <url de la app>/integraciones/telegram_webhook.php`,
  `secret_token = telegram_webhook_secret`, `allowed_updates = ["message","callback_query"]`) y
  **Desconectar**. Si falta el token: "Bot sin configurar" y pasos para crearlo con @BotFather.

### 2.2 Receptor del webhook

- Nuevo `integraciones/telegram_webhook.php`, igual de rápido que `ml_notificaciones.php`: valida el
  encabezado `X-Telegram-Bot-Api-Secret-Token` (si no coincide, 403), guarda el update en
  `eventos_entrantes` con origen `telegram` y clave única `update_id`, y responde **200 de inmediato**.
- El procesamiento va por `procesar_eventos` con `registrar_procesador('telegram', …)`.

### 2.3 Ligar cuentas (cambio necesario)

- Hoy `telegram_ligar()` lee `getUpdates`. **Con webhook activo, Telegram ya no entrega `getUpdates`**,
  así que se cambia a enlace profundo: el botón **Ligar Telegram** de cada usuario abre
  `https://t.me/<bot>?start=LIGAR_<codigo>`; el webhook recibe `/start LIGAR_<codigo>`, valida el código
  (un solo uso, vence en 15 min, guardado en tabla, no en sesión) y guarda `telegram_chat_id`.
- `telegram_chat_id` debe servir para **todos los roles** (bodega, paquetería, full, compras), no solo
  administradores. Los avisos actuales a administradores siguen igual.
- Seguridad: el bot **solo atiende chats ligados a usuarios activos**. A un desconocido le responde una
  sola vez "Este bot es privado" y registra el intento en la bitácora. Un usuario desactivado deja de
  ser atendido.

### 2.4 Flujo guiado de fotos

1. **Inicio**, de cualquiera de estas formas:
   - En la app, en cada pedido: botón **Enviar evidencia (bajada)** y **Enviar evidencia (empaque)**, que
     abre `https://t.me/<bot>?start=EV_<token>` (token de un solo uso con venta, etapa y usuario).
   - En el bot: el trabajador escribe o escanea el **folio**, el **número de guía** o el **número de venta
     de ML**; el bot busca la venta y pregunta la etapa con botones **Bajada** / **Empaque**.
2. El bot pide en orden: **Foto 1: publicación**, **Foto 2: descripción**, **Foto 3: productos**, con
   botones **Saltar**, **Rehacer la anterior** y **Cancelar**. Acepta foto normal o imagen enviada como
   archivo; de una foto normal toma el tamaño más grande del arreglo `photo`.
3. Al terminar: "Listo: pedido N-123, empaque, 3 fotos" y la sesión se cierra. Las sesiones vencen a los
   30 min sin actividad.
4. Etapa extra **Devolución**: para fotografiar un paquete devuelto; esas fotos quedan ligadas a la
   devolución (`devolucion_id`) y aparecen preseleccionadas al revisar la devolución (Bloque 1).

### 2.5 Base de datos (en la migración 011)

- `evidencias`: `id`, `venta_id` (NULL si es de devolución sin venta), `devolucion_id` NULL,
  `etapa` ENUM('bajada','empaque','devolucion'), `paso` ENUM('publicacion','descripcion','productos','otra'),
  `usuario_id`, `telegram_file_id`, `telegram_file_unique_id`, `ancho`, `alto`, `bytes`,
  `ruta_local` NULL, `creado`. Índices por `venta_id`, `devolucion_id`, `creado`. Única por
  (`venta_id`, `etapa`, `paso`) para que "Rehacer" reemplace la anterior.
- `telegram_sesiones`: `chat_id`, `usuario_id`, `venta_id`, `devolucion_id`, `etapa`, `paso`, `vence`.
- `telegram_codigos`: código, usuario, tipo (`ligar`/`evidencia`), datos JSON, `vence`, `usado`.

### 2.6 Ver las fotos

- Galería en la ficha del pedido (6 casillas: bajada × 3, empaque × 3) y en la ficha de la devolución.
- Ruta protegida `?p=evidencia_tg&id=…`: revisa permisos, pide `getFile` (el `file_path` dura ~1 hora:
  guardarlo en caché con su vencimiento), descarga la imagen y la sirve. Límite de Telegram: 20 MB por archivo.
- **Copia local** (`datos/evidencias/`, ya protegida con 403) solo cuando la venta tiene reclamo o
  devolución, para poder mandarla a ML. Ajuste "Días que se guardan las copias locales" (por defecto 90)
  y limpieza en `cron/purgar_logs.php`.
- Las fotos de guías tienen nombre y dirección del comprador (datos personales): solo los roles con
  permiso de ver pedidos pueden abrirlas.

### 2.7 Control

- Indicador en Pedidos: **Evidencia 6/6**, **3/6**, **0/6**, y filtro **Despachados sin evidencia completa**.
- Ajuste opcional **Exigir evidencia de empaque para marcar como despachado** (apagado por defecto).
- Aviso diario a administradores con los pedidos despachados ayer sin evidencia completa.

### 2.8 Pruebas

Webhook con secreto incorrecto → 403; update repetido no se procesa dos veces; chat no ligado → respuesta
privada; ligar con `/start LIGAR_x` (código válido, vencido y usado); flujo completo de 3 fotos;
"Rehacer" reemplaza; "Cancelar" cierra la sesión; foto de devolución queda en `devolucion_id`; sin token
la app funciona y oculta los botones.

---

## Bloque 3 — Línea y marca en productos

**Necesidad:** algunas marcas son **líneas** con varias **marcas o submarcas** dentro. Ejemplos:
- Línea **HUMAREX** → marcas COLT, GLOCK, BERETTA…
- Línea **AIRVENTURE** → sus propias marcas.

Debe poder elegirse **Línea** y luego **Marca**, y verse como "HUMAREX · COLT". Hay marcas que no
pertenecen a ninguna línea, y eso debe seguir funcionando.

### 3.1 Modelo de datos (en la migración 011)

- `catalogo.grupo` acepta `'linea'` además de `'marca','color','tipo'`.
- Nueva columna `catalogo.padre_id INT UNSIGNED NULL` con llave foránea a `catalogo(id)`: una **marca**
  puede apuntar a su **línea**. Índice por (`grupo`, `padre_id`).
- La llave única actual (`grupo`, `valor`) impide que dos líneas tengan una marca con el mismo nombre
  (por ejemplo COLT en HUMAREX y COLT en otra línea). Cambiarla a única por (`grupo`, `padre_id`, `valor`)
  y validar en código el caso `padre_id` NULL (MariaDB permite varios NULL en una llave única).
- `productos` **sigue con `marca_id`**; la línea se obtiene de la marca (no se guarda dos veces, así no se
  pueden contradecir).
- Las marcas actuales quedan **sin línea**; el administrador las asigna. No adivinar líneas por nombre.

### 3.2 Pantallas

- **Alta y edición de producto**: selector **Línea** (con "Sin línea") y selector **Marca** que solo
  muestra las marcas de la línea elegida (o las sin línea). Botón **+ Nueva marca** que la crea ya dentro
  de la línea elegida, y **+ Nueva línea**.
- **Catálogos**: pestaña **Líneas** (crear, renombrar, desactivar) y, en cada marca, a qué línea
  pertenece (se puede mover de línea).
- **Productos (listado)**: filtros **Línea** y **Marca** (la marca se filtra según la línea), columna
  "Línea · Marca", y la búsqueda de texto también encuentra por línea.
- Los mismos filtros **Línea** y **Marca** en Reportes, Por resurtir, Full, Compras y Conteo, donde hoy
  hay filtro de marca.
- **Alertas**: el alcance acepta `linea` además de `todos`, `marca` y `sku`.

### 3.3 Integraciones

- `api.php`: el producto incluye `linea` y `marca`, y el listado acepta el filtro `linea`.
- Exportar/importar CSV de productos: columnas `linea` y `marca`; al importar, crea la línea y la marca si
  no existen y las liga.

### 3.4 Pruebas

Crear línea HUMAREX con COLT y GLOCK; producto con COLT muestra "HUMAREX · COLT"; filtro por línea trae
los de todas sus marcas; COLT puede existir en dos líneas distintas; marca sin línea sigue funcionando;
mover una marca de línea cambia el filtro de sus productos; CSV con línea nueva la crea.

---

## Al terminar

1. Las pruebas pasan todas.
2. Commit por bloque, con mensajes claros.
3. Resume en el chat: archivos tocados, migración 011 y qué hay que configurar en Hostinger y en
   @BotFather cuando el bot exista.
