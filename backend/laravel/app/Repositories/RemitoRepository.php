<?php

namespace App\Repositories;

use App\Models\Remito;
use Illuminate\Database\Eloquent\Collection;

/**
 * Acceso a datos de los remitos (`remitos`). Solo queries, sin lógica de negocio.
 */
class RemitoRepository
{
    public function buscarPorPedido(int $pedidoId): ?Remito
    {
        return Remito::query()->with('generadoPor:id,name')->where('pedido_id', $pedidoId)->first();
    }

    /**
     * @param array<int, int> $pedidoIds
     * @return Collection<int, Remito>
     */
    public function buscarPorPedidos(array $pedidoIds): Collection
    {
        return Remito::query()->whereIn('pedido_id', $pedidoIds)->get()->keyBy('pedido_id');
    }

    public function crear(int $pedidoId, string $ruta, ?int $usuarioId): Remito
    {
        return Remito::create(['pedido_id' => $pedidoId, 'ruta' => $ruta, 'generado_por' => $usuarioId])
            ->load('generadoPor:id,name');
    }
}
