<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices B-tree faltantes en claves foráneas de alto tráfico (PostgreSQL no indexa FKs automáticamente).
 * Aceleran drásticamente Saldos Pendientes, Pedidos, Cobros, Despacho y Métricas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedido_historial_estado', function (Blueprint $table) {
            $table->index(['pedido_id', 'created_at', 'id'], 'phe_pedido_created_id_idx');
        });

        Schema::table('pagos', function (Blueprint $table) {
            $table->index(['pedido_id', 'estado'], 'pagos_pedido_estado_idx');
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->index(['cliente_id', 'deleted_at'], 'pedidos_cliente_deleted_idx');
            $table->index(['user_id', 'deleted_at'], 'pedidos_user_deleted_idx');
        });
    }

    public function down(): void
    {
        Schema::table('pedido_historial_estado', function (Blueprint $table) {
            $table->dropIndex('phe_pedido_created_id_idx');
        });

        Schema::table('pagos', function (Blueprint $table) {
            $table->dropIndex('pagos_pedido_estado_idx');
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropIndex('pedidos_cliente_deleted_idx');
            $table->dropIndex('pedidos_user_deleted_idx');
        });
    }
};
