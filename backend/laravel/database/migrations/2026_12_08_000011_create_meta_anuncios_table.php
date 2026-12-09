<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_anuncios', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('nombre');
            $table->string('adset_id')->nullable();
            $table->string('adset_nombre')->nullable();
            $table->string('meta_campania_id')->nullable();
            $table->foreign('meta_campania_id')
                ->references('id')
                ->on('meta_campanias')
                ->nullOnDelete();
            $table->string('estado')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_anuncios');
    }
};
