<?php

namespace App\Services\Produccion;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Consultas en bloque de pedidos, estados, productos y tareas para los tiempos de producción.
 * Arma arrays simples (sin modelos) para no disparar los accessors de Pedido por cada fila.
 */
class RegistroProduccion
{
    /** Estados que cierran la producción si el pedido nunca pasó por "completado" */
    private const ESTADOS_ENVIADO = ['enviado', 'enviado_faltante'];

    public function __construct(private DiasHabiles $dias)
    {
    }

    /**
     * Pedidos terminados (primer "completado", o el envío si nunca se marcó completado) entre dos
     * fechas de Argentina, inclusive. Excluye pedidos borrados y los que hoy están cancelados.
     *
     * Por cada pedido devuelve las fechas (hora de Argentina) y los días hábiles de cada tramo:
     * - diseño: de creado (pendiente) a listo para producción
     * - producción: de listo para producción a completado
     * Si el pedido nunca pasó por "listo para producción", se usa el fin de su etapa de diseño;
     * si tampoco hay, los tramos quedan en null y solo se conoce el total.
     *
     * @return list<array{id:int,codigo:?string,cliente:string,tipo:?string,creado:CarbonImmutable,listo:?CarbonImmutable,fin:CarbonImmutable,dias_total:int,dias_diseno:?int,dias_produccion:?int}>
     */
    public function pedidosTerminados(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $desdeLocal = $this->dias->local($desde)->startOfDay();
        $hastaLocal = $this->dias->local($hasta)->endOfDay();

        // Los pedidos que pueden haber terminado en el período se crearon como mucho un año antes
        $candidatos = DB::table('pedidos')
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $desdeLocal->subYear()->utc()->toDateTimeString())
            ->where('created_at', '<=', $hastaLocal->utc()->toDateTimeString())
            ->select('id');

        $fechas = DB::table('pedido_historial_estado')
            ->whereIn('pedido_id', $candidatos)
            ->groupBy('pedido_id')
            ->select('pedido_id')
            ->selectRaw("MIN(CASE WHEN estado = 'completado' THEN created_at END) AS completado")
            ->selectRaw("MIN(CASE WHEN estado IN ('enviado', 'enviado_faltante') THEN created_at END) AS enviado")
            ->selectRaw("MIN(CASE WHEN estado = 'listo_para_produccion' THEN created_at END) AS listo")
            ->get();

        $terminados = [];
        foreach ($fechas as $fila) {
            $fin = $this->dias->local($fila->completado ?? $fila->enviado);
            if ($fin && $fin->betweenIncluded($desdeLocal, $hastaLocal)) {
                $terminados[(int) $fila->pedido_id] = ['fin' => $fin, 'listo' => $this->dias->local($fila->listo)];
            }
        }
        if (empty($terminados)) {
            return [];
        }

        $ids = array_keys($terminados);
        $cancelados = array_flip($this->idsConEstadoActual($ids, ['cancelado']));
        $finDiseno = $this->finDeDiseno($ids);

        $pedidos = collect();
        foreach (array_chunk($ids, 900) as $lote) {
            $pedidos = $pedidos->concat(
                DB::table('pedidos')
                    ->leftJoin('clientes', 'clientes.id', '=', 'pedidos.cliente_id')
                    ->whereIn('pedidos.id', $lote)
                    ->get(['pedidos.id', 'pedidos.codigo', 'pedidos.tipo', 'pedidos.created_at', 'clientes.nombre_cliente', 'clientes.nombre_empresa'])
            );
        }

        $resultado = [];
        foreach ($pedidos as $pedido) {
            if (isset($cancelados[$pedido->id])) {
                continue;
            }
            $creado = $this->dias->local($pedido->created_at);
            $fin = $terminados[$pedido->id]['fin'];
            $listo = $terminados[$pedido->id]['listo'] ?? $finDiseno[$pedido->id] ?? null;
            // Un "listo" posterior al fin (pedido reabierto) no sirve para separar los tramos
            if ($listo && ($listo->greaterThan($fin) || $listo->lessThan($creado))) {
                $listo = null;
            }

            $resultado[] = [
                'id' => (int) $pedido->id,
                'codigo' => $pedido->codigo,
                'cliente' => self::nombreCliente($pedido->nombre_empresa, $pedido->nombre_cliente, (int) $pedido->id),
                'tipo' => $pedido->tipo,
                'creado' => $creado,
                'listo' => $listo,
                'fin' => $fin,
                'dias_total' => max(0, $this->dias->entre($creado, $fin)),
                'dias_diseno' => $listo ? max(0, $this->dias->entre($creado, $listo)) : null,
                'dias_produccion' => $listo ? max(0, $this->dias->entre($listo, $fin)) : null,
            ];
        }

        usort($resultado, fn($a, $b) => $b['fin'] <=> $a['fin']);

        return $resultado;
    }

    /**
     * Líneas de productos de cada pedido (sin las líneas quitadas).
     *
     * @param list<int> $pedidoIds
     * @return array<int, list<array{producto_id:int,nombre:string,familia_id:?int,cantidad:int}>>
     */
    public function productosDe(array $pedidoIds): array
    {
        if (empty($pedidoIds)) {
            return [];
        }

        $lineas = [];
        foreach (array_chunk($pedidoIds, 900) as $lote) {
            DB::table('pedido_productos')
                ->join('productos', 'productos.id', '=', 'pedido_productos.producto_id')
                ->whereIn('pedido_productos.pedido_id', $lote)
                ->whereNull('pedido_productos.deleted_at')
                ->orderBy('pedido_productos.id')
                ->get(['pedido_productos.pedido_id', 'productos.id AS producto_id', 'productos.nombre', 'productos.familia_id', 'pedido_productos.cantidad'])
                ->each(function ($fila) use (&$lineas) {
                    $lineas[(int) $fila->pedido_id][] = [
                        'producto_id' => (int) $fila->producto_id,
                        'nombre' => (string) $fila->nombre,
                        'familia_id' => $fila->familia_id !== null ? (int) $fila->familia_id : null,
                        'cantidad' => (int) ($fila->cantidad ?? 1),
                    ];
                });
        }

        return $lineas;
    }

    /**
     * Mapa [pedido_id => estado_actual] de los pedidos no borrados cuyo último estado está en $estados.
     * Usa ROW_NUMBER() en una sola pasada (compatible con PostgreSQL y SQLite).
     *
     * @param list<string> $estados
     * @return array<int, string>
     */
    public function pedidosConEstadoActual(array $estados): array
    {
        if (empty($estados)) {
            return [];
        }

        $ranked = DB::table('pedido_historial_estado')
            ->select([
                'pedido_id',
                'estado',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY pedido_id ORDER BY created_at DESC, id DESC) AS rn'),
            ]);

        $ultimoEstado = DB::query()
            ->fromSub($ranked, 'phe_ranked')
            ->where('rn', 1)
            ->select(['pedido_id', 'estado']);

        return DB::table('pedidos AS p')
            ->joinSub($ultimoEstado, 'ue', 'ue.pedido_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->whereIn('ue.estado', $estados)
            ->pluck('ue.estado', 'p.id')
            ->mapWithKeys(fn($estado, $id) => [(int) $id => (string) $estado])
            ->all();
    }

    /**
     * Ids de los pedidos cuyo estado actual (último del historial) está en la lista.
     *
     * @param list<int> $pedidoIds
     * @param list<string> $estados
     * @return list<int>
     */
    public function idsConEstadoActual(array $pedidoIds, array $estados): array
    {
        if (empty($pedidoIds) || empty($estados)) {
            return [];
        }

        $ids = [];
        foreach (array_chunk($pedidoIds, 900) as $lote) {
            $ranked = DB::table('pedido_historial_estado')
                ->whereIn('pedido_id', $lote)
                ->select([
                    'pedido_id',
                    'estado',
                    DB::raw('ROW_NUMBER() OVER (PARTITION BY pedido_id ORDER BY created_at DESC, id DESC) AS rn'),
                ]);

            $filas = DB::query()
                ->fromSub($ranked, 'phe_ranked')
                ->where('rn', 1)
                ->whereIn('estado', $estados)
                ->pluck('pedido_id');

            foreach ($filas as $id) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * Fin de la última tarea de diseño completada de cada pedido (respaldo de "listo para producción").
     *
     * @param list<int> $pedidoIds
     * @return array<int, CarbonImmutable>
     */
    public function finDeDiseno(array $pedidoIds): array
    {
        if (empty($pedidoIds)) {
            return [];
        }

        $resultado = [];
        foreach (array_chunk($pedidoIds, 900) as $lote) {
            DB::table('responsables_etapas AS re')
                ->join('etapas_productos AS ep', 'ep.id', '=', 're.etapa_producto_id')
                ->join('etapas AS e', 'e.id', '=', 'ep.etapa_id')
                ->whereIn('re.pedido_id', $lote)
                ->where('re.estado', 'completado')
                ->whereNotNull('re.fecha_fin')
                ->where(fn($q) => $q->whereRaw('LOWER(e.nombre) LIKE ?', ['%diseño%'])
                    ->orWhereRaw('LOWER(e.nombre) LIKE ?', ['%diseno%']))
                ->groupBy('re.pedido_id')
                ->selectRaw('re.pedido_id, MAX(re.fecha_fin) AS fecha')
                ->get()
                ->each(function ($fila) use (&$resultado) {
                    $resultado[(int) $fila->pedido_id] = $this->dias->local($fila->fecha);
                });
        }

        return $resultado;
    }

    public static function nombreCliente(?string $empresa, ?string $cliente, int $pedidoId): string
    {
        $nombre = trim((string) ($empresa ?: $cliente));

        return $nombre !== '' ? $nombre : 'Pedido #' . $pedidoId;
    }

    /**
     * @return list<string>
     */
    public static function estadosEnviado(): array
    {
        return self::ESTADOS_ENVIADO;
    }
}
