<?php

namespace App\Repositories;

use App\Models\Guia;

/**
 * Acceso a datos de las guías (`guias`). Solo queries, sin lógica de negocio.
 */
class GuiaRepository
{
    public function buscarPorPedido(int $pedidoId): ?Guia
    {
        return Guia::query()->with('subidoPor:id,name')->where('pedido_id', $pedidoId)->first();
    }

    /**
     * Crea la guía del pedido o, si ya tenía una, la reemplaza (Guia::$wasRecentlyCreated indica cuál fue el caso).
     */
    public function guardar(int $pedidoId, string $ruta, ?int $usuarioId): Guia
    {
        $guia = Guia::firstOrNew(['pedido_id' => $pedidoId]);
        // La ruta es siempre la misma por pedido: sin tocar updated_at no cambiaría la fecha al reemplazar
        $guia->fill(['ruta' => $ruta, 'subido_por' => $usuarioId])->updated_at = now();
        $guia->save();

        return $guia->load('subidoPor:id,name');
    }

    public function eliminar(Guia $guia): void
    {
        $guia->delete();
    }
}
