# Instrucciones para el asistente de VS Code — Split, kits virtuales y freno de llamadas de Mercado Libre

Proyecto: InventarioXtreme (PHP 8.0 en Hostinger, MariaDB). Rama: `fase-2-ventas-y-bodega`.
Tres ajustes de Mercado Libre: dos en el procesamiento de órdenes (`app/integraciones/ml_ventas.php` y relacionados) y uno en el cliente de la API (`app/integraciones/mercadolibre.php`).
**Un commit por ajuste**, con todas las pruebas en verde (`INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php`).

## Reglas

- Compatible con **PHP 8.0** (nada de `readonly`, `never`, `enum`, `foo(...)`).
- Si hace falta tocar la base: **una sola migración nueva `sql/migraciones/012_split_y_kits_ml.sql`**, idempotente,
  con el mismo estilo de la 009–011, y actualiza `sql/schema.sql`. Si no hace falta, no la crees.
- No toques `config.php`. Todas las llamadas a ML por `ml_api()`; `/shipments/*` lleva `x-format-new: true`
  (ya lo pone `ml_api()`).
- Donde la documentación no muestra la forma exacta de una respuesta, léela con tolerancia y deja `CONFIRMAR`.
- Pruebas nuevas en `tests/` con `tests/simuladores/ml_falso.php` (sin red).
- En modo **sombra** solo se anota lo que pasaría (como hoy), sin mover ventas ni stock.

---

## Ajuste 1 — División de paquetes (split de envío)

**Qué hace Mercado Libre** (guía "Envíos", sección "Crear paquetes de envío adicionales (Split de envíos)"):
cuando un envío se divide en dos cajas (`POST /shipments/{id}/split`), Mercado Libre:
- Deja el **pack original** con `"status": "cancelled"` y `"status_detail": "splitted"`.
- Deja sus **órdenes** con `"status": "cancelled"` y en `cancel_detail` el `"code": "pack_splitted"`.
- Deja el **envío original** con `"status": "cancelled"` y `"substatus": "pack_splitted"`.
- Crea **envíos nuevos** con las órdenes separadas. El envío nuevo trae `sibling_id` para relacionarlo con el
  anterior. Llegan por notificaciones de `orders_v2` y `shipments`.
- No aplica para Flex ni Full.

**Problema actual:** `ml_procesar_orden()` ve el carrito con todas sus órdenes canceladas y llama
`cancelar_venta_externa(…, 'Cancelada en Mercado Libre')`: libera lo apartado y avisa una cancelación. Después llegan
las órdenes nuevas y se crea **otra venta**. El inventario termina bien, pero bodega ve una cancelación que no existió
y la venta pierde su historial (folio, guía impresa, evidencias de Telegram, notas).

**Cómo debe quedar:**
1. Antes de cancelar, detectar el split: cualquier orden cancelada con `cancel_detail.code = "pack_splitted"`, o el
   pack con `status_detail = "splitted"`, o el envío con `substatus = "pack_splitted"`. En ese caso **no** cancelar.
2. Marcar la venta como **"En división"** (estado interno; si hace falta, columna `ml_split_desde` o una nota en
   `ventas`) **sin liberar** lo apartado, y registrar en la bitácora "Mercado Libre dividió el paquete en dos envíos".
3. Cuando lleguen las órdenes/envíos nuevos del split (mismas `order_id` originales u órdenes cuyo envío trae
   `sibling_id` apuntando al envío viejo — CONFIRMAR cuál de los dos casos usa ML: si las órdenes conservan su
   `order_id` y solo cambian de pack/envío, buscar la venta por `order_id`):
   - Si todas las órdenes del split pertenecían a la misma venta: **la venta original se conserva** y queda con
     **varios envíos** (una venta, dos guías). Guardar la relación venta ↔ envíos (tabla `ventas_envios_ml` con
     `venta_id`, `shipment_id`, `pack_id`, estado), para que Pedidos, Imprimir guías y el SLA funcionen por envío.
   - Los renglones de la venta y lo apartado **no cambian** (son las mismas piezas).
4. Pedidos muestra un distintivo **"2 envíos"** y, en la ficha, cada guía con su estado. "Imprimir guías" imprime
   las dos. La venta se considera despachada cuando todos sus envíos lo están.
5. Si pasan 24 h en "En división" sin que lleguen los envíos nuevos, crear un aviso para revisarla a mano
   (no cancelar sola).
6. Pruebas: carrito de 2 órdenes dividido → la venta no se cancela, no se libera stock, queda con 2 envíos;
   reproceso de la misma notificación no duplica; una cancelación real (sin `pack_splitted`) sigue cancelando
   como hoy; split en modo sombra solo se anota.

---

## Ajuste 2 — Kits virtuales de Mercado Libre

**Qué hace Mercado Libre** (guía "Kits virtuales"):
- Un kit es una publicación que agrupa de 2 a 6 productos (User Products) del vendedor; su stock lo calcula ML.
- **Cuando se vende un kit, ML no crea una sola orden: crea una orden por cada producto componente**, ligadas
  entre sí. Con el `order_id` de cualquiera de ellas, el recurso **`/bundle`** de órdenes regresa todas las órdenes
  relacionadas de esa venta de kit (CONFIRMAR la ruta exacta, por ejemplo `GET /orders/{order_id}/bundle` o
  `GET /bundle/{…}`; léela con tolerancia).
- El ítem kit tiene el tag de kit y el nodo `bundle` (la app ya lo detecta con `ml_es_kit()` y no le manda stock).

**Problema actual:** si las órdenes de un kit **no** vienen en el mismo `pack_id`, `ml_procesar_orden()` crea
**una venta por componente**: 2 o 3 ventas para un solo paquete, con riesgo de surtirlo dos veces o de imprimir la
guía dos veces. (Si sí vienen en el mismo pack, ya quedan juntas y no hay que cambiar nada.)

**Cómo debe quedar:**
1. Al procesar una orden, si su renglón es de un componente de kit — la orden o su ítem trae indicio de bundle/kit
   (tag, campo `bundle`, o el ítem vendido es una publicación con `kit_ml = 1`) — y la orden **no** tiene `pack_id`,
   consultar el recurso `/bundle` para obtener todas las órdenes hermanas.
2. Usar como **número de venta** un identificador estable del grupo (el id del bundle si ML lo da; si no, el menor
   `order_id` del grupo con prefijo `B`), para que todas las órdenes del kit caigan en **una sola venta**, igual que
   un carrito. Reusar la lógica de carritos (`pack_id`) en lugar de duplicarla.
3. Cada orden componente aporta su renglón (su producto ligado y su cantidad); lo apartado es la suma, como hoy en
   carritos. Comisión y costo de envío se suman por orden.
4. Cancelaciones: si se cancelan **todas** las órdenes del kit, se cancela la venta; si solo una, aviso de
   cancelación parcial (igual que en carritos).
5. Si el recurso `/bundle` falla o no responde, no perder la venta: crearla con la orden que llegó y un aviso
   "Venta de kit: revisar que no falten componentes"; al llegar la siguiente orden del mismo kit, unirla a esa venta.
6. Mostrar en la venta el distintivo **"Kit de ML"** y el título de la publicación del kit.
7. Pruebas: kit de 2 componentes sin `pack_id` → una sola venta con 2 renglones; la segunda notificación no crea otra
   venta; kit dentro de un pack → sin cambios respecto a hoy; cancelación total y parcial; `/bundle` caído → aviso y
   unión posterior.

---

## Ajuste 3 — Freno de llamadas a Mercado Libre compartido entre procesos

**Contexto:** Mercado Libre cuenta el límite de llamadas **por aplicación (Client ID) y por endpoint**, no por cuenta.
Las 11 cuentas usan la misma aplicación. Exceder el límite regresa **429** (no es un bloqueo, es "más despacio").

**Problema actual** (`app/integraciones/mercadolibre.php`, función `ml_esperar_turno()`): el freno de
`ml_llamadas_por_segundo` (5 por defecto) vive en una variable `static`, o sea **por proceso**. Como corren varios
cron a la vez (`procesar_eventos`, `sincronizar_stock`, `ml_cada_hora`, `reconciliar_*`, `stock_full`, importación),
entre todos pueden pasar de 5 por segundo sin saberlo.

**Cómo debe quedar:**
1. **Freno global en la base de datos**, compartido por todos los procesos de la app:
   - Tabla nueva (en la migración 012) `ml_cupo_llamadas` con `segundo` (INT, la marca de tiempo Unix en segundos,
     llave primaria) y `llamadas` (INT).
   - Antes de cada llamada a ML: `INSERT INTO ml_cupo_llamadas (segundo, llamadas) VALUES (?, 1)
     ON DUPLICATE KEY UPDATE llamadas = llamadas + 1`, y leer el valor resultante en la misma conexión
     (`LAST_INSERT_ID(llamadas + 1)` o un `SELECT` inmediato). Si pasa de `ml_llamadas_por_segundo`, esperar al
     siguiente segundo con `dormir()` y volver a intentar. Debe ser **atómico** (sin carreras entre procesos) y no
     abrir transacciones largas.
   - Limpieza: borrar filas de más de 1 hora en `cron/purgar_logs.php`.
2. **Pausa global ante un 429:** cuando cualquier proceso recibe 429, guardar en `ajustes_app` la clave
   `ml_pausa_hasta` = ahora + `Retry-After` (o la espera del backoff si no viene). Antes de cada llamada, todos los
   procesos respetan esa pausa. Así un 429 frena a **toda** la app unos segundos, no solo al proceso que lo recibió.
3. Mantener el backoff exponencial con jitter que ya existe y el máximo de 5 reintentos.
4. **Visibilidad** en Integraciones → Resumen: llamadas a ML en el último minuto y en la última hora, cuántos 429 en
   las últimas 24 h y si hay pausa activa. Los datos ya están en `log_integracion`; solo agregar el conteo.
5. Ajuste editable `ml_llamadas_por_segundo` en Ajustes (rango 1–20, por defecto 5), con la nota: "Mercado Libre
   cuenta el límite por aplicación; este número es para toda la app, no por cuenta".
6. **No cambia nada de cómo se ve cada cuenta en Mercado Libre:** cada llamada sigue saliendo con el token de su
   propia cuenta. Esto solo ordena la velocidad.
7. Pruebas: dos "procesos" simulados (dos conexiones PDO) no pasan juntos del límite en el mismo segundo; un 429 con
   `Retry-After: 3` hace que el siguiente intento de **otro** proceso espere; la limpieza borra filas viejas; con
   `ml_llamadas_por_segundo = 1` las llamadas quedan espaciadas un segundo.

---

## Al terminar

1. Todas las pruebas pasan.
2. Commit por ajuste con mensaje claro (son 3: split, kits, freno compartido).
3. Resume en el chat: archivos tocados, migración 012 y qué revisar con la primera cuenta real en modo sombra
   (los nuevos puntos `CONFIRMAR`).
