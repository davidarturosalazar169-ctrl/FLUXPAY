<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Inventario;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventarioController extends Controller
{
    // Mostrar inventario
   public function index()
{

    $inventario = Inventario::with([
        "producto",
        "negocio"
    ])->get();

    return response()->json([

        "productos"=>$inventario->count(),

        "stock_bajo"=>$inventario->where("estado","Bajo")->count(),

        "agotados"=>$inventario->where("estado","Agotado")->count(),

        "produccion"=>$inventario->sum("en_produccion"),

        "inventario"=>$inventario

    ]);

}

    public function update(Request $request, Inventario $inventario)
    {
        $validated = $request->validate([
            'stock' => 'required|integer|min:0',
            'stock_minimo' => 'required|integer|min:0',
            'en_produccion' => 'required|integer|min:0',
        ]);

        $inventario->fill($validated);
        $inventario->estado = $this->calcularEstado(
            $inventario->stock,
            $inventario->stock_minimo
        );
        $inventario->save();

        return response()->json($inventario->load(['producto', 'negocio']));
    }

    // Sincronizar productos existentes
    public function sincronizar()
    {
        $productos = Producto::all();

        foreach ($productos as $producto) {

            $existe = Inventario::where("idproducto", $producto->id)->first();

            if (!$existe) {

                Inventario::create([
                    "idproducto" => $producto->id,
                    "idnegocio" => $producto->idnegocio,
                    "stock" => 0,
                    "stock_minimo" => 10,
                    "en_produccion" => 0,
                    "estado" => "Agotado"
                ]);

            }

        }

        return response()->json([
            "message" => "Inventario sincronizado correctamente"
        ]);
    }

    private function calcularEstado($stock, $stockMinimo)
{
        if ($stock <= 0) {
            return "Agotado";
        }

        if ($stock <= $stockMinimo) {
            return "Bajo";
        }

        return "Disponible";


}
/**
 * Obtener productos que alcanzaron su punto de reorden (Stock Bajo o Agotado)
 */

/**
 * Obtener productos que alcanzaron su punto de reorden.
 * Exclusivo para el plan Premium.
 */
public function alertasReorden(Request $request)
{
    try {

        $user = $request->user();

        if (!$user) {
            return response()->json([
                'error' => 'No autorizado'
            ], 401);
        }

        // Obtener negocio del usuario.
        $negocio = \App\Models\Negocio::where(
            'iduser',
            $user->id
        )->first();

        if (!$negocio) {
            return response()->json([
                'error' => 'El usuario no tiene un negocio asociado'
            ], 404);
        }

        // Consultar suscripción activa.
        $suscripcion = DB::table('planesnegocio as pn')
            ->join('plan as p', 'p.id', '=', 'pn.idplan')
            ->where('pn.idnegocio', $negocio->id)
            ->where('pn.status', 'activa')
            ->where('pn.fecha_inicio', '<=', now())
            ->where('pn.fecha_fin', '>', now())
            ->orderByDesc('pn.fecha_fin')
            ->select('p.nombre as nombre_plan')
            ->first();

        // Verificar que tenga una suscripción activa.
        if (!$suscripcion) {
            return response()->json([
                'error' => 'No tienes una suscripción activa.'
            ], 403);
        }

        // Solamente Premium puede consultar alertas.
        if (strtolower(trim($suscripcion->nombre_plan)) !== 'premium') {
            return response()->json([
                'error' => 'Las alertas de inventario están disponibles únicamente en el plan Premium.'
            ], 403);
        }

        // Consultar inventario que alcanzó su punto de reorden.
        $alertas = Inventario::with(['producto.marca'])
            ->where('idnegocio', $negocio->id)
            ->whereColumn('stock', '<=', 'stock_minimo')
            ->get();

        return response()->json([
            'total_alertas' => $alertas->count(),
            'alertas' => $alertas
        ]);

    } catch (\Exception $e) {

        \Log::error('ERROR EN ALERTAS REORDEN', [
            'mensaje' => $e->getMessage(),
            'archivo' => $e->getFile(),
            'linea' => $e->getLine()
        ]);

        return response()->json([
            'error' => 'Error al consultar las alertas de inventario'
        ], 500);
    }
}
}