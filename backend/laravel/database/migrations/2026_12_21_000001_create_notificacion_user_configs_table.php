<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración por usuario de los tipos de notificaciones internas habilitados.
 *
 * Si no existe fila para (user_id, tipo), se aplica el valor por defecto del rol
 * definido en NotificacionService::ROLES_DESTINATARIOS (admin => true, resto => false).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notificacion_user_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('tipo', 50);
            $table->boolean('habilitado');
            $table->timestamps();

            $table->unique(['user_id', 'tipo']);
            $table->index(['tipo', 'habilitado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacion_user_configs');
    }
};
