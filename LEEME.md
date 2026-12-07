# Inventario Xtremechiwas · Guía de instalación y uso

App web para llevar el inventario de la bodega con lectores de código de barras (USB o Bluetooth) y con la cámara del celular.

- **Productos:** nombre, marca, color, tipo (de listas), códigos de barras, SKU, ubicación (piso y anaquel), existencia y aviso de mínimo.
- **Listas:** marcas, submarcas, colores, tipos y ubicaciones que se eligen sin teclear. Cada submarca va dentro de su marca.
- **Códigos únicos:** un código (UPC, otro código o SKU) solo puede ser de un producto. Un administrador puede marcarlo como compartido entre variantes.
- **Entradas, Devoluciones y Dañados:** pantallas propias con lector o cámara. Entradas tiene modo "pieza por pieza". Una devolución que llega dañada entra y se aparta como dañado. Un dañado se puede "Recuperar".
- **Escanear:** entrada, salida, devolución, corrección (conteo físico) y chequeo.
- **La existencia nunca queda negativa:** si no alcanzan las piezas, el movimiento se rechaza. Las correcciones con diferencia y los dañados piden motivo.
- **Alertas** que crea el equipo. Las que vienen listas son: stock mínimo, agotado, ajuste grande y **baja acelerada**. La baja acelerada avisa antes de llegar al mínimo si un producto se vende más rápido de lo normal.
- **Stock mínimo sugerido** según la venta real.
- **Historial completo:** quién movió qué, cuándo y por qué. El stock nunca se edita a mano.
- **Kits:** al vender un kit se descuenta cada pieza.
- **Complementos sin UPC:** la app genera un código interno (XC0000123) y lo imprime en etiqueta.
- **Usuarios con roles:** administrador, compras, bodega y paquetería.
- **Ventas con apartado y validación en puerta:** cada venta aparta sus piezas, se escanea pieza por pieza al armarla y pasa por Por surtir, Por empacar, Por entregar y Entregado. Folio V-00001 sin huecos (las notas de venta llevan su propio folio N-00001).
- **11 cuentas de Mercado Libre y de 1 a 3 tiendas WooCommerce:** las ventas entran solas (con modo sombra para empezar), y el disponible se publica en cada cuenta y tienda en segundos. Colchones por producto y por publicación contra la sobreventa.
- **Mercado Libre Full:** envíos con escaneo, piezas en tránsito, stock en los centros de ML, alertas de cobertura y "Armar sugerido".
- **Notas de venta:** sección propia con catálogo de clientes. La nota es una venta (aparta y se valida en puerta) con precio por producto, condiciones, envío, descuento, IVA, anticipo y pagos en varias fechas (**apartados**: se surten al liquidar), y se imprime con formato de factura (códigos de barras, vendido a / enviar a, totales).
- **Todo en MAYÚSCULAS:** lo que se escribe a mano se guarda en mayúsculas para que no haya variantes ("Rojo", "rojo", "ROJO"). No se tocan correos, usuarios de acceso, contraseñas ni llaves.
- **Compras (sin proveedores), conteo físico por anaquel, panel con periodos y bitácora de todo.**
- **API** con llaves para conectar otros sistemas con las mismas reglas.

Requisitos: PHP 8.0 o mayor (las pruebas corren en 8.3; el código evita funciones exclusivas de 8.1) y MySQL 8 o MariaDB 10.6. Funciona en el hosting de Hostinger que ya tienen.

---

## 1. Plan recomendado en Hostinger

Usen un plan **Business** o **Cloud Startup**. Los dos incluyen respaldos diarios automáticos (los planes más baratos solo hacen respaldos semanales), SSL gratis y tareas programadas (cron). El plan Cloud tiene recursos dedicados y no los comparte con otros sitios, así que es la mejor opción si la usarán 20 o más personas al mismo tiempo.

Pónganla en un **subdominio propio**, por ejemplo `inventario.xtremechiwas.com`, separado del WordPress. Así una falla o un plugin del sitio no afecta al inventario.

## 2. Instalación paso a paso

1. **Subdominio:** en hPanel → Dominios → Subdominios, creen `inventario`.
2. **SSL:** en hPanel → Seguridad → SSL, actívenlo para el subdominio. Sin https la cámara no funciona.
3. **Base de datos:** en hPanel → Bases de datos → MySQL, creen una base y un usuario con una contraseña larga. Anoten el nombre de la base, el usuario y la contraseña.
4. **Crear las tablas:** abran phpMyAdmin, elijan la base, vayan a la pestaña **Importar** y suban `sql/schema.sql`.
5. **Subir los archivos:** suban todo el contenido de esta carpeta a la carpeta del subdominio (por ejemplo `public_html/inventario` o `domains/inventario.xtremechiwas.com/public_html`). Pueden usar el Administrador de archivos, FTP o Git.
6. **Configuración:** copien `config.example.php` como `config.php` y llenen los datos de la base, la URL, el correo remitente y una `cron_llave` larga y aleatoria.
7. **Correo de alertas:** en hPanel → Correos, creen `alertas@xtremechiwas.com`, que es el remitente de los avisos.
8. **Cron de alertas:** en hPanel → Avanzado → Cron Jobs, agreguen una tarea cada hora (`0 * * * *`) con este comando:
   ```
   /usr/bin/php /home/USUARIO/domains/inventario.xtremechiwas.com/public_html/cron/alertas.php
   ```
   La ruta exacta aparece en el Administrador de archivos. Si su plan no permite correr PHP en el cron, usen la URL:
   `https://inventario.xtremechiwas.com/cron/alertas.php?llave=SU_CRON_LLAVE`
   **Cron de integraciones** (Mercado Libre y WooCommerce). Hostinger corre los cron en **horario UTC** (Chihuahua + 6 horas). Tipo PHP, con la ruta desde la carpeta principal:

   | Tarea | Ruta | Horario (UTC) | Cuándo |
   |---|---|---|---|
   | Procesar eventos | `domains/inventario.xtremechiwas.com/public_html/cron/procesar_eventos.php` | `* * * * *` | Cada minuto |
   | Sincronizar stock | `domains/inventario.xtremechiwas.com/public_html/cron/sincronizar_stock.php` | `* * * * *` | Cada minuto (espera 20 s al arrancar para no encimarse) |
   | Renovar tokens de ML | `domains/inventario.xtremechiwas.com/public_html/cron/renovar_tokens_ml.php` | `*/10 * * * *` | Cada 10 minutos |
   | Reconciliar órdenes (ML y Woo) | `domains/inventario.xtremechiwas.com/public_html/cron/reconciliar_ordenes.php` | `*/15 * * * *` | Cada 15 minutos |
   | Reconciliar stock | `domains/inventario.xtremechiwas.com/public_html/cron/reconciliar_stock.php` | `*/10 8-11 * * *` | Cada 10 min de 2:00 a 5:59 a.m. en Chihuahua |
   | Importar publicaciones de ML | `domains/inventario.xtremechiwas.com/public_html/cron/importar_publicaciones_ml.php` | `0 9 * * *` | 3:00 a.m. en Chihuahua |
   | Purgar logs | `domains/inventario.xtremechiwas.com/public_html/cron/purgar_logs.php` | `30 8 * * *` | 2:30 a.m. en Chihuahua |
   | Stock en Full | `domains/inventario.xtremechiwas.com/public_html/cron/stock_full.php` | `5 * * * *` | Cada hora (lee el stock de Full, las recepciones de los envíos y revisa las alertas de Full) |
   | ML cada hora | `domains/inventario.xtremechiwas.com/public_html/cron/ml_cada_hora.php` | `20 * * * *` | Cada hora: reclamos abiertos, preguntas sin responder, reputación de cada cuenta, visitas de 30 días y la reposición de Full que sugiere ML |

   **Encender el stock, cuenta por cuenta.** Una cuenta solo puede mandar stock si está conectada, en modo real y sin publicaciones activas sin ligar. Empiecen por la de menos ventas, revisen un día la pestaña Diferencias de stock y sigan con la siguiente. Mandar 0 pausa la publicación en ML por falta de stock; cuando vuelve a haber, se reactiva sola. Las pausadas a mano en ML no se tocan.

   **Conectar Mercado Libre.** En developers.mercadolibre.com.mx → Mis aplicaciones, creen **una sola** app para las 11 cuentas:
   - Desde el 30/08/2026, ML exige que la app de Mercado Libre esté separada de la de Mercado Pago y sin permisos de Mercado Pago (confirmen en el panel de developers al crearla).
   - Permisos: lectura y escritura de publicaciones, ventas y envíos, y **offline_access** (sin él, ML no entrega el token para renovar).
   - URI de redirección: `https://inventario.xtremechiwas.com/integraciones/ml_callback.php` (exacta).
   - Copien el client_id y el client_secret a `config.php` (`ml_client_id`, `ml_client_secret`).
   - En la app: Listas → Cuentas de Mercado Libre (una por cuenta) y luego Integraciones → **Conectar**. Inicien sesión en ML con la cuenta correcta antes de autorizar: la app rechaza un usuario de ML que ya esté conectado en otra cuenta.
   - **Notificaciones:** en la app de ML, URL de notificaciones `https://inventario.xtremechiwas.com/integraciones/ml_notificaciones.php` y tópicos **orders_v2**, **shipments**, **items**, **questions**, **claims** y **claims_actions** (Post Purchase), **ubicación de stock** (stock-locations) y **User Products** (no activen `created_orders`: duplica avisos; **invoices** es opcional). La tarea "Reconciliar órdenes" además lee cada 15 minutos las notificaciones que ML no pudo entregar (`missed_feeds`, hasta 2 días atrás). Para Full activen también el tópico de **operaciones de stock de Fulfillment** (en la documentación vigente aparece como `fbm_stock_operations`; confirmen el nombre exacto en el panel de la app). Sin él, Full se actualiza igual cada hora con la tarea "Stock en Full".
   - **Modo sombra:** cada cuenta nace en modo sombra: sus órdenes NO crean ventas, solo se comparan contra las que la bodega captura a mano (Integraciones → Modo sombra). Después de una semana sin diferencias, pasen esa cuenta a **modo real** desde el Resumen y dejen de capturar a mano sus ventas.
   - Las ventas que entran solas las firma el usuario "Integraciones (automático)", que aparece inactivo en Cuentas: no se edita ni sirve para entrar.
   - **Prueben primero con una sola cuenta**, con la sincronización de stock apagada. Al conectar se importan sus publicaciones; liguen las que falten en Integraciones → Publicaciones sin ligar. La pestaña **Integraciones → Resumen** pone en rojo cualquier tarea que deje de correr.
   **Conectar las tiendas WooCommerce** (una por una):
   - En WordPress → WooCommerce → Ajustes → Avanzado → **API REST** → Agregar clave: usuario administrador, permisos **Lectura/Escritura**. Copien la consumer key (`ck_…`) y el consumer secret (`cs_…`): Woo solo los muestra una vez.
   - Inventen un secreto largo para los webhooks (por ejemplo, 40 letras y números al azar).
   - En la app: Integraciones → Tiendas WooCommerce → Agregar tienda, con la dirección (`https://…`), las dos llaves, el secreto y los estados que crean venta ("Procesando" = pagado). Al guardar se prueba la conexión; también está el botón **Probar conexión**. Cada tienda crea su canal "Página: nombre".
   - En WooCommerce → Ajustes → Avanzado → **Webhooks**, creen tres, activos, con API **WP REST API v3**, el mismo secreto y la URL que muestra la app (`…/integraciones/woo_webhook.php?tienda=N`): **Pedido creado**, **Pedido actualizado** y **Pedido eliminado**. Opcional: **Producto actualizado**.
   - En cada producto que se vende en la tienda, activen **Gestionar inventario** (pestaña Inventario del producto o de cada variación). Los que no lo tengan aparecen con error en Integraciones.
   - **Importar productos** desde la tarjeta de la tienda, liguen los que falten y, cuando estén todos, **Encender sincronización**. Revisen un día "Diferencias de stock" antes de conectar la siguiente tienda.
   - Si la tienda está en un hosting que borra el encabezado de autorización, la app lo detecta y manda las llaves en la dirección (siempre por https; en el log aparecen tapadas).
   Antes de programarlas, agreguen `llave_cifrado` en `config.php` (ver `config.example.php`) y confirmen en hPanel → Avanzado → Configuración de PHP que estén activas las extensiones `curl`, `sodium`, `pdo_mysql` y `mbstring`. Si falta algo, la app sigue funcionando y solo las integraciones se detienen, con el aviso en Integraciones.
9. **Primer administrador:** abran `https://inventario.xtremechiwas.com`. La primera vez la app pide crear el administrador.
10. **Usuarios:** creen uno por persona en Usuarios. Nunca compartan cuentas.

## 3. Pasar el inventario desde Google Sheets

1. Abran la hoja "Indice Inventarios XtremeChiwas" y vayan a Extensiones → Apps Script.
2. Peguen el contenido de `herramientas/consolidar-inventarios.gs` y ejecuten la función `consolidar`.
3. Revisen las pestañas nuevas que crea el script:
   - **CONSOLIDADO:** todo junto, con un renglón por SKU.
   - **DUPLICADOS:** SKUs que aparecen en dos hojas. Decidan cuál es el correcto.
   - **SIN_CODIGO:** renglones sin SKU ni UPC. Denles un código antes de importarlos.
   - **REPORTE:** qué se leyó y qué se saltó. Revisen las pestañas marcadas como "Sin encabezado reconocido".
4. Descarguen CONSOLIDADO como CSV y súbanlo en la app → Importar.
5. **Desde ese momento la hoja de Google deja de editarse.** Pueden dejarla en solo lectura como respaldo histórico.

> Importante: el script toma como stock la columna "Cantidad", "Unid" o "Existencias". Si en alguna hoja "Cantidad" era lo que se pidió al proveedor y no lo que hay en bodega, hagan un conteo físico de esa marca con el modo Ajuste después de importar.

## 4. Lectores de código de barras

- **USB o Bluetooth:** configúrenlos en modo teclado (HID) y con **sufijo Enter**. La mayoría ya viene así. Abran Escanear, elijan el modo y escaneen: cada lectura se registra sola.
- **Cámara:** en Escanear, botón 📷 Cámara. Si el navegador tiene lector nativo (Chrome en Android), lo usa porque es muy rápido. Si no lo tiene (por ejemplo Safari en iPhone), usa el lector incluido en la app. La primera vez el navegador pide permiso para usar la cámara.
- **Si un código no se encuentra,** la app hace un sonido de error y ofrece crear el producto (solo Compras y Administrador).
- **Si un UPC es de varias variantes,** la app pregunta cuál es.

## 5. Roles

### Cómo está organizada la app

Arriba hay **botones grandes**: **Inicio**, **Escanear**, **Pedidos**, **Productos**, **Full** y **Reportes** (en el teléfono bajan a una barra fija, para el pulgar). A la derecha: la **campanita** de alertas, el **engrane de Ajustes** y quién está dentro ("Admin" es el administrador principal; los demás administradores salen como "Admin" y su nombre). Cada rol ve solo los botones que usa. El número junto a un botón solo aparece cuando hay algo pendiente.

| Botón | Qué tiene adentro |
|---|---|
| Inicio | "Para empezar a usar el sistema" (4 pasos; desaparece al terminar), **Pendientes de hoy** (Por surtir, Por empacar, Por entregar y Por resurtir; en gris cuando están en 0) y la liga a Reportes. Bodega y paquetería ven aquí sus botones grandes |
| Escanear | Un botón por movimiento: **Entrada** (llega mercancía), **Salida** (sale por venta), **Devolución** (regresa un cliente), **Dañado** (se aparta), **Ajuste** (corrige el stock; solo administrador), **Chequeo** (solo verificar) y **Contar anaquel** (conteo físico). Izquierda: escanear; derecha: lo escaneado. Todo queda en Historial |
| Pedidos | Pedidos (las 4 etapas) y Notas de venta (también con el botón "+ Nota de venta") |
| Full | El área de Mercado Libre Full. **Por modelo (SKU)**: escaneas o buscas un SKU (o el número MLM…) y ves por cada cuenta de ML sus publicaciones, lo que hay en Full, lo que va en camino, lo vendido en 7 y 30 días, para cuántos días le alcanza, el mínimo en Full actual y el sugerido (con **Aplicar**) y cuánto enviar; arriba, el stock general (bodega + camino + Full) y el mínimo de bodega sugerido. Exporta las estimaciones de todos los modelos en CSV. **Envíos y cobertura**: armar, preparar y enviar envíos y los retornos |
| Productos | Productos, **Por resurtir** (con el mínimo sugerido, "Armar orden de compra" y el filtro **Mínimos sugeridos · todos los productos**, que antes era otra pantalla) y Órdenes de compra |
| Reportes | **¿Cómo nos fue?** (Hoy, Semana, Mes o Año; filtros por canal, cuenta de ML y vendedor; ventas, utilidad, margen, devoluciones, dañados, gráfica y rankings) e Historial |
| Ajustes (engrane) | Alertas y reglas, Integraciones, Listas, Importar, Cuentas, Seguridad, Configuración, Mi cuenta y la Guía de inicio |
| Campanita | Las últimas alertas, cada una con liga a donde se resuelve, y "Ver todas y configurar" |

**Viñeta de actividad (solo el administrador principal):** junto a la campanita, un número con lo que hizo el resto del equipo desde su última revisión (no cuenta las entradas al sistema). Al tocarla ve lo último; **Ver todo por usuario** abre Seguridad → Por usuario, con la viñeta en cada persona, y ahí queda como visto.

**Etapas de un pedido** (un solo nombre en toda la app): **1 Por surtir** (entró la venta; bodega la busca y la escanea) → **2 Por empacar** (falta empacar y poner guía; paquetería) → **3 Por entregar** (falta dárselo a la paquetería o a Full) → **4 Entregado**. "Salidas" ahora es **Pedidos**, "Panel" es **Inicio**, "Corrección" es **Ajuste** y "Conteo físico" es **Contar anaquel**.

**Guía de inicio:** cada usuario ve un aviso "¿Primera vez?" en Inicio con pasos breves según su rol, hasta que toca "No volver a mostrar". Siempre está en **Ajustes → Guía de inicio**.

### Qué ve cada rol

Los perfiles definitivos se deciden después; por ahora:

- **Administrador principal (el dueño):** todo, y es el **único** que crea o cambia cuentas de administrador. Puede pasar su cargo a otro administrador (Cuentas → "Hacer principal"). Si nadie está marcado, el principal es el administrador más antiguo.
- **Administrador:** todo, incluido el dinero (costos, precios, utilidad), seguridad y bitácora. Es el único que hace **Ajustes** de existencia y aprueba los conteos de anaquel. Crea y cambia cuentas que no sean de administrador.
- **Compras:** ve costos y precios (transparencia: varias personas revisan que las ventas sean rentables) y Reportes con dinero.
- **Bodega:** Escanear (entrada, devolución, dañado, chequeo), surtir pedidos, Contar anaquel y buscar productos. No ve precios, utilidad, compras ni ajustes. La salida manual no es suya: lo vendido sale al surtir el pedido.
- **Paquetería:** Por empacar y Por entregar. No ve Full, entradas, compras, precios ni ajustes.
- **Full (Mercado Libre):** la persona del área de Full: Por modelo, mínimos en Full, envíos y retornos, ligar publicaciones y chequeo. No ve precios, pedidos ni ajustes.

| Rol | Puede |
|---|---|
| Administrador | Todo: ajustes de existencia, aprobar conteos, cancelar ventas, usuarios, seguridad, configuración, integraciones y llaves de la API, importar, deshacer cualquier movimiento |
| Compras | Ver, entradas, chequeo, crear y editar productos, costos, alertas y reglas, mínimos sugeridos, por resurtir, compras, registrar ventas y notas de venta (y sus clientes), ligar publicaciones, reportes (Full es solo del rol Full y de los administradores) |
| Bodega | Ver productos (sin precios), entradas, devoluciones, dañados, chequeo, surtir pedidos (escanear) y contar anaquel |
| Paquetería | Ver productos (sin precios), empacar y entregar pedidos |
| Full | Ver productos (sin precios), chequeo, alertas, planear y preparar envíos a Full, retornos, mínimos en Full, ligar publicaciones |

Para cambiar permisos, editen solo la lista `PERMISOS` en `app/permisos.php`.

### Notas de venta

1. **Una sola vez:**
   - **Configuración → Nota de venta:** dirección, teléfono, RFC y leyenda del pie (salen impresos con el nombre y el logo).
   - **Listas → Teléfonos de venta:** los teléfonos de WhatsApp de la empresa donde se vende (nombre y número).
   - **Listas → Cuentas de pago:** cada tarjeta donde reciben pagos, con su **terminación** (últimos 4 dígitos).
   - **Listas → Trabajadores:** los vendedores.
2. **Notas de venta → + Nueva nota** (para las ventas de WhatsApp): elijan el cliente (o "+ Cliente nuevo"). El canal WhatsApp ya viene elegido y, si dejan vacío el teléfono del cliente, se usa el de su ficha. En **Venta y pago** elijan quién vendió, **en qué teléfono se vendió** y **la tarjeta donde se recibió el pago** (obligatoria si hay anticipo). Después escaneen o busquen los productos y ajusten el precio de cada uno (propone el precio de venta del producto). Abajo van condiciones, envío vía, costo de envío, descuento, IVA y anticipo; los totales se calculan solos.
3. Al registrarla, la nota recibe su **folio de nota (N-00001, N-00002…)**, **aparta las piezas** y sigue el camino de cualquier pedido: por surtir, por empacar, por entregar. Se edita mientras está por surtir. El anticipo queda como el primer **pago**; los siguientes (abonos y liquidación) se registran en la ficha de la nota, sección **Pagos**, cada uno con su día y su tarjeta. Un pago capturado por error se **anula** con motivo (no se borra).
4. **Notas de venta → Resumen:** por periodo, cuántas notas, piezas, vendido, pagado y por cobrar **por vendedor** y **por teléfono de venta**, y los **pagos por tarjeta** por día del pago (para cuadrar con el banco). "Exportar CSV" baja cada nota con su vendedor, teléfono y tarjeta.
5. **Imprimir nota** abre la nota con formato de factura (tamaño carta, con códigos de barras). Las ventas que no son nota también se imprimen así, pero sin precios.
6. **Apartados** (producto sobre pedido o venta pagada en varias fechas): al crear la nota marquen **"Es apartado"** y escriban el anticipo. Las piezas se le guardan al cliente aunque todavía no haya existencia (cuando llega la mercancía ya queda reservada para él). **No se puede surtir hasta que se liquide.** En **Notas de venta → Apartados** se ve cada apartado con lo que falta pagar y si **ya llegó el producto**, para avisarle al cliente. Cuando paga, se registra la liquidación en la nota y ya se surte y se envía. La nota impresa dice **NOTA DE APARTADO** mientras tenga saldo y lista los pagos.

**Turno:** si llega menos mercancía de la que se espera, las piezas son de la venta que **entró primero** al sistema (apartado o no). Bodega no puede surtir una venta posterior con esas piezas: el sistema dice qué folios van antes. En Apartados se ve "Esperando" y quién va antes.

Ejemplo: Rodrigo aparta unos AUDÍFONOS 1 de $2,500 con $1,000 → nota N-00012 "Apartado", saldo $1,500, "Esperando". Llegan los audífonos → sale "Ya llegó". Rodrigo paga $1,500 → "Registrar pago" en la nota → queda liquidada, bodega la surte, la empaca y la entrega a paquetería.

Cuentas: subtotal = cantidad × precio; IVA = (subtotal − descuento) × 16 %; total = subtotal − descuento + IVA + envío; saldo = total − pagado (anticipo + abonos). Con IVA, los precios se capturan **sin** IVA. Los datos del cliente se corrigen en **Clientes** (o con "Editar datos del cliente" desde la nota) y la nota sale con los datos corregidos. La nota es el comprobante de la venta; la factura se hace fuera del sistema.

### Telegram: avisos y fotos de evidencia

Un bot de Telegram manda las alertas y los avisos urgentes a los **administradores** ligados y recibe las **fotos de evidencia** de los pedidos de **cualquier rol** (bodega, paquetería, Full, compras). Sin token todo esto queda apagado: no aparecen los botones y la app funciona igual.

**Configuración (una sola vez):**
1. En Telegram busquen **@BotFather** → `/newbot` → nombre (por ejemplo "Inventario Xtremechiwas") y un usuario que termine en `bot`. Copien el **token**.
2. En `config.php` (en Hostinger, nunca en GitHub ni en el chat):
   - `'telegram_bot_token' => '…'` (el token de BotFather).
   - `'telegram_webhook_secret' => '…'`: una cadena aleatoria. Genérenla con `php -r "echo bin2hex(random_bytes(24));"`.
   - `'url'` debe ser la dirección pública con **https**.
3. En la app: **Ajustes → Telegram → Conectar webhook**. Ahí se ve el bot, si el webhook está conectado, el último error de Telegram y cuántas fotos llegaron hoy.
4. **Cada persona:** Mi cuenta → **Ligar Telegram** → se abre el bot → **Iniciar**. El enlace es de un solo uso y vence en 15 minutos.
5. En **Ajustes → Alertas → Reglas**, marquen el canal **Telegram** en las reglas que quieran recibir así (solo administradores).

**Fotos de cada paquete (6):** 3 de quien baja el pedido y 3 de quien empaca, en este orden: la publicación, la descripción y los productos.
- Desde la app: en la ficha del pedido, **Enviar evidencia (bajada)** o **(empaque)** abre el bot ya en ese pedido.
- Desde el bot: escriban o escaneen el **folio**, la **guía** o el **número de venta de ML** y elijan **Bajada** o **Empaque**.
- El bot pide Foto 1, 2 y 3 con botones **Saltar**, **Rehacer la anterior** y **Cancelar**. Acepta foto normal o imagen como archivo. Al terminar contesta "Listo: pedido N-123, empaque, 3 fotos". Sin actividad, la sesión vence a los 30 minutos.
- **Devolución:** con la guía del envío de regreso (o el botón en la ficha de la devolución) se fotografía el paquete devuelto; esas fotos salen preseleccionadas al revisar la devolución y se mandan a ML.
- El bot solo atiende a usuarios activos ligados; a un desconocido le contesta una vez "Este bot es privado" y queda en la bitácora.

**Dónde quedan:** Telegram guarda las fotos; la app solo guarda su referencia y las trae al abrirlas. Se guarda copia en el servidor (`datos/evidencias`, protegida) solo de los pedidos con reclamo o devolución, para mandarlas a ML; se borra a los **90 días** (Ajustes → Telegram; la limpieza la hace la tarea nocturna `purgar_logs.php`). Las fotos traen nombre y dirección del comprador: solo las abre quien puede ver pedidos.

**Control:** en Pedidos cada tarjeta muestra **Evidencia 6/6, 3/6…** y en Entregados hay el filtro **Sin evidencia completa**. Opcional: Ajustes → Telegram → **Exigir las 3 fotos de empaque** para marcar un pedido como entregado (apagado de inicio). Cada mañana los administradores reciben la lista de pedidos entregados el día anterior sin las 6 fotos (lo manda la tarea de alertas).

### Devoluciones de Mercado Libre

Pedidos → **Reclamos y devoluciones** → pestaña Devoluciones → **Revisar**. La ficha tiene dos partes que se pueden hacer juntas o por separado:

1. **Revisión ante Mercado Libre** (decide a quién le regresan el dinero y cuenta para la reputación): *Llegó bien* o *Llegó con falla*. Con falla se elige el **motivo de la lista que da ML** para ese reclamo (no una lista propia). Los motivos **SRF2** y **SRF4** exigen fotos: se suben en la misma ficha o se eligen las que llegaron por Telegram. Si ML todavía no permite revisar (casi siempre porque el paquete no ha llegado), la ficha lo dice y deja hacer solo la parte de la bodega.
2. **Bodega:** *Vuelve al stock* (reingreso), *Merma* (entra y sale como dañada) o *No mover*. Al elegir el resultado de ML se sugiere la opción (bien → stock, falla → merma), pero se puede cambiar. Solo mueve inventario si el pedido salió.

Si ML rechaza la revisión, la ficha muestra el error y el botón **Reintentar envío a ML**: no vuelve a mover el inventario, no vuelve a subir las fotos y, en carritos con revisión por orden, no repite las órdenes que ML ya aceptó.

### Paquetes divididos por Mercado Libre (split)

Cuando Mercado Libre divide un envío en dos cajas, cancela el carrito y el envío originales con el motivo *pack_splitted* y crea envíos nuevos. La app **no** lo toma como cancelación:

1. La venta queda **En división** (distintivo en Pedidos y en la ficha), sin liberar lo apartado. La bitácora dice "Mercado Libre dividió el paquete en dos envíos".
2. Al llegar los envíos nuevos se ligan a la **misma venta** (mismo folio, renglones, guía impresa, evidencias y notas). Pedidos muestra **2 envíos** y la ficha cada guía con su estado.
3. **Imprimir guías** imprime las dos. La hora de despacho es la del envío que sale primero. La venta queda despachada cuando **salieron todos** sus envíos.
4. Si pasan 24 horas en división sin los envíos nuevos, llega un aviso urgente para revisarla a mano (nunca se cancela sola).

En modo sombra solo se anota (estado *pack_splitted* en la comparación), sin tocar ventas.

### Kits virtuales de Mercado Libre

Un kit agrupa de 2 a 6 productos y Mercado Libre crea **una orden por componente**. Si no vienen en un carrito, la app consulta las órdenes relacionadas del kit y las junta en **una sola venta** (como un carrito): un renglón por componente, lo apartado es la suma y la comisión y el envío se suman por orden. La venta lleva el distintivo **Kit de ML** y el título del kit.

- Si se cancelan todas las órdenes del kit, se cancela la venta; si solo una, llega el aviso de cancelación parcial.
- Si Mercado Libre no responde las órdenes relacionadas, la venta se crea igual con la orden que llegó y el aviso "Venta de kit: revisar que no falten componentes"; la siguiente orden del mismo kit (mismo envío) se une a esa venta.

### Freno de llamadas a Mercado Libre

Mercado Libre cuenta el límite de llamadas **por aplicación**, no por cuenta: las 11 cuentas, el cron y los webhooks comparten el mismo cupo. La app lleva ese cupo en la base (tabla `ml_cupo_llamadas`), así que todos los procesos respetan juntos el máximo por segundo.

- Si Mercado Libre responde *demasiadas llamadas* (429), **toda la app** hace una pausa (`ml_pausa_hasta`) antes de volver a llamar; cada llamada sigue con sus reintentos (hasta 5, cada vez más espaciados).
- **Integraciones → Resumen:** llamadas en el último minuto y la última hora, avisos 429 en 24 h y si hay pausa activa.
- **Ajustes → Configuración → Velocidad con Mercado Libre:** llamadas por segundo (1 a 20; 5 de fábrica). Es para toda la app, no por cuenta.
- El cupo se limpia solo cada noche (`purgar_logs`): borra lo de más de 1 hora.

### Marcas y submarcas

Una **marca** (UMAREX) puede tener **submarcas** (WALTHER, COLT…). La submarca es opcional: un producto puede ser solo de la marca o de una de sus submarcas. El tipo de producto (pistola, rifle…) sigue siendo el campo **Tipo**. Las marcas y productos que ya existían no cambian: quedan sin submarca.

- **Listas → Submarcas:** se agregan eligiendo su marca; renombrar, desactivar y **pasar a otra marca** (sus productos se van con ella). La misma submarca puede estar en dos marcas.
- **Listas → Marcas:** columna Submarcas con el número y el enlace a ellas. Una marca con submarcas no se borra.
- **Producto:** Marca, luego Submarca (solo las de esa marca) con *+ Agregar nueva…*, que crea la submarca dentro de la marca elegida. Elegir una submarca elige su marca.
- **Productos (inventario):** filtros Marca y Submarca (con *Sin submarca*), columna *Marca · Submarca*; la búsqueda también encuentra por submarca. Es la única pantalla con filtro de submarca.
- **CSV:** la exportación trae la columna Submarca; la importación la acepta y crea la marca y la submarca si no existen. Si la fila trae submarca sin marca, se usa la marca que ya tiene el producto (si no tiene, se avisa y no se aplica). Si un producto cambia de marca sin submarca, la anterior se quita.

### Qué hace cada usuario (solo administradores)

Todo lo que se hace en el sistema queda en la **bitácora** con el nombre del usuario que lo hizo: notas y ventas registradas, cambios, pagos y anulaciones, salidas de bodega, cancelaciones, correcciones de existencia, cambios a productos, listas y configuración, entradas al sistema. Pueden ser varios administradores (por ejemplo 5) y todos lo ven igual.

- **Seguridad → Por usuario:** por periodo, cuántas notas registró cada usuario, cuántos pagos, salidas, cancelaciones, etc. Al tocar un usuario o un número se abre su detalle.
- **Seguridad → Bitácora:** filtro **Usuario** y tipo de registro (por ejemplo "Venta cancelada"); cada renglón tiene "Ver" para abrir la nota o el producto.
- **En cada nota o venta**, abajo, el **Historial**: quién la registró, la cambió, recibió pagos, la surtió o la canceló.
- **Notas de venta:** filtro **Registró (usuario)**; cada nota dice quién la registró y, si se canceló, quién la canceló.

Los perfiles y permisos de cada tipo de usuario (qué puede hacer cada quien) todavía están por definirse; hoy la bitácora la ven solo los administradores.

## 6. Para que siga funcionando a futuro

1. **Una sola fuente de verdad.** Todo movimiento se registra en la app. Si alguien vuelve a "corregir" en Excel o en Sheets, el inventario deja de servir.
2. **El stock nunca se edita a mano.** Una diferencia se corrige con un Ajuste (conteo), y así queda registro de quién, cuándo y por qué.
3. **Conteos cíclicos.** Cuenten una marca o un anaquel cada día con el modo Ajuste. Con más de 100,000 SKUs es la única manera de que el stock se mantenga real todo el año. La alerta "Ajuste grande" les avisa dónde hay fugas.
4. **Ningún producto entra a bodega sin código.** Si no trae UPC, primero se genera el código interno y se pega su etiqueta.
5. **Usuarios personales y contraseñas de al menos 10 caracteres.** Cuando alguien deja la empresa, desactiven su usuario ese mismo día.
6. **Respaldos.** Hostinger respalda diario (Business o Cloud). Además, una vez al mes descarguen un respaldo de la base desde phpMyAdmin → Exportar y guárdenlo fuera de Hostinger. Prueben restaurarlo de vez en cuando.
7. **Revisen los mínimos cada mes** en "Mínimos sugeridos". Si nadie los ajusta, las alertas se vuelven ruido y la gente las ignora.
8. **Un dueño de la app.** Que una persona reciba fallas y pedidos de cambio, y que el programador guarde el código en GitHub (privado) con un registro de cambios.
9. **Actualizaciones.** Mantengan PHP actualizado en hPanel (8.2 o 8.3) y prueben en un subdominio de pruebas antes de cambiar la app en producción.
10. **Midan.** Anoten cada semana los paquetes con error y las ventas sin stock. Si no bajan, algo del proceso no se está siguiendo.

## 7. Actualizar la base que ya está en Hostinger (migraciones)

Cada cambio de estructura viene en `sql/migraciones/`, numerado. Se corren **en orden y una sola vez**:

1. phpMyAdmin → **Exportar** → descarguen un respaldo completo y guárdenlo.
2. Pruébenla primero en la base del sitio de pruebas (sección 8).
3. phpMyAdmin → elijan la base → **Importar** → suban la migración (por ejemplo `002_fase2_etapa1.sql`).
4. Revisen los reportes del final de la migración (si phpMyAdmin no los muestra, copien esas consultas en la pestaña SQL).
5. Suban los archivos nuevos de la app **justo después** de correr la migración: el código nuevo necesita la estructura nueva.

| Migración | Qué hace |
|---|---|
| `002_fase2_etapa1.sql` | Listas (marca, color, tipo), ubicaciones, `modelo` → `nombre`, SKU opcional, mínimo opcional, códigos compartidos, bitácora |
| `002_fase2_etapa2.sql` | Tipo de movimiento "Dañado", motivo, `id_cliente` contra dobles envíos, devoluciones por cancelación, movimiento de origen. Al final reporta productos con existencia negativa |
| `002_fase2_etapa3.sql` | Trabajadores, canales de venta, cuentas de Mercado Libre y de pago, paqueterías, ventas con folio, partidas, avance de la validación en puerta y apartado (`reservado`) |
| `002_fase2_etapa7.sql` | Sesiones registradas (pantalla Seguridad), último acceso de cada cuenta y configuración de la empresa (nombre, logo, colores, duración de la sesión). Al correrla, todos tienen que volver a entrar una vez |
| `002_fase2_etapa8.sql` | Proveedores, órdenes de compra, conteo físico por anaquel, costo y precio de los productos (y de cada partida vendida), proveedor y costo opcionales en las entradas, canal WhatsApp en las alertas y teléfono en las cuentas |
| `003_integraciones.sql` | Base de las integraciones: cuentas de ML con tokens cifrados, tiendas WooCommerce, publicaciones externas y su liga con los productos, bandeja de eventos entrantes, cola de stock, log de llamadas, órdenes de ML por venta y el "colchón para publicaciones" de cada producto. No conecta nada todavía |
| `004_ventas_ml.sql` | Ventas de Mercado Libre que entran solas: modo sombra por cuenta (comparación contra lo capturado a mano) y avisos de integraciones (venta cancelada que ya se armó, paquete que salió sin escanear, sobreventa…) |
| `005_full.sql` | Mercado Libre Full: envíos a Full con folio F, movimientos "Envío a Full" y "Retorno de Full", stock que ML reporta en sus centros, operaciones de Full, días de reabasto y objetivo, y las alertas de Full (cobertura baja, agotado, sin stock en bodega, no disponible, envío con diferencias) |
| `006_api.sql` | Llaves de la API interna (solo se guarda su hash) y el conteo por minuto para el límite de 60 peticiones |
| `007_notas_y_mayusculas.sql` | Clientes, teléfonos de venta, terminación de las tarjetas y notas de venta con folio propio N- (cliente, condiciones, envío, descuento, IVA y anticipo en cada venta). **Pasa a MAYÚSCULAS** el texto ya capturado: productos, SKU, códigos, listas, ubicaciones, trabajadores, canales, ventas, movimientos, reglas y notas. No toca correos, usuarios de acceso, la bitácora ni lo que llega de ML o WooCommerce. Los proveedores se conservan en la base pero ya no se usan |
| `008_apartados_y_pagos.sql` | **Apartados** y **pagos de cada nota** (anticipo, abonos y liquidación con día y tarjeta). Las notas que ya existían con anticipo y tarjeta reciben ese anticipo como su primer pago. Revisa antes cada tabla, columna y llave: completa lo que le haya faltado a la 007 (aunque haya quedado a medias o se haya modificado) y se puede correr dos veces sin dañar nada. También permite el rol **Full**, agrega a las cuentas el **chat de Telegram** y la **última revisión de actividad** del administrador principal, y pasa ahí lo que ya estaba guardado. Al final muestra las notas con anticipo pero sin tarjeta, que se quedan sin pago registrado |
| `009_ml_actualizacion.sql` | **Mercado Libre al día con su documentación vigente.** Tres modos de stock por cuenta: por publicación, **User Products** (las publicaciones del mismo producto comparten stock: se manda una vez, con el menor valor) y **multiorigen** (al depósito de la bodega con `seller_warehouse`; `selling_address` solo vale en Argentina y Chile). Las cuentas que ya estaban como "User Products" pasan a multiorigen. Guarda las etiquetas de ML de cada cuenta y el depósito elegido, y marca los **kits virtuales de ML** (su stock lo calcula ML: nunca se les manda). Se puede correr dos veces |
| `010_ml_funciones.sql` | **Funciones nuevas de Mercado Libre.** Despacho: estado del envío de ML, guía impresa y atraso en cada venta (botón **Imprimir guías** en Pedidos, "Sale hoy 14:00" y avisos antes y después de la hora de despacho). Posventa: **reclamos y devoluciones** (revisión OK o con falla, reingreso o merma, fotos de evidencia). Dinero: **comisión de ML y costo del envío** por venta (utilidad neta en Reportes). Métricas: **reputación por cuenta**, **preguntas** con respuesta desde la app, **visitas y conversión** por publicación y la **reposición de Full que sugiere ML**. Correr después de la 009; se puede correr dos veces |
| `011_devoluciones_telegram_lineas.sql` | **Devoluciones de ML como pide su documentación vigente:** la revisión ante ML (OK, o con falla con el **motivo que da ML** y las fotos que se le suben) queda **separada** de lo que hace la bodega (vuelve al stock o merma). Guarda el subtipo, el estado del dinero, las órdenes y lo que dijo la revisión de ML de cada devolución. **Evidencias por Telegram:** fotos de cada paquete (solo la referencia de Telegram), sesiones del bot, códigos de un solo uso y chats desconocidos; la bandeja de eventos acepta las actualizaciones del bot. **Submarcas:** el catálogo acepta el grupo `submarca` con `padre_id` (su marca), llave única por grupo + padre + valor, y los productos ganan `submarca_id` (opcional). Las marcas y productos actuales no cambian. Correr después de la 010; se puede correr dos veces |
| `012_split_y_kits_ml.sql` | **Paquetes divididos por ML (split):** la venta ya no se cancela cuando ML divide el envío en dos cajas; queda *en división* (`ml_split_desde`) y luego con sus envíos (`ventas_envios_ml`): una venta, varias guías. **Kits virtuales:** `ventas.ml_kit_titulo` (las órdenes de cada componente caen en una sola venta). **Freno compartido:** tabla `ml_cupo_llamadas` y ajuste `ml_pausa_hasta`. Correr después de la 011; se puede correr dos veces |

## 8. Entorno para programar y probar

Nunca se prueba directo en Hostinger. En la Mac:

1. **Herramientas de Apple** (para git): `xcode-select --install`.
2. **Homebrew** (https://brew.sh) y luego: `brew install php mysql` y `brew services start mysql`.
   - Otra opción es Docker Desktop: `docker run -d --name inv-mysql -e MYSQL_ROOT_PASSWORD=local -p 3306:3306 mysql:8`.
3. **Base de datos local:**
   ```
   mysql -u root -e "CREATE DATABASE inventario_local CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   mysql -u root inventario_local < sql/schema.sql
   ```
   Cuando existan migraciones (`sql/migraciones/*.sql`), en una base que ya existe se corren en orden. En una base nueva basta `schema.sql`.
4. **config.php local:** copia `config.example.php` a `config.php`, pon `host` `127.0.0.1`, la base `inventario_local`, usuario `root`, y `'depurar' => true`. Ese archivo nunca se sube.
5. **Arrancar:** desde la carpeta del proyecto:
   ```
   php -S localhost:8000 -t . herramientas/router_local.php
   ```
   Abre http://localhost:8000. El router bloquea `app/`, `sql/`, `herramientas/` y `config.php`, igual que el `.htaccess` en Hostinger.
6. **La cámara** solo funciona en `localhost` o con https. Para probarla desde el celular hace falta https (por ejemplo, un subdominio de pruebas en Hostinger).
7. **Datos de prueba** (solo en una base cuyo nombre diga prueba, test, local o dev): `php herramientas/datos_prueba.php` crea 4 trabajadores, 2 cuentas de ML, 2 cuentas de pago, 200 productos con código y ubicación, 1,000 movimientos y 50 ventas en todos los estados.
8. **Pruebas automáticas** (sección 8 del documento de la fase 2: ventas, apartado, kits, cancelaciones, permisos por URL, Mercado Libre y WooCommerce con simuladores, Full, API y la prueba de carga de 500 ventas). Usan **otra base**, porque la borran en cada prueba:
   ```
   mysql -u root -e "CREATE DATABASE inventario_pruebas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
   cp config.example.php config.pruebas.php      # base inventario_pruebas, depurar => true y una llave_cifrado
   INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php              # todas
   INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php --sin-carga  # sin la de carga (la más lenta)
   INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php woo          # solo las que digan "woo"
   ```
   Nunca llaman a Mercado Libre ni a WooCommerce de verdad: usan `tests/simuladores/`. `config.pruebas.php` tampoco se sube.
9. **Consistencia:** `php herramientas/verificar_existencias.php` revisa que cada existencia sea la suma de sus movimientos y que lo apartado cuadre con las ventas pendientes y los envíos a Full en preparación. No corrige nada.
10. **Rendimiento:** en la base local, `php herramientas/datos_prueba.php --movimientos=100000` y luego `php herramientas/medir_rendimiento.php`: el panel, el historial y los contadores deben quedar abajo de 1 segundo.

## 9. API para otros sistemas

`https://inventario.xtremechiwas.com/api.php/<ruta>` (o `/api/<ruta>`). Las llaves se crean en **Integraciones → API**: se muestran una sola vez y se guardan como hash. Cada llave tiene sus permisos y un límite de 60 peticiones por minuto; todo lo que escribe queda en la bitácora con su nombre.

- La llave va **siempre** en el encabezado `Authorization: Bearer ixk_…`. Si llega en la dirección, la API la rechaza: revóquenla y creen otra.
- Cuerpo y respuestas en JSON. Errores: `{"error":{"codigo":"…","mensaje":"…"}}` con 400 (petición mal hecha), 401 (llave), 403 (permiso), 404, 409 (duplicado o estado que no lo permite), 422 (regla del negocio, por ejemplo "no hay suficientes piezas") y 429 (límite; trae `Retry-After`).
- Listas con `?pagina=` y `?por_pagina=` (máximo 100).

| Método | Ruta | Permiso | Qué hace |
|---|---|---|---|
| GET | `/productos` (`?q=`, `?activo=`, `?marca=` y `?submarca=` por id o nombre) | consultar | Productos con existencia, apartado y disponible; cada uno trae `marca` y `submarca` |
| GET | `/productos/buscar?codigo=` | consultar | Por SKU o código de barras |
| GET | `/productos/por-resurtir` | consultar | Los que llegaron a su mínimo, con sugerido |
| GET | `/productos/{id}`, `/productos/{id}/disponible`, `/productos/{id}/movimientos` | consultar | Ficha, disponible por publicación, kardex |
| POST, PATCH | `/productos`, `/productos/{id}` | productos | Alta (nace en 0) y edición parcial |
| POST | `/productos/{id}/codigos` | productos | Agrega un código (`codigo`, `tipo`: upc u otro) |
| GET | `/movimientos` (`?producto_id=`, `?tipo=`, `?desde=`, `?hasta=`) | consultar | Historial |
| POST | `/movimientos` | movimientos / correcciones | `{"tipo":"entrada","producto_id":1,"cantidad":5,"id_cliente":"uuid"}` o `{"movimientos":[…]}` en una sola transacción. Con el mismo `id_cliente` no se duplica |
| GET | `/ventas` (`?estado=`, `?canal_id=`, `?numero_venta=`, `?desde=`), `/ventas/{id}` | consultar | Ventas con partidas y avance |
| POST | `/ventas` | ventas | Registra y aparta. Mismo canal + cuenta + número (o mismo `id_cliente`) regresa la que ya existe con 200 |
| PATCH | `/ventas/{id}` | ventas | Edita una venta pendiente capturada a mano |
| POST | `/ventas/{id}/escaneos`, `/surtir`, `/empacar`, `/despachar` | ventas_proceso | Ciclo de la venta (`{"codigo":"…"}`, `{"paqueteria_id":1,"guia":"…"}`) |
| POST | `/ventas/{id}/cancelar` | ventas_cancelar | `{"motivo":"…"}`. Una despachada no se cancela (409) |
| GET | `/panel` (`?periodo=dia|semana|mes`, `?fecha=`) | consultar | Cifras del panel |
| GET | `/bitacora`, `/integraciones/estado` | estado | Bitácora; cron, bandeja, cola de stock y avisos |

Ejemplo: `curl -H "Authorization: Bearer ixk_…" https://inventario.xtremechiwas.com/api.php/productos/buscar?codigo=7501234567893`

## 10. Siguientes fases (ya contempladas en la estructura)

- **Amazon** sobre el mismo stock.
- **Estudio de mercado para los mínimos:** cruzar las ventas propias con la demanda en Mercado Libre.
- **Guías de mensajería** generadas con los datos de la orden.

## 11. Estructura de archivos

```
index.php                Entrada de la app (todas las pantallas)
api.php                  API para otros sistemas (sección 9)
config.example.php       Plantilla de configuración → copiar como config.php (y config.pruebas.php para las pruebas)
app/                     Lógica (no accesible desde internet)
  bootstrap.php          Carga todo; lee config.php
  controladores.php      Entrada, panel, escanear, alertas, historial… y carga controladores/
  controladores/         productos, listas, movimientos, ventas, resurtir, cuentas (usuarios, seguridad, configuración),
                         compras, conteo, integraciones (incluye llaves de la API), full y notas (notas de venta y clientes)
  inventario.php         Movimientos (única forma de cambiar existencias), kits, ritmo de venta, búsqueda
  ventas.php             Ventas: registrar, apartar, escanear, surtir, empacar, despachar, cancelar
  notas.php              Notas de venta: datos del cliente, precios, IVA, envío, descuento, totales, pagos y apartados
  compras.php, conteo.php, full.php, dashboard.php, alertas.php, seguridad.php, configuracion.php, catalogos.php
  permisos.php           Roles y permisos (la matriz está aquí)
  api.php                Llaves, permisos y rutas de la API
  integraciones/         cifrado, transporte (HTTP), eventos (bandeja), stock_publicado (cola y disponible_para),
                         publicaciones, mercadolibre (OAuth, importación), ml_ventas, ml_stock, ml_full,
                         ventas_externas (ventas que entran solas y avisos), woocommerce
  views/                 Pantallas; las que empiezan con _ son componentes (parcial())
integraciones/           Puntos públicos: ml_notificaciones.php, ml_callback.php, woo_webhook.php y telegram_webhook.php
cron/                    Tareas programadas (sección 2): alertas, procesar_eventos, sincronizar_stock, renovar_tokens_ml,
                         importar_publicaciones_ml, reconciliar_ordenes, reconciliar_stock, stock_full, purgar_logs
assets/                  Estilos y scripts (escaner.js: lector USB/Bluetooth y cámara para cualquier pantalla)
sql/schema.sql           Estructura completa para una instalación nueva
sql/migraciones/         Cambios para una base que ya existe (sección 7)
herramientas/            router_local.php (php -S), verificar_existencias.php, datos_prueba.php, medir_rendimiento.php,
                         consolidar-inventarios.gs (pasar las hojas de Google)
tests/                   correr.php y prueba_*.php; simuladores/ de Mercado Libre y WooCommerce
docs/                    Documento de la fase 2
```
