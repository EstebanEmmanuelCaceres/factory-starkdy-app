<?php

namespace App\Services\Produccion;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pestaña Historial: cuánto tardó cada pedido completado en el período, separando
 * diseño (pendiente → listo para producción) y producción (listo → completado).
 * Los indicadores y el gráfico semanal se calculan en el navegador a partir de estas filas,
 * así siguen a los filtros.
 */
class HistorialProduccion
{
    public function __construct(
        private RegistroProduccion $registro,
        private TiemposProduccion $tiempos,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pedidos(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $pedidos = $this->registro->pedidosTerminados($desde, $hasta);
        $ids = array_column($pedidos, 'id');
        $productos = $this->registro->productosDe($ids);
        $usuarios = $this->usuariosDeTareas($ids);

        $filas = [];
        foreach ($pedidos as $pedido) {
            $lineas = $productos[$pedido['id']] ?? [];
            $estimacion = $this->tiempos->estimar($lineas);

            $filas[] = [
                'id' => $pedido['id'],
                'codigo' => $pedido['codigo'],
                'cliente' => $pedido['cliente'],
                'tipo' => $pedido['tipo'],
                'productos' => array_map(fn($l) => [
                    'id' => $l['producto_id'],
                    'nombre' => $l['nombre'],
                    'cantidad' => $l['cantidad'],
                    'familia_id' => $l['familia_id'],
                ], $lineas),
                'familia_ids' => array_values(array_unique(array_filter(array_column($lineas, 'familia_id'), fn($f) => $f !== null))),
                'usuarios' => $usuarios[$pedido['id']] ?? [],
                'creado' => $pedido['creado']->toIso8601String(),
                'listo' => $pedido['listo']?->toIso8601String(),
                'completado' => $pedido['fin']->toIso8601String(),
                'dias_diseno' => $pedido['dias_diseno'],
                'dias_produccion' => $pedido['dias_produccion'],
                'dias_total' => $pedido['dias_total'],
                'p75' => $estimacion['dias'],
                'diferencia' => $pedido['dias_total'] - $estimacion['dias'],
            ];
        }

        return $filas;
    }

    /**
     * Usuarios que tuvieron alguna tarea de cada pedido.
     *
     * @param list<int> $ids
     * @return array<int, list<array{id:int,nombre:string}>>
     */
    private function usuariosDeTareas(array $ids): array
    {
        $resultado = [];
        foreach (array_chunk($ids, 900) as $lote) {
            DB::table('responsables_etapas AS re')
                ->join('users AS u', 'u.id', '=', 're.user_id')
                ->leftJoin('roles AS r', 'r.id', '=', 'u.role_id')
                ->whereIn('re.pedido_id', $lote)
                ->where(fn($q) => $q->whereNull('r.slug')->orWhere('r.slug', '!=', 'admin'))
                ->distinct()
                ->get(['re.pedido_id', 'u.id', 'u.name'])
                ->each(function ($fila) use (&$resultado) {
                    $resultado[(int) $fila->pedido_id][] = ['id' => (int) $fila->id, 'nombre' => (string) $fila->name];
                });
        }

        return $resultado;
    }
}
