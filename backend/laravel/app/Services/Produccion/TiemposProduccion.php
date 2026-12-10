<?php

namespace App\Services\Produccion;

use App\Models\FamiliaProducto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tiempos de producción de los últimos 90 días y estimación de entrega.
 *
 * - Tiempo de un pedido: días hábiles desde que se creó hasta que se completó.
 * - Por producto y por familia: mínimo, promedio, mediana, P75 (el plazo que se promete) y máximo.
 *   Un pedido cuenta una sola vez por producto aunque tenga varias líneas del mismo producto.
 * - Estimación de un pedido: P75 del producto si tiene al menos 4 pedidos; si no, el de su familia;
 *   si tampoco hay, el P75 global. Con varios productos manda el que más tarda.
 * - Por etapa: días hábiles (con decimales) de cada tarea completada. Si no se tocó "Iniciar",
 *   la etapa se mide desde que terminó la anterior.
 *
 * Los resultados se guardan en caché unos minutos: se recalculan solos.
 */
class TiemposProduccion
{
    public const VENTANA_DIAS = 90;
    private const CACHE_MINUTOS = 15;

    /** @var array<string, mixed>|null */
    private ?array $estadisticas = null;

    public function __construct(
        private DiasHabiles $dias,
        private RegistroProduccion $registro,
    ) {
    }

    /**
     * Estadísticas por familia, producto y etapa de los últimos 90 días.
     *
     * @return array<string, mixed>
     */
    public function estadisticas(): array
    {
        if ($this->estadisticas !== null) {
            return $this->estadisticas;
        }

        $hoy = $this->dias->hoy();
        $clave = 'produccion:tiempos:v1:' . $hoy->toDateString();

        return $this->estadisticas = Cache::remember($clave, now()->addMinutes(self::CACHE_MINUTOS), fn() => $this->calcular($hoy));
    }

    /**
     * Estimación de un pedido a partir de sus líneas de productos.
     *
     * @param list<array{producto_id:int,nombre:string,familia_id:?int}> $productos
     * @return array{dias:int,rango:array{0:int,1:int},fuente:string,base:string,confianza:string}
     */
    public function estimar(array $productos): array
    {
        $stats = $this->estadisticas();
        $global = $stats['global'];
        $mejor = null;

        foreach ($productos as $linea) {
            $porProducto = $stats['productos_idx'][$linea['producto_id']] ?? null;
            $porFamilia = $linea['familia_id'] !== null ? ($stats['familias_idx'][$linea['familia_id']] ?? null) : null;

            if ($porProducto && $porProducto['n'] >= Estadistica::MINIMO_PRODUCTO) {
                $candidato = ['resumen' => $porProducto, 'fuente' => 'producto', 'base' => $linea['nombre']];
            } elseif ($porFamilia) {
                $candidato = ['resumen' => $porFamilia, 'fuente' => 'familia', 'base' => $porFamilia['nombre']];
            } elseif ($global) {
                $candidato = ['resumen' => $global, 'fuente' => 'global', 'base' => 'Todos los pedidos'];
            } else {
                continue;
            }

            if ($mejor === null || $candidato['resumen']['p75'] > $mejor['resumen']['p75']) {
                $mejor = $candidato;
            }
        }

        if ($mejor === null && $global) {
            $mejor = ['resumen' => $global, 'fuente' => 'global', 'base' => 'Todos los pedidos'];
        }
        if ($mejor === null) {
            // Sin historia todavía: 10 días hábiles, el P75 global de la planilla
            return ['dias' => 10, 'rango' => [8, 10], 'fuente' => 'sin_datos', 'base' => 'Sin datos', 'confianza' => 'baja'];
        }

        return [
            'dias' => $mejor['resumen']['p75'],
            'rango' => $mejor['resumen']['rango'],
            'fuente' => $mejor['fuente'],
            'base' => $mejor['base'],
            'confianza' => $mejor['resumen']['confianza'],
        ];
    }

    /**
     * Datos de la pestaña Tiempos, listos para la API (sin los índices internos).
     *
     * @return array<string, mixed>
     */
    public function paraApi(): array
    {
        $stats = $this->estadisticas();
        unset($stats['productos_idx'], $stats['familias_idx']);

        return $stats;
    }

    /**
     * @return array<string, mixed>
     */
    private function calcular(CarbonImmutable $hoy): array
    {
        $desde = $hoy->subDays(self::VENTANA_DIAS);
        $pedidos = $this->registro->pedidosTerminados($desde, $hoy);
        $productos = $this->registro->productosDe(array_column($pedidos, 'id'));
        $familias = FamiliaProducto::query()->pluck('nombre', 'id')->all();

        $global = [];
        $porProducto = [];
        $nombresProducto = [];
        $familiaDeProducto = [];
        $porFamilia = [];

        foreach ($pedidos as $pedido) {
            $dias = $pedido['dias_total'];
            $global[] = $dias;

            $vistosProducto = [];
            $vistasFamilia = [];
            foreach ($productos[$pedido['id']] ?? [] as $linea) {
                $pid = $linea['producto_id'];
                if (!isset($vistosProducto[$pid])) {
                    $vistosProducto[$pid] = true;
                    $porProducto[$pid][] = $dias;
                    $nombresProducto[$pid] = $linea['nombre'];
                    $familiaDeProducto[$pid] = $linea['familia_id'];
                }
                $fid = $linea['familia_id'];
                if ($fid !== null && !isset($vistasFamilia[$fid])) {
                    $vistasFamilia[$fid] = true;
                    $porFamilia[$fid][] = $dias;
                }
            }
        }

        $familiasIdx = [];
        foreach ($porFamilia as $fid => $valores) {
            $familiasIdx[$fid] = ['id' => $fid, 'nombre' => $familias[$fid] ?? 'Sin familia'] + Estadistica::resumenDias($valores);
        }

        $productosIdx = [];
        foreach ($porProducto as $pid => $valores) {
            $fid = $familiaDeProducto[$pid];
            $productosIdx[$pid] = [
                'id' => $pid,
                'nombre' => $nombresProducto[$pid],
                'familia_id' => $fid,
                'familia' => $fid !== null ? ($familias[$fid] ?? null) : null,
            ] + Estadistica::resumenDias($valores);
        }

        $ordenar = fn(array $a, array $b) => [$b['n'], $a['nombre']] <=> [$a['n'], $b['nombre']];
        $listaFamilias = array_values($familiasIdx);
        usort($listaFamilias, $ordenar);
        $listaProductos = array_values($productosIdx);
        usort($listaProductos, $ordenar);

        return [
            'ventana' => [
                'dias' => self::VENTANA_DIAS,
                'desde' => $desde->toDateString(),
                'hasta' => $hoy->toDateString(),
            ],
            'calculado_at' => now()->toIso8601String(),
            'pedidos' => count($pedidos),
            'global' => Estadistica::resumenDias($global),
            'familias' => $listaFamilias,
            'productos' => $listaProductos,
            'etapas' => $this->tiemposPorEtapa($desde),
            'familias_idx' => $familiasIdx,
            'productos_idx' => $productosIdx,
        ];
    }

    /**
     * Días hábiles por etapa de las tareas completadas en la ventana, en total y por familia.
     *
     * @return array{todas: list<array<string,mixed>>, por_familia: array<int, list<array<string,mixed>>>|object}
     */
    private function tiemposPorEtapa(CarbonImmutable $desde): array
    {
        $candidatas = DB::table('responsables_etapas AS re')
            ->join('pedidos AS pe', 'pe.id', '=', 're.pedido_id')
            ->whereNull('pe.deleted_at')
            ->where('re.estado', 'completado')
            ->whereNotNull('re.fecha_fin')
            ->where('re.fecha_fin', '>=', $desde->startOfDay()->utc()->toDateTimeString())
            ->get(['re.id', 're.pedido_id']);

        $cancelados = array_flip($this->registro->idsConEstadoActual(
            $candidatas->pluck('pedido_id')->unique()->map(fn($id) => (int) $id)->values()->all(),
            ['cancelado']
        ));
        $tareaIds = $candidatas
            ->reject(fn($fila) => isset($cancelados[(int) $fila->pedido_id]))
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->values()
            ->all();

        $tareas = $this->duracionesDeTareas($tareaIds);

        $todas = [];
        $porFamilia = [];
        foreach ($tareas as $tarea) {
            $todas[$tarea['etapa']][] = $tarea;
            if ($tarea['familia_id'] !== null) {
                $porFamilia[$tarea['familia_id']][$tarea['etapa']][] = $tarea;
            }
        }

        return [
            'todas' => $this->resumenEtapas($todas),
            'por_familia' => empty($porFamilia)
                ? (object) []
                : array_map(fn(array $grupo) => $this->resumenEtapas($grupo), $porFamilia),
        ];
    }

    /**
     * @param array<string, list<array<string,mixed>>> $grupos tareas agrupadas por nombre de etapa
     * @return list<array<string,mixed>>
     */
    private function resumenEtapas(array $grupos): array
    {
        $filas = [];
        foreach ($grupos as $etapa => $tareas) {
            $conInicio = count(array_filter($tareas, fn($t) => $t['inicio_real']));
            $filas[] = [
                'etapa' => $etapa,
                'tareas' => count($tareas),
                'con_inicio_pct' => (int) round($conInicio * 100 / count($tareas)),
            ] + Estadistica::resumenDecimal(array_column($tareas, 'dias'));
        }
        usort($filas, fn($a, $b) => [$b['tareas'], $a['etapa']] <=> [$a['tareas'], $b['etapa']]);

        return $filas;
    }

    /**
     * Duración de tareas completadas, en días hábiles con decimales.
     *
     * Inicio de cada tarea:
     * 1. su fecha de inicio, si el operario tocó "Iniciar";
     * 2. si no, el fin más reciente de las etapas de las que depende (en el mismo pedido);
     * 3. si no tiene dependencias, el fin más reciente de las etapas anteriores del mismo producto;
     * 4. si es la primera etapa, la creación del pedido.
     *
     * @param list<int> $tareaIds
     * @return list<array{id:int,pedido_id:int,user_id:?int,etapa:string,producto_id:int,familia_id:?int,inicio:CarbonImmutable,fin:CarbonImmutable,inicio_real:bool,dias:float}>
     */
    public function duracionesDeTareas(array $tareaIds): array
    {
        if (empty($tareaIds)) {
            return [];
        }

        $columnas = [
            're.id', 're.pedido_id', 're.user_id', 're.etapa_producto_id', 're.fecha_inicio', 're.fecha_fin',
            'ep.producto_id', 'ep.orden', 'e.nombre AS etapa', 'p.familia_id', 'pe.created_at AS pedido_creado',
        ];
        $base = fn() => DB::table('responsables_etapas AS re')
            ->join('etapas_productos AS ep', 'ep.id', '=', 're.etapa_producto_id')
            ->join('etapas AS e', 'e.id', '=', 'ep.etapa_id')
            ->join('productos AS p', 'p.id', '=', 'ep.producto_id')
            ->join('pedidos AS pe', 'pe.id', '=', 're.pedido_id');

        $tareas = collect();
        foreach (array_chunk($tareaIds, 900) as $lote) {
            $tareas = $tareas->concat($base()->whereIn('re.id', $lote)->get($columnas));
        }

        // Todas las tareas terminadas de esos pedidos, para encontrar la etapa anterior
        $terminadasPorPedido = collect();
        foreach (array_chunk($tareas->pluck('pedido_id')->unique()->values()->all(), 900) as $lote) {
            $terminadasPorPedido = $terminadasPorPedido->concat(
                $base()->whereIn('re.pedido_id', $lote)->whereNotNull('re.fecha_fin')->get($columnas)
            );
        }
        $terminadasPorPedido = $terminadasPorPedido->groupBy('pedido_id');

        $dependenciasFilas = collect();
        foreach (array_chunk($tareas->pluck('etapa_producto_id')->unique()->values()->all(), 900) as $lote) {
            $dependenciasFilas = $dependenciasFilas->concat(
                DB::table('etapa_producto_dependencias')
                    ->whereIn('etapa_producto_id', $lote)
                    ->get()
            );
        }
        $dependencias = $dependenciasFilas
            ->groupBy('etapa_producto_id')
            ->map(fn($filas) => $filas->pluck('depende_de_etapa_producto_id')->map(fn($id) => (int) $id)->all());

        $resultado = [];
        foreach ($tareas as $tarea) {
            $fin = $this->dias->local($tarea->fecha_fin);
            $inicioReal = $tarea->fecha_inicio !== null;
            $inicio = $inicioReal ? $this->dias->local($tarea->fecha_inicio) : null;

            if (!$inicio) {
                $otras = $terminadasPorPedido->get($tarea->pedido_id, collect())->where('id', '!=', $tarea->id);
                $deps = $dependencias->get($tarea->etapa_producto_id, []);
                $previas = !empty($deps)
                    ? $otras->whereIn('etapa_producto_id', $deps)
                    : $otras->where('producto_id', $tarea->producto_id)->where('orden', '<', $tarea->orden);
                $finPrevio = $previas->max('fecha_fin');
                $inicio = $this->dias->local($finPrevio ?? $tarea->pedido_creado);
            }

            $resultado[] = [
                'id' => (int) $tarea->id,
                'pedido_id' => (int) $tarea->pedido_id,
                'user_id' => $tarea->user_id !== null ? (int) $tarea->user_id : null,
                'etapa' => (string) $tarea->etapa,
                'producto_id' => (int) $tarea->producto_id,
                'familia_id' => $tarea->familia_id !== null ? (int) $tarea->familia_id : null,
                'inicio' => $inicio,
                'fin' => $fin,
                'inicio_real' => $inicioReal,
                'dias' => $this->dias->fraccion($inicio, $fin),
            ];
        }

        return $resultado;
    }
}
