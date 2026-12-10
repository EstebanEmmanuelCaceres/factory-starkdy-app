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
        $pedidos = $item['pedidos'] ?? [];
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
            'ultima_finalizacion_at' => $this->formatearFecha($item['ultima_finalizacion_at'] ?? null),
            'pedidos' => array_map(fn (object $pedido) => $this->formatearPedido($pedido), $pedidos),
            'pagos' => array_map(fn (object $pago) => $this->formatearPago($pago), $pagos),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatearPedido(object $pedido): array
    {
        $productos = is_array($pedido->productos ?? null) ? $pedido->productos : [];
        $responsablesRaw = is_array($pedido->responsables ?? null) ? $pedido->responsables : [];

        $responsables = array_values(array_unique(array_filter(
            array_map(fn (object $r) => trim((string) ($r->responsable_nombre ?? '')), $responsablesRaw),
            fn (string $nombre) => $nombre !== ''
        )));

        return [
            'id' => (int) $pedido->id,
            'codigo' => (string) ($pedido->codigo ?: "Pedido #{$pedido->id}"),
            'estado' => (string) ($pedido->estado ?? 'pendiente'),
            'precio' => round((float) ($pedido->precio ?? 0), 2),
            'monto_pagado' => round((float) ($pedido->monto_pagado ?? 0), 2),
            'saldo_pendiente' => round((float) ($pedido->saldo_pendiente ?? 0), 2),
            'created_at' => $this->formatearFecha($pedido->created_at ?? null),
            'fecha_finalizacion' => $this->formatearFecha($pedido->fecha_finalizacion ?? null),
            'productos' => array_map(fn (object $prod) => [
                'nombre' => (string) ($prod->producto_nombre ?? ''),
                'cantidad' => (int) ($prod->cantidad ?? 1),
                'atributos' => $this->decodificarAtributos($prod->atributos ?? null),
            ], $productos),
            'responsables' => $responsables,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodificarAtributos(mixed $raw): array
    {
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        if (is_array($raw)) {
            return $raw;
        }
        if (is_object($raw)) {
            return (array) $raw;
        }

        return [];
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
