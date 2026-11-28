<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;

class SuscripcionWebhookController extends Controller
{
    public function recibir(Request $request)
    {
        $secret = config('services.stripe_suscripcion.webhook_secret');

        if (!$secret) {
            return response()->json(['message' => 'Webhook no configurado'], 503);
        }

        try {
            $evento = Webhook::constructEvent(
                $request->getContent(),
                $request->header('Stripe-Signature'),
                $secret
            );
        } catch (\UnexpectedValueException | SignatureVerificationException $e) {
            return response()->json(['message' => 'Firma o contenido inválido'], 400);
        }

        if ($evento->type !== 'checkout.session.completed') {
            return response()->json(['received' => true]);
        }

        $sesion = $evento->data->object;

        if (
            $sesion->mode !== 'payment' ||
            $sesion->payment_status !== 'paid' ||
            ($sesion->metadata->tipo ?? null) !== 'suscripcion_impulsapay'
        ) {
            return response()->json(['received' => true]);
        }

        try {
            $resultado = DB::transaction(function () use ($evento, $sesion) {
                $idNegocio = (int) ($sesion->metadata->idnegocio ?? 0);
                $idPlan = (int) ($sesion->metadata->idplan ?? 0);

                // Serializar confirmaciones simultáneas del mismo negocio.
                $negocio = DB::table('negocio')
                    ->where('id', $idNegocio)
                    ->lockForUpdate()
                    ->first();

                $plan = DB::table('plan')->where('id', $idPlan)->first();

                if (!$negocio || !$plan || (float) $plan->precio <= 0) {
                    throw new \RuntimeException('Plan o negocio no encontrado o no válido');
                }

                $montoEsperado = (int) round((float) $plan->precio * 100);

                if (
                    (string) ($sesion->client_reference_id ?? '') !== (string) $idNegocio ||
                    strtolower($sesion->currency ?? '') !== 'mxn' ||
                    (int) $sesion->amount_total !== $montoEsperado ||
                    (int) $plan->dias !== 30
                ) {
                    throw new \RuntimeException('Los datos del pago no coinciden con el plan');
                }

                $procesado = DB::table('eventos_stripe_suscripcion')
                    ->where('stripe_checkout_session_id', $sesion->id)
                    ->exists();

                if ($procesado) {
                    return 'duplicado';
                }

                $inicio = now();
                $fin = $inicio->copy()->addDays(30);

                // IMPORTANTE: confirmar que 'cancelada' es un valor permitido
                // por la columna status de planesnegocio en tu base de datos.
                DB::table('planesnegocio')
                    ->where('idnegocio', $idNegocio)
                    ->where('status', 'activa')
                    ->update([
                        'status' => 'cancelada',
                        'fecha_fin' => $inicio,
                    ]);

                DB::table('eventos_stripe_suscripcion')->insert([
                    'stripe_event_id' => $evento->id,
                    'stripe_checkout_session_id' => $sesion->id,
                    'idnegocio' => $idNegocio,
                    'idplan' => $idPlan,
                    'created_at' => $inicio,
                    'updated_at' => $inicio,
                ]);

                $idSuscripcion = DB::table('planesnegocio')->insertGetId([
                    'idplan' => $idPlan,
                    'idnegocio' => $idNegocio,
                    'fecha_inicio' => $inicio,
                    'fecha_fin' => $fin,
                    'status' => 'activa',
                ]);

                DB::table('pagos')->insert([
                    'idplanesnegocio' => $idSuscripcion,
                    'monto' => $plan->precio,
                    'fecha_pago' => $inicio,
                    'metodo_pago' => 'Tarjeta',
                    'status' => 'completado',
                ]);

                DB::table('historial_suscripcion')->insert([
                    'idplanesnegocio' => $idSuscripcion,
                    'accion' => 'contratacion',
                    'fecha' => $inicio,
                    'descripcion' => 'Compra o cambio de plan mediante Stripe Checkout: ' . $sesion->id,
                ]);

                return 'registrado';
            });

            return response()->json([
                'received' => true,
                'resultado' => $resultado,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error en webhook de suscripción', [
                'evento' => $evento->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'No se pudo procesar el pago'], 500);
        }
    }
}
