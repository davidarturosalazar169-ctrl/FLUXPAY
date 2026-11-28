<?php

namespace App\Http\Controllers;



use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SuscripcionController extends Controller
{
    public function index(Request $request)
    {
        // Usuario autenticado mediante Sanctum
        $usuario = $request->user();

        if (!$usuario) {
            return response()->json([
                'message' => 'No autenticado'
            ], 401);
        }

        // Buscar el negocio del usuario
        $negocio = DB::table('negocio')
            ->where('iduser', $usuario->id)
            ->first();

        if (!$negocio) {
            return response()->json([
                'message' => 'No tienes un negocio registrado'
            ], 404);
        }

        // Obtener los planes disponibles
        $planes = DB::table('plan')
            ->orderBy('precio')
            ->get();

        // Obtener la última suscripción del negocio
        $suscripcion = DB::table('planesnegocio as pn')
            ->join('plan as p', 'pn.idplan', '=', 'p.id')
            ->where('pn.idnegocio', $negocio->id)
            ->select(
                'pn.id',
                'pn.idplan',
                'pn.fecha_inicio',
                'pn.fecha_fin',
                'pn.status',
                'p.nombre',
                'p.precio',
                'p.dias'
            )
            ->orderByDesc('pn.fecha_inicio')
            ->orderByDesc('pn.id')
            ->first();

        // Comprobar vigencia real
        $vigente = $suscripcion
            && $suscripcion->status === 'activa'
            && $suscripcion->fecha_inicio <= now()->toDateTimeString()
            && $suscripcion->fecha_fin > now()->toDateTimeString();

        // Pagos correspondientes al negocio
        $pagos = DB::table('pagos as pg')
            ->join(
                'planesnegocio as pn',
                'pg.idplanesnegocio',
                '=',
                'pn.id'
            )
            ->where('pn.idnegocio', $negocio->id)
            ->select(
                'pg.id',
                'pg.monto',
                'pg.fecha_pago',
                'pg.metodo_pago',
                'pg.status'
            )
            ->orderByDesc('pg.fecha_pago')
            ->limit(20)
            ->get();

        return response()->json([
            'negocio' => [
                'id' => $negocio->id,
                'nombre' => $negocio->nombre
            ],
            'planes' => $planes,
            'suscripcion' => $suscripcion,
            'vigente' => (bool) $vigente,
            'pagos' => $pagos
        ]);
    }
}
