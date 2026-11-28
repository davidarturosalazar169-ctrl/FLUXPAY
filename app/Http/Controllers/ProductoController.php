<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Producto;
use App\Models\Inventario;
use App\Models\Negocio;

class ProductoController extends Controller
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
     * LISTAR PRODUCTOS (¡Aquí agregamos el 'inventario'!)
     */
    public function index(Request $request)
    {
        try {

            $negocio = $this->obtenerNegocioUsuario($request);

            if (!$negocio) {
                return response()->json([
                    'error' => 'El usuario no tiene un negocio asociado'
                ], 404);
            }

            // MODIFICACIÓN SEGURA: Añadimos 'inventario' para que traiga el stock y reorden
            $productos = Producto::with(['marca', 'inventario'])
                ->where('idnegocio', $negocio->id)
                ->get();

            return response()->json($productos);

        } catch (\Exception $e) {

            \Log::error('PRODUCTOS - ERROR INDEX', [
                'mensaje' => $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine(),
            ]);

            return response()->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * CREAR PRODUCTO
     */
    public function store(Request $request)
    {
        try {

            $validated = $request->validate([
                'nombre'       => 'required|string',
                'idmarca'      => 'required|integer',
                'tipoProducto' => 'required|string',
                'precio'       => 'required|numeric',
                'stock'        => 'sometimes|integer|min:0',        // Opcional por si viene del form
                'stock_minimo' => 'sometimes|integer|min:0',        // Opcional por si viene del form
            ]);

            // Obtener negocio real del usuario
            $negocio = $this->obtenerNegocioUsuario($request);

            if (!$negocio) {
                return response()->json([
                    'error' => 'El usuario no tiene un negocio asociado'
                ], 404);
            }

            // Asignar negocio correcto
            $validated['idnegocio'] = $negocio->id;

            // Forzar status a 1
            $validated['status'] = 1;

            // Crear producto
            $producto = Producto::create($validated);

            // Capturar stock y stock_minimo enviados (o usar valores por defecto si no vienen)
            $stockInicial = $request->input('stock', 25);
            $stockMinimo = $request->input('stock_minimo', 10);
            
            // Calcular estado inicial basado en tu regla de negocio
            $estadoInicial = $stockInicial <= 0 ? 'Agotado' : ($stockInicial <= $stockMinimo ? 'Bajo' : 'Disponible');

            // Crear inventario automáticamente ligado al producto
            Inventario::create([
                'idproducto'    => $producto->id,
                'idnegocio'     => $negocio->id,
                'stock'         => $stockInicial,
                'stock_minimo'  => $stockMinimo,
                'en_produccion' => 0,
                'estado'        => $estadoInicial
            ]);

            return response()->json($producto->load(['marca', 'inventario']), 201);

        } catch (\Exception $e) {

            \Log::error('PRODUCTOS - ERROR STORE', [
                'mensaje' => $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine(),
            ]);

            return response()->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * EDITAR PRODUCTO
     */
    public function update(Request $request, $id)
    {
        try {

            // Obtener negocio real del usuario
            $negocio = $this->obtenerNegocioUsuario($request);

            if (!$negocio) {
                return response()->json([
                    'error' => 'El usuario no tiene un negocio asociado'
                ], 404);
            }

            // Buscar producto dentro del negocio
            $producto = Producto::where('id', $id)
                ->where('idnegocio', $negocio->id)
                ->first();

            if (!$producto) {
                return response()->json([
                    'error' => 'Producto no encontrado en el negocio'
                ], 404);
            }

            $validated = $request->validate([
                'nombre'       => 'required|string',
                'idmarca'      => 'required|integer',
                'tipoProducto' => 'required|string',
                'precio'       => 'required|numeric',
                'stock'        => 'sometimes|integer|min:0',
                'stock_minimo' => 'sometimes|integer|min:0',
            ]);

            // Actualizar datos del producto
            $producto->update($validated);

            // Actualizar también el inventario si el usuario modificó stock o stock_minimo
            $inventario = Inventario::where('idproducto', $producto->id)->first();
            if ($inventario) {
                $nuevoStock = $request->has('stock') ? $request->stock : $inventario->stock;
                $nuevoMinimo = $request->has('stock_minimo') ? $request->stock_minimo : $inventario->stock_minimo;
                
                $nuevoEstado = $nuevoStock <= 0 ? 'Agotado' : ($nuevoStock <= $nuevoMinimo ? 'Bajo' : 'Disponible');

                $inventario->update([
                    'stock'        => $nuevoStock,
                    'stock_minimo' => $nuevoMinimo,
                    'estado'       => $nuevoEstado
                ]);
            }

            return response()->json([
                'message' => 'Producto actualizado correctamente',
                'producto' => $producto->load(['marca', 'inventario'])
            ]);

        } catch (\Exception $e) {

            \Log::error('PRODUCTOS - ERROR UPDATE', [
                'id_producto' => $id,
                'mensaje' => $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine(),
            ]);

            return response()->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * ELIMINAR PRODUCTO
     */
    public function destroy(Request $request, $id)
    {
        try {

            // Obtener negocio real del usuario
            $negocio = $this->obtenerNegocioUsuario($request);

            if (!$negocio) {
                return response()->json([
                    'error' => 'El usuario no tiene un negocio asociado'
                ], 404);
            }

            // Buscar producto dentro del negocio
            $producto = Producto::where('id', $id)
                ->where('idnegocio', $negocio->id)
                ->first();

            if (!$producto) {
                return response()->json([
                    'error' => 'Producto no encontrado en el negocio'
                ], 404);
            }

            // Eliminar inventario relacionado
            Inventario::where('idproducto', $producto->id)->delete();

            // Eliminar producto
            $producto->delete();

            return response()->json([
                'message' => 'Producto eliminado correctamente'
            ]);

        } catch (\Exception $e) {

            \Log::error('PRODUCTOS - ERROR DELETE', [
                'id_producto' => $id,
                'mensaje' => $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine(),
            ]);

            return response()->json([
                'error' => $e->getMessage()
            ], 500);
        }
    }
}