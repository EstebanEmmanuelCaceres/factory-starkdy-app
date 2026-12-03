<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guía de envío en PDF cargada en un pedido: una por pedido (si se carga otra, reemplaza a la anterior).
 * El archivo vive en el disco privado (storage/app/private/guias); esta tabla guarda dónde está y quién lo subió.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->unique()->constrained('pedidos')->restrictOnDelete();
            $table->string('ruta'); // relativa al disco configurado en config/guia.php
            $table->foreignId('subido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guias');
    }
};
