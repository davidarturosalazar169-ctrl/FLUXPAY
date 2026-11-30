<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\Producto;
use App\Models\Inventario;
use App\Models\Negocio;

class ProductoController extends Controller
{
    /**
     * Obtener el negocio del usuario autenticado.
     */
    private function obtenerNegocioUsuario(Request $request)
    {
        $user = $request->user();

        return Negocio::where('iduser', $user->id)->first();
    }

    /**
     * Obtener la suscripción activa del negocio.
     */
    private function obtenerSuscripcionActiva($idNegocio)
    {
        return DB::table('planesnegocio as pn')
            ->join('plan as p', 'p.id', '=', 'pn.idplan')
            ->where('pn.idnegocio', $idNegocio)
            ->where('pn.status', 'activa')
            ->where('pn.fecha_inicio', '<=', now())
            ->where('pn.fecha_fin', '>', now())
            ->orderByDesc('pn.fecha_fin')
            ->select('p.nombre as nombre_plan')
            ->first();
    }

    /**
     * Identificar el tipo de plan.
     */
    private function obtenerTipoPlan($idNegocio)
    {
        $suscripcion = $this->obtenerSuscripcionActiva($idNegocio);

        if (!$suscripcion) {
            return null;
        }

        return strtolower(trim($suscripcion->nombre_plan));
    }

    /**
     * LISTAR PRODUCTOS.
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
                'error' => 'Error al consultar los productos'
            ], 500);
        }
    }

    /**
     * CREAR PRODUCTO.
     */
    public function store(Request $request)
    {
        try {

            $validated = $request->validate([
                'nombre'       => 'required|string',
                'idmarca'      => 'required|integer',
                'tipoProducto' => 'required|string',
                'precio'       => 'required|numeric|min:0',
                'stock'        => 'sometimes|integer|min:0',
                'stock_minimo' => 'sometimes|integer|min:0',
            ]);

            $negocio = $this->obtenerNegocioUsuario($request);

            if (!$negocio) {
                return response()->json([
                    'error' => 'El usuario no tiene un negocio asociado'
                ], 404);
            }

            $producto = DB::transaction(function () use (
                $request,
                $negocio,
                $validated
            ) {

                // Bloquear el negocio mientras se verifica el límite.
                $negocioBloqueado = Negocio::where('id', $negocio->id)
                    ->lockForUpdate()
                    ->first();

                if (!$negocioBloqueado) {
                    throw new \Exception('No se encontró el negocio');
                }

                // Verificar suscripción activa.
                $plan = $this->obtenerTipoPlan($negocio->id);

                if (!$plan) {
                    abort(403, 'No tienes una suscripción activa. Activa un plan para registrar productos.');
                }

                // Validar que el plan sea reconocido.
                if (!in_array($plan, ['basico', 'estandar', 'premium'])) {
                    abort(403, 'El plan de suscripción no es válido.');
                }

                // Límite de 75 productos para Básico.
                if ($plan === 'basico') {

                    $totalProductos = Producto::where(
                        'idnegocio',
                        $negocio->id
                    )->count();

                    if ($totalProductos >= 75) {
                        abort(403, 'Has alcanzado el límite de 75 productos del plan Básico. Cambia a Estándar o Premium para registrar más productos.');
                    }
                }

                // Obtener valores del inventario.
                $stockInicial = $request->input('stock', 0);

                // Básico utiliza un punto de reorden fijo de 10.
                // Estándar y Premium pueden configurarlo.
                $stockMinimo = $plan === 'basico'
                    ? 10
                    : $request->input('stock_minimo', 10);

                // Calcular estado del inventario.
                $estadoInicial = $stockInicial <= 0
                    ? 'Agotado'
                    : (
                        $stockInicial <= $stockMinimo
                            ? 'Bajo'
                            : 'Disponible'
                    );

                // Los datos de inventario no pertenecen a productos.
                unset(
                    $validated['stock'],
                    $validated['stock_minimo']
                );

                // Asignar negocio y estado.
                $validated['idnegocio'] = $negocio->id;
                $validated['status'] = 1;

                // Crear producto.
                $nuevoProducto = Producto::create($validated);

                // Crear inventario relacionado.
                Inventario::create([
                    'idproducto'    => $nuevoProducto->id,
                    'idnegocio'     => $negocio->id,
                    'stock'         => $stockInicial,
                    'stock_minimo'  => $stockMinimo,
                    'en_produccion' => 0,
                    'estado'        => $estadoInicial
                ]);

                return $nuevoProducto->load([
                    'marca',
                    'inventario'
                ]);
            });

            return response()->json($producto, 201);

        } catch (ValidationException $e) {
            throw $e;

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'error' => $e->getMessage()
            ], $e->getStatusCode());

        } catch (\Exception $e) {

            \Log::error('PRODUCTOS - ERROR STORE', [
                'mensaje' => $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine(),
            ]);

            return response()->json([
                'error' => 'Error al crear el producto'
            ], 500);
        }
    }

    /**
     * EDITAR PRODUCTO.
     */
    public function update(Request $request, $id)
    {
        try {

            $negocio = $this->obtenerNegocioUsuario($request);

            if (!$negocio) {
                return response()->json([
                    'error' => 'El usuario no tiene un negocio asociado'
                ], 404);
            }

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
                'precio'       => 'required|numeric|min:0',
                'stock'        => 'sometimes|integer|min:0',
                'stock_minimo' => 'sometimes|integer|min:0',
            ]);

            $plan = $this->obtenerTipoPlan($negocio->id);

            if (!$plan || !in_array($plan, [
                'basico',
                'estandar',
                'premium'
            ])) {
                return response()->json([
                    'error' => 'No tienes una suscripción activa o tu plan no es válido.'
                ], 403);
            }

            DB::transaction(function () use (
                $producto,
                $validated,
                $request,
                $plan
            ) {

                $inventario = Inventario::where(
                    'idproducto',
                    $producto->id
                )->first();

                $nuevoStock = $request->has('stock')
                    ? $request->input('stock')
                    : ($inventario->stock ?? 0);

                if ($plan === 'basico') {

                    // Básico no puede modificar el punto de reorden.
                    $nuevoMinimo = 10;

                } else {

                    $nuevoMinimo = $request->has('stock_minimo')
                        ? $request->input('stock_minimo')
                        : ($inventario->stock_minimo ?? 10);
                }

                $nuevoEstado = $nuevoStock <= 0
                    ? 'Agotado'
                    : (
                        $nuevoStock <= $nuevoMinimo
                            ? 'Bajo'
                            : 'Disponible'
                    );

                // Evitar guardar los campos de inventario en productos.
                unset(
                    $validated['stock'],
                    $validated['stock_minimo']
                );

                // Actualizar producto.
                $producto->update($validated);

                // Actualizar inventario.
                if ($inventario) {

                    $inventario->update([
                        'stock'        => $nuevoStock,
                        'stock_minimo' => $nuevoMinimo,
                        'estado'       => $nuevoEstado
                    ]);
                }
            });

            return response()->json([
                'message' => 'Producto actualizado correctamente',
                'producto' => $producto->fresh()->load([
                    'marca',
                    'inventario'
                ])
            ]);

        } catch (ValidationException $e) {
            throw $e;

        } catch (\Exception $e) {

            \Log::error('PRODUCTOS - ERROR UPDATE', [
                'id_producto' => $id,
                'mensaje' => $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine(),
            ]);

            return response()->json([
                'error' => 'Error al actualizar el producto'
            ], 500);
        }
    }

    /**
     * ELIMINAR PRODUCTO.
     */
    public function destroy(Request $request, $id)
    {
        try {

            $negocio = $this->obtenerNegocioUsuario($request);

            if (!$negocio) {
                return response()->json([
                    'error' => 'El usuario no tiene un negocio asociado'
                ], 404);
            }

            $producto = Producto::where('id', $id)
                ->where('idnegocio', $negocio->id)
                ->first();

            if (!$producto) {
                return response()->json([
                    'error' => 'Producto no encontrado en el negocio'
                ], 404);
            }

            DB::transaction(function () use ($producto) {

                // Eliminar inventario relacionado.
                Inventario::where(
                    'idproducto',
                    $producto->id
                )->delete();

                // Eliminar producto.
                $producto->delete();
            });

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
                'error' => 'Error al eliminar el producto'
            ], 500);
        }
    }
}
