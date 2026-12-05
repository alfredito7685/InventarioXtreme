# Inventario Xtremechiwas · Guía de instalación y uso

App web para llevar el inventario de la bodega con lectores de código de barras (USB o Bluetooth) y con la cámara del celular.

- **Inventario:** marca, modelo, SKU, UPC, stock y stock mínimo.
- **Escanear:** entrada, salida, devolución, ajuste (conteo físico) y chequeo.
- **Alertas** que crea el equipo. Las que vienen listas son: stock mínimo, agotado, ajuste grande y **baja acelerada**. La baja acelerada avisa antes de llegar al mínimo si un producto se vende más rápido de lo normal.
- **Stock mínimo sugerido** según la venta real.
- **Historial completo:** quién movió qué, cuándo y por qué. El stock nunca se edita a mano.
- **Kits:** al vender un kit se descuenta cada pieza.
- **Complementos sin UPC:** la app genera un código interno (XC0000123) y lo imprime en etiqueta.
- **Usuarios con roles:** administrador, compras, bodega y paquetería.

Requisitos: PHP 8.1 o mayor y MySQL 8 o MariaDB 10.6. Funciona en el hosting de Hostinger que ya tienen.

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

| Rol | Puede |
|---|---|
| Administrador | Todo: importar, usuarios, deshacer cualquier movimiento, ajustes |
| Compras | Ver, entradas, chequeo, crear y editar productos, alertas, mínimos sugeridos |
| Bodega | Entradas, salidas, devoluciones, conteos, chequeo, ver alertas, deshacer lo propio (15 min) |
| Paquetería | Salidas y chequeo |

Para cambiar permisos, editen solo la lista `PERMISOS` en `app/permisos.php`.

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

## 7. Siguientes fases (ya contempladas en la estructura)

- **Conexión con la API de Mercado Libre** para las 11 cuentas: descontar stock con cada venta y mandar el stock a las publicaciones.
- **Amazon, web (WooCommerce) y notas de venta de WhatsApp** sobre el mismo stock.
- **Estudio de mercado para los mínimos:** cruzar las ventas propias con la demanda en Mercado Libre.
- **Guías de mensajería** generadas con los datos de la orden.

## 8. Estructura de archivos

```
index.php              Entrada de la app (todas las páginas)
config.example.php     Plantilla de configuración → copiar como config.php
app/                   Lógica (no accesible desde internet)
  controladores.php    Páginas y acciones
  inventario.php       Movimientos, kits, ritmo de venta
  alertas.php          Motor de alertas y correos
  permisos.php         Roles y permisos
  views/               Pantallas
assets/                Estilos, scripts y lectores de código (ZXing, JsBarcode)
cron/alertas.php       Revisión de alertas cada hora
sql/schema.sql         Estructura de la base de datos
herramientas/          Script para consolidar las hojas de Google
```
