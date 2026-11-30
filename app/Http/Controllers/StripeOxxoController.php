<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Negocio;
use Stripe\Stripe;
use Stripe\PaymentIntent;
use Exception;

class StripeOxxoController extends Controller
{

    /**
     * Verificar si el negocio tiene una suscripción Premium vigente.
     */
    private function negocioTienePremium($idNegocio)
    {
        $suscripcion = DB::table('planesnegocio as pn')
            ->join('plan as p', 'pn.idplan', '=', 'p.id')
            ->where('pn.idnegocio', $idNegocio)
            ->where('pn.status', 'activa')
            ->where('pn.fecha_inicio', '<=', now())
            ->where('pn.fecha_fin', '>', now())
            ->orderByDesc('pn.id')
            ->select('p.nombre')
            ->first();

        return $suscripcion &&
            strtolower(trim($suscripcion->nombre)) === 'premium';
    }


    public function crear(Request $request)
    {
        $request->validate([
            'total' => 'required|numeric|min:10|max:10000',
            'subtotal' => 'required|numeric|min:0',
            'comision' => 'required|numeric|min:0',
            'email' => 'required|email',
            'productos' => 'required|array|min:1',
            'productos.*.idproducto' => 'required|integer',
            'productos.*.cantidad' => 'required|integer|min:1',
        ]);

        try {
            // Identificar al usuario únicamente para localizar su negocio.
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'message' => 'Debes iniciar sesión.'
                ], 401);
            }

            $negocio = Negocio::where('iduser', $user->id)->first();

            if (!$negocio) {
                return response()->json([
                    'message' => 'No se encontró un negocio asociado al usuario.'
                ], 404);
            }

            // NUEVO: OXXO es exclusivo del plan Premium.
            if (!$this->negocioTienePremium($negocio->id)) {
                return response()->json([
                    'message' => 'Los cobros en OXXO están disponibles únicamente en el plan Premium.',
                    'plan_requerido' => 'Premium'
                ], 403);
            }

            Stripe::setApiKey(
                config('services.stripe.secret') ?: env('STRIPE_SECRET')
            );

            // Crear pago OXXO en Stripe.
            $pago = PaymentIntent::create([
                'amount' => (int) round($request->total * 100),
                'currency' => 'mxn',
                'payment_method_types' => ['oxxo'],
                'payment_method_data' => [
                    'type' => 'oxxo',
                    'billing_details' => [
                        'name' => 'Cliente ImpulsaPay',
                        'email' => $request->email,
                    ],
                ],
                'confirm' => true,
            ]);

            $ficha = $pago->next_action->oxxo_display_details ?? null;

            if (!$ficha) {
                return response()->json([
                    'message' => 'Stripe no devolvió los datos de la ficha OXXO.',
                    'estado' => $pago->status,
                ], 422);
            }

            // Registrar movimiento y todos sus detalles.
            $movimientoId = DB::transaction(function () use (
                $request,
                $negocio,
                $pago,
                $ficha
            ) {
                $detalles = [];

                foreach ($request->productos as $item) {

                    // Verificar que el producto pertenezca al negocio.
                    $producto = DB::table('productos')
                        ->where('id', $item['idproducto'])
                        ->where('idnegocio', $negocio->id)
                        ->first();

                    if (!$producto) {
                        throw new Exception(
                            'El producto ' . $item['idproducto'] .
                            ' no pertenece a este negocio.'
                        );
                    }

                    $cantidad = (int) $item['cantidad'];
                    $precio = (float) $producto->precio;
                    $subtotalProducto = $precio * $cantidad;

                    $detalles[] = [
                        'idproducto' => $producto->id,
                        'cantidad' => $cantidad,
                        'precio_unitario' => $precio,
                        'subtotal' => $subtotalProducto,
                        'status' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                // 1. Insertar en movimiento.
                $movimientoId = DB::table('movimiento')->insertGetId([
                    'idnegocio' => $negocio->id,
                    'iduser' => $negocio->id,
                    'monto_total' => $request->total,
                    'comision' => $request->comision,
                    'metodo_pago' => 'oxxo',
                    'referencia_pago' => $ficha->number ?? null,
                    'fecha_movimiento' => now(),
                    'fecha_devolucion' => null,
                    'status' => 0,
                    'stripe_payment_intent' => $pago->id,
                    'stripe_charge_id' => null,
                    'stripe_status' => $pago->status,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // 2. Insertar todos los productos en detalle_movimientos.
                foreach ($detalles as &$detalle) {
                    $detalle['idmovimiento'] = $movimientoId;
                }

                unset($detalle);

                DB::table('detalle_movimientos')->insert($detalles);

                return $movimientoId;
            });

            return response()->json([
                'message' => 'Ficha OXXO generada y ambas tablas registradas correctamente.',
                'movimiento_id' => $movimientoId,
                'estado' => $pago->status,
                'status_movimiento' => 0,
                'ficha' => $ficha->hosted_voucher_url ?? null,
                'referencia' => $ficha->number ?? null,
                'payment_intent' => $pago->id,
            ]);

        } catch (Exception $e) {

            return response()->json([
                'message' => 'No se pudo generar o registrar el pago OXXO.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * COMPLETAR MOVIMIENTO Y DESCONTAR INVENTARIO
     * Este método será utilizado por el botón y por Stripe.
     */
    private function completarMovimiento($movimientoId, $idNegocio = null, $stripeStatus = null)
    {
        return DB::transaction(function () use (
            $movimientoId,
            $idNegocio,
            $stripeStatus
        ) {
            $query = DB::table('movimiento')
                ->where('id', $movimientoId);

            if ($idNegocio !== null) {
                $query->where('idnegocio', $idNegocio);
            }

            $movimiento = $query->lockForUpdate()->first();

            if (!$movimiento) {
                throw new \RuntimeException('Movimiento no encontrado.');
            }

            if ($movimiento->metodo_pago !== 'oxxo') {
                throw new \RuntimeException('El movimiento no corresponde a OXXO.');
            }

            // Evitar descontar dos veces.
            if ((int) $movimiento->status === 1) {
                return [
                    'ya_completado' => true,
                    'mensaje' => 'Este movimiento ya estaba completado.'
                ];
            }

            $detalles = DB::table('detalle_movimientos')
                ->where('idmovimiento', $movimientoId)
                ->get();

            if ($detalles->isEmpty()) {
                throw new \RuntimeException('El movimiento no tiene productos registrados.');
            }

            // Agrupar por producto por si aparece más de una vez.
            $productos = $detalles->groupBy('idproducto');

            foreach ($productos as $idProducto => $items) {

                $cantidadTotal = (int) $items->sum('cantidad');

                $inventario = DB::table('inventarios')
                    ->where('idproducto', $idProducto)
                    ->where('idnegocio', $movimiento->idnegocio)
                    ->lockForUpdate()
                    ->first();

                if (!$inventario) {
                    throw new \RuntimeException(
                        "No existe inventario para el producto {$idProducto}."
                    );
                }

                if ((int) $inventario->stock < $cantidadTotal) {
                    throw new \RuntimeException(
                        "Stock insuficiente para el producto {$idProducto}. Disponible: {$inventario->stock}."
                    );
                }

                $nuevoStock = (int) $inventario->stock - $cantidadTotal;

                $nuevoEstado = $nuevoStock <= 0
                    ? 'Agotado'
                    : ($nuevoStock <= $inventario->stock_minimo
                        ? 'Bajo'
                        : 'Disponible');

                DB::table('inventarios')
                    ->where('idproducto', $idProducto)
                    ->where('idnegocio', $movimiento->idnegocio)
                    ->update([
                        'stock' => $nuevoStock,
                        'estado' => $nuevoEstado,
                        'updated_at' => now()
                    ]);
            }

            // Marcar detalles como completados.
            DB::table('detalle_movimientos')
                ->where('idmovimiento', $movimientoId)
                ->update([
                    'status' => 1,
                    'updated_at' => now()
                ]);

            // Marcar movimiento como completado.
            $actualizacion = [
                'status' => 1,
                'updated_at' => now()
            ];

            if ($stripeStatus !== null) {
                $actualizacion['stripe_status'] = $stripeStatus;
            }

            DB::table('movimiento')
                ->where('id', $movimientoId)
                ->update($actualizacion);

            return [
                'ya_completado' => false,
                'mensaje' => 'Pago completado e inventario actualizado correctamente.'
            ];
        });
    }


    /**
     * COMPLETAR MANUALMENTE DESDE EL BOTÓN
     * Solo para pruebas.
     */
    public function completarManual(Request $request, $id)
    {
        $negocio = Negocio::where('iduser', $request->user()->id)->first();

        if (!$negocio) {
            return response()->json(['message' => 'Negocio no encontrado'], 404);
        }

        try {
            $resultado = $this->completarMovimiento($id, $negocio->id);

            return response()->json($resultado);

        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 422);
        }
    }


    /**
     * WEBHOOK STRIPE: DETECTAR PAGO OXXO REALIZADO
     */
    public function webhookOxxo(Request $request)
    {
        $secret = config('services.stripe.webhook_secret')
            ?: env('STRIPE_WEBHOOK_SECRET');

        if (!$secret) {
            return response()->json([
                'message' => 'No está configurado el secreto del webhook.'
            ], 500);
        }

        try {
            $event = \Stripe\Webhook::constructEvent(
                $request->getContent(),
                $request->header('Stripe-Signature'),
                $secret
            );

        } catch (\UnexpectedValueException $e) {
            return response()->json([
                'message' => 'Payload inválido.'
            ], 400);

        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            return response()->json([
                'message' => 'Firma de Stripe inválida.'
            ], 400);
        }

        // Solo procesar pagos realmente completados.
        if ($event->type !== 'payment_intent.succeeded') {
            return response()->json([
                'received' => true
            ]);
        }

        $paymentIntent = $event->data->object;

        $movimiento = DB::table('movimiento')
            ->where('stripe_payment_intent', $paymentIntent->id)
            ->first();

        if (!$movimiento) {
            \Log::warning('Webhook OXXO: movimiento no encontrado.', [
                'payment_intent' => $paymentIntent->id
            ]);

            return response()->json([
                'received' => true,
                'message' => 'No se encontró el movimiento asociado.'
            ]);
        }

        try {
            $resultado = $this->completarMovimiento(
                $movimiento->id,
                null,
                $paymentIntent->status
            );

            return response()->json([
                'received' => true,
                'resultado' => $resultado
            ]);

        } catch (\Throwable $e) {
            \Log::error('Error al completar pago OXXO desde Stripe.', [
                'payment_intent' => $paymentIntent->id,
                'error' => $e->getMessage()
            ]);

            // Stripe podrá reintentar la notificación.
            return response()->json([
                'message' => 'No se pudo procesar el pago.'
            ], 500);
        }
    }

}
