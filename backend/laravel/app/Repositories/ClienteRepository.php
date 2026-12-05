<?php

namespace App\Repositories;

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Pedido;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Repositorio de acceso a datos para la entidad Cliente (`clientes`).
 *
 * Única responsabilidad: construir y ejecutar queries estructuradas sin lógica de roles ni formateo HTTP.
 */
class ClienteRepository
{
    // Literal numérico constante (nunca entrada de usuario): evita que PDO enlace floats como string en SQLite.
    private const UMBRAL_SALDO_SQL = '0.009';

    /**
     * Clientes con saldo pendiente > 0 calculado únicamente desde ventas válidas (no eliminadas,
     * no canceladas, excluyendo reposiciones) y pagos confirmados ('pagado').
     * Ignora el campo legacy `clientes.ingreso` para evitar duplicación de cobros y saldos negativos.
     *
     * @param array{search: ?string, ordenar_por: string, direccion: 'asc'|'desc'} $filtros
     * @return Collection<int, object>
     */
    public function obtenerConSaldosPendientes(array $filtros, ?int $vendedorId = null): Collection
    {
        $pagosPorPedido = DB::table('pagos')
            ->selectRaw('pedido_id, COALESCE(SUM(monto), 0) as monto_pagado')
            ->where('estado', Pago::ESTADO_PAGADO)
            ->groupBy('pedido_id');

        $resumenPorCliente = DB::table('pedidos')
            ->leftJoinSub($pagosPorPedido, 'pp', 'pp.pedido_id', '=', 'pedidos.id')
            ->whereNull('pedidos.deleted_at')
            ->where('pedidos.tipo', Pedido::TIPO_VENTA)
            ->when($vendedorId !== null, fn (QueryBuilder $q) => $q->where('pedidos.user_id', $vendedorId))
            ->tap(fn (QueryBuilder $q) => $this->excluirPedidosCancelados($q))
            ->selectRaw('pedidos.cliente_id')
            ->selectRaw('COALESCE(SUM(pedidos.precio), 0) as total_pedidos')
            ->selectRaw('COALESCE(SUM(COALESCE(pp.monto_pagado, 0)), 0) as total_pagado')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN pedidos.precio > COALESCE(pp.monto_pagado, 0) '
                . 'THEN pedidos.precio - COALESCE(pp.monto_pagado, 0) ELSE 0 END), 0) as saldo_pendiente'
            )
            ->selectRaw('COUNT(pedidos.id) as cantidad_pedidos')
            ->selectRaw(
                'SUM(CASE WHEN pedidos.precio - COALESCE(pp.monto_pagado, 0) > '
                . self::UMBRAL_SALDO_SQL
                . ' THEN 1 ELSE 0 END) as cantidad_pedidos_pendientes'
            )
            ->selectRaw('MAX(pedidos.created_at) as ultimo_pedido_at')
            ->groupBy('pedidos.cliente_id');

        $query = Cliente::query()
            ->joinSub($resumenPorCliente, 'resumen', 'resumen.cliente_id', '=', 'clientes.id')
            ->whereRaw('resumen.saldo_pendiente > ' . self::UMBRAL_SALDO_SQL)
            ->select([
                'clientes.id',
                'clientes.nombre_cliente',
                'clientes.nombre_empresa',
                'clientes.email',
                'clientes.telefono',
                'resumen.total_pedidos',
                'resumen.total_pagado',
                'resumen.saldo_pendiente',
                'resumen.cantidad_pedidos',
                'resumen.cantidad_pedidos_pendientes',
                'resumen.ultimo_pedido_at',
            ]);

        if (!empty($filtros['search'])) {
            $like = '%' . mb_strtolower($filtros['search']) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(clientes.nombre_cliente) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(clientes.nombre_empresa) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(clientes.email, '')) LIKE ?", [$like]);
            });
        }

        $direccion = $filtros['direccion'] === 'asc' ? 'asc' : 'desc';
        match ($filtros['ordenar_por']) {
            'total_pedidos' => $query->orderBy('resumen.total_pedidos', $direccion),
            'total_pagado' => $query->orderBy('resumen.total_pagado', $direccion),
            'porcentaje_pagado' => $query->orderByRaw(
                "CASE WHEN resumen.total_pedidos > 0 THEN (resumen.total_pagado * 100.0) / resumen.total_pedidos ELSE 0 END {$direccion}"
            ),
            'nombre_cliente' => $query->orderByRaw("LOWER(clientes.nombre_cliente) {$direccion}"),
            'nombre_empresa' => $query->orderByRaw("LOWER(clientes.nombre_empresa) {$direccion}"),
            'ultimo_pedido' => $query->orderBy('resumen.ultimo_pedido_at', $direccion),
            default => $query->orderBy('resumen.saldo_pendiente', $direccion),
        };

        return $query
            ->orderBy('clientes.id', 'asc')
            ->toBase()
            ->get();
    }

    /**
     * Pagos confirmados ('pagado') pertenecientes a ventas válidas de los clientes indicados,
     * en una sola query (sin N+1) y respetando el alcance del vendedor.
     *
     * @param list<int> $clienteIds
     * @return Collection<int, object>
     */
    public function obtenerPagosDeSaldosPorClientes(array $clienteIds, ?int $vendedorId = null): Collection
    {
        if (empty($clienteIds)) {
            return collect();
        }

        $query = Pago::query()
            ->join('pedidos', 'pedidos.id', '=', 'pagos.pedido_id')
            ->leftJoin('users as vendedores', 'vendedores.id', '=', 'pagos.vendedor_id')
            ->where('pagos.estado', Pago::ESTADO_PAGADO)
            ->whereNull('pedidos.deleted_at')
            ->where('pedidos.tipo', Pedido::TIPO_VENTA)
            ->whereIn('pedidos.cliente_id', $clienteIds)
            ->when($vendedorId !== null, fn ($q) => $q->where('pedidos.user_id', $vendedorId));

        $this->excluirPedidosCancelados($query->getQuery());

        return $query
            ->select([
                'pagos.id',
                'pagos.pedido_id',
                'pedidos.cliente_id',
                'pedidos.codigo as pedido_codigo',
                'pagos.monto',
                'pagos.tipo_cobro',
                'pagos.medio_pago',
                'pagos.medio',
                'pagos.observaciones',
                'pagos.fecha_pago',
                'pagos.pagado_at',
                'pagos.created_at',
                'vendedores.name as vendedor_nombre',
            ])
            ->ordenarPorFechaCobro('desc')
            ->toBase()
            ->get();
    }

    /**
     * Excluye pedidos cuyo último registro en `pedido_historial_estado` es 'cancelado'.
     * Compatible con PostgreSQL y SQLite (testing).
     */
    private function excluirPedidosCancelados(QueryBuilder $query): void
    {
        $query->whereNotExists(function (QueryBuilder $sub) {
            $sub->selectRaw('1')
                ->from('pedido_historial_estado as phe')
                ->whereColumn('phe.pedido_id', 'pedidos.id')
                ->whereRaw(
                    'phe.id = (SELECT phe2.id FROM pedido_historial_estado phe2 '
                    . 'WHERE phe2.pedido_id = pedidos.id ORDER BY phe2.created_at DESC, phe2.id DESC LIMIT 1)'
                )
                ->where('phe.estado', 'cancelado');
        });
    }
}
