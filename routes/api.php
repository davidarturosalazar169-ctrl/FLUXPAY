<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

// Controllers
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\NegocioController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\TarjetaClienteController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\SesionController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\MarcaController;
use App\Http\Controllers\Api\TiendaClienteDashController;
use App\Http\Controllers\Api\RolPermisoController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\GenerarTicketController;
use App\Http\Controllers\Api\MovimientoController;
use App\Http\Controllers\StripeController;
use App\Http\Controllers\Api\InventarioController;
use App\Http\Controllers\Api\AdminNotificationController;
use App\Http\Controllers\RenderControllerPrueba;

/*
|--------------------------------------------------------------------------
| TEST
|--------------------------------------------------------------------------
*/
Route::get('/test', function () {
    return response()->json(['mensaje' => 'API funcionando']);
});

/*
|--------------------------------------------------------------------------
| AUTENTICACIÓN (PÚBLICAS)
|--------------------------------------------------------------------------
*/
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::get('/dashboard', [DashboardController::class, 'index']);

/*
|--------------------------------------------------------------------------
| RUTAS PROTEGIDAS (SANCTUM)
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {

    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::get('/admin', [AdminController::class, 'show']);
    Route::put('/admin', [AdminController::class, 'update']);

    Route::apiResource('negocios', NegocioController::class);
    Route::apiResource('productos', ProductoController::class);

    Route::apiResource('tickets', TicketController::class);
    Route::get('/inventario', [InventarioController::class, 'index']);
    Route::put('/inventario/{inventario}', [InventarioController::class, 'update']);

    Route::post('/logout', [AuthController::class, 'logout']);
});

/*
|--------------------------------------------------------------------------
| SOLO ADMIN
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'rol:1'])->group(function () {
    Route::get('/admin-negocios', [NegocioController::class, 'index']);
    Route::get('/admin/notificaciones', [AdminNotificationController::class, 'index']);
    Route::patch('/admin/notificaciones/{notification}/leer', [AdminNotificationController::class, 'markAsRead']);
    Route::patch('/admin/notificaciones/leer-todas', [AdminNotificationController::class, 'markAllAsRead']);
});
//INVENTARIO
// 2. Crea un grupo separado para el inventario del negocio (solo requiere estar autenticado)
Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/inventario', [InventarioController::class, 'index']);
    Route::get('/inventario/sincronizar', [InventarioController::class, 'sincronizar']);
    Route::get('/inventario/alertas', [InventarioController::class, 'alertasReorden']); // <-- Aquí queda perfecta
});
/*
|--------------------------------------------------------------------------
| ROLES Y PERMISOS
|--------------------------------------------------------------------------
*/
Route::get("/roles", [RolPermisoController::class, "roles"]);
Route::get("/permisos", [RolPermisoController::class, "permisos"]);
Route::get("/roles/{id}/permisos", [RolPermisoController::class, "permisosRol"]);
Route::put("/roles/{id}/permisos", [RolPermisoController::class, "guardar"]);

/*
|--------------------------------------------------------------------------
| TARJETAS
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/tarjetas', [TarjetaClienteController::class, 'listado']);
    Route::post('/tarjetas', [TarjetaClienteController::class, 'guardar']);
    Route::delete('/tarjetas/{id}', [TarjetaClienteController::class, 'eliminar']);
});

/*
|--------------------------------------------------------------------------
| CLIENTES
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/historial', [ClienteController::class, 'historialCliente']);
    Route::get('/cliente/configuracion', [ClienteController::class, 'configuracion']);
    Route::put('/cliente/actualizar', [ClienteController::class, 'actualizar']);

    Route::get('/clientes', [ClienteController::class, 'index']);
    Route::post('/clientes', [ClienteController::class, 'store']);
});

Route::put('/clientes/{id}', [ClienteController::class, 'update']);
Route::delete('/clientes/{id}', [ClienteController::class, 'destroy']);

/*
|--------------------------------------------------------------------------
| PRODUCTOS Y MARCAS
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    Route::apiResource('productos', ProductoController::class);
});

Route::apiResource('marcas', MarcaController::class);

/*
|--------------------------------------------------------------------------
| TIENDA DASHBOARD
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->prefix('tienda/dashboard')->group(function () {
    Route::get('productos', [TiendaClienteDashController::class, 'productos']);
    Route::get('ingresos', [TiendaClienteDashController::class, 'ingresos']);
    Route::get('resumen', [TiendaClienteDashController::class, 'resumen']);
    // NUEVA RUTA
    Route::get('top-productos', [TiendaClienteDashController::class, 'topProductos' ]);
    Route::get('estadisticas', [TiendaClienteDashController::class, 'estadisticas']);
     Route::get('ventas-diarias', [TiendaClienteDashController::class, 'ventasDiarias']);
     Route::get('ultimas-transacciones', [TiendaClienteDashController::class, 'ultimasTransacciones']);
    Route::get('alertas-inventario', [TiendaClienteDashController::class, 'alertasInventario']);
    
});

/*
|--------------------------------------------------------------------------
| TICKETS
|--------------------------------------------------------------------------
*/
Route::get('/tickets', [GenerarTicketController::class, 'index']);
Route::post('/tickets', [GenerarTicketController::class, 'store']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/movimientos', [MovimientoController::class, 'index']);
    Route::get('/movimientos/{id}', [MovimientoController::class, 'show']);
});

/*
|--------------------------------------------------------------------------
| STRIPE
|--------------------------------------------------------------------------
*/
Route::post('/create-payment', [StripeController::class, 'createPayment']);
Route::post('/save-movimiento', [StripeController::class, 'saveMovimiento']);
Route::get('/crear-cuenta-prueba', [StripeController::class, 'crearCuentaPrueba']);


// Asegúrate de que las rutas apunten exactamente a tu controlador
Route::post('/api/create-payment', [StripeController::class, 'createPayment']);
Route::post('/api/save-movimiento', [StripeController::class, 'saveMovimiento']);

Route::get('/render-status', [RenderControllerPrueba::class, 'renderStatus']);

use App\Http\Controllers\StripeQRController;

Route::middleware('auth:sanctum')->group(function () {

    Route::post('/crear-pedido', [StripeQRController::class, 'crearPedido']);

    Route::post('/crear-checkout', [StripeQRController::class, 'crearCheckout']);

    Route::post('/confirmar-pago-stripe', [StripeQRController::class, 'confirmarPago']);

});

// Obtener pedido desde el QR
Route::get('/pedido/{id}', [StripeQRController::class, 'obtenerPedido']);

use App\Http\Controllers\ClienteNegocioController;

/*
|--------------------------------------------------------------------------
| CLIENTES DEL NEGOCIO
|--------------------------------------------------------------------------
*/
/*
|--------------------------------------------------------------------------
| CLIENTES DEL NEGOCIO - SOLO PREMIUM
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {

    Route::get('/clientes-negocios', [
        ClienteNegocioController::class,
        'index'
    ]);

    Route::post('/clientes-negocios', [
        ClienteNegocioController::class,
        'store'
    ]);

    Route::put('/clientes-negocios/{id}', [
        ClienteNegocioController::class,
        'update'
    ]);

    Route::delete('/clientes-negocios/{id}', [
        ClienteNegocioController::class,
        'destroy'
    ]);

});


use App\Http\Controllers\PuntosClienteController;

/*
|--------------------------------------------------------------------------
| SISTEMA DE PUNTOS - SOLO PREMIUM
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {

    Route::get('/clientes-negocios/{id}/puntos', [
        PuntosClienteController::class,
        'consultar'
    ]);

    Route::post('/clientes-negocios/puntos/acumular', [
        PuntosClienteController::class,
        'acumular'
    ]);

    Route::post('/clientes-negocios/puntos/canjear', [
        PuntosClienteController::class,
        'canjear'
    ]);

    Route::get('/clientes-negocios/puntos/configuracion', [
        PuntosClienteController::class,
        'consultarConfiguracion'
    ]);

    Route::post('/clientes-negocios/puntos/configuracion', [
        PuntosClienteController::class,
        'guardarConfiguracion'
    ]);

});

use App\Http\Controllers\MetabaseController;

Route::get('/metabase/token', [MetabaseController::class, 'token']);

use App\Http\Controllers\StripeOxxoController;

Route::middleware('auth:sanctum')->post('/crear-pago-oxxo', [
    StripeOxxoController::class,
    'crear'
]);

Route::middleware('auth:sanctum')->post(
    '/oxxo/{id}/completar',
    [StripeOxxoController::class, 'completarManual']
);

Route::post(
    '/stripe/webhook-oxxo',
    [StripeOxxoController::class, 'webhookOxxo']
);

use App\Http\Controllers\ApiKeyController;

Route::prefix('integraciones')->group(function () {

    Route::post('/api-keys', [ApiKeyController::class, 'generar']);

    Route::get('/api-keys', [ApiKeyController::class, 'listar']);

    Route::put('/api-keys/{id}/revocar', [ApiKeyController::class, 'revocar']);

});

use App\Http\Controllers\ApiQrController;

Route::post('/integraciones/crear-qr', [ApiQrController::class, 'crear']);
Route::get('/integraciones/prueba-qr', [ApiQrController::class, 'prueba']);
Route::post('/integraciones/solicitar-qr', [ApiQrController::class, 'recibirSolicitud']);

use App\Http\Controllers\ApiPagoExternoController;

Route::post(
    '/integraciones/crear-pago',
    [ApiPagoExternoController::class, 'crearPago']
);
Route::post(
    '/integraciones/confirmar-pago',
    [ApiPagoExternoController::class, 'confirmarPago']
);
Route::get(
    '/integraciones/estado-pedido/{id}',
    [ApiPagoExternoController::class, 'consultarEstado']
);
Route::get(
    '/integraciones/obtener-pago/{id}',
    [ApiPagoExternoController::class, 'obtenerPago']
);
Route::post('/integraciones/stripe-webhook', [ApiPagoExternoController::class, 'webhookStripe']);
use App\Http\Controllers\SupersetController;

Route::get('/superset/guest-token', [SupersetController::class, 'guestToken']);

use App\Http\Controllers\SuscripcionController;
use App\Http\Controllers\SuscripcionStripeController;
use App\Http\Controllers\SuscripcionWebhookController;
use App\Http\Controllers\Api\DireccionController;
use App\Http\Controllers\Api\CambioPasswordController;

/*
|--------------------------------------------------------------------------
| SUSCRIPCIONES
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->get(
    '/negocio/suscripcion',
    [SuscripcionController::class, 'index']
);

Route::middleware('auth:sanctum')->post(
    '/negocio/suscripcion/checkout',
    [SuscripcionStripeController::class, 'crearCheckout']
);

Route::middleware('auth:sanctum')->post(
    '/negocio/suscripcion/recuperar',
    [SuscripcionStripeController::class, 'recuperarPago']
);

Route::post(
    '/negocio/suscripcion/webhook',
    [SuscripcionWebhookController::class, 'recibir']
);

/*
|--------------------------------------------------------------------------
| DIRECCIÓN Y CAMBIO DE CONTRASEÑA
|--------------------------------------------------------------------------
*/

Route::middleware('auth:sanctum')->group(function () {

    Route::get(
        '/negocios/{id}/direccion',
        [DireccionController::class, 'show']
    );

    Route::put(
        '/negocios/{id}/direccion',
        [DireccionController::class, 'update']
    );

    Route::put(
        '/usuario/cambiar-password',
        [CambioPasswordController::class, 'actualizar']
    );

});

Route::get(
    '/integraciones/historial',
    [ApiQrController::class, 'historial']
);