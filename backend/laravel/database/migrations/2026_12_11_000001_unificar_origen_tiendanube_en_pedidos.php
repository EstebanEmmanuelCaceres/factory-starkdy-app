<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Unifica el canal/origen de Tiendanube bajo el valor 'tiendanube' (mismo valor que el webhook).
 * - pedidos.canal_marketing = 'tiendanube_web' -> 'tiendanube'
 * - pedidos con canal_marketing = 'tiendanube' y origen = 'manual' -> origen = 'tiendanube'
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pedidos')
            ->where('canal_marketing', 'tiendanube_web')
            ->update(['canal_marketing' => 'tiendanube']);

        DB::table('pedidos')
            ->where('canal_marketing', 'tiendanube')
            ->where('origen', 'manual')
            ->update(['origen' => 'tiendanube']);
    }

    /**
     * Normalización de datos irreversible.
     */
    public function down(): void
    {
    }
};
