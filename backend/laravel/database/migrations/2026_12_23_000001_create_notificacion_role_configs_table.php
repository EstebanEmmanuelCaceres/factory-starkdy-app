<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración por rol de los tipos de notificaciones internas habilitados.
 *
 * Precedencia de configuración efectiva:
 * 1. Override individual en `notificacion_user_configs` (`user_id`, `tipo`).
 * 2. Configuración por rol en `notificacion_role_configs` (`role_id`, `tipo`).
 * 3. Fallback en código `NotificacionService::ROLES_DESTINATARIOS[$tipo]`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notificacion_role_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('tipo', 50);
            $table->boolean('habilitado');
            $table->timestamps();

            $table->unique(['role_id', 'tipo']);
            $table->index(['tipo', 'habilitado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacion_role_configs');
    }
};
