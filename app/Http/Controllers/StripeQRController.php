<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Stripe\Stripe;
use Stripe\PaymentIntent;
use App\Models\Negocio;

class StripeQRController extends Controller
{

    private function obtenerNegocioUsuario(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return null;
        }

        return Negocio::where('iduser', $user->id)->first();
    }

    // CREAR PEDIDO ANTES DEL QR
    public function crearPedido(Request $request)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'message' => 'No se encontró un negocio asociado al usuario.'
            ], 404);
        }

        $pedido = DB::table('pedidos')->insertGetId([
            'negocio_id' => $negocio->id,
            'user_id' => $request->user()->id,
            'total' => $request->total,
            'status' => 'pendiente',
            'created_at' => now(),
            'updated_at' => now()
        ]);

        foreach ($request->productos as $producto) {
            DB::table('pedido_detalles')->insert([
                'pedido_id' => $pedido,
                'producto_nombre' => $producto['nombre'],
                'cantidad' => $producto['cantidad'],
                'precio' => $producto['precio'],
                'created_at' => now(),
                'updated_at' => now()
            ]);
        }

        return response()->json([
            'pedido_id' => $pedido
        ]);
    }

    // OBTENER PEDIDO DESDE EL QR
    public function obtenerPedido($id)
    {
        $pedido = DB::table('pedidos')
            ->where('id', $id)
            ->first();

        $productos = DB::table('pedido_detalles')
            ->where('pedido_id', $id)
            ->get();

        return response()->json([
            "pedido" => $pedido,
            "productos" => $productos
        ]);
    }

    // CREAR CHECKOUT STRIPE
    public function crearCheckout(Request $request)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'message' => 'No se encontró un negocio asociado al usuario.'
            ], 404);
        }

        // Verificar que el pedido pertenezca al usuario y a su negocio.
        $pedido = DB::table('pedidos')
            ->where('id', $request->pedido_id)
            ->where('negocio_id', $negocio->id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (!$pedido) {
            return response()->json([
                'message' => 'El pedido no existe o no pertenece a este usuario.'
            ], 404);
        }

        Stripe::setApiKey(env('STRIPE_SECRET'));

        $productos = $request->productos;

        $monto = $request->total * 100;

        $paymentIntent = PaymentIntent::create([

            'amount' => $monto,

            'currency' => 'mxn',

            'payment_method_types' => [
                'card'
            ],

            'metadata' => [

                'idnegocio' => $negocio->id,

                'iduser' => $request->user()->id,

                'pedido_id' => $pedido->id,

                'productos' => json_encode($productos)

            ]

        ]);

        return response()->json([
            'client_secret' => $paymentIntent->client_secret,
            'payment_intent_id' => $paymentIntent->id
        ]);
    }

    // CONFIRMAR PAGO
    public function confirmarPago(Request $request)
    {
        Stripe::setApiKey(env('STRIPE_SECRET'));

        $paymentIntent = PaymentIntent::retrieve(
            $request->payment_intent
        );

        if ($paymentIntent->status != "succeeded") {
            return response()->json([
                "status" => $paymentIntent->status
            ]);
        }

        $metadata = $paymentIntent->metadata;

        $productos = json_decode(
            $metadata->productos,
            true
        );

        try {

            $resultado = DB::transaction(function () use (
                $paymentIntent,
                $metadata,
                $productos
            ) {

                // Evitar registrar dos veces el mismo pago.
                $existe = DB::table('movimiento')
                    ->where('stripe_payment_intent', $paymentIntent->id)
                    ->lockForUpdate()
                    ->first();

                if ($existe) {
                    return [
                        "status" => "already_saved",
                        "movimiento_id" => $existe->id
                    ];
                }

                // Registrar movimiento.
                $movimiento = DB::table('movimiento')->insertGetId([
                    'idnegocio' => $metadata->idnegocio,
                    'iduser' => $metadata->iduser,
                    'monto_total' => $paymentIntent->amount / 100,
                    'comision' => 0,
                    'metodo_pago' => 'tarjeta',
                    'referencia_pago' => $paymentIntent->id,
                    'stripe_payment_intent' => $paymentIntent->id,
                    'stripe_status' => $paymentIntent->status,
                    'status' => 1,
                    'fecha_movimiento' => now(),
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                foreach ($productos as $producto) {

                    $idProducto = $producto['idproducto'];
                    $cantidad = (int) $producto['cantidad'];

                    // Registrar detalle de venta.
                    DB::table('detalle_movimientos')->insert([
                        'idmovimiento' => $movimiento,
                        'idproducto' => $idProducto,
                        'cantidad' => $cantidad,
                        'precio_unitario' => $producto['precio'],
                        'subtotal' => $producto['subtotal'],
                        'status' => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]);

                    // Consultar inventario.
                    $inventario = DB::table('inventarios')
                        ->where('idproducto', $idProducto)
                        ->where('idnegocio', $metadata->idnegocio)
                        ->lockForUpdate()
                        ->first();

                    if (!$inventario) {
                        throw new \Exception(
                            "No existe inventario para el producto {$idProducto}."
                        );
                    }

                    if ((int) $inventario->stock < $cantidad) {
                        throw new \Exception(
                            "Stock insuficiente para el producto {$idProducto}."
                        );
                    }

                    // Descontar inventario.
                    $nuevoStock = (int) $inventario->stock - $cantidad;

                    $nuevoEstado = $nuevoStock <= 0
                        ? 'Agotado'
                        : ($nuevoStock <= $inventario->stock_minimo
                            ? 'Bajo'
                            : 'Disponible');

                    DB::table('inventarios')
                        ->where('idproducto', $idProducto)
                        ->where('idnegocio', $metadata->idnegocio)
                        ->update([
                            'stock' => $nuevoStock,
                            'estado' => $nuevoEstado,
                            'updated_at' => now()
                        ]);
                }

                return [
                    "status" => "succeeded",
                    "movimiento_id" => $movimiento
                ];
            });

            return response()->json($resultado);

        } catch (\Throwable $e) {

            return response()->json([
                "message" => "Error al confirmar el pago QR.",
                "error" => $e->getMessage()
            ], 500);
        }
    }

    // GUARDAR TRANSACCIÓN QR
    public function guardarTransaccionQR(Request $request)
    {
        $request->validate([
            'payment_intent' => ['required', 'string'],
        ]);

        try {
            Stripe::setApiKey(env('STRIPE_SECRET'));

            // Verificar el pago directamente con Stripe
            $paymentIntent = PaymentIntent::retrieve(
                $request->payment_intent
            );

            if ($paymentIntent->status !== 'succeeded') {
                return response()->json([
                    'message' => 'El pago todavía no ha sido confirmado.',
                    'status' => $paymentIntent->status
                ], 400);
            }

            $metadata = $paymentIntent->metadata;

            $productos = json_decode(
                $metadata->productos ?? '[]',
                true
            );

            if (empty($productos)) {
                return response()->json([
                    'message' => 'No se encontraron productos.'
                ], 422);
            }

            $resultado = DB::transaction(function () use (
                $paymentIntent,
                $metadata,
                $productos
            ) {
                // Evitar movimientos duplicados
                $existe = DB::table('movimiento')
                    ->where('stripe_payment_intent', $paymentIntent->id)
                    ->first();

                if ($existe) {
                    return [
                        'status' => 'already_saved',
                        'movimiento_id' => $existe->id
                    ];
                }

                // Guardar movimiento
                $movimiento = DB::table('movimiento')->insertGetId([
                    'idnegocio' => $metadata->idnegocio,
                    'iduser' => $metadata->iduser,
                    'monto_total' => $paymentIntent->amount / 100,
                    'comision' => 0,
                    'metodo_pago' => 'tarjeta',
                    'referencia_pago' => $paymentIntent->id,
                    'stripe_payment_intent' => $paymentIntent->id,
                    'stripe_status' => $paymentIntent->status,
                    'status' => 1,
                    'fecha_movimiento' => now(),
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                // Guardar detalles y descontar inventario.
                foreach ($productos as $producto) {

                    $idProducto = $producto['idproducto'];
                    $cantidad = (int) $producto['cantidad'];

                    // Registrar detalle de la venta.
                    DB::table('detalle_movimientos')->insert([
                        'idmovimiento' => $movimiento,
                        'idproducto' => $idProducto,
                        'cantidad' => $cantidad,
                        'precio_unitario' => $producto['precio'],
                        'subtotal' => $producto['subtotal'],
                        'status' => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]);

                    // Buscar inventario del producto.
                    $inventario = DB::table('inventarios')
                        ->where('idproducto', $idProducto)
                        ->where('idnegocio', $metadata->idnegocio)
                        ->lockForUpdate()
                        ->first();

                    if (!$inventario) {
                        throw new \Exception(
                            "No existe inventario para el producto {$idProducto}."
                        );
                    }

                    if ((int) $inventario->stock < $cantidad) {
                        throw new \Exception(
                            "Stock insuficiente para el producto {$idProducto}."
                        );
                    }

                    // Descontar existencias.
                    $nuevoStock = (int) $inventario->stock - $cantidad;

                    $nuevoEstado = $nuevoStock <= 0
                        ? 'Agotado'
                        : ($nuevoStock <= $inventario->stock_minimo
                            ? 'Bajo'
                            : 'Disponible');

                    DB::table('inventarios')
                        ->where('idproducto', $idProducto)
                        ->where('idnegocio', $metadata->idnegocio)
                        ->update([
                            'stock' => $nuevoStock,
                            'estado' => $nuevoEstado,
                            'updated_at' => now()
                        ]);
                }

                return [
                    'status' => 'succeeded',
                    'movimiento_id' => $movimiento
                ];
            });

            return response()->json($resultado);

        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error al guardar la transacción QR.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

}
