<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Negocio;

class MovimientoController extends Controller
{
    /**
     * Obtener el negocio del usuario autenticado
     */
    private function obtenerNegocioUsuario(Request $request)
    {
        $user = $request->user();

        return Negocio::where('iduser', $user->id)->first();
    }

    /**
     * Consultar historial de movimientos
     */
    public function index(Request $request)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'mensaje' => 'No se encontró un negocio asociado al usuario.'
            ], 404);
        }

        $query = DB::table('movimiento')
            ->where('idnegocio', $negocio->id);

        // Buscar por referencia
        if ($request->filled('q')) {
            $query->where(
                'referencia_pago',
                'LIKE',
                '%' . $request->q . '%'
            );
        }

        // Filtrar por fechas
        if ($request->filled('desde')) {
            $query->whereDate('fecha_movimiento', '>=', $request->desde);
        }

        if ($request->filled('hasta')) {
            $query->whereDate('fecha_movimiento', '<=', $request->hasta);
        }

        // Filtrar por estado
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $movimientos = $query
            ->orderBy('fecha_movimiento', 'desc')
            ->limit(50)
            ->get();

        return response()->json($movimientos);
    }

    /**
     * Consultar detalle de un movimiento
     */
    public function show(Request $request, $id)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'mensaje' => 'No se encontró un negocio asociado al usuario.'
            ], 404);
        }

        $movimiento = DB::table('movimiento')
            ->where('id', $id)
            ->where('idnegocio', $negocio->id)
            ->first();

        if (!$movimiento) {
            return response()->json([
                'mensaje' => 'Movimiento no encontrado.'
            ], 404);
        }

$detalles = DB::table('detalle_movimientos')
    ->leftJoin('productos', 'detalle_movimientos.idproducto', '=', 'productos.id')
    ->where('detalle_movimientos.idmovimiento', $id)
    ->select(
        'detalle_movimientos.id',
        'detalle_movimientos.idproducto',
        'productos.nombre as producto',
        'detalle_movimientos.cantidad',
        'detalle_movimientos.precio_unitario',
        'detalle_movimientos.subtotal',
        'detalle_movimientos.status'
    )
    ->get();
            return response()->json([
            'movimiento' => $movimiento,
            'detalles' => $detalles
        ]);
    }
}
