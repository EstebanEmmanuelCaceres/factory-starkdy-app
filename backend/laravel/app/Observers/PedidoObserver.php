<?php

namespace App\Observers;

use App\Models\Pedido;
use App\Services\AtribucionService;

class PedidoObserver
{
    public function __construct(private readonly AtribucionService $atribucionService)
    {
    }

    public function created(Pedido $pedido): void
    {
        $this->atribucionService->atribuir($pedido);
    }

    public function updated(Pedido $pedido): void
    {
        if ($pedido->wasChanged('cliente_id') && $pedido->atribucion_tipo !== 'manual') {
            $this->atribucionService->atribuir($pedido);
        }
    }
}
