<?php

namespace App\Repositories;

use App\Models\Remito;

/**
 * Acceso a datos de los remitos (`remitos`). Solo queries, sin lógica de negocio.
 */
class RemitoRepository
{
    public function buscarPorPedido(int $pedidoId): ?Remito
    {
        return Remito::query()->with('generadoPor:id,name')->where('pedido_id', $pedidoId)->first();
    }

    public function crear(int $pedidoId, string $ruta, ?int $usuarioId): Remito
    {
        return Remito::create(['pedido_id' => $pedidoId, 'ruta' => $ruta, 'generado_por' => $usuarioId])
            ->load('generadoPor:id,name');
    }
}
