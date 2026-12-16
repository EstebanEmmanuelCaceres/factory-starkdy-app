<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('configuraciones', function (Blueprint $table) {
            $table->string('clave', 100)->primary();
            $table->string('valor', 255);
            $table->timestamps();
        });

        $ahora = now();
        DB::table('configuraciones')->insert([
            'clave' => 'produccion_dias_vencimiento',
            'valor' => (string) max(1, (int) config('produccion.dias_vencimiento', 13)),
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('configuraciones');
    }
};
