<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class CambioPasswordController extends Controller
{
    public function actualizar(Request $request)
    {
        $datos = $request->validate([
            'password_actual' => 'required|string',
            'password_nueva' => [
                'required',
                'string',
                'min:8',
                'confirmed',
                'different:password_actual'
            ]
        ]);

        $usuario = $request->user();

        if (!Hash::check(
            $datos['password_actual'],
            $usuario->password
        )) {
            return response()->json([
                'message' => 'La contraseña actual es incorrecta.'
            ], 422);
        }

        $usuario->password = Hash::make(
            $datos['password_nueva']
        );

        $usuario->save();

        return response()->json([
            'message' => 'Contraseña actualizada correctamente.'
        ]);
    }
}
