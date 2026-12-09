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

    // Estados considerados "finalizados" para calcular la fecha de finalización de un pedido.
    private const ESTADOS_FINALIZADOS = ['completado', 'enviado', 'enviado_faltante'];
    private const ESTADOS_FINALIZADOS_SQL = "('completado', 'enviado', 'enviado_faltante')";

    // Estados excluidos cuando se filtra por "activos" (misma definición que PedidoController::index).
    private const ESTADOS_INACTIVOS = ['completado', 'finalizado', 'cancelado', 'enviado', 'enviado_faltante'];

    /**
     * Clientes con saldo pendiente > 0 calculado únicamente desde ventas válidas (no eliminadas,
     * no canceladas, excluyendo reposiciones) y pagos confirmados ('pagado').
     * Ignora el campo legacy `clientes.ingreso` para evitar duplicación de cobros y saldos negativos.
     *
     * @param array{
     *     search: ?string,
     *     ordenar_por: string,
     *     direccion: 'asc'|'desc',
     *     fecha_desde?: ?string,
     *     fecha_hasta?: ?string,
     *     campo_fecha?: 'creacion'|'finalizacion'
     * } $filtros
     * @return Collection<int, object>
     */
    public function obtenerConSaldosPendientes(array $filtros, ?int $vendedorId = null): Collection
    {
        $resumenPorCliente = DB::table('pedidos')
            ->leftJoinSub($this->subqueryPagosPorPedido(), 'pp', 'pp.pedido_id', '=', 'pedidos.id')
            ->leftJoinSub($this->subqueryUltimoEstado(), 'ue', 'ue.pedido_id', '=', 'pedidos.id')
            ->whereNull('pedidos.deleted_at')
            ->where('pedidos.tipo', Pedido::TIPO_VENTA)
            ->whereRaw("COALESCE(ue.estado, 'pendiente') != 'cancelado'")
            ->when($vendedorId !== null, fn (QueryBuilder $q) => $q->where('pedidos.user_id', $vendedorId));

        $this->aplicarFiltroEstado($resumenPorCliente, $filtros);
        $this->aplicarFiltroFechas($resumenPorCliente, $filtros);

        $resumenPorCliente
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
            ->selectRaw(
                'MAX(CASE WHEN ue.estado IN ' . self::ESTADOS_FINALIZADOS_SQL
                . ' THEN ue.estado_at ELSE NULL END) as ultima_finalizacion_at'
            )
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
                'resumen.ultima_finalizacion_at',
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
            'ultima_finalizacion' => $query
                ->orderByRaw('CASE WHEN resumen.ultima_finalizacion_at IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('resumen.ultima_finalizacion_at', $direccion),
            default => $query->orderBy('resumen.saldo_pendiente', $direccion),
        };

        return $query
            ->orderBy('clientes.id', 'asc')
            ->toBase()
            ->get();
    }

    /**
     * Ventas válidas de los clientes indicados con su estado, fecha de creación y fecha de finalización
     * (si está completado o enviado), en una sola query (sin N+1).
     *
     * @param list<int> $clienteIds
     * @param array{
     *     fecha_desde?: ?string,
     *     fecha_hasta?: ?string,
     *     campo_fecha?: 'creacion'|'finalizacion'
     * } $filtros
     * @return Collection<int, object>
     */
    public function obtenerPedidosDeSaldosPorClientes(
        array $clienteIds,
        ?int $vendedorId = null,
        array $filtros = []
    ): Collection {
        if (empty($clienteIds)) {
            return collect();
        }

        $query = DB::table('pedidos')
            ->leftJoinSub($this->subqueryPagosPorPedido(), 'pp', 'pp.pedido_id', '=', 'pedidos.id')
            ->leftJoinSub($this->subqueryUltimoEstado(), 'ue', 'ue.pedido_id', '=', 'pedidos.id')
            ->whereNull('pedidos.deleted_at')
            ->where('pedidos.tipo', Pedido::TIPO_VENTA)
            ->whereIn('pedidos.cliente_id', $clienteIds)
            ->whereRaw("COALESCE(ue.estado, 'pendiente') != 'cancelado'")
            ->when($vendedorId !== null, fn (QueryBuilder $q) => $q->where('pedidos.user_id', $vendedorId));

        $this->aplicarFiltroEstado($query, $filtros);
        $this->aplicarFiltroFechas($query, $filtros);

        return $query
            ->select([
                'pedidos.id',
                'pedidos.cliente_id',
                'pedidos.codigo',
                'pedidos.precio',
                'pedidos.created_at',
            ])
            ->selectRaw("COALESCE(ue.estado, 'pendiente') as estado")
            ->selectRaw('COALESCE(pp.monto_pagado, 0) as monto_pagado')
            ->selectRaw(
                'CASE WHEN pedidos.precio > COALESCE(pp.monto_pagado, 0) '
                . 'THEN pedidos.precio - COALESCE(pp.monto_pagado, 0) ELSE 0 END as saldo_pendiente'
            )
            ->selectRaw(
                'CASE WHEN ue.estado IN ' . self::ESTADOS_FINALIZADOS_SQL
                . ' THEN ue.estado_at ELSE NULL END as fecha_finalizacion'
            )
            ->orderByDesc('pedidos.created_at')
            ->orderByDesc('pedidos.id')
            ->get();
    }

    /**
     * Pagos confirmados ('pagado') pertenecientes a los pedidos válidos ya resueltos,
     * evitando volver a evaluar el historial de estados.
     *
     * @param list<int> $pedidoIds
     * @return Collection<int, object>
     */
    public function obtenerPagosDeSaldosPorPedidos(array $pedidoIds): Collection
    {
        if (empty($pedidoIds)) {
            return collect();
        }

        return Pago::query()
            ->join('pedidos', 'pedidos.id', '=', 'pagos.pedido_id')
            ->leftJoin('users as vendedores', 'vendedores.id', '=', 'pagos.vendedor_id')
            ->where('pagos.estado', Pago::ESTADO_PAGADO)
            ->whereIn('pagos.pedido_id', $pedidoIds)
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
     * Líneas de productos (incluyendo archivados) pertenecientes a los pedidos resueltos,
     * en una sola query (sin N+1).
     *
     * @param list<int> $pedidoIds
     * @return Collection<int, object>
     */
    public function obtenerProductosDeSaldosPorPedidos(array $pedidoIds): Collection
    {
        if (empty($pedidoIds)) {
            return collect();
        }

        return DB::table('pedido_productos')
            ->join('productos', 'productos.id', '=', 'pedido_productos.producto_id')
            ->whereIn('pedido_productos.pedido_id', $pedidoIds)
            ->select([
                'pedido_productos.pedido_id',
                'productos.nombre as producto_nombre',
                'pedido_productos.cantidad',
                'pedido_productos.atributos',
            ])
            ->orderBy('pedido_productos.id', 'asc')
            ->get();
    }

    /**
     * Responsables asignados a etapas de producción de los pedidos resueltos,
     * en una sola query (sin N+1).
     *
     * @param list<int> $pedidoIds
     * @return Collection<int, object>
     */
    public function obtenerResponsablesDeSaldosPorPedidos(array $pedidoIds): Collection
    {
        if (empty($pedidoIds)) {
            return collect();
        }

        return DB::table('responsables_etapas')
            ->join('users', 'users.id', '=', 'responsables_etapas.user_id')
            ->whereIn('responsables_etapas.pedido_id', $pedidoIds)
            ->select([
                'responsables_etapas.pedido_id',
                'users.name as responsable_nombre',
            ])
            ->orderBy('responsables_etapas.id', 'asc')
            ->get();
    }

    /**
     * Filtra los pedidos por su último estado (si se indicó uno).
     *
     * @param array{
     *     estado?: ?string
     * } $filtros
     */
    private function aplicarFiltroEstado(QueryBuilder $query, array $filtros): void
    {
        $estado = $filtros['estado'] ?? null;

        if ($estado === null || $estado === '') {
            return;
        }

        if ($estado === 'activos') {
            $placeholders = implode(', ', array_fill(0, count(self::ESTADOS_INACTIVOS), '?'));
            $query->whereRaw("COALESCE(ue.estado, 'pendiente') NOT IN ({$placeholders})", self::ESTADOS_INACTIVOS);
            return;
        }

        $query->whereRaw("COALESCE(ue.estado, 'pendiente') = ?", [$estado]);
    }

    /**
     * Aplica filtro de rango de fechas por creación del pedido (`pedidos.created_at`)
     * o por finalización (`ue.estado_at` con estado finalizado).
     * Compatible con PostgreSQL y SQLite (testing).
     *
     * @param array{
     *     fecha_desde?: ?string,
     *     fecha_hasta?: ?string,
     *     campo_fecha?: 'creacion'|'finalizacion'
     * } $filtros
     */
    private function aplicarFiltroFechas(QueryBuilder $query, array $filtros): void
    {
        $fechaDesde = $filtros['fecha_desde'] ?? null;
        $fechaHasta = $filtros['fecha_hasta'] ?? null;

        if ($fechaDesde === null && $fechaHasta === null) {
            return;
        }

        $desde = $fechaDesde !== null ? $fechaDesde . ' 00:00:00' : null;
        $hasta = $fechaHasta !== null ? $fechaHasta . ' 23:59:59' : null;
        $campoFecha = $filtros['campo_fecha'] ?? 'creacion';

        if ($campoFecha === 'finalizacion') {
            $query->whereIn('ue.estado', self::ESTADOS_FINALIZADOS);

            if ($desde !== null) {
                $query->where('ue.estado_at', '>=', $desde);
            }
            if ($hasta !== null) {
                $query->where('ue.estado_at', '<=', $hasta);
            }

            return;
        }

        if ($desde !== null) {
            $query->where('pedidos.created_at', '>=', $desde);
        }
        if ($hasta !== null) {
            $query->where('pedidos.created_at', '<=', $hasta);
        }
    }

    private function subqueryPagosPorPedido(): QueryBuilder
    {
        return DB::table('pagos')
            ->selectRaw('pedido_id, COALESCE(SUM(monto), 0) as monto_pagado')
            ->where('estado', Pago::ESTADO_PAGADO)
            ->groupBy('pedido_id');
    }

    /**
     * Último registro de `pedido_historial_estado` por pedido en una sola pasada O(N log N)
     * usando ROW_NUMBER() en lugar de subconsulta correlacionada O(N²).
     * Compatible con PostgreSQL y SQLite (testing).
     */
    private function subqueryUltimoEstado(): QueryBuilder
    {
        $ranked = DB::table('pedido_historial_estado')
            ->select([
                'pedido_id',
                'estado',
                'created_at as estado_at',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY pedido_id ORDER BY created_at DESC, id DESC) as rn'),
            ]);

        return DB::query()
            ->fromSub($ranked, 'phe_ranked')
            ->where('rn', 1)
            ->select(['pedido_id', 'estado', 'estado_at']);
    }
}
