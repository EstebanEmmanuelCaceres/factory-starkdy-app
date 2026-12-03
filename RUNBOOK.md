# 🚀 Guía de Ejecución Rápida y Mantenimiento (Runbook)

Este documento contiene los pasos estandarizados y más eficientes para levantar y operar el proyecto **Sistema de Gestión Industrial (factory-starkdy-app)**, junto con el registro histórico de optimizaciones técnicas.

---

## 📋 1. Checklist Previo

Antes de ejecutar los comandos, verificar:
1. **Docker Desktop** iniciado y corriendo en Windows.
2. Archivo [`.env`](file:///c:/Users/hp/Desktop/factory-starkdy-app/.env) configurado en la raíz (si no existe, copiar desde `.env.example`).
3. Puertos libres en tu máquina:
   - Frontend: `3000`
   - Backend API: `8000`
   - Adminer: `8080`

---

## ⚡ 2. Pasos para Levantar el Proyecto

### Opción A: Modo Desarrollo con Hot-Reload (Recomendado para programar)
Permite que los cambios en el frontend (`./frontend`) se reflejen automáticamente en el navegador usando polling optimizado para Windows:

```bash
docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
```

### Opción B: Modo Producción / Standalone
Construye el bundle optimizado de Next.js (`next build` + `next start`):

```bash
docker compose up -d --build
```

---

## 🔍 3. Verificación de Servicios Activos

Una vez ejecutado el comando, comprobar que los contenedores estén saludables:

```bash
# Ver estado de los contenedores
docker compose ps
```

### Endpoints y Accesos Locales:
| Servicio | URL Local | Estado esperado |
|---|---|---|
| **Frontend** | [http://localhost:3000](http://localhost:3000) | Pantalla de Login / Dashboard |
| **Backend Health** | [http://localhost:8000/up](http://localhost:8000/up) | HTTP 200 OK |
| **API Base** | [http://localhost:8000/api](http://localhost:8000/api) | Respuesta API / Rutas activas |
| **Adminer (DB UI)** | [http://localhost:8080](http://localhost:8080) | Login DB (Server: `db`, DB/User: `.env`) |

### Credenciales de Prueba:
- **Admin**: `admin@fabrica.com` | Contraseña: `password`
- **Supervisor**: `supervisor@fabrica.com` | Contraseña: `password`
- **Operador**: `operador@fabrica.com` | Contraseña: `password`

---

## 🛠️ 4. Comandos Frecuentes y Operación Diaria

### Actualización rápida en el Servidor (Script Automatizado)
Para actualizar el proyecto en el servidor con un solo comando (descarga cambios de Git, recompila imágenes, corre migraciones y limpia caché):
```bash
./update.sh
```

### Otros comandos útiles:
```bash
# Ver logs en tiempo real
docker compose logs -f frontend
docker compose logs -f backend

# Detener los servicios sin borrar datos
docker compose stop

# Bajar servicios manteniendo volúmenes de base de datos
docker compose down

# Reiniciar backend o frontend puntualmente tras un cambio
docker compose restart backend
docker compose restart frontend

# Ejecutar migraciones o seeders de Laravel
docker compose exec backend php artisan migrate
docker compose exec backend php artisan db:seed

# Reinicio completo desde cero (¡Atención: borra volumen de base de datos!)
docker compose down -v
docker compose up -d --build
```

---

## ⚠️ 5. Resolución de Problemas Comunes

1. **Error de variables o CORS en Frontend (`NEXT_PUBLIC_API_URL`)**:
   - `NEXT_PUBLIC_API_URL` se incrusta durante la compilación.
   - Si se cambia en `.env`, es obligatorio recompilar:
     ```bash
     docker compose up -d --build frontend
     ```

2. **Puerto ocupado (3000, 8000 u 8080)**:
   - Cambiar los puertos en `.env` (`FRONTEND_PORT`, `BACKEND_PORT`, `ADMINER_PORT`) o liberar el proceso que los use con:
     ```powershell
     Get-Process -Id (Get-NetTCPConnection -LocalPort 3000).OwningProcess | Stop-Process
     ```

3. **Laravel no conecta a Postgres en el arranque inicial**:
   - El script `backend/docker-entrypoint.sh` incluye reintentos automáticos (hasta 40 intentos).
   - Verificar con `docker compose logs -f backend`.

---

## 📝 6. Bitácora de Cambios Clave y Optimizaciones Operativas

> **Instrucción para el Asistente:** Documentar en esta sección cada cambio técnico relevante (nuevos servicios, variables requeridas, cambios en scripts de build o dependencias críticas) para mantener la ejecución siempre optimizada.

| Fecha | Cambio / Optimización | Impacto en la Ejecución |
|---|---|---|
| **05/11/2026** | Creación de `RUNBOOK.md` y regla en `AGENTS.md`. | Protocolo estandarizado de levantamiento del entorno y persistencia de memoria para el asistente. |
| **05/11/2026** | Hot-Reload de desarrollo con `docker-compose.dev.yml`. | Activa `WATCHPACK_POLLING=true` para sincronización en caliente de Next.js sobre Windows/Docker sin rebuild manual. |
| **05/11/2026** | Configuración de persistencia y healthcheck en PostgreSQL 16. | Evita arranques prematuros de Laravel esperando condición `service_healthy`. |
| **05/11/2026** | Corrección de persistencia y visibilidad de `comentario` / `descripcion` en Pedidos. | Se removió `comentario` y `fecha_entrega` de `makeHidden` en `PedidoController::index`, se añadieron a la selección SQL, se creó accesor/mutador bidireccional `descripcion` en `Pedido` y sincronización en formularios y modales (`EditPedidoModal`, `PedidoDetailModal` y wizard de creación). |
| **06/11/2026** | Corrección de tipo TypeScript en `EditPedidoModal.tsx` (`current.precio`). | Resuelve fallo en Docker build (`next build`) por posible valor `null` no controlado en `pedido.precio.toString()`. |
| **06/11/2026** | Creación del script de despliegue `update.sh` y `.gitattributes`. | Automatiza pull, build docker, migraciones, optimización de Laravel y limpieza de imágenes residuales en el servidor en un solo paso. |
| **08/11/2026** | Migración `2026_11_08_000000_add_soft_deletes_e_imagenes_a_comentarios_pedido`: `deleted_at` en `comentarios_pedido` y `comentario_id` (FK nullable) en `pedido_imagenes`. Rutas nuevas: `PATCH/DELETE /api/pedidos/{id}/comentarios/{comentarioId}` (autor o admin) y `PATCH /api/pedidos/estado` (cambio de estado en lote, solo admin). `POST /api/pedidos/{id}/comentarios` acepta `imagenes[]` (multipart). | Requiere `php artisan migrate` al desplegar (lo hace `update.sh`). Las imágenes de comentarios se suben a `storage/app/public/pedidos` igual que las de la galería, y aparecen en ambos lados. |
| **08/11/2026** | Dashboard para Rol Diseñadora (ID 7 / slug `disenadora`) y Panel de Pedidos sin Imagen. | Se aisló el rol diseñadora de la lógica previa de vendedor; se ocultaron todas las cajas y métricas financieras de cobros/saldos/comisiones; se creó el componente `PedidosSinImagenPanel` con filtrado por vendedor, buscador y acción rápida para cargar planos/imágenes directo a la galería del pedido. |
| **09/11/2026** | Remoción de la feature de "Diseños Pendientes" del Dashboard. | Se eliminó la caja `PendingDesignsCard` y modal `CompleteDesignModal`, sus endpoints en Laravel (`GET /disenos-pendientes`, `POST /pedidos/{id}/completar-disenos`) y métodos asociados en `ResponsableEtapaController` y `responsable_etapas.ts`. |
| **10/11/2026** | Integración Tiendanube: ventas online → pedidos (webhook `POST /api/webhooks/tiendanube`). | Migraciones nuevas ejecutadas: `pedidos.tiendanube_order_id` (único, evita duplicados) + `pedidos.origen`, y `productos.sku` (relaciona cada producto con su par en Tiendanube; si no hay SKU se intenta por nombre exacto). Nuevas variables `TIENDANUBE_*` en `backend/laravel/.env` (se requiere `TIENDANUBE_CLIENT_SECRET` para validar la firma HMAC). El webhook procesa con bloque `try/catch` devolviendo HTTP 500 en fallo para que Tiendanube reintente. Búsqueda de clientes por email case-insensitive (`LOWER(TRIM(email))`). Detalle completo de compra volcado al campo descripción del pedido para carga manual. Soporte completo de SKU en backend (`ProductoController::store/update/index`) y frontend (`lib/products.ts` y vista/modales de productos). Comandos: `php artisan tiendanube:webhooks listar\|registrar\|borrar` y `tiendanube:importar {orden}`. Tests: `tests/Feature/TiendanubeWebhookTest.php` (15 tests passing). |
| **10/11/2026** | Descarga de Remito Proforma (PDF) en Paso 3 de creación de pedidos (`CreatePedidoModal`). | Se incorporaron `jspdf` y `jspdf-autotable` en el frontend. Se implementó `lib/remitoProformaPdf.ts` replicando con precisión el diseño corporativo de COMATE SRL / STARK DY: barra superior negra con logo, razón social, CUIT e Industria Argentina; título "REMITO PROFORMA" con nota de validez; tabla dinámica de productos con precio unitario, cantidad, total y saldo total; bloque de datos bancarios con credenciales Galicia (cuenta, CUIT, Razón Social, CBU, Alias STARKDY); y footer negro institucional. Disponible tanto en el resumen del Paso 3 (`OrderSummary`) como tras confirmar el pedido (`OrderCreated`). |
| **10/11/2026** | Desbloqueo y combinación de filtros con el buscador en el panel de pedidos. | Se eliminó el bloqueo (`disabled`) sobre los selectores de prioridad y estado al ingresar texto en el buscador de pedidos. Al comenzar a escribir en el buscador, el selector de estado se cambia automáticamente a 'Todos los estados' (`todos`) para reflejar la búsqueda global, permitiendo al usuario volver a seleccionar 'Estados Activos' o cualquier estado puntual para acotar los resultados. Se implementó soporte en el backend (`estado=activos`) y en el filtrado de frontend (`INACTIVE_ESTADOS`) para excluir completados, cancelados y enviados al buscar pedidos activos. |
| **10/11/2026** | Rediseño de sección de pedidos en Dashboard Admin: Caja de Pedidos Activos y Cargados Hoy. | Para el rol Admin en el dashboard (`/dashboard`), se reemplazó la tabla de pedidos actuales por una tarjeta/caja resumen de KPIs que expone el total de pedidos activos y pendientes (con desglose de pendientes y en fabricación) y destaca la cantidad de pedidos cargados en el día de la fecha (`created_at` hoy), con enlace directo a la vista de Pedidos. Se reacomodó el ancho de la tabla adyacente de "Completados por Cobrar" a 8 columnas. |
| **10/11/2026** | Caja contraíble de "Completados por Cobrar" (exclusiva para rol Admin). | Se implementó el estado `isUnpaidCollapsed` en el panel de Completados por Cobrar en el dashboard. Para el rol Admin la caja inicia contraída de forma compacta, mostrando el resumen de pedidos terminados con deuda y el saldo total pendiente acumulado (`totalCompletedUnpaidBalance`), permitiendo desplegar la tabla completa con un clic en la cabecera o mediante el botón de toggle con chevron animado. Para los demás roles se mantiene desplegada y fija sin alterar su flujo de trabajo. |
| **10/11/2026** | Gráfico interactivo de líneas de rendimiento diario por vendedor (Dashboard Admin). | Se creó el endpoint `GET /api/metricas/vendedores-diario` en `MetricaController` (con soporte para rango de fechas y filtro por vendedor) y la relación `pedidos()` en el modelo `User`. En el frontend se desarrolló el componente `VendedoresLineChart` con renderizado SVG interactivo, tooltip hover por día, conmutador de métrica (Plata Cobrada vs Ventas en pedidos), selectores de fecha desde/hasta, selector de vendedor, botón de mes actual y leyenda interactiva para ocultar/mostrar líneas por vendedor. Posicionado al pie del dashboard de Admin debajo de las cajas de pedidos activos y completados por cobrar. |
| **11/11/2026** | Visualización de estado de pago (completado / pendiente) sin montos para rol Encargada. | Se implementó el helper `isPedidoPagoCompletado(pedido)` en `lib/pedidos.ts`. En la vista de pedidos (`/dashboard/pedidos`), para el rol encargada se reemplazó la visualización de montos y precios por un aviso visual de 'Pago completado' o 'Pago pendiente' con soporte de ordenamiento en la columna 'Pago' y en las tarjetas móviles. En el modal de detalle (`PedidoDetailModal`), se incorporó una tarjeta destacada de aviso de estado de pago y un badge en el encabezado, preservando la restricción de confidencialidad financiera (sin exponer precios, montos pagados ni saldos). |
| **15/11/2026** | Pegado de imágenes (`Ctrl+V` / Drag & Drop) y mensaje adjunto en Comentarios de Pedidos (`PedidoComentarios.tsx`). | Se mejoró `PedidoComentarios` para capturar imágenes del portapapeles (`clipboardData.items` y `clipboardData.files`) tanto dentro del campo de comentario como en cualquier parte del modal del pedido (`PedidoDetailModal`), además de soportar arrastrar y soltar. Al pegar o seleccionar una imagen se muestra su vista previa ampliable, se enfoca automáticamente el campo de mensaje adjunto (opcional) y se permite agregar/editar el mensaje posteriormente en comentarios que solo tenían imagen. |
| **15/11/2026** | Aumento de límite de subida de archivos en PHP-FPM (`upload_max_filesize = 50M` / `post_max_size = 55M`) y optimización de arranque en `backend`. | Se agregó `/usr/local/etc/php/conf.d/uploads.ini` en `backend/Dockerfile` y `backend/docker-entrypoint.sh` para evitar el error `validation.uploaded` (`UPLOAD_ERR_INI_SIZE` por el límite de 2 MB por defecto de `php:8.3-fpm`) al subir o pegar capturas e imágenes de alta resolución en comentarios y galería (hasta 25 MB por imagen). Además, se acotó `chown`/`chmod` en `docker-entrypoint.sh` a `storage` y `bootstrap/cache` para acelerar los reinicios del contenedor y se agregó la ejecución automática de `FixSequencesSeeder` para mantener las secuencias de PostgreSQL sincronizadas. |
| **15/11/2026** | Corrección de pérdida visual de comentario al publicar con imagen en `PedidoDetailModal.tsx`. | En `PedidoDetailModal`, cuando `PedidoComentarios` ejecutaba `onChange(comentarios)` e inmediatamente `onImagenesAgregadas(imagenes)` en el mismo tick, la segunda llamada a `actualizarPedidoLocal` leía el estado `currentPedido` previo del closure (con `comentarios: []`) y pisaba el comentario recién publicado en la UI. Se incorporó `currentPedidoRef` para encadenar actualizaciones sincrónicas sin pérdida de estado. |
| **17/11/2026** | Restauración completa y reemplazo de base de datos (`factory_db (4).sql.gz`). | Se reinició por completo el esquema `public` y se importaron 35 tablas con 684 pedidos, 662 clientes, 139 productos y datos operativos actualizados. Se verificó el estado de las 40 migraciones de Laravel y se ejecutó `php artisan optimize:clear`. |
| **17/11/2026** | Optimización de consultas N+1 en `Pedido` y `Cliente` y carga priorizada en Panel de Pedidos (`/dashboard/pedidos`). | Se eliminaron más de 2.000 consultas SQL redundantes por carga que provocaban `timeout of 30000ms exceeded`: en `Pedido::getMontoPagadoAttribute()` se reutiliza la colección precargada `$this->pagos` en memoria (en lugar de ejecutar 4 queries `SUM(monto)` por pedido para `monto_pagado`, `saldo_pendiente`, `porcentaje_pagado` y `estado_pago`); en `Cliente::getTotalPedidosAttribute()` y `ClienteController` se precalcula la suma mediante `withSum` en una única consulta y se ocultan los atributos calculados de crédito sobre la relación `pedido.cliente` en los listados de pedidos; y en `frontend/app/dashboard/pedidos/page.tsx` se prioriza `fetchPedidos` sin bloquear la vista esperando los catálogos auxiliares. |
| **17/11/2026** | Nuevo Módulo de Despacho (`/dashboard/despacho`) exclusivo para roles `admin` y `encargado`. | Se agregó el endpoint `GET /api/pedidos/despacho` (`PedidoController::listosParaDespacho`) que retorna los pedidos en estado completado (`completado` / `completado_pd`) y con pago 100% completado, incluyendo los datos completos de envío del cliente (`dni`, `telefono`, `email`, `direccion`, `localidad`, `provincia`, `cp`, `observaciones`) y respetando la confidencialidad de montos para el rol `encargado`. En el frontend se incorporó la ruta `/dashboard/despacho` en `Sidebar` y `Header`, listado completo sin paginación con selección masiva por checkboxes, generación de CSV con datos del cliente (`lib/despachoCsv.ts` con BOM UTF-8 compatible con Excel) y acción masiva para marcar como `enviado`. |
| **17/11/2026** | Panel de Unidades Vendidas por Producto e Intervalo Acotado en Dashboard General con arquitectura en capas. | Se implementó en el backend una arquitectura desacoplada en 5 capas para consultar `pedido_productos`: Modelo (`App\Models\PedidoProducto` con relaciones `pedido()` y `producto()`), Repositorio (`App\Repositories\PedidoProductoRepository`), Servicio (`App\Services\UnidadesVendidasService`), FormRequest (`App\Http\Requests\UnidadesVendidasRequest`), Resources (`App\Http\Resources\UnidadesVendidasResource` y `ProductoUnidadesVendidasResource`) y Controlador (`App\Http\Controllers\Api\UnidadesVendidasController` en `GET /api/metricas/unidades-vendidas`). En el frontend se agregó el componente `UnidadesVendidasPanel.tsx` al Dashboard General con filtros por mes/año, intervalos acotados rápidos y rango de fechas. |
| **18/11/2026** | Activación de `SoftDeletes` en `Producto` y preservación en pedidos históricos con `withTrashed()`. | Se incorporó el trait `SoftDeletes` en `App\Models\Producto` y se ajustó la validación `unique` de `sku` en `ProductoController` para ignorar productos dados de baja lógicamente (`deleted_at IS NULL`). Se agregó `->withTrashed()` en `Pedido::productos()`, `PedidoProducto::producto()`, `EtapaProducto::producto()` y `PedidoLineasService` para que los productos eliminados del catálogo sigan apareciendo en todos los pedidos existentes, etapas de producción y reportes de unidades vendidas. |
| **18/11/2026** | Implementación del formato oficial de importación masiva en CSV nativo para Despacho. | Se reestructuró el exportador `frontend/lib/despachoCsv.ts` adoptando de forma pura y nativa en el navegador (vía `Blob` con BOM UTF-8) el formato CSV de 20 columnas para envíos a domicilio. Se unificó el celular en una única columna de texto completo (`cli.telefono`), y se desglosaron `Provincia`, `Localidad` y `Código Postal` en columnas individuales (`cli.provincia`, `cli.localidad`, `cli.cp`). Mantiene separación de nombre/apellido (última palabra como apellido), desglose de dirección (`calle`, `número`, `piso`, `departamento`), paquete guardado en `caja 30`, peso en `1000gr` y valor declarado en `$35000`. |
| **18/11/2026** | Corrección de cálculo de Variación % en Panel de Unidades Vendidas (Dashboard Admin). | Se ajustó la lógica en `UnidadesVendidasService.php` para que, cuando el intervalo seleccionado alcance o sobrepase el mes corriente en curso (incompleto), la columna de variación porcentual calcule la comparación entre el último mes cerrado (mes anterior al corriente) y el anterior a ese (ej. Octubre vs Septiembre en lugar de Noviembre incompleto vs Octubre). Se añadieron tests unitarios en `backend/laravel/tests/Unit/UnidadesVendidasServiceTest.php` y se actualizó el texto descriptivo y memoización de columnas en `frontend/components/UnidadesVendidasPanel.tsx`. |
| **19/11/2026** | Ajuste de columnas en el CSV de Despacho (`frontend/lib/despachoCsv.ts`). | Se unificaron las 4 columnas de domicilio (`Calle`, `Número`, `Piso`, `Departamento`) en una única columna `Dirección *` con `cli.direccion` completo, manteniendo `Provincia *`, `Localidad *` y `Código Postal *` en columnas separadas, y se configuró la columna `Numero Interno` con el nombre de la empresa (`cli.nombre_empresa`). El archivo pasa a 17 columnas (7 Características, 5 Destinatario, 5 Domicilio destino) y se actualizó la descripción en `frontend/app/dashboard/despacho/page.tsx`. |
| **23/11/2026** | **Reposiciones.** Migración `2026_11_23_000000_add_reposicion_to_pedidos_table`: columnas `tipo` (`venta`/`reposicion`, default `venta`), `pedido_origen_id` (FK a `pedidos`, `ON DELETE RESTRICT`) y `motivo_reposicion`, con 5 CHECK en Postgres (una reposición siempre tiene origen y motivo, y precio 0). Ruta nueva `POST /api/pedidos/{id}/reposicion` (admin y encargado/a). `GET /api/pedidos` acepta `?tipo=`. | Requiere `php artisan migrate` (lo hace `update.sh`); los pedidos existentes quedan como `venta`. Las reposiciones (código `DV-<número>-<n>`) no reciben pagos y no cuentan en métricas ni en unidades vendidas. |
| **25/11/2026** | Tiendanube por polling: comando `tiendanube:sincronizar` cada 5 min (proceso `scheduler` en `supervisord.conf`). | Las aplicaciones a medida no tienen client secret, así que los webhooks se rechazan por firma inválida. El comando trae las órdenes modificadas en las últimas 24 h y crea los pedidos de las **pagadas** (idempotente; las canceladas cancelan el pedido existente). Requiere **rebuild de la imagen backend** (`docker compose up -d --build backend`) porque `supervisord.conf` va dentro de la imagen. Opciones: `--horas=N` (recuperar ventas viejas), `--por-pagina=N`. Tests: `tests/Feature/TiendanubeSincronizarTest.php`. |
| **26/11/2026** | Activación de webhooks de Tiendanube con app Partner (`order/created`, `order/paid`, `order/cancelled`) y ajuste de polling de respaldo a cada 30 min (`routes/console.php`). | Con la app de Partner se obtiene `TIENDANUBE_CLIENT_SECRET` y token con `read_orders`, permitiendo validar la firma HMAC en tiempo real en `POST /api/webhooks/tiendanube`. El scheduler `tiendanube:sincronizar` pasa de `everyFiveMinutes()` a `everyThirtyMinutes()` como respaldo idempotente ante reinicios o entregas fallidas. |
| **26/11/2026** | **Reposición solo desde pedidos Enviados** (`Pedido::ESTADOS_REPONIBLES`, validado en `ReposicionService`; otro estado devuelve 422 en `pedido`). En el front el botón "Crear reposición" también está en el modal de detalle, a la izquierda de "Editar Pedido". | Sin migraciones ni variables nuevas. Una reposición recién creada queda `pendiente`, así que no se puede volver a reponer hasta que se envíe. |
| **26/11/2026** | **Caja "Completados sin Datos de Envío"** en el dashboard del vendedor. Ruta nueva `GET /api/pedidos/completados-sin-datos` (vendedor: solo sus pedidos; resto de roles: todos). La regla de qué datos exige el envío está en `Cliente::DATOS_ENVIO` (teléfono, DNI, email, dirección, provincia, localidad y CP; vacío o `-` cuentan como no cargado). | Sin migraciones. Para cambiar qué datos se exigen se edita esa constante. La caja de "Completados por Cobrar" avisa cuántos de sus pedidos también están sin datos. |
| **26/11/2026** | **Prioridades reducidas a `normal` y `alta`, y se elimina el estado `completado_pd`.** Migración `2026_11_26_000000_simplificar_prioridades_y_estados_de_pedidos` (solo datos): `baja` → `normal`, `critica` → `alta` en `pedidos.prioridad`, y `completado_pd` → `completado` en todo `pedido_historial_estado`. Las validaciones (crear, editar y reposición) usan `Pedido::PRIORIDADES`. | Requiere `php artisan migrate` (lo hace `update.sh`). **No se puede revertir** (el `down()` está vacío): conviene un backup de la base antes de migrar en producción. Los pedidos que estaban en `completado_pd` pasan a `completado` y siguen apareciendo en "Completados por Cobrar" si tienen saldo. |
| **26/11/2026** | **Botón "Regenerar etapas" (solo admin)** en cada producto del detalle del pedido. Ruta nueva `POST /api/pedidos/{id}/productos/{productoId}/regenerar-etapas` (middleware `admin`), que usa `PedidoWorkflowService::regenerarEtapasDeProducto`. Aplica al pedido las etapas que el producto tiene hoy, en cualquier estado (incluidos enviado y completado), y recalcula bloqueos y estado. | Sin migraciones. Agrega las etapas nuevas y quita las que no empezaron; las iniciadas o completadas se conservan. Si el pedido estaba `completado` y se agrega una etapa, vuelve a `en_progreso`. |
| **28/11/2026** | **Remito en PDF de pedidos completados.** Dependencia nueva `setasign/fpdf` (composer). Migración `2026_11_28_000000_create_remitos_table` (una fila por pedido). Rutas nuevas `POST /api/pedidos/{id}/remito` (genera una sola vez; si ya existe devuelve el guardado) y `GET /api/pedidos/{id}/remito` (descarga), solo admin y encargado, y solo con el pedido en estado `completado`. `GET /api/pedidos` y `GET /api/pedidos/{id}` suman `remito_exists`. El emisor, el logo y la marca de agua se configuran en `config/remito.php` y `resources/remito/`. | **Requiere `composer install` en el servidor** (el entrypoint solo lo corre si falta `vendor/`; ya está en el paso 4b de `update.sh`, pero si se despliega a mano: `docker compose exec -T backend composer install --no-interaction --optimize-autoloader`) y `php artisan migrate`. Los PDF quedan en `backend/laravel/storage/app/private/remitos/`: no se sirven por HTTP (nginx solo expone `storage/app/public`) y git los ignora, pero **conviene incluir esa carpeta en los backups**. Si se borra un PDF, se rehace solo al descargar. |
| **30/11/2026** | **Catálogo Tiendanube con variantes y sincronización por webhook/API.** Migración `2026_11_30_000001_add_tiendanube_y_variantes_to_productos`: agrega `tiendanube_product_id` y `tiendanube_handle` a `productos` y crea la tabla `producto_variantes` (precio exacto por combinación de atributos, `precio_promocional`, `sku`, `stock`, `tiendanube_variant_id`). Nuevos comandos `tiendanube:importar-csv` y `tiendanube:sincronizar-productos`. `TiendanubeWebhookController` y `tiendanube:webhooks` ahora soportan `product/created`, `product/updated` y `product/deleted`. `TiendanubeOrderImporter` resuelve ítems por `tiendanube_variant_id`/`tiendanube_product_id` y carga sus atributos. En frontend, `ProductDrawer` autocompleta el precio según la variante elegida. | Requiere `php artisan migrate` (lo hace `update.sh`). Se reemplazaron los 143 productos anteriores (baja lógica, preservando pedidos históricos) por los 55 productos visibles (327 variantes) del CSV de Tiendanube. Para activar los webhooks de productos ejecutar `php artisan tiendanube:webhooks registrar`; si la app de Tiendanube no tiene client secret, usar `php artisan tiendanube:sincronizar-productos`. Tests: `tests/Feature/TiendanubeProductoTest.php`. |
| **01/12/2026** | **Remitos en lote desde Despacho y actualización de datos de emisor.** Se actualizó el emisor en `config/remito.php` a `COMATE SRL` / CUIT `30716010690`. Se agregó `POST /api/pedidos/remitos/descargar` (solo admin y encargado) para generar los remitos faltantes de una selección de pedidos completados y devolver un único PDF combinado (un remito por página). `GET /api/pedidos/despacho` ahora incluye `remito_exists`. En el frontend de Despacho (`/dashboard/despacho`) se agregó acción individual de remito por fila y el botón masivo **Descargar remitos** cuando hay checkboxes seleccionados. | No requiere nuevas migraciones ni dependencias. Si en producción hay caché de rutas/configuración activa, ejecutar `php artisan config:clear && php artisan route:clear` (o recachear) tras desplegar, y rebuildear el contenedor de `frontend`. Los remitos ya generados previamente en `storage/app/private/remitos/` conservan el encabezado anterior salvo que se eliminen para que se regeneren al descargar. |
| **01/12/2026** | **Endurecimiento del catálogo Tiendanube, `SoftDeletes` y merge de `main` en `integracion-tienda-nube`.** Migración `2026_12_01_000001_make_productos_unique_indexes_partial`: convierte `productos.sku`, `tiendanube_product_id` y `tiendanube_handle` a índices únicos parciales (`WHERE deleted_at IS NULL`) para permitir reutilizar claves tras baja lógica. **Backend (`SoftDeletes`)**: `EtapaProductoController::index` y `ProductoImagen::producto()` con `withTrashed()`; `PedidoController::store` rechaza productos archivados y `update` solo permite activos o ya adjuntos al pedido. **Tiendanube**: `tiendanube:importar-csv` convierte automáticamente CSV Windows-1252/Latin-1 → UTF-8 y resguarda `--reemplazar` si no se importa ningún producto; `TiendanubeProductImporter` agrega `lockForUpdate()` y restauración atómica segura al reemplazar variantes; `TiendanubeWebhookController` trata HTTP 404 en `product/created\|updated` como baja lógica (HTTP 200); `routes/console.php` suma polling horario de respaldo `tiendanube:sincronizar-productos` (sin `--reemplazar`). **Frontend**: badge `Archivado` en `PedidoDetailModal` y `EditPedidoModal`, resolución estable de productos archivados en pedidos existentes, búsqueda por SKU de producto/variante (`productMatchesQuery`), corrección de paginación en `/dashboard/productos` y fixes de precio/cantidad y variantes `$0` en `CreatePedidoModal` y `ProductDrawer`. | **Pasos de despliegue / cutover cuando se decida aplicar sobre la BD** (hacer backup previo): 1) `docker compose exec -T backend php artisan migrate` (aplica `2026_11_30_000001` y `2026_12_01_000001`), 2) carga inicial reemplazando productos previos por baja lógica con `docker compose exec -T backend php artisan tiendanube:importar-csv <ruta.csv> --reemplazar` (o `php artisan tiendanube:sincronizar-productos --reemplazar` desde la API), 3) activar webhooks de productos con `docker compose exec -T backend php artisan tiendanube:webhooks registrar`, y 4) rebuildear `frontend` (`docker compose up -d --build frontend`) para incorporar los cambios de UI. Tests: `ProductoSoftDeleteTest`, `TiendanubeProductoTest`, `TiendanubeWebhookTest` y `TiendanubeSincronizarTest`. |
| **01/12/2026** | **Valor personalizado (`permite_personalizado` + `placeholder`) en atributos de tipo `opciones`.** **Backend**: `AtributosProducto` valida y normaliza `permite_personalizado` (booleano) y `placeholder` (hasta 120 caracteres) en atributos `opciones` (aplicado en `ProductoController::store/update`); `PedidoLineasService::normalizar()` acepta y guarda valores personalizados verbatim cuando `permite_personalizado === true` (y se reflejan en comentarios y remitos vía `etiquetarAtributos()`); `TiendanubeProductImporter::guardarNormalizado()` preserva automáticamente `permite_personalizado`, `placeholder` y `prefijo_etiqueta` de atributos existentes por `clave` en webhooks, `tiendanube:sincronizar-productos` y `tiendanube:importar-csv`. **Frontend**: toggle *"Permitir valor personalizado (Otra...)"* y placeholder en `AtributoCard`, chip `"Otra..."` con input de texto y validación de vacío en `AtributosLineaFields`, `ProductDrawer` (con hint de precio manual al usar valor personalizado) y `EditPedidoModal` (reabre valores guardados fuera de catálogo en modo personalizado). | Sin migraciones ni nuevas variables de entorno (se almacena en `productos.atributos` JSONB). Requiere rebuildear `frontend` en producción para habilitar la UI `"Otra..."`. Tests: `tests/Feature/AtributosPersonalizadosTest.php`. |
| **01/12/2026** | **Eliminación de autoasignación de etapas por defecto, copiado de etapas, paginación 60 y mejoras UI.** **Backend**: se desregistró y eliminó `ProductoObserver` (`AppServiceProvider`) y se quitó `$producto->asignarEtapasPorDefecto()` en `TiendanubeProductImporter`, de modo que los productos nuevos nacen con 0 etapas; `ProductoController` expone `tiene_etapas_personalizadas`, `etapas_count` y soporte `?incluir_archivados=1` (manteniendo `tieneEtapasPersonalizadas() === false` tanto para productos sin etapas como para legacy con solo `diseño`/`produccion`/`finalizado`). **Frontend**: paginación de `/dashboard/productos` ampliada a 60 ítems por página; resaltado rojizo y badge diferenciado (`Sin etapas` / `Solo etapas default`) para productos sin etapas personalizadas; componente `CopyProductStagesControl` para copiar etapas y dependencias desde cualquier producto activo o archivado; grilla de 2 columnas en `PaymentMethodField` del carrito de pedidos. | Sin migraciones ni variables nuevas. Si hay caché de proveedores/clases activa en producción, ejecutar `php artisan optimize:clear` tras desplegar y rebuildear `frontend`. Los productos nuevos no tienen tareas de producción hasta que se les configuren o copien etapas. Tests: `ProductoDefaultEtapasTest` y `ProductoEtapasPersonalizadasTest`. |
| **02/12/2026** | **Scheduler diario de productos (12:00 AR) y Panel de Comandos Tiendanube (solo Admin).** Se programó `tiendanube:sincronizar-productos` todos los días a las `12:00` (`America/Argentina/Buenos_Aires`) en `routes/console.php`. Se crearon las rutas `GET /api/admin/comandos` y `POST /api/admin/comandos/ejecutar` (`TiendanubeCommandController`, lista blanca estricta de los 5 comandos Tiendanube con validación de parámetros y carga de archivo CSV). En frontend se agregó la sección `/dashboard/comandos` en `Sidebar` y `Header` con formularios, confirmaciones para acciones destructivas y consola de salida. | Sin migraciones ni variables nuevas. Permite operar todos los comandos de Tiendanube (`sincronizar-productos`, `sincronizar`, `importar`, `webhooks`, `importar-csv`) desde el navegador sin acceso SSH. Tests: `tests/Feature/AdminTiendanubeComandosTest.php` (7 tests passing). |
