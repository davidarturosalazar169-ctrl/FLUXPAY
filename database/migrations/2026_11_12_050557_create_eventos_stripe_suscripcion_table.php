<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eventos_stripe_suscripcion', function (Blueprint $table) {
            $table->id();

            // Identificador único del evento recibido de Stripe
            $table->string('stripe_event_id')->unique();

            // Identificador de la sesión de pago
            $table->string('stripe_checkout_session_id')->unique();

            // Negocio y plan relacionados
            $table->unsignedBigInteger('idnegocio');
            $table->unsignedBigInteger('idplan');

            // Fecha en que se procesó el evento
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('eventos_stripe_suscripcion');
    }
};
