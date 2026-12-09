<?php

namespace App\Console\Commands;

use App\Models\Pedido;
use App\Services\AtribucionService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class RecalcularAtribucionPedidos extends Command
{
    protected $signature = 'atribucion:recalcular {--desde= : Fecha mínima de creación (YYYY-MM-DD)}';

    protected $description = 'Recalcula la atribución automática de pedidos no manuales';

    public function handle(AtribucionService $atribucionService): int
    {
        $query = Pedido::query()
            ->where(function ($q): void {
                $q->whereNull('atribucion_tipo')
                    ->orWhere('atribucion_tipo', '!=', 'manual');
            })
            ->orderBy('id');

        $desde = $this->option('desde');
        if (is_string($desde) && trim($desde) !== '') {
            $query->where('created_at', '>=', Carbon::parse(trim($desde))->startOfDay());
        }

        $recalculados = 0;

        $query->chunkById(200, function ($pedidos) use ($atribucionService, &$recalculados): void {
            foreach ($pedidos as $pedido) {
                $atribucionService->atribuir($pedido);
                $recalculados++;
            }
        });

        $this->info("Pedidos recalculados: {$recalculados}.");

        return self::SUCCESS;
    }
}
