<?php

use App\Services\Produccion\ClasificadorFamilia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Familias de producto: agrupan productos equivalentes o renombrados para estimar tiempos de
 * producción con más pedidos. Crea las 16 familias de la planilla de tiempos y clasifica los
 * productos existentes por su nombre (ver ClasificadorFamilia).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('familias_producto', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 120)->unique();
            $table->timestamps();
        });

        Schema::table('productos', function (Blueprint $table) {
            if (DB::getDriverName() === 'sqlite') {
                // En SQLite (tests) agregar una FK reconstruye la tabla y pierde los índices únicos parciales
                $table->unsignedBigInteger('familia_id')->nullable();
            } else {
                $table->foreignId('familia_id')->nullable()->after('sku')
                    ->constrained('familias_producto')->nullOnDelete();
            }
        });

        $ahora = now();
        $ids = [];
        foreach (ClasificadorFamilia::FAMILIAS as $nombre) {
            $ids[$nombre] = DB::table('familias_producto')->insertGetId([
                'nombre' => $nombre,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        // Incluye los productos dados de baja: siguen apareciendo en pedidos viejos que entran en las estadísticas
        DB::table('productos')->select('id', 'nombre')->orderBy('id')->chunk(500, function ($productos) use ($ids) {
            foreach ($productos as $producto) {
                DB::table('productos')->where('id', $producto->id)->update([
                    'familia_id' => $ids[ClasificadorFamilia::clasificar($producto->nombre)],
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            if (DB::getDriverName() === 'sqlite') {
                $table->dropColumn('familia_id');
            } else {
                $table->dropConstrainedForeignId('familia_id');
            }
        });
        Schema::dropIfExists('familias_producto');
    }
};
