<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->foreignId('lead_atribucion_id')->nullable()->constrained('lead_atribuciones')->nullOnDelete();
            $table->string('atribucion_tipo')->nullable(); // auto, manual, sin_dato
            $table->string('canal_marketing')->nullable(); // ctwa, organico, tiendanube_web, local, recomendacion, otro
            $table->string('meta_campania_id')->nullable()->index();
            $table->timestamp('capi_enviado_at')->nullable();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['meta_campania_id']);
            $table->dropConstrainedForeignId('lead_atribucion_id');
            $table->dropColumn([
                'atribucion_tipo',
                'canal_marketing',
                'meta_campania_id',
                'capi_enviado_at',
            ]);
        });
    }
};
