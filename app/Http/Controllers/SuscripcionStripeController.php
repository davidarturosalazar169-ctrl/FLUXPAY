<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;

class SuscripcionStripeController extends Controller
{
    // =====================================================
    // 1. CREAR CHECKOUT PARA CONTRATAR UN PLAN
    // =====================================================
    public function crearCheckout(Request $request)
    {
        $datos = $request->validate([
            'idplan' => 'required|integer|exists:plan,id',
        ]);

        $usuario = $request->user();

        $negocio = DB::table('negocio')
            ->where('iduser', $usuario->id)
            ->first();

        if (!$negocio) {
            return response()->json([
                'message' => 'No tienes un negocio registrado.'
            ], 404);
        }

        $plan = DB::table('plan')
            ->where('id', $datos['idplan'])
            ->first();

        if (!$plan || (float) $plan->precio <= 0) {
            return response()->json([
                'message' => 'Este plan no requiere pago.'
            ], 422);
        }

        if ((int) $plan->dias !== 30) {
            return response()->json([
                'message' => 'Este plan no tiene duración de 30 días.'
            ], 422);
        }

        $suscripcionActual = DB::table('planesnegocio')
            ->where('idnegocio', $negocio->id)
            ->where('status', 'activa')
            ->where('fecha_inicio', '<=', now())
            ->where('fecha_fin', '>', now())
            ->orderByDesc('fecha_fin')
            ->first();

        // Se permite contratar cualquier plan de pago aunque exista uno vigente.
        // El plan actual se conserva hasta confirmar el nuevo pago.

        $stripe = new StripeClient(
            config('services.stripe.secret')
        );

// Detectar el frontend que inició la solicitud.
$origin = $request->header('Origin');

$frontendsPermitidos = [
    'http://localhost:5173',
    'http://localhost:5174',
    'http://127.0.0.1:5173',
    'https://fluxpay-frontend-dun.vercel.app',
];

if (!in_array($origin, $frontendsPermitidos, true)) {
    return response()->json([
        'message' => 'Origen del frontend no autorizado.'
    ], 403);
}

$frontend = rtrim($origin, '/');

        try {
            $sesion = $stripe->checkout->sessions->create([
                'mode' => 'payment',
                'payment_method_types' => ['card'],

                'line_items' => [[
                    'price_data' => [
                        'currency' => 'mxn',
                        'unit_amount' =>
                            (int) round((float) $plan->precio * 100),
                        'product_data' => [
                            'name' =>
                                'ImpulsaPay - ' . ucfirst($plan->nombre),
                            'description' => 'Acceso por 30 días'
                        ]
                    ],
                    'quantity' => 1
                ]],

                'client_reference_id' => (string) $negocio->id,

                'metadata' => [
                    'tipo' => 'suscripcion_impulsapay',
                    'idnegocio' => (string) $negocio->id,
                    'idplan' => (string) $plan->id
                ],

                'payment_intent_data' => [
                    'metadata' => [
                        'tipo' => 'suscripcion_impulsapay',
                        'idnegocio' => (string) $negocio->id,
                        'idplan' => (string) $plan->id
                    ]
                ],

                'success_url' =>
                    $frontend .
                    '/Negocio/Cuenta?checkout=success&session_id={CHECKOUT_SESSION_ID}',

                'cancel_url' =>
                    $frontend . '/Negocio/Cuenta?checkout=cancel'
            ]);

            return response()->json([
                'checkout_url' => $sesion->url
            ]);

        } catch (\Throwable $e) {
            Log::error('Error creando Checkout de suscripción', [
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'message' => 'No se pudo iniciar el pago.'
            ], 500);
        }
    }

    // =====================================================
    // 2. RECUPERAR UN PAGO YA REALIZADO EN STRIPE
    // =====================================================
    public function recuperarPago(Request $request)
    {
        $datos = $request->validate([
            'session_id' => 'required|string|starts_with:cs_',
        ]);

        $usuario = $request->user('sanctum');

if (!$usuario) {
    return response()->json([
        'message' => 'No hay una sesión válida. Inicia sesión nuevamente.'
    ], 401);
}

        $negocio = DB::table('negocio')
            ->where('iduser', $usuario->id)
            ->first();

        if (!$negocio) {
            return response()->json([
                'message' => 'Negocio no encontrado.'
            ], 404);
        }

        try {
            // Consultar directamente a Stripe.
            // Esta operación NO realiza ningún cobro.
            $stripe = new StripeClient(
                config('services.stripe.secret')
            );

            $sesion = $stripe->checkout->sessions->retrieve(
                $datos['session_id'],
                []
            );

            // Verificar que sea un pago completado
            // y que pertenezca al negocio autenticado.
            if (
                $sesion->mode !== 'payment' ||
                $sesion->status !== 'complete' ||
                $sesion->payment_status !== 'paid' ||
                ($sesion->metadata->tipo ?? null) !==
                    'suscripcion_impulsapay' ||
                (int) ($sesion->metadata->idnegocio ?? 0) !==
                    (int) $negocio->id ||
                (string) ($sesion->client_reference_id ?? '') !==
                    (string) $negocio->id
            ) {
                return response()->json([
                    'message' =>
                        'El pago no está confirmado o no corresponde a este negocio.'
                ], 422);
            }

            $idPlan = (int) ($sesion->metadata->idplan ?? 0);

            $plan = DB::table('plan')
                ->where('id', $idPlan)
                ->first();

            // Validar el precio, la moneda y la duración.
            if (
                !$plan ||
                (float) $plan->precio <= 0 ||
                (int) $plan->dias !== 30 ||
                strtolower($sesion->currency ?? '') !== 'mxn' ||
                (int) $sesion->amount_total !==
                    (int) round((float) $plan->precio * 100)
            ) {
                return response()->json([
                    'message' =>
                        'Los datos del pago no coinciden con el plan.'
                ], 422);
            }

            $resultado = DB::transaction(function () use (
                $sesion,
                $negocio,
                $plan
            ) {
                // Bloquear el negocio durante el registro
                // para reducir solicitudes simultáneas.
                DB::table('negocio')
                    ->where('id', $negocio->id)
                    ->lockForUpdate()
                    ->first();

                // Evitar registrar dos veces el mismo Checkout.
                $yaProcesado = DB::table(
                    'eventos_stripe_suscripcion'
                )
                    ->where(
                        'stripe_checkout_session_id',
                        $sesion->id
                    )
                    ->exists();

                if ($yaProcesado) {
                    return 'duplicado';
                }

                // Cerrar la vigencia anterior SOLO después de verificar el pago.
                // Se cancela el plan anterior después de verificar el pago.
                DB::table('planesnegocio')
                    ->where('idnegocio', $negocio->id)
                    ->where('status', 'activa')
                    ->where('fecha_inicio', '<=', now())
                    ->where('fecha_fin', '>', now())
                   ->update([
    'fecha_fin' => now(),
    'status' => 'cancelada'
]);
                $inicio = now();
                $fin = $inicio->copy()->addDays(30);

                // Registrar el identificador de la sesión.
                // Los índices únicos impiden duplicados.
                DB::table('eventos_stripe_suscripcion')->insert([
                    'stripe_event_id' =>
                        'recovery_' . $sesion->id,
                    'stripe_checkout_session_id' => $sesion->id,
                    'idnegocio' => $negocio->id,
                    'idplan' => $plan->id,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                // Activar el plan.
                $idSuscripcion = DB::table('planesnegocio')
                    ->insertGetId([
                        'idplan' => $plan->id,
                        'idnegocio' => $negocio->id,
                        'fecha_inicio' => $inicio,
                        'fecha_fin' => $fin,
                        'status' => 'activa'
                    ]);

                // Registrar el pago.
                DB::table('pagos')->insert([
                    'idplanesnegocio' => $idSuscripcion,
                    'monto' => $plan->precio,
                    'fecha_pago' => now(),
                    'metodo_pago' => 'Tarjeta',
                    'status' => 'completado'
                ]);

                // Guardar historial de la suscripción.
                DB::table('historial_suscripcion')->insert([
                    'idplanesnegocio' => $idSuscripcion,
                    'accion' => 'contratacion',
                    'fecha' => now(),
                    'descripcion' =>
                        'Pago recuperado desde Stripe Checkout: ' .
                        $sesion->id
                ]);

                return 'registrado';
            });

            return response()->json([
                'message' => $resultado === 'duplicado'
                    ? 'Este pago ya estaba registrado.'
                    : 'Suscripción activada correctamente.',
                'resultado' => $resultado
            ]);

        } catch (\Throwable $e) {
            Log::error('Error recuperando suscripción Stripe', [
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'message' => 'No se pudo recuperar el pago.'
            ], 500);
        }
    }
}
