<?php

namespace App\Http\Controllers;

use App\Models\ClienteNegocio;
use App\Models\Negocio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClienteNegocioController extends Controller
{
    /**
     * Obtener el negocio del usuario autenticado.
     */
    private function obtenerNegocioUsuario(Request $request)
    {
        $usuario = $request->user();

        if (!$usuario) {
            return null;
        }

        return Negocio::where('iduser', $usuario->id)->first();
    }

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

    /**
     * Respuesta cuando el negocio no tiene Premium.
     */
    private function accesoDenegado()
    {
        return response()->json([
            'error' => 'La gestión de clientes está disponible únicamente en el plan Premium.',
            'plan_requerido' => 'Premium'
        ], 403);
    }

    // CONSULTAR: listar clientes del negocio.
    public function index(Request $request)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'error' => 'El usuario no tiene un negocio asociado.',
            ], 404);
        }

        if (!$this->negocioTienePremium($negocio->id)) {
            return $this->accesoDenegado();
        }

        $clientes = ClienteNegocio::where('idnegocio', $negocio->id)
            ->orderBy('nombreCliente')
            ->get();

        return response()->json($clientes);
    }

    // ALTA: registrar un cliente.
    public function store(Request $request)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'error' => 'El usuario no tiene un negocio asociado.',
            ], 404);
        }

        if (!$this->negocioTienePremium($negocio->id)) {
            return $this->accesoDenegado();
        }

        $validated = $request->validate([
            'nombreCliente' => 'required|string|max:255',
            'telefono' => 'nullable|string|max:20',
        ]);

        $cliente = ClienteNegocio::create([
            'nombreCliente' => $validated['nombreCliente'],
            'telefono' => $validated['telefono'] ?? null,
            'idnegocio' => $negocio->id,
            'puntos' => 0,
        ]);

        return response()->json([
            'mensaje' => 'Cliente registrado correctamente.',
            'cliente' => $cliente,
        ], 201);
    }

    // MODIFICAR: actualizar nombre o teléfono.
    public function update(Request $request, $id)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'error' => 'El negocio no existe.',
            ], 404);
        }

        if (!$this->negocioTienePremium($negocio->id)) {
            return $this->accesoDenegado();
        }

        $cliente = ClienteNegocio::where('id', $id)
            ->where('idnegocio', $negocio->id)
            ->first();

        if (!$cliente) {
            return response()->json([
                'error' => 'Cliente no encontrado en este negocio.',
            ], 404);
        }

        $validated = $request->validate([
            'nombreCliente' => 'sometimes|required|string|max:255',
            'telefono' => 'sometimes|nullable|string|max:20',
        ]);

        $cliente->fill($validated);
        $cliente->save();

        return response()->json([
            'mensaje' => 'Cliente actualizado correctamente.',
            'cliente' => $cliente,
        ]);
    }

    // BAJA: eliminar un cliente del negocio.
    public function destroy(Request $request, $id)
    {
        $negocio = $this->obtenerNegocioUsuario($request);

        if (!$negocio) {
            return response()->json([
                'error' => 'El negocio no existe.',
            ], 404);
        }

        if (!$this->negocioTienePremium($negocio->id)) {
            return $this->accesoDenegado();
        }

        $cliente = ClienteNegocio::where('id', $id)
            ->where('idnegocio', $negocio->id)
            ->first();

        if (!$cliente) {
            return response()->json([
                'error' => 'Cliente no encontrado en este negocio.',
            ], 404);
        }

        $cliente->delete();

        return response()->json([
            'mensaje' => 'Cliente eliminado correctamente.',
        ]);
    }
}
