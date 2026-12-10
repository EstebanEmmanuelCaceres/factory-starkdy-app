<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices para la vista de Producción (tablero, tiempos e historial), que consulta tareas y
 * líneas de pedido en bloque. PostgreSQL no indexa las claves foráneas solo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('responsables_etapas', function (Blueprint $table) {
            $table->index('pedido_id', 're_pedido_idx');
            $table->index(['estado', 'fecha_fin'], 're_estado_fecha_fin_idx');
            $table->index(['user_id', 'estado'], 're_user_estado_idx');
        });

        Schema::table('pedido_productos', function (Blueprint $table) {
            $table->index('pedido_id', 'pp_pedido_idx');
        });
    }

    public function down(): void
    {
        Schema::table('responsables_etapas', function (Blueprint $table) {
            $table->dropIndex('re_pedido_idx');
            $table->dropIndex('re_estado_fecha_fin_idx');
            $table->dropIndex('re_user_estado_idx');
        });

        Schema::table('pedido_productos', function (Blueprint $table) {
            $table->dropIndex('pp_pedido_idx');
        });
    }
};
