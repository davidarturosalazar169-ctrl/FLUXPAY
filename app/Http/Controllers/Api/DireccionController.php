<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Negocio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DireccionController extends Controller
{
    private function verificarNegocio(Request $request, $id)
    {
        $query = Negocio::where('id', $id);

        if ((int) $request->user()->idrol !== 1) {
            $query->where('iduser', $request->user()->id);
        }

        return $query->firstOrFail();
    }

    public function show(Request $request, $id)
    {
        $this->verificarNegocio($request, $id);

        $direccion = DB::table('direccion')
            ->where('idnegocio', $id)
            ->first();

        return response()->json([
            'direccion' => $direccion
        ]);
    }

    public function update(Request $request, $id)
    {
        $this->verificarNegocio($request, $id);

        $datos = $request->validate([
            'numero_exterior' => 'nullable|string|max:100',
            'numero_interior' => 'nullable|string|max:100',
            'estado' => 'nullable|string|max:100'
        ]);

        $ahora = now();

        $existe = DB::table('direccion')
            ->where('idnegocio', $id)
            ->exists();

        if ($existe) {
            DB::table('direccion')
                ->where('idnegocio', $id)
                ->update(array_merge($datos, [
                    'updated_at' => $ahora
                ]));
        } else {
            DB::table('direccion')->insert(
                array_merge($datos, [
                    'idnegocio' => $id,
                    'created_at' => $ahora,
                    'updated_at' => $ahora
                ])
            );
        }

        $direccion = DB::table('direccion')
            ->where('idnegocio', $id)
            ->first();

        return response()->json([
            'message' => 'Dirección actualizada correctamente',
            'direccion' => $direccion
        ]);
    }
}
