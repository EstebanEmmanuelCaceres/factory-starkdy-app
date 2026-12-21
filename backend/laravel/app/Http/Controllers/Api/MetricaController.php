<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\User;
use App\Services\ReporteCampaniasService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MetricaController extends Controller
{
    /**
     * Roles que solo pueden ver sus propias métricas (mismo criterio que el dashboard).
     */
    private const ROLES_PROPIOS = ['vendedor', 'disenador', 'disenadora'];

    /**
     * Roles sin acceso a información financiera.
     */
    private const ROLES_SIN_ACCESO = ['operario', 'operator'];

    /**
     * Métricas de cobros y comisiones de un período (criterio cohorte del período).
     *
     * Parámetros (todos opcionales):
     * - mes: 1-12. Si no se envía, se usa el mes actual. 0 = todo el año.
     * - anio: si no se envía, se usa el año actual.
     * - vendedor_id: filtra por el vendedor del pedido (pedidos.user_id). Sin él, trae todos.
     *
     * Criterios:
     * - total_pedidos, cobrado, cantidad_pagos y por_cobrar corresponden TODOS a los pedidos
     *   activos de venta (ventas()->noCancelados()) creados en el período seleccionado.
     * - cobrado: suma de pagos con estado 'pagado' de esos mismos pedidos, sin importar en qué
     *   mes ingresó el cobro ni qué usuario lo registró.
     * - por_cobrar: saldo pendiente de esos mismos pedidos (SUM(GREATEST(0, precio - pagado))).
     * - comision: escala evaluada sobre total_pedidos (0-39M: 2%, 40-50M: 3%, 51M+: 4%)
     *   cuando hay un vendedor activo; en 0 cuando se consulta toda la fábrica sin vendedor.
     */
    public function cobros(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mes' => 'nullable|integer|between:0,12',
            'anio' => 'nullable|integer|between:2000,2100',
            'vendedor_id' => 'nullable|integer|exists:users,id',
        ]);

        $currentUser = auth()->user();
        $role = $currentUser?->role?->slug;

        if (in_array($role, self::ROLES_SIN_ACCESO)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No autorizado para ver métricas de cobros.'
            ], 403);
        }

        $now = now();
        $mes = isset($validated['mes']) ? (int) $validated['mes'] : $now->month;
        $anio = isset($validated['anio']) ? (int) $validated['anio'] : $now->year;

        if ($mes === 0) {
            $desde = Carbon::create($anio, 1, 1)->startOfYear();
            $hasta = $desde->copy()->endOfYear();
        } else {
            $desde = Carbon::create($anio, $mes, 1)->startOfMonth();
            $hasta = $desde->copy()->endOfMonth();
        }

        // Vendedores y diseñadores solo ven lo propio, aunque manden otro vendedor_id
        $vendedorId = in_array($role, self::ROLES_PROPIOS)
            ? $currentUser->id
            : ($validated['vendedor_id'] ?? null);

        // ── Pedidos activos de venta creados en el período ─────────────
        $pedidosQuery = Pedido::query()
            ->ventas() // las reposiciones no son ventas
            ->noCancelados()
            ->whereBetween('created_at', [$desde, $hasta]);

        if ($vendedorId) {
            $pedidosQuery->where('user_id', $vendedorId);
        }

        $pedidos = $pedidosQuery
            ->select('id', 'precio')
            ->addSelect([
                'total_pagado' => Pago::selectRaw('COALESCE(SUM(monto), 0)')
                    ->whereColumn('pagos.pedido_id', 'pedidos.id')
                    ->where('estado', Pago::ESTADO_PAGADO),
                'cantidad_pagos' => Pago::selectRaw('COUNT(*)')
                    ->whereColumn('pagos.pedido_id', 'pedidos.id')
                    ->where('estado', Pago::ESTADO_PAGADO),
            ])
            ->toBase()
            ->get();

        $totalPedidos = 0.0;
        $cobrado = 0.0;
        $porCobrar = 0.0;
        $cantidadPagos = 0;

        foreach ($pedidos as $pedido) {
            $precio = (float) ($pedido->precio ?? 0);
            $pagado = (float) ($pedido->total_pagado ?? 0);
            $totalPedidos += $precio;
            $cobrado += $pagado;
            $porCobrar += max(0, $precio - $pagado);
            $cantidadPagos += (int) ($pedido->cantidad_pagos ?? 0);
        }

        $totalPedidos = round($totalPedidos, 2);
        $cobrado = round($cobrado, 2);
        $porCobrar = round($porCobrar, 2);

        $comision = $this->calcularComision($totalPedidos, $cobrado, $porCobrar, $vendedorId !== null);

        return response()->json([
            'status' => 'success',
            'data' => [
                'periodo' => [
                    'mes' => $mes,
                    'anio' => $anio,
                    'desde' => $desde->toDateString(),
                    'hasta' => $hasta->toDateString(),
                ],
                'vendedor_id' => $vendedorId,
                'total_pedidos' => $totalPedidos,
                'cantidad_pedidos' => $pedidos->count(),
                'cobrado' => $cobrado,
                'cantidad_pagos' => $cantidadPagos,
                'por_cobrar' => $porCobrar,
                'comision' => $comision,
            ],
        ]);
    }

    /**
     * Calcula la comisión escalonada sobre total_pedidos:
     * < 40M -> 2%, 40M..50.99M -> 3%, >= 51M -> 4%.
     * Sin vendedor seleccionado devuelve todos los valores en 0 (conservando base_escala).
     */
    private function calcularComision(
        float $totalPedidos,
        float $cobrado,
        float $porCobrar,
        bool $aplicaVendedor
    ): array {
        if (!$aplicaVendedor) {
            return [
                'porcentaje' => 0,
                'tasa' => 0.0,
                'base_escala' => $totalPedidos,
                'sobre_cobrado' => 0.0,
                'sobre_por_cobrar' => 0.0,
                'sobre_total' => 0.0,
            ];
        }

        if ($totalPedidos >= 51_000_000) {
            $porcentaje = 4;
        } elseif ($totalPedidos >= 40_000_000) {
            $porcentaje = 3;
        } else {
            $porcentaje = 2;
        }

        $tasa = $porcentaje / 100;

        return [
            'porcentaje' => $porcentaje,
            'tasa' => $tasa,
            'base_escala' => $totalPedidos,
            'sobre_cobrado' => round($cobrado * $tasa, 2),
            'sobre_por_cobrar' => round($porCobrar * $tasa, 2),
            'sobre_total' => round($totalPedidos * $tasa, 2),
        ];
    }

    /**
     * Métricas diarias por vendedor para gráfico de líneas.
     *
     * Parámetros:
     * - fecha_desde: string (YYYY-MM-DD), default: primer día del mes actual.
     * - fecha_hasta: string (YYYY-MM-DD), default: día de hoy.
     * - vendedor_id: integer (opcional, para filtrar un solo vendedor).
     */
    public function vendedoresDiario(Request $request): JsonResponse
    {
        $currentUser = auth()->user();
        $role = $currentUser?->role?->slug;

        if (in_array($role, self::ROLES_SIN_ACCESO)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No autorizado para ver métricas de vendedores.'
            ], 403);
        }

        $validated = $request->validate([
            'fecha_desde' => 'nullable|date',
            'fecha_hasta' => 'nullable|date',
            'vendedor_id' => 'nullable|integer|exists:users,id',
        ]);

        $now = now();
        $desde = !empty($validated['fecha_desde'])
            ? Carbon::parse($validated['fecha_desde'])->startOfDay()
            : $now->copy()->startOfMonth()->startOfDay();

        $hasta = !empty($validated['fecha_hasta'])
            ? Carbon::parse($validated['fecha_hasta'])->endOfDay()
            : $now->copy()->endOfDay();

        if ($desde->gt($hasta)) {
            [$desde, $hasta] = [$hasta->copy()->startOfDay(), $desde->copy()->endOfDay()];
        }

        // Limitamos el rango a un máximo razonable de 90 días para evitar sobrecarga
        if ($desde->diffInDays($hasta) > 90) {
            $desde = $hasta->copy()->subDays(90)->startOfDay();
        }

        // Vendedores propios solo ven sus propios datos
        $vendedorId = in_array($role, self::ROLES_PROPIOS)
            ? $currentUser->id
            : ($validated['vendedor_id'] ?? null);

        // Generamos la lista de días hábiles (lunes a viernes, excluyendo sábado y domingo) en formato Y-m-d
        $fechas = [];
        $cursor = $desde->copy()->startOfDay();
        $hastaDay = $hasta->copy()->startOfDay();
        while ($cursor->lte($hastaDay)) {
            if (!$cursor->isWeekend()) {
                $fechas[] = $cursor->format('Y-m-d');
            }
            $cursor->addDay();
        }

        // Obtenemos únicamente los usuarios con rol de vendedor
        $vendedoresQuery = User::query()
            ->whereHas('role', fn ($rq) => $rq->whereIn('slug', ['vendedor', 'vendedora']));

        if ($vendedorId) {
            $vendedoresQuery->where('id', $vendedorId);
        }

        $vendedores = $vendedoresQuery->select('id', 'name')->orderBy('name')->get();
        $vendedorIds = $vendedores->pluck('id')->all();

        // ── Cobros por día y vendedor ────────────────────────────────
        $cobrosMap = [];
        if (!empty($vendedorIds) && !empty($fechas)) {
            $pagosRows = Pago::query()
                ->join('pedidos', 'pedidos.id', '=', 'pagos.pedido_id')
                ->where('pagos.estado', 'pagado')
                ->whereHas('pedido', fn ($q) => $q->ventas()->noCancelados())
                ->whereIn(DB::raw('COALESCE(pagos.vendedor_id, pedidos.user_id)'), $vendedorIds)
                ->whereRaw('COALESCE(pagos.fecha_pago, pagos.pagado_at, pagos.created_at) BETWEEN ? AND ?', [$desde, $hasta])
                ->selectRaw('DATE(COALESCE(pagos.fecha_pago, pagos.pagado_at, pagos.created_at)) as fecha')
                ->selectRaw('COALESCE(pagos.vendedor_id, pedidos.user_id) as vendedor_id')
                ->selectRaw('SUM(pagos.monto) as total')
                ->groupByRaw('DATE(COALESCE(pagos.fecha_pago, pagos.pagado_at, pagos.created_at)), COALESCE(pagos.vendedor_id, pedidos.user_id)')
                ->get();

            // Mapeamos [vendedor_id][fecha] => total
            foreach ($pagosRows as $row) {
                $cobrosMap[$row->vendedor_id][$row->fecha] = (float) $row->total;
            }
        }

        // ── Ventas (pedidos creados) por día y vendedor ───────────────
        $ventasMap = [];
        if (!empty($vendedorIds) && !empty($fechas)) {
            $pedidosRows = Pedido::query()
                ->ventas() // las reposiciones no son ventas
                ->whereIn('user_id', $vendedorIds)
                ->whereBetween('created_at', [$desde, $hasta])
                ->whereDoesntHave('ultimoEstado', fn ($q) => $q->where('estado', 'cancelado'))
                ->selectRaw('DATE(created_at) as fecha')
                ->selectRaw('user_id as vendedor_id')
                ->selectRaw('SUM(precio) as total')
                ->groupByRaw('DATE(created_at), user_id')
                ->get();

            foreach ($pedidosRows as $row) {
                $ventasMap[$row->vendedor_id][$row->fecha] = (float) $row->total;
            }
        }

        // Armamos las series para cada vendedor
        $vendedoresData = [];
        $totalesPorDiaCobros = array_fill_keys($fechas, 0.0);
        $totalesPorDiaVentas = array_fill_keys($fechas, 0.0);

        foreach ($vendedores as $vend) {
            $serieCobros = [];
            $serieVentas = [];
            $totalCobradoVend = 0.0;
            $totalVentasVend = 0.0;

            foreach ($fechas as $fecha) {
                $cobradoDia = $cobrosMap[$vend->id][$fecha] ?? 0.0;
                $ventasDia = $ventasMap[$vend->id][$fecha] ?? 0.0;

                $serieCobros[] = round($cobradoDia, 2);
                $serieVentas[] = round($ventasDia, 2);

                $totalCobradoVend += $cobradoDia;
                $totalVentasVend += $ventasDia;

                $totalesPorDiaCobros[$fecha] += $cobradoDia;
                $totalesPorDiaVentas[$fecha] += $ventasDia;
            }

            // Solo incluimos vendedores que tengan alguna actividad en el período o si fueron explícitamente filtrados
            if ($totalCobradoVend > 0 || $totalVentasVend > 0 || $vendedorId) {
                $vendedoresData[] = [
                    'id' => $vend->id,
                    'name' => $vend->name,
                    'total_cobrado' => round($totalCobradoVend, 2),
                    'total_ventas' => round($totalVentasVend, 2),
                    'series' => [
                        'cobros' => $serieCobros,
                        'ventas' => $serieVentas,
                    ],
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'periodo' => [
                    'desde' => $desde->toDateString(),
                    'hasta' => $hasta->toDateString(),
                ],
                'fechas' => $fechas,
                'vendedores' => $vendedoresData,
                'totales_por_dia' => [
                    'cobros' => array_values(array_map(fn ($v) => round($v, 2), $totalesPorDiaCobros)),
                    'ventas' => array_values(array_map(fn ($v) => round($v, 2), $totalesPorDiaVentas)),
                ],
            ],
        ]);
    }

    /**
     * Reporte de rendimiento de campañas Meta Ads (solo admin).
     *
     * Parámetros:
     * - desde: YYYY-MM-DD (default: primer día del mes actual hora Argentina)
     * - hasta: YYYY-MM-DD >= desde (default: hoy hora Argentina)
     * - agrupar: campania | anuncio | numero | vendedor (default: campania)
     */
    public function campanias(Request $request, ReporteCampaniasService $service): JsonResponse
    {
        if (!$request->user()?->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'No autorizado para ver métricas de campañas.',
            ], 403);
        }

        $hoyAr = Carbon::now('America/Argentina/Buenos_Aires');

        $validated = $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
            'agrupar' => 'nullable|in:campania,anuncio,numero,vendedor',
        ]);

        $desde = !empty($validated['desde'])
            ? Carbon::parse($validated['desde'])->toDateString()
            : $hoyAr->copy()->startOfMonth()->toDateString();

        $hasta = !empty($validated['hasta'])
            ? Carbon::parse($validated['hasta'])->toDateString()
            : $hoyAr->toDateString();

        if ($hasta < $desde) {
            return response()->json([
                'status' => 'error',
                'message' => 'La fecha hasta debe ser mayor o igual a la fecha desde.',
                'errors' => ['hasta' => ['La fecha hasta debe ser mayor o igual a la fecha desde.']],
            ], 422);
        }

        $agrupar = $validated['agrupar'] ?? 'campania';

        return response()->json([
            'status' => 'success',
            'data' => $service->generar($desde, $hasta, $agrupar),
        ]);
    }
}
