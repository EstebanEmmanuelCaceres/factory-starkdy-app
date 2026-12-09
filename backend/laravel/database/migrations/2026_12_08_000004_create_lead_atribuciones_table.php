<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_atribuciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->foreignId('whatsapp_numero_id')->nullable()->constrained('whatsapp_numeros')->nullOnDelete();
            $table->string('canal'); // ctwa, organico, manual
            $table->string('meta_ad_id')->nullable()->index();
            $table->string('ctwa_clid')->nullable();
            $table->text('source_url')->nullable();
            $table->string('headline')->nullable();
            $table->text('body')->nullable();
            $table->string('media_type')->nullable();
            $table->string('wamid')->nullable();
            $table->timestamp('recibido_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_atribuciones');
    }
};
