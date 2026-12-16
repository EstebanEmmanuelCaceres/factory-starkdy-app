<?php

namespace App\Jobs;

use App\Services\MercadoLibreOrderImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Procesa una orden de Mercado Libre recibida por webhook.
 * El webhook lo despacha con dispatchAfterResponse() para responder HTTP 200 < 500ms
 * sin requerir un daemon queue:work en el contenedor.
 */
class ImportarOrdenMercadoLibre implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $orderId,
        public readonly ?string $mlUserId = null,
    ) {
    }

    public function handle(MercadoLibreOrderImporter $importer): void
    {
        try {
            $resultado = $importer->importarPorId($this->orderId, $this->mlUserId);

            Log::info('MercadoLibre job: orden procesada', [
                'order_id' => $this->orderId,
                'ml_user_id' => $this->mlUserId,
                'resultado' => $resultado,
            ]);
        } catch (Throwable $e) {
            Log::error('MercadoLibre job: error procesando orden', [
                'order_id' => $this->orderId,
                'ml_user_id' => $this->mlUserId,
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }
}
