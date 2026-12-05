<?php

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Formato de salida tipado para cada cliente en el listado de saldos pendientes.
 */
class ClienteSaldoPendienteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $item = (array) $this->resource;
        $pagos = $item['pagos'] ?? [];

        return [
            'id' => (int) $item['id'],
            'nombre_cliente' => (string) ($item['nombre_cliente'] ?? ''),
            'nombre_empresa' => (string) ($item['nombre_empresa'] ?? ''),
            'email' => !empty($item['email']) ? (string) $item['email'] : null,
            'telefono' => !empty($item['telefono']) ? (string) $item['telefono'] : null,
            'total_pedidos' => round((float) ($item['total_pedidos'] ?? 0), 2),
            'total_pagado' => round((float) ($item['total_pagado'] ?? 0), 2),
            'saldo_pendiente' => round((float) ($item['saldo_pendiente'] ?? 0), 2),
            'porcentaje_pagado' => round((float) ($item['porcentaje_pagado'] ?? 0), 2),
            'cantidad_pedidos' => (int) ($item['cantidad_pedidos'] ?? 0),
            'cantidad_pedidos_pendientes' => (int) ($item['cantidad_pedidos_pendientes'] ?? 0),
            'ultimo_pedido_at' => $this->formatearFecha($item['ultimo_pedido_at'] ?? null),
            'pagos' => array_map(fn (object $pago) => $this->formatearPago($pago), $pagos),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatearPago(object $pago): array
    {
        $medio = $pago->medio_pago ?: $pago->medio ?: null;
        $fechaRaw = $pago->fecha_pago ?? $pago->pagado_at ?? $pago->created_at ?? null;

        return [
            'id' => (int) $pago->id,
            'pedido_id' => (int) $pago->pedido_id,
            'pedido_codigo' => (string) ($pago->pedido_codigo ?: "Pedido #{$pago->pedido_id}"),
            'monto' => round((float) $pago->monto, 2),
            'tipo_cobro' => (string) ($pago->tipo_cobro ?? ''),
            'medio_pago' => $medio !== null ? (string) $medio : '',
            'vendedor_nombre' => !empty($pago->vendedor_nombre) ? (string) $pago->vendedor_nombre : 'Sistema',
            'observaciones' => !empty($pago->observaciones) ? (string) $pago->observaciones : null,
            'fecha_pago' => $this->formatearFecha($fechaRaw),
        ];
    }

    private function formatearFecha(mixed $valor): ?string
    {
        if (empty($valor)) {
            return null;
        }

        return Carbon::parse((string) $valor)->toISOString();
    }
}
