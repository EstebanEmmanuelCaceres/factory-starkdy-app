<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_insights_diarios', function (Blueprint $table) {
            $table->id();
            $table->date('fecha');
            $table->string('meta_ad_id')->index();
            $table->decimal('gasto', 14, 2)->default(0);
            $table->string('moneda', 3)->default('ARS');
            $table->unsignedBigInteger('impresiones')->default(0);
            $table->unsignedBigInteger('clics')->default(0);
            $table->unsignedInteger('conversaciones_iniciadas')->default(0);
            $table->timestamps();

            $table->unique(['fecha', 'meta_ad_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_insights_diarios');
    }
};
