<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DetallePedidoApiKey extends Model
{
    protected $table = 'detalle_pedidos_apikey';

    protected $fillable = [
        'pedido_api_id',
        'producto_externo_id',
        'referencia_producto',
        'nombre_producto',
        'cantidad',
        'precio_unitario',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'precio_unitario' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }
}
