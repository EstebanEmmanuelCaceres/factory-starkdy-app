<?php

namespace App\Services;

use App\Models\User;
use App\Repositories\ClienteRepository;

/**
 * Servicio de lógica de negocio del dominio Cliente.
 *
 * Centraliza reglas de alcance por rol y consolidación de saldos pendientes para mantener
 * los controladores delgados y facilitar una eventual extracción del submódulo de saldos.
 */
class ClienteService
{
    private const ROLES_SOLO_PROPIOS = ['vendedor'];

    public function __construct(
        private readonly ClienteRepository $clienteRepository
    ) {
    }

    /**
     * Obtiene el listado de clientes con saldo pendiente real y su resumen consolidado.
     *
     * @param array{
     *     search: ?string,
     *     vendedor_id?: ?int,
     *     ordenar_por: string,
     *     direccion: 'asc'|'desc',
     *     fecha_desde?: ?string,
     *     fecha_hasta?: ?string,
     *     campo_fecha?: 'creacion'|'finalizacion',
     *     estado?: ?string
     * } $filtros
     * @return array{
     *     clientes: list<array<string, mixed>>,
     *     resumen: array{total_clientes: int, total_pedidos: float, total_pagado: float, total_saldo_pendiente: float}
     * }
     */
    public function obtenerSaldosPendientes(array $filtros, ?User $usuarioActual = null): array
    {
        $rol = $usuarioActual?->role?->slug;
        $vendedorId = in_array($rol, self::ROLES_SOLO_PROPIOS, true)
            ? $usuarioActual?->id
            : ($filtros['vendedor_id'] ?? null);

        $filas = $this->clienteRepository->obtenerConSaldosPendientes($filtros, $vendedorId);
        $clienteIds = $filas->pluck('id')->map(fn ($id) => (int) $id)->all();

        $pedidos = $this->clienteRepository->obtenerPedidosDeSaldosPorClientes($clienteIds, $vendedorId, $filtros);
        $pedidoIds = $pedidos->pluck('id')->map(fn ($id) => (int) $id)->all();

        $productosPorPedido = $this->clienteRepository
            ->obtenerProductosDeSaldosPorPedidos($pedidoIds)
            ->groupBy('pedido_id');
        $responsablesPorPedido = $this->clienteRepository
            ->obtenerResponsablesDeSaldosPorPedidos($pedidoIds)
            ->groupBy('pedido_id');

        foreach ($pedidos as $pedido) {
            $pedido->productos = $productosPorPedido->get($pedido->id, collect())->values()->all();
            $pedido->responsables = $responsablesPorPedido->get($pedido->id, collect())->values()->all();
        }

        $pedidosPorCliente = $pedidos->groupBy('cliente_id');
        $pagosPorCliente = $this->clienteRepository
            ->obtenerPagosDeSaldosPorPedidos($pedidoIds)
            ->groupBy('cliente_id');

        $clientes = [];
        $totalPedidosGeneral = 0.0;
        $totalPagadoGeneral = 0.0;
        $totalSaldoGeneral = 0.0;

        foreach ($filas as $fila) {
            $totalPedidos = round((float) $fila->total_pedidos, 2);
            $totalPagado = round((float) $fila->total_pagado, 2);
            $saldoPendiente = round(max(0.0, (float) $fila->saldo_pendiente), 2);
            $porcentajePagado = $totalPedidos > 0
                ? round(min(100.0, ($totalPagado / $totalPedidos) * 100), 2)
                : 0.0;

            $totalPedidosGeneral += $totalPedidos;
            $totalPagadoGeneral += $totalPagado;
            $totalSaldoGeneral += $saldoPendiente;

            $clientes[] = [
                'id' => (int) $fila->id,
                'nombre_cliente' => $fila->nombre_cliente,
                'nombre_empresa' => $fila->nombre_empresa,
                'email' => $fila->email,
                'telefono' => $fila->telefono,
                'total_pedidos' => $totalPedidos,
                'total_pagado' => $totalPagado,
                'saldo_pendiente' => $saldoPendiente,
                'porcentaje_pagado' => $porcentajePagado,
                'cantidad_pedidos' => (int) $fila->cantidad_pedidos,
                'cantidad_pedidos_pendientes' => (int) $fila->cantidad_pedidos_pendientes,
                'ultimo_pedido_at' => $fila->ultimo_pedido_at,
                'ultima_finalizacion_at' => $fila->ultima_finalizacion_at,
                'pedidos' => $pedidosPorCliente->get($fila->id, collect())->values()->all(),
                'pagos' => $pagosPorCliente->get($fila->id, collect())->values()->all(),
            ];
        }

        return [
            'clientes' => $clientes,
            'resumen' => [
                'total_clientes' => count($clientes),
                'total_pedidos' => round($totalPedidosGeneral, 2),
                'total_pagado' => round($totalPagadoGeneral, 2),
                'total_saldo_pendiente' => round($totalSaldoGeneral, 2),
            ],
        ];
    }
}
