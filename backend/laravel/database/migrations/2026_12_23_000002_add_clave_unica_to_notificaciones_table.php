<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega `clave_unica` nullable + unique a `notificaciones` para deduplicar
 * avisos programados (ej. `vencimiento:{pedido_id}:{YYYY-MM-DD}`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notificaciones', function (Blueprint $table) {
            $table->string('clave_unica', 120)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('notificaciones', function (Blueprint $table) {
            $table->dropUnique(['clave_unica']);
            $table->dropColumn('clave_unica');
        });
    }
};
