<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo de notificaciones internas:
 * - `notificaciones`: 1 fila por evento ocurrido (pedido cargado, cobro registrado, etc.).
 * - `notificacion_usuarios`: 1 fila por usuario destinatario, con su estado de lectura individual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notificaciones', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 50)->index();
            $table->string('titulo', 150);
            $table->text('mensaje');
            $table->string('entidad_tipo', 50)->nullable();
            $table->unsignedBigInteger('entidad_id')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['entidad_tipo', 'entidad_id']);
        });

        Schema::create('notificacion_usuarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notificacion_id')->constrained('notificaciones')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('leida_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['notificacion_id', 'user_id']);
            $table->index(['user_id', 'leida_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notificacion_usuarios');
        Schema::dropIfExists('notificaciones');
    }
};
