<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Integración de productos y variantes de Tiendanube (aditiva).
 *
 * - productos.tiendanube_product_id: id numérico del producto en Tiendanube (como string, nullable + único).
 * - productos.tiendanube_handle: slug / "Identificador de URL" de Tiendanube (nullable + único).
 * - producto_variantes: cada permutación de atributos de un producto con su precio exacto, SKU, stock y tiendanube_variant_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            if (!Schema::hasColumn('productos', 'tiendanube_product_id')) {
                $table->string('tiendanube_product_id')->nullable()->unique();
            }
            if (!Schema::hasColumn('productos', 'tiendanube_handle')) {
                $table->string('tiendanube_handle')->nullable()->unique();
            }
        });

        $esPgsql = DB::getDriverName() === 'pgsql';

        Schema::create('producto_variantes', function (Blueprint $table) use ($esPgsql) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->string('tiendanube_variant_id')->nullable()->unique();
            $table->string('sku', 100)->nullable()->index();
            if ($esPgsql) {
                $table->jsonb('valores')->default(DB::raw("'{}'::jsonb"));
            } else {
                $table->json('valores')->default('{}');
            }
            $table->decimal('precio', 12, 2)->nullable();
            $table->decimal('precio_promocional', 12, 2)->nullable();
            $table->integer('stock')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        if ($esPgsql) {
            DB::statement(<<<'SQL'
                ALTER TABLE producto_variantes
                ADD CONSTRAINT pv_valores_objeto_chk CHECK (jsonb_typeof(valores) = 'object')
            SQL);

            DB::statement(<<<'SQL'
                CREATE UNIQUE INDEX pv_unica_variante
                ON producto_variantes (producto_id, valores)
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_variantes');

        Schema::table('productos', function (Blueprint $table) {
            if (Schema::hasColumn('productos', 'tiendanube_handle')) {
                $table->dropUnique(['tiendanube_handle']);
                $table->dropColumn('tiendanube_handle');
            }
            if (Schema::hasColumn('productos', 'tiendanube_product_id')) {
                $table->dropUnique(['tiendanube_product_id']);
                $table->dropColumn('tiendanube_product_id');
            }
        });
    }
};
