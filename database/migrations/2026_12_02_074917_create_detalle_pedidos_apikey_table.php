<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('detalle_pedidos_apikey', function (Blueprint $table) {
            $table->id();

            $table->foreignId('pedido_api_id')
                ->constrained('pedidos_apikey')
                ->cascadeOnDelete();

            $table->unsignedBigInteger('producto_externo_id');
            $table->string('referencia_producto', 100);
            $table->string('nombre_producto', 255);
            $table->integer('cantidad');
            $table->decimal('precio_unitario', 12, 2);
            $table->decimal('subtotal', 12, 2);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('detalle_pedidos_apikey');
    }
};
