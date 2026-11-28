<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Exception;

class TiendaClienteDashController extends Controller
{
    /**
     * Función privada para obtener el ID real del negocio.
     * Basado en tu tabla 'negocio', buscamos el 'id' donde 'iduser' sea el del usuario actual.
     */
    private function getNegocioId(Request $request) 
    {
        $user = $request->user();
        
        if (!$user) {
            throw new \Exception("Usuario no autenticado.");
        }

        $negocio = DB::table('negocio')->where('iduser', $user->id)->first();
        
        if (!$negocio) {
            throw new \Exception("El usuario ID: " . $user->id . " no tiene nada en la tabla 'negocio' bajo la columna 'iduser'");
        }

        return $negocio->id;
    }

    // 1. PRODUCTOS: Basado en tu tabla 'productos'
    public function productos(Request $request)
    {
        try {
            $idNegocio = $this->getNegocioId($request);

            if (!$idNegocio) {
                return response()->json(['error' => 'No se encontró un negocio asociado'], 404);
            }

            $data = DB::table('productos')
                ->select('nombre as name', 'status as units', 'precio as income')
                ->where('idnegocio', $idNegocio) 
                ->get();

            return response()->json($data);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error en Productos: ' . $e->getMessage()], 500);
        }
    }

    // 2. INGRESOS: Basado en tu tabla 'movimiento' (Para las gráficas)
   public function ingresos(Request $request)
{
    try {
        $idNegocio = $this->getNegocioId($request);

        $query = DB::table('movimiento')
            ->select(
                'metodo_pago',
                DB::raw('SUM(monto_total) as total')
            )
            ->where('idnegocio', $idNegocio)
            ->where('status', 1);

        if ($request->filled('desde')) {
            $query->whereDate(
                'fecha_movimiento',
                '>=',
                $request->desde
            );
        }

        if ($request->filled('hasta')) {
            $query->whereDate(
                'fecha_movimiento',
                '<=',
                $request->hasta
            );
        }

        $data = $query
            ->groupBy('metodo_pago')
            ->get();

        return response()->json($data);

    } catch (\Exception $e) {
        return response()->json([
            'error' => $e->getMessage()
        ], 500);
    }
}

    // 3. RESUMEN: Calcula totales para las cards del dashboard incluyendo los 4 métodos
    public function resumen(Request $request)
{
    try {
        $idNegocio = $this->getNegocioId($request);

        $query = DB::table('movimiento')
            ->where('idnegocio', $idNegocio)
            ->where('status', 1);

        if ($request->filled('desde')) {
            $query->whereDate(
                'fecha_movimiento',
                '>=',
                $request->desde
            );
        }

        if ($request->filled('hasta')) {
            $query->whereDate(
                'fecha_movimiento',
                '<=',
                $request->hasta
            );
        }

        $totales = $query
            ->select(
                'metodo_pago',
                DB::raw('SUM(monto_total) as total')
            )
            ->groupBy('metodo_pago')
            ->get();

        $resumen = [
            'total' => 0,
            'efectivo' => 0,
            'qr' => 0,
            'tarjeta' => 0,
            'transferencia' => 0
        ];

        foreach ($totales as $item) {
            $metodo = strtolower(trim($item->metodo_pago));

            if (array_key_exists($metodo, $resumen)
                && $metodo !== 'total') {
                $resumen[$metodo] += (float) $item->total;
            }
        }

        $resumen['total'] =
            $resumen['efectivo'] +
            $resumen['qr'] +
            $resumen['tarjeta'] +
            $resumen['transferencia'];

        return response()->json($resumen);

    } catch (\Exception $e) {
        return response()->json([
            'error' => $e->getMessage()
        ], 500);
    }
}

    public function topProductos(Request $request)
{
    try {
        $idNegocio = $this->getNegocioId($request);

        $orden = $request->query('orden', 'unidades');

$query = DB::table('detalle_movimientos as d')
    ->join('movimiento as m', 'd.idmovimiento', '=', 'm.id')
    ->join('productos as p', 'd.idproducto', '=', 'p.id')
    ->where('m.idnegocio', $idNegocio)
    ->where('p.idnegocio', $idNegocio)
    ->where('m.status', 1) // NUEVO
    ->where('d.status', 1) // NUEVO
    ->select(
        'p.id',
        'p.nombre'
    )
    ->selectRaw('SUM(d.cantidad) as unidades_vendidas')
    ->selectRaw('SUM(d.subtotal) as ingresos')
    ->groupBy('p.id', 'p.nombre');

        if ($request->filled('desde')) {
            $query->whereDate(
                'm.fecha_movimiento',
                '>=',
                $request->desde
            );
        }

        if ($request->filled('hasta')) {
            $query->whereDate(
                'm.fecha_movimiento',
                '<=',
                $request->hasta
            );
        }

        if ($orden === 'ingresos') {
            $query->orderByDesc('ingresos');
        } else {
            $query->orderByDesc('unidades_vendidas');
        }

        return response()->json(
            $query->limit(5)->get()
        );

    } catch (\Exception $e) {
        return response()->json([
            'error' => $e->getMessage()
        ], 500);
    }
}

public function estadisticas(Request $request)
{
    try {
        $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
        ]);

        $idNegocio = $this->getNegocioId($request);

        $movimientos = DB::table('movimiento')
            ->where('idnegocio', $idNegocio)
            ->where('status', 1);

        if ($request->filled('desde')) {
            $movimientos->whereDate(
                'fecha_movimiento', '>=', $request->desde
            );
        }

        if ($request->filled('hasta')) {
            $movimientos->whereDate(
                'fecha_movimiento', '<=', $request->hasta
            );
        }

        $resumen = (clone $movimientos)
            ->selectRaw('COUNT(*) as ventas')
            ->selectRaw('COALESCE(SUM(monto_total), 0) as ingresos')
            ->first();

        $unidades = DB::table('detalle_movimientos as d')
            ->join('movimiento as m', 'd.idmovimiento', '=', 'm.id')
            ->where('m.idnegocio', $idNegocio)
            ->where('m.status', 1)
            ->where('d.status', 1)
            ->when($request->filled('desde'), function ($q) use ($request) {
                $q->whereDate('m.fecha_movimiento', '>=', $request->desde);
            })
            ->when($request->filled('hasta'), function ($q) use ($request) {
                $q->whereDate('m.fecha_movimiento', '<=', $request->hasta);
            })
            ->sum('d.cantidad');

        $ventas = (int) $resumen->ventas;
        $ingresos = (float) $resumen->ingresos;

        return response()->json([
            'ingresos' => $ingresos,
            'ventas' => $ventas,
            'unidades' => (int) $unidades,
            'ticket_promedio' => $ventas > 0
                ? round($ingresos / $ventas, 2)
                : 0
        ]);

    } catch (\Exception $e) {
        return response()->json([
            'error' => $e->getMessage()
        ], 500);
    }
}

public function ventasDiarias(Request $request)
{
    try {
        $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde'
        ]);

        $idNegocio = $this->getNegocioId($request);

        $query = DB::table('movimiento')
            ->where('idnegocio', $idNegocio)
            ->where('status', 1);

        // Filtrar desde una fecha
        if ($request->filled('desde')) {
            $query->whereDate(
                'fecha_movimiento',
                '>=',
                $request->desde
            );
        }

        // Filtrar hasta una fecha
        if ($request->filled('hasta')) {
            $query->whereDate(
                'fecha_movimiento',
                '<=',
                $request->hasta
            );
        }

        // Agrupar ingresos por día
        $datos = $query
            ->selectRaw('DATE(fecha_movimiento) as fecha')
            ->selectRaw('SUM(monto_total) as total')
            ->groupByRaw('DATE(fecha_movimiento)')
            ->orderBy('fecha', 'asc')
            ->get();

        return response()->json($datos, 200);

    } catch (\Exception $e) {
        return response()->json([
            'error' => 'Error al obtener ventas diarias',
            'detalle' => $e->getMessage()
        ], 500);
    }
}
public function ultimasTransacciones(Request $request)
{
    try {
        $idNegocio = $this->getNegocioId($request);

        $transacciones = DB::table('movimiento')
            ->where('idnegocio', $idNegocio)
            ->select(
                'id',
                'fecha_movimiento',
                'monto_total',
                'metodo_pago',
                'status'
            )
            ->orderByDesc('fecha_movimiento')
            ->limit(5)
            ->get();

        return response()->json($transacciones);

    } catch (\Exception $e) {
        return response()->json([
            'error' => $e->getMessage()
        ], 500);
    }
}
public function alertasInventario(Request $request)
{
    try {
        $idNegocio = $this->getNegocioId($request);

        $productos = DB::table('inventarios as i')
            ->join('productos as p', 'i.idproducto', '=', 'p.id')
            ->where('i.idnegocio', $idNegocio)
            ->where('p.idnegocio', $idNegocio)
            ->whereColumn('i.stock', '<=', 'i.stock_minimo')
            ->select(
                'p.id',
                'p.nombre',
                'i.stock',
                'i.stock_minimo'
            )
            ->orderBy('i.stock')
            ->get();

        return response()->json([
            'total_alertas' => $productos->count(),
            'agotados' => $productos->where('stock', '<=', 0)->count(),
            'stock_bajo' => $productos->filter(
                fn($p) => $p->stock > 0
            )->count(),
            'productos' => $productos
        ]);

    } catch (\Exception $e) {
        return response()->json([
            'error' => $e->getMessage()
        ], 500);
    }
}

}