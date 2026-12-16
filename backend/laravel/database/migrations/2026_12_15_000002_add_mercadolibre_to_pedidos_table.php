<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('mercadolibre_order_id', 64)->nullable()->unique();
            $table->string('mercadolibre_pack_id', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropUnique(['mercadolibre_order_id']);
            $table->dropIndex(['mercadolibre_pack_id']);
            $table->dropColumn(['mercadolibre_order_id', 'mercadolibre_pack_id']);
        });
    }
};
