<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Negocio;
use Illuminate\Http\Request;

class NegocioController extends Controller
{
    // LISTAR
    public function index(Request $request)
    {
        $query = Negocio::query();

        // ADMIN VE TODO
        if ($request->user()->idrol != 1) {
            $query->where('iduser', $request->user()->id);
        }

        return response()->json($query->get());
    }

    // CREAR
    public function store(Request $request)
    {
        $request->validate([
            'nombre' => 'required',
            'descripcion' => 'nullable',
            'telefono' => 'nullable',
            'status' => 'nullable|integer|in:0,1,2',
        ]);

        $negocio = Negocio::create([
            'nombre' => $request->nombre,
            'descripcion' => $request->descripcion,
            'telefono' => $request->telefono,
            'status' => $request->status ?? 1,
            'iduser' => $request->user()->id, // 🔥 toma el usuario logueado
        ]);

        return response()->json($negocio, 201);
    }

    // ACTUALIZAR
    
public function update(Request $request, $id)
{
    $query = Negocio::where('id', $id);

    if ($request->user()->idrol != 1) {
        $query->where('iduser', $request->user()->id);
    }

    $negocio = $query->firstOrFail();

    if ($request->has('status') && $request->user()->idrol != 1) {
        return response()->json([
            'message' => 'No tienes permiso para cambiar el estado.'
        ], 403);
    }

    $datos = $request->validate([
        'nombre' => 'required|string|max:255',
        'descripcion' => 'nullable|string',
        'telefono' => 'nullable|string|max:20',
        'rfc' => 'nullable|string|max:13',
        'codigo_postal' => 'nullable|string|max:10',
        'status' => 'sometimes|integer|in:0,1,2',
    ]);

    $negocio->update($datos);

    return response()->json([
        'message' => 'Negocio actualizado correctamente',
        'negocio' => $negocio->fresh()
    ]);
}


    // ELIMINAR
    public function destroy(Request $request, $id)
    {
        $query = Negocio::where('id', $id);

        if ($request->user()->idrol != 1) {
            $query->where('iduser', $request->user()->id);
        }

        $negocio = $query->firstOrFail();
        $negocio->delete();

        return response()->json(['message' => 'Negocio eliminado']);
    }
}