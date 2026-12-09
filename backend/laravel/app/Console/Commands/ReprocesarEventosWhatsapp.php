<?php

namespace App\Console\Commands;

use App\Models\WhatsappEvento;
use App\Services\WhatsappLeadService;
use Illuminate\Console\Command;

class ReprocesarEventosWhatsapp extends Command
{
    protected $signature = 'whatsapp:reprocesar';

    protected $description = 'Reprocesa eventos de WhatsApp pendientes con menos de 5 intentos';

    public function handle(WhatsappLeadService $service): int
    {
        $procesados = 0;
        $fallidos = 0;

        WhatsappEvento::whereNull('procesado_at')
            ->where('intentos', '<', 5)
            ->orderBy('id')
            ->chunkById(100, function ($eventos) use ($service, &$procesados, &$fallidos): void {
                foreach ($eventos as $evento) {
                    $service->procesar($evento);
                    $evento->refresh();

                    if ($evento->procesado_at !== null) {
                        $procesados++;
                    } else {
                        $fallidos++;
                    }
                }
            });

        $this->info("Eventos de WhatsApp reprocesados: {$procesados}. Fallidos: {$fallidos}.");

        return self::SUCCESS;
    }
}
