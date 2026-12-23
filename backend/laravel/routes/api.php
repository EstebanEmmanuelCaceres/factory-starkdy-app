<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProductoController;
use App\Http\Controllers\Api\EtapaController;
use App\Http\Controllers\Api\EtapaProductoController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\PedidoController;
use App\Http\Controllers\Api\RemitoController;
use App\Http\Controllers\Api\GuiaController;
use App\Http\Controllers\Api\ResponsabilidadController;
use App\Http\Controllers\Api\ResponsableEtapaController;
use App\Http\Controllers\Api\OperarioTaskController;
use App\Http\Controllers\Api\EtapaDependenciaController;
use App\Http\Controllers\Api\PagoController;
use App\Http\Controllers\Api\NotificacionController;
use App\Http\Controllers\Api\MetricaController;
use App\Http\Controllers\Api\UnidadesVendidasController;
use App\Http\Controllers\Api\Admin\CobroController;
use App\Http\Controllers\Api\Admin\MercadoLibreOAuthController;
use App\Http\Controllers\Api\Admin\NotificacionConfigController;
use App\Http\Controllers\Api\Admin\TiendanubeCommandController;
use App\Http\Controllers\Api\ProductoImagenController;
use App\Http\Controllers\Api\PedidoImagenController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\CategoriaController;
use App\Http\Controllers\Api\MercadoLibreWebhookController;
use App\Http\Controllers\Api\TiendanubeWebhookController;
use App\Http\Controllers\Api\WhatsappWebhookController;
use App\Http\Controllers\Api\WhatsappNumeroController;
use App\Http\Controllers\Api\MetaCampaniaController;
use App\Http\Controllers\Api\ProduccionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — Sistema Fábrica
|--------------------------------------------------------------------------
*/

// ── Rutas de autenticación (públicas) ───────────────────────────────
Route::prefix('auth')->group(function () {
    Route::post('/login',    [AuthController::class, 'login'])->name('api.auth.login');
    Route::post('/register', [AuthController::class, 'register'])->name('api.auth.register');
});

// ── Webhook de Tiendanube (público: se autentica con la firma HMAC del body) ──
Route::post('/webhooks/tiendanube', TiendanubeWebhookController::class)->name('api.webhooks.tiendanube');

// ── Mercado Libre (webhook público y callback OAuth) ────────────────
Route::post('/webhooks/mercadolibre', MercadoLibreWebhookController::class)->name('api.webhooks.mercadolibre');
Route::get('/mercadolibre/oauth/callback', [MercadoLibreOAuthController::class, 'callback'])->name('api.mercadolibre.oauth.callback');

// ── Webhook de WhatsApp Cloud API (público: verificación por token y firma HMAC) ──
Route::get('/webhooks/whatsapp', [WhatsappWebhookController::class, 'verify'])->name('api.webhooks.whatsapp.verify');
Route::post('/webhooks/whatsapp', [WhatsappWebhookController::class, 'handle'])->name('api.webhooks.whatsapp.handle');

// ── Rutas protegidas (requieren token Sanctum) ───────────────────────
Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
        Route::get('/me', [AuthController::class, 'me'])->name('api.auth.me');
    });

    Route::get('/users', [AuthController::class, 'users'])->name('api.users.index');

    // ── Módulo de Administración de Usuarios (Solo Admin) ───────────
    Route::middleware('admin')->prefix('admin')->group(function () {
        Route::get('users', [UserController::class, 'index']);
        Route::post('users', [UserController::class, 'store']);
        Route::get('users/{id}', [UserController::class, 'show']);
        Route::patch('users/{id}', [UserController::class, 'update']);
        Route::patch('users/{id}/role', [UserController::class, 'changeRole']);
        Route::patch('users/{id}/password', [UserController::class, 'changePassword']);
        Route::delete('users/{id}', [UserController::class, 'destroy']);
        Route::get('roles', [UserController::class, 'roles']);

        // Cobros (CRUD solo admin; cancelar = anular, no se borran)
        Route::get('cobros', [CobroController::class, 'index']);
        Route::post('cobros', [CobroController::class, 'store']);
        // 'buscar' y 'exportar' van antes de {cobro} para que no se tomen como un id
        Route::get('cobros/buscar', [CobroController::class, 'search']);
        Route::get('cobros/exportar', [CobroController::class, 'export']);
        Route::get('cobros/{cobro}', [CobroController::class, 'show']);
        Route::patch('cobros/{cobro}', [CobroController::class, 'update']);
        Route::patch('cobros/{cobro}/cancelar', [CobroController::class, 'cancel']);

        // Comandos de integración Tiendanube / Mercado Libre (solo admin)
        Route::get('comandos', [TiendanubeCommandController::class, 'index']);
        Route::post('comandos/ejecutar', [TiendanubeCommandController::class, 'ejecutar']);

        // Integración OAuth Mercado Libre (solo admin)
        Route::get('mercadolibre/estado', [MercadoLibreOAuthController::class, 'estado']);
        Route::get('mercadolibre/auth-url', [MercadoLibreOAuthController::class, 'authUrl']);
        Route::delete('mercadolibre/desconectar', [MercadoLibreOAuthController::class, 'desconectar']);

        // Configuración de notificaciones por rol y por usuario (solo admin)
        Route::get('notificaciones/configuracion', [NotificacionConfigController::class, 'index']);
        Route::patch('notificaciones/configuracion/roles/{role}', [NotificacionConfigController::class, 'updateRol']);
        Route::patch('notificaciones/configuracion/usuarios/{user}', [NotificacionConfigController::class, 'updateUsuario']);
        Route::delete('notificaciones/configuracion/usuarios/{user}/overrides', [NotificacionConfigController::class, 'resetOverridesUsuario']);
    });

    // ── Módulos de fábrica ──────────────────────────────
    Route::get('productos', [ProductoController::class, 'index']);
    Route::post('productos', [ProductoController::class, 'store']);
    Route::get('productos/{id}', [ProductoController::class, 'show']);
    Route::patch('productos/{id}', [ProductoController::class, 'update']);
    Route::delete('productos/{id}', [ProductoController::class, 'destroy']);

    // ── Imágenes de Productos ─────────────────────────────────────
    Route::get('productos/{id}/imagenes', [ProductoImagenController::class, 'index']);
    Route::post('productos/{id}/imagenes', [ProductoImagenController::class, 'store']);
    Route::patch('productos/{id}/imagenes/{imagenId}/principal', [ProductoImagenController::class, 'setPrincipal']);
    Route::delete('productos/{id}/imagenes/{imagenId}', [ProductoImagenController::class, 'destroy']);
    Route::post('productos/{id}/imagenes/reordenar', [ProductoImagenController::class, 'reorder']);

    // ── Catálogo Maestro de Etapas ─────────────────────────────────
    Route::get('etapas', [EtapaController::class, 'index']);
    Route::post('etapas', [EtapaController::class, 'store']);
    Route::get('etapas/{id}', [EtapaController::class, 'show']);
    Route::patch('etapas/{id}', [EtapaController::class, 'update']);
    Route::delete('etapas/{id}', [EtapaController::class, 'destroy']);

    // ── Categorías ──────────────────────────────────────────────────
    Route::get('categorias', [CategoriaController::class, 'index']);
    Route::post('categorias', [CategoriaController::class, 'store']);
    Route::get('categorias/{id}', [CategoriaController::class, 'show']);
    Route::patch('categorias/{id}', [CategoriaController::class, 'update']);
    Route::put('categorias/{id}', [CategoriaController::class, 'update']);
    Route::delete('categorias/{id}', [CategoriaController::class, 'destroy']);

    // ── Etapas de un Producto (NxN - etapas_productos) ────────────
    Route::get('productos/{id}/etapas', [EtapaProductoController::class, 'index']);
    Route::post('productos/{id}/etapas/sync', [EtapaProductoController::class, 'sync']);

    // ── Dependencias entre Etapas ──────────────────────────────────
    Route::get('etapa-dependencias', [EtapaDependenciaController::class, 'index']);
    Route::post('etapa-dependencias', [EtapaDependenciaController::class, 'store']);
    Route::delete('etapa-dependencias/{id}', [EtapaDependenciaController::class, 'destroy']);

    // ── Clientes ──────────────────────────────────────────────────
    Route::get('clientes', [ClienteController::class, 'index']);
    Route::post('clientes', [ClienteController::class, 'store']);
    // 'saldos-pendientes' va antes de {id} para que no se tome como un id
    Route::get('clientes/saldos-pendientes', [ClienteController::class, 'saldosPendientes']);
    Route::get('clientes/{id}', [ClienteController::class, 'show']);
    Route::patch('clientes/{id}', [ClienteController::class, 'update']);
    Route::delete('clientes/{id}', [ClienteController::class, 'destroy']);

    // ── Pedidos ───────────────────────────────────────────────────
    Route::get('pedidos', [PedidoController::class, 'index']);
    Route::post('pedidos', [PedidoController::class, 'store']);
    Route::get('pedidos/completados-por-cobrar', [PedidoController::class, 'completadosPorCobrar']);
    Route::get('pedidos/completados-sin-datos', [PedidoController::class, 'completadosSinDatos']);
    Route::get('pedidos/despacho', [PedidoController::class, 'listosParaDespacho']);
    Route::post('pedidos/remitos/descargar', [RemitoController::class, 'lote']); // genera faltantes y baja PDF combinado, admin y encargado/a
    // 'progreso' va antes de {id} para que no se tome como un id
    Route::get('pedidos/progreso', [PedidoController::class, 'progresos']);
    Route::patch('pedidos/estado', [PedidoController::class, 'cambiarEstado']); // en lote, solo admin
    Route::get('pedidos/{id}/progreso', [PedidoController::class, 'progreso']);
    Route::get('pedidos/{id}', [PedidoController::class, 'show']);
    Route::patch('pedidos/{id}', [PedidoController::class, 'update']);
    Route::patch('pedidos/{id}/atribucion', [PedidoController::class, 'actualizarAtribucion']);
    Route::delete('pedidos/{id}', [PedidoController::class, 'destroy']);
    Route::post('pedidos/{id}/generar-tareas', [PedidoController::class, 'generarTareasManual']);
    Route::post('pedidos/{id}/reposicion', [PedidoController::class, 'crearReposicion']); // admin y encargado/a
    Route::post('pedidos/{id}/remito', [RemitoController::class, 'store']); // genera el PDF una sola vez, admin y encargado/a
    Route::get('pedidos/{id}/remito', [RemitoController::class, 'show']);   // descarga el PDF guardado
    Route::post('pedidos/{id}/guia', [GuiaController::class, 'store']);      // carga o reemplaza la guía en PDF, admin y encargado/a
    Route::get('pedidos/{id}/guia', [GuiaController::class, 'show']);        // descarga: admin, encargado/a, diseñador/a y el vendedor del pedido
    Route::delete('pedidos/{id}/guia', [GuiaController::class, 'destroy']);  // quita la guía, admin y encargado/a
    Route::post('pedidos/{id}/productos/{productoId}/completar-etapas', [PedidoController::class, 'completarEtapasProducto']);
    Route::post('pedidos/{id}/productos/{productoId}/regenerar-etapas', [PedidoController::class, 'regenerarEtapasProducto'])->middleware('admin');
    Route::get('pedidos/{id}/comentarios', [PedidoController::class, 'getComentarios']);
    Route::post('pedidos/{id}/comentarios', [PedidoController::class, 'addComentario']);
    Route::patch('pedidos/{id}/comentarios/{comentarioId}', [PedidoController::class, 'updateComentario']);
    Route::delete('pedidos/{id}/comentarios/{comentarioId}', [PedidoController::class, 'deleteComentario']);
    Route::get("clientes-with-pedidos", [ClienteController::class, 'clientesWithPedidos']);

    // ── Imágenes de Pedidos ───────────────────────────────────────
    Route::get('pedidos/{id}/imagenes', [PedidoImagenController::class, 'index']);
    Route::post('pedidos/{id}/imagenes', [PedidoImagenController::class, 'store']);
    Route::patch('pedidos/{id}/imagenes/{imagenId}/principal', [PedidoImagenController::class, 'setPrincipal']);
    Route::delete('pedidos/{id}/imagenes/{imagenId}', [PedidoImagenController::class, 'destroy']);
    Route::post('pedidos/{id}/imagenes/reordenar', [PedidoImagenController::class, 'reorder']);

    // ── Notificaciones internas ───────────────────────────────────
    Route::get('notificaciones', [NotificacionController::class, 'index']);
    Route::get('notificaciones/no-leidas', [NotificacionController::class, 'noLeidas']);
    Route::patch('notificaciones/leer-todas', [NotificacionController::class, 'marcarTodasLeidas']);
    Route::patch('notificaciones/{id}/leer', [NotificacionController::class, 'marcarLeida']);

    // ── Pagos de Pedidos ───────────────────────────────────────────
    Route::get('cobros/{cobro}', [PagoController::class, 'show']);
    Route::post('pagos/comprobante', [PagoController::class, 'uploadComprobante']);
    Route::get('pedidos/{pedido}/pagos', [PagoController::class, 'index']);
    Route::post('pedidos/{pedido}/pagos', [PagoController::class, 'store']);
    Route::patch('pagos/{pago}', [PagoController::class, 'update']);
    Route::delete('pagos/{pago}', [PagoController::class, 'destroy']);

    // ── Métricas ──────────────────────────────────────────────────
    Route::get('metricas/cobros', [MetricaController::class, 'cobros']);
    Route::get('metricas/vendedores-diario', [MetricaController::class, 'vendedoresDiario']);
    Route::get('metricas/unidades-vendidas', [UnidadesVendidasController::class, 'index']);
    Route::get('metricas/campanias', [MetricaController::class, 'campanias'])->middleware('admin');

    // ── Producción: tablero en vivo, tiempos e historial ──────────
    Route::prefix('produccion')->group(function () {
        Route::get('tablero', [ProduccionController::class, 'tablero']);
        Route::get('movimiento', [ProduccionController::class, 'movimiento']);
        Route::get('actividad', [ProduccionController::class, 'actividad']);
        Route::get('tiempos', [ProduccionController::class, 'tiempos']);
        Route::get('historial', [ProduccionController::class, 'historial']);
        Route::get('configuracion', [ProduccionController::class, 'configuracion']);
        Route::patch('configuracion', [ProduccionController::class, 'actualizarConfiguracion']);
    });
    Route::get('familias-producto', [ProduccionController::class, 'familias']);

    // ── Meta Ads (catálogo de campañas para selectores) ───────────
    Route::get('meta/campanias', [MetaCampaniaController::class, 'index']);

    // ── Administración de números WhatsApp (solo admin) ───────────
    Route::middleware('admin')->group(function () {
        Route::get('whatsapp-numeros', [WhatsappNumeroController::class, 'index']);
        Route::patch('whatsapp-numeros/{id}', [WhatsappNumeroController::class, 'update']);
    });

    // ── Responsabilidades ──────────────────────────────────────────
    Route::get('responsabilidades', [ResponsabilidadController::class, 'index']);
    Route::post('responsabilidades', [ResponsabilidadController::class, 'store']);
    Route::get('responsabilidades/{id}', [ResponsabilidadController::class, 'show']);
    Route::patch('responsabilidades/{id}', [ResponsabilidadController::class, 'update']);
    Route::delete('responsabilidades/{id}', [ResponsabilidadController::class, 'destroy']);

    // ── Gestión de Responsables de Etapa (Supervisor/Encargado) ───
    Route::get('responsables-etapas', [ResponsableEtapaController::class, 'index']);
    Route::post('responsables-etapas', [ResponsableEtapaController::class, 'store']);
    Route::delete('responsables-etapas/{id}', [ResponsableEtapaController::class, 'destroy']);
    Route::post('responsables-etapas/{id}/start', [OperarioTaskController::class, 'start']);
    Route::post('responsables-etapas/{id}/cancel', [OperarioTaskController::class, 'cancel']);
    Route::post('responsables-etapas/{id}/complete', [OperarioTaskController::class, 'complete']);
    Route::post('responsables-etapas/{id}/uncomplete', [OperarioTaskController::class, 'uncomplete']);

    // ── Panel del Operario ─────────────────────────────────────────
    Route::prefix('operario')->group(function () {
        Route::get('tasks', [OperarioTaskController::class, 'index']);
        Route::get('tasks/por-categoria', [OperarioTaskController::class, 'tasksPorCategoria']);
        Route::post('tasks/{id}/start', [OperarioTaskController::class, 'start']);
        Route::post('tasks/{id}/cancel', [OperarioTaskController::class, 'cancel']);
        Route::post('tasks/{id}/complete', [OperarioTaskController::class, 'complete']);
        Route::post('tasks/{id}/uncomplete', [OperarioTaskController::class, 'uncomplete']);
        Route::get('historial', [OperarioTaskController::class, 'historial']);
    });
});
