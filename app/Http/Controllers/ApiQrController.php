<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\PedidoApiKey;
use App\Models\ApiKeyNegocio;   
use App\Models\DetallePedidoApiKey;
use Illuminate\Support\Facades\DB;

class ApiQrController extends Controller
{
    public function prueba()
    {
        return response()->json([
            'success' => true,
            'mensaje' => 'API QR de ImpulsaPay funcionando correctamente'
        ]);
    }
    

public function recibirSolicitud(Request $request)
{
    $datos = $request->validate([
        'monto' => 'required|numeric|min:1',
        'referencia_externa' => 'required|string|max:100',
    ]);

    return response()->json([
        'success' => true,
        'mensaje' => 'Solicitud recibida y validada correctamente',
        'datos_recibidos' => $datos,
    ]);
}


public function crear(Request $request)
{
    // Validar los datos recibidos
$datos = $request->validate([
    'monto' => 'required|numeric|min:1',
    'referencia_externa' => 'required|string|max:100',
    'productos' => 'nullable|array',
    'productos.*.id' => 'nullable|integer',
    'productos.*.referencia' => 'nullable|string',
    'productos.*.nombre' => 'nullable|string',
    'productos.*.cantidad' => 'nullable|integer|min:1',
    'productos.*.precio_centavos' => 'nullable|numeric|min:0',
]);

    // Obtener API Key enviada en los encabezados
    $apiKey = $request->header('X-API-KEY');

    if (!$apiKey) {
        return response()->json([
            'success' => false,
            'mensaje' => 'API Key no proporcionada'
        ], 401);
    }

    // Buscar la API Key mediante su hash
    $apiKeyHash = hash('sha256', $apiKey);

    $clave = ApiKeyNegocio::where('api_key_hash', $apiKeyHash)
        ->where('activa', true)
        ->first();

    if (!$clave) {
        return response()->json([
            'success' => false,
            'mensaje' => 'API Key inválida o revocada'
        ], 401);
    }

    // Actualizar último uso
    $clave->update([
        'ultimo_uso' => now()
    ]);

// Crear pedido y guardar productos
$pedido = DB::transaction(function () use ($datos, $clave) {

    $pedido = PedidoApiKey::create([
        'api_key_negocio_id' => $clave->id,
        'negocio_externo_id' => $clave->negocio_externo_id,
        'referencia_externa' => $datos['referencia_externa'],
        'monto' => $datos['monto'],
        'status' => 'pendiente',
    ]);

    foreach ($datos['productos'] ?? [] as $producto) {

        $cantidad = $producto['cantidad'] ?? 1;
        $precio = ($producto['precio_centavos'] ?? 0) / 100;

        $pedido->detalles()->create([
            'producto_externo_id' => $producto['id'] ?? 0,
            'referencia_producto' => $producto['referencia'] ?? '',
            'nombre_producto' => $producto['nombre'] ?? 'Producto',
            'cantidad' => $cantidad,
            'precio_unitario' => $precio,
            'subtotal' => $precio * $cantidad,
        ]);
    }

    return $pedido;
});

    return response()->json([
        'success' => true,
        'mensaje' => 'Pedido externo creado correctamente',
        'pedido_id' => $pedido->id,
        'monto' => $pedido->monto,
        'referencia_externa' => $pedido->referencia_externa,
        'status' => $pedido->status,
    ], 201);
}
public function historial()
{
    $pedidos = PedidoApiKey::query()
        ->join(
            'api_keys_negocios as a',
            'a.id',
            '=',
            'pedidos_apikey.api_key_negocio_id'
        )
        ->select(
            'pedidos_apikey.*',
            'a.nombre as nombre_negocio_externo'
        )
        ->with('detalles')
        ->orderByDesc('pedidos_apikey.created_at')
        ->paginate(10);

    return response()->json([
        'success' => true,
        'mensaje' => 'Historial consultado correctamente',
        'pedidos' => $pedidos
    ]);
}

}
