<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Convierte los índices únicos de productos (sku, tiendanube_product_id, tiendanube_handle)
 * en índices únicos parciales (WHERE deleted_at IS NULL).
 *
 * Así un producto dado de baja lógicamente no bloquea la creación o reimportación
 * de un nuevo producto activo con el mismo SKU, ID de Tiendanube o handle.
 */
return new class extends Migration
{
    /** @var array<string, string> columna => nombre de constraint/índice */
    private const COLUMNAS_UNICAS = [
        'sku' => 'productos_sku_unique',
        'tiendanube_product_id' => 'productos_tiendanube_product_id_unique',
        'tiendanube_handle' => 'productos_tiendanube_handle_unique',
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        foreach (self::COLUMNAS_UNICAS as $columna => $indice) {
            if (!Schema::hasColumn('productos', $columna)) {
                continue;
            }

            if ($driver === 'pgsql') {
                DB::statement("ALTER TABLE productos DROP CONSTRAINT IF EXISTS {$indice}");
                DB::statement("DROP INDEX IF EXISTS {$indice}");
                DB::statement("CREATE UNIQUE INDEX {$indice} ON productos ({$columna}) WHERE deleted_at IS NULL");
            } elseif ($driver === 'sqlite') {
                DB::statement("DROP INDEX IF EXISTS {$indice}");
                DB::statement("CREATE UNIQUE INDEX {$indice} ON productos ({$columna}) WHERE deleted_at IS NULL");
            }
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        foreach (self::COLUMNAS_UNICAS as $columna => $indice) {
            if (!Schema::hasColumn('productos', $columna)) {
                continue;
            }

            if ($driver === 'pgsql') {
                DB::statement("DROP INDEX IF EXISTS {$indice}");
                DB::statement("ALTER TABLE productos ADD CONSTRAINT {$indice} UNIQUE ({$columna})");
            } elseif ($driver === 'sqlite') {
                DB::statement("DROP INDEX IF EXISTS {$indice}");
                DB::statement("CREATE UNIQUE INDEX {$indice} ON productos ({$columna})");
            }
        }
    }
};
