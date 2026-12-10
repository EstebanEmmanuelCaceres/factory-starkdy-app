<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->string('telefono_e164')->unique();
            $table->string('wa_id')->nullable();
            $table->string('nombre_perfil')->nullable();
            $table->foreignId('cliente_id')->nullable()->index()->constrained('clientes')->nullOnDelete();
            $table->foreignId('whatsapp_numero_id')->nullable()->constrained('whatsapp_numeros')->nullOnDelete();
            $table->string('estado')->default('nuevo'); // nuevo, ganado
            $table->timestamp('primer_contacto_at');
            $table->timestamp('ultimo_contacto_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
