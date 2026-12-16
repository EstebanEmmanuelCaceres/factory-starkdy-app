<?php

namespace App\Console\Commands;

use App\Services\MercadoLibreOrderImporter;
use Illuminate\Console\Command;

class MercadoLibreImportarOrden extends Command
{
    protected $signature = 'mercadolibre:importar {orden : id de la orden en Mercado Libre}';

    protected $description = 'Importa a mano una orden de Mercado Libre como pedido';

    public function handle(MercadoLibreOrderImporter $importer): int
    {
        $ordenId = (string) $this->argument('orden');
        $resultado = $importer->importarPorId($ordenId);

        $this->info("Orden Mercado Libre {$ordenId}: {$resultado}");

        return self::SUCCESS;
    }
}
