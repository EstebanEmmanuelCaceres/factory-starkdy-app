<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mercadolibre_cuentas', function (Blueprint $table) {
            $table->id();
            $table->string('ml_user_id', 64)->unique();
            $table->string('nickname')->nullable();
            $table->string('site_id', 8)->default('MLA');
            $table->text('access_token');
            $table->text('refresh_token');
            $table->timestamp('expires_at')->nullable();
            $table->string('scope')->nullable();
            $table->boolean('activo')->default(true);
            $table->text('ultimo_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mercadolibre_cuentas');
    }
};
