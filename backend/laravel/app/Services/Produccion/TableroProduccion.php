<?php

namespace App\Services\Produccion;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Datos en vivo de la pestaña Tablero: pedidos en producción con su plazo estimado,
 * pedidos nuevos vs enviados por día y las últimas tareas de los operarios.
 */
class TableroProduccion
{
    /** Estados de un pedido que todavía no se completó */
    public const ESTADOS_ACTIVOS = ['pendiente', 'listo_para_produccion', 'en_progreso'];

    /** Días hábiles que faltan para considerar un pedido "próximo" a vencer */
    private const DIAS_PROXIMO = 2;

    public function __construct(
        private DiasHabiles $dias,
        private RegistroProduccion $registro,
        private TiemposProduccion $tiempos,
    ) {
    }

    /**
     * Pedidos activos ordenados por urgencia, con estimación de entrega, saldo, etapas y encargados.
     *
     * @return list<array<string, mixed>>
     */
    public function pedidosActivos(bool $conSaldos): array
    {
        $estados = $this->registro->pedidosConEstadoActual(self::ESTADOS_ACTIVOS);
        $ids = array_keys($estados);
        if (empty($ids)) {
            return [];
        }

        $hoy = $this->dias->hoy();
        $productos = $this->registro->productosDe($ids);
        $imagenes = $this->imagenesDe($ids, $productos);
        $tareas = $this->tareasDe($ids);
        $encargados = $this->encargadosDe($tareas);
        $pagado = $conSaldos ? $this->pagadoPorPedido($ids) : [];

        $pedidos = collect();
        foreach (array_chunk($ids, 900) as $lote) {
            $pedidos = $pedidos->concat(
                DB::table('pedidos')
                    ->leftJoin('clientes', 'clientes.id', '=', 'pedidos.cliente_id')
                    ->whereIn('pedidos.id', $lote)
                    ->get(['pedidos.id', 'pedidos.codigo', 'pedidos.tipo', 'pedidos.prioridad', 'pedidos.precio', 'pedidos.created_at', 'clientes.nombre_cliente', 'clientes.nombre_empresa'])
            );
        }

        $filas = [];
        foreach ($pedidos as $pedido) {
            $id = (int) $pedido->id;
            $creado = $this->dias->local($pedido->created_at);
            $lineas = $productos[$id] ?? [];
            $estimacion = $this->tiempos->estimar($lineas);
            $fechaEstimada = $this->dias->sumar($creado, $estimacion['dias']);
            $plazo = $this->plazo($hoy, $fechaEstimada);

            $filas[] = [
                'id' => $id,
                'codigo' => $pedido->codigo,
                'imagen_url' => $imagenes[$id] ?? null,
                'cliente' => RegistroProduccion::nombreCliente($pedido->nombre_empresa, $pedido->nombre_cliente, $id),
                'tipo' => $pedido->tipo,
                'prioridad' => $pedido->prioridad,
                'estado' => $estados[$id] ?? 'pendiente',
                'creado' => $creado->toIso8601String(),
                'productos' => array_map(fn($l) => [
                    'id' => $l['producto_id'],
                    'nombre' => $l['nombre'],
                    'cantidad' => $l['cantidad'],
                    'familia_id' => $l['familia_id'],
                ], $lineas),
                'familia_ids' => array_values(array_unique(array_filter(array_column($lineas, 'familia_id'), fn($f) => $f !== null))),
                'encargados' => $encargados[$id] ?? [],
                'etapas' => $this->progreso($tareas[$id] ?? []),
                'saldo' => $conSaldos ? max(0, round((float) $pedido->precio - ($pagado[$id] ?? 0), 2)) : null,
                'estimacion' => $estimacion,
                'fecha_estimada' => $fechaEstimada->toDateString(),
                'dias_transcurridos' => $this->dias->entre($creado, $hoy),
                'plazo' => $plazo,
            ];
        }

        usort($filas, fn($a, $b) => [$a['plazo']['orden'], $a['plazo']['dias'], $a['creado']]
            <=> [$b['plazo']['orden'], $b['plazo']['dias'], $b['creado']]);

        return $filas;
    }

    /**
     * Pedidos nuevos (creados) y enviados (primer envío) por día de los últimos N días corridos.
     * Muestra los días hábiles y también los no hábiles que tuvieron movimiento.
     *
     * @return array{desde:string,hasta:string,dias:list<array{fecha:string,nuevos:int,enviados:int}>,totales:array{nuevos:int,enviados:int}}
     */
    public function movimientoDiario(int $cantidadDias): array
    {
        $hoy = $this->dias->hoy();
        $desde = $hoy->subDays($cantidadDias - 1)->startOfDay();
        $desdeUtc = $desde->utc()->toDateTimeString();

        $nuevos = [];
        $creados = DB::table('pedidos')
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $desdeUtc)
            ->get(['id', 'created_at']);
        $cancelados = array_flip($this->registro->idsConEstadoActual($creados->pluck('id')->map(fn($id) => (int) $id)->all(), ['cancelado']));
        foreach ($creados as $pedido) {
            if (isset($cancelados[(int) $pedido->id])) {
                continue;
            }
            $fecha = $this->dias->local($pedido->created_at)->toDateString();
            $nuevos[$fecha] = ($nuevos[$fecha] ?? 0) + 1;
        }

        $enviados = [];
        $enviadosFilas = DB::table('pedido_historial_estado AS h')
            ->join('pedidos AS p', 'p.id', '=', 'h.pedido_id')
            ->whereNull('p.deleted_at')
            ->whereIn('h.estado', RegistroProduccion::estadosEnviado())
            ->groupBy('h.pedido_id')
            ->havingRaw('MIN(h.created_at) >= ?', [$desdeUtc])
            ->selectRaw('h.pedido_id, MIN(h.created_at) AS fecha')
            ->get();
        $canceladosEnviados = array_flip($this->registro->idsConEstadoActual(
            $enviadosFilas->pluck('pedido_id')->map(fn($id) => (int) $id)->all(),
            ['cancelado']
        ));
        foreach ($enviadosFilas as $fila) {
            if (isset($canceladosEnviados[(int) $fila->pedido_id])) {
                continue;
            }
            $fecha = $this->dias->local($fila->fecha)->toDateString();
            $enviados[$fecha] = ($enviados[$fecha] ?? 0) + 1;
        }

        $dias = [];
        for ($d = $desde; $d->lessThanOrEqualTo($hoy); $d = $d->addDay()) {
            $fecha = $d->toDateString();
            $n = $nuevos[$fecha] ?? 0;
            $e = $enviados[$fecha] ?? 0;
            if ($this->dias->esHabil($d) || $n > 0 || $e > 0) {
                $dias[] = ['fecha' => $fecha, 'nuevos' => $n, 'enviados' => $e];
            }
        }

        return [
            'desde' => $desde->toDateString(),
            'hasta' => $hoy->toDateString(),
            'dias' => $dias,
            'totales' => ['nuevos' => array_sum($nuevos), 'enviados' => array_sum($enviados)],
        ];
    }

    /**
     * Tareas en curso, operarios sin tarea iniciada y últimas tareas completadas.
     *
     * @return array{en_curso:list<array<string,mixed>>,sin_tarea:list<array<string,mixed>>,completadas:list<array<string,mixed>>}
     */
    public function actividad(int $limite = 20): array
    {
        $ahora = CarbonImmutable::now();
        $columnas = [
            're.id', 're.pedido_id', 're.user_id', 're.fecha_inicio', 're.fecha_fin', 'ep.producto_id',
            'e.nombre AS etapa', 'p.nombre AS producto', 'u.name AS usuario',
            'c.nombre_cliente', 'c.nombre_empresa',
        ];
        $base = fn() => DB::table('responsables_etapas AS re')
            ->join('etapas_productos AS ep', 'ep.id', '=', 're.etapa_producto_id')
            ->join('etapas AS e', 'e.id', '=', 'ep.etapa_id')
            ->join('productos AS p', 'p.id', '=', 'ep.producto_id')
            ->join('pedidos AS pe', 'pe.id', '=', 're.pedido_id')
            ->leftJoin('clientes AS c', 'c.id', '=', 'pe.cliente_id')
            ->leftJoin('users AS u', 'u.id', '=', 're.user_id')
            ->whereNull('pe.deleted_at');

        $enCurso = $base()->where('re.estado', 'en_progreso')->orderByDesc('re.fecha_inicio')->get($columnas);
        $completadasFilas = $base()->where('re.estado', 'completado')->whereNotNull('re.fecha_fin')
            ->orderByDesc('re.fecha_fin')->limit($limite)->get($columnas);

        // Última tarea completada de cada operario (para "última: X" y los que no tienen tarea en curso)
        $operarios = $this->operarios();
        $ultimaIds = DB::table('responsables_etapas AS re')
            ->join('pedidos AS pe', 'pe.id', '=', 're.pedido_id')
            ->whereNull('pe.deleted_at')
            ->where('re.estado', 'completado')
            ->where('re.fecha_fin', '>=', $ahora->subDays(30)->utc()->toDateTimeString())
            ->whereIn('re.user_id', array_keys($operarios) ?: [0])
            ->orderByDesc('re.fecha_fin')
            ->get(['re.id', 're.user_id'])
            ->unique('user_id')
            ->pluck('id')
            ->map(fn($id) => (int) $id)
            ->values()
            ->all();
        $ultimas = $base()->whereIn('re.id', $ultimaIds ?: [0])->get($columnas)->keyBy('user_id');

        $duraciones = collect($this->tiempos->duracionesDeTareas(
            array_values(array_unique(array_merge($completadasFilas->pluck('id')->all(), $ultimaIds)))
        ))->keyBy('id');
        $cantidades = $this->cantidades($enCurso->concat($completadasFilas)->concat($ultimas->values()));

        $formatear = function ($fila) use ($duraciones, $cantidades) {
            $duracion = $duraciones->get((int) $fila->id);

            return [
                'id' => (int) $fila->id,
                'pedido_id' => (int) $fila->pedido_id,
                'usuario_id' => $fila->user_id !== null ? (int) $fila->user_id : null,
                'usuario' => $fila->usuario ?? 'Sin asignar',
                'etapa' => $fila->etapa,
                'cliente' => RegistroProduccion::nombreCliente($fila->nombre_empresa, $fila->nombre_cliente, (int) $fila->pedido_id),
                'producto' => $fila->producto,
                'cantidad' => $cantidades[$fila->pedido_id . ':' . $fila->producto_id] ?? null,
                'fin' => $fila->fecha_fin ? $this->dias->local($fila->fecha_fin)->toIso8601String() : null,
                'minutos' => $duracion ? (int) round($duracion['dias'] * 1440) : null,
                'inicio_real' => $duracion['inicio_real'] ?? null,
            ];
        };

        $ocupados = [];
        $listaEnCurso = [];
        foreach ($enCurso as $fila) {
            $ocupados[(int) $fila->user_id] = true;
            $ultima = $ultimas->get($fila->user_id);
            $listaEnCurso[] = [
                'id' => (int) $fila->id,
                'pedido_id' => (int) $fila->pedido_id,
                'usuario_id' => $fila->user_id !== null ? (int) $fila->user_id : null,
                'usuario' => $fila->usuario ?? 'Sin asignar',
                'etapa' => $fila->etapa,
                'cliente' => RegistroProduccion::nombreCliente($fila->nombre_empresa, $fila->nombre_cliente, (int) $fila->pedido_id),
                'producto' => $fila->producto,
                'cantidad' => $cantidades[$fila->pedido_id . ':' . $fila->producto_id] ?? null,
                'inicio' => $fila->fecha_inicio ? $this->dias->local($fila->fecha_inicio)->toIso8601String() : null,
                'minutos_en_curso' => $fila->fecha_inicio
                    ? max(0, (int) floor(($ahora->getTimestamp() - $this->dias->local($fila->fecha_inicio)->getTimestamp()) / 60))
                    : null,
                'ultima' => $ultima ? $formatear($ultima) : null,
            ];
        }

        $sinTarea = [];
        foreach ($operarios as $userId => $nombre) {
            if (isset($ocupados[$userId])) {
                continue;
            }
            $ultima = $ultimas->get($userId);
            $sinTarea[] = [
                'usuario_id' => $userId,
                'usuario' => $nombre,
                'ultima' => $ultima ? $formatear($ultima) : null,
            ];
        }
        usort($sinTarea, fn($a, $b) => ($b['ultima']['fin'] ?? '') <=> ($a['ultima']['fin'] ?? ''));

        return [
            'en_curso' => $listaEnCurso,
            'sin_tarea' => $sinTarea,
            'completadas' => $completadasFilas->map($formatear)->values()->all(),
        ];
    }

    /**
     * Estado del plazo de un pedido según su fecha estimada.
     * orden: 0 vencido, 1 vence hoy, 2 próximo (≤ 2 días hábiles), 3 en plazo.
     * dias: días hábiles de atraso (vencido) o que faltan (resto).
     *
     * @return array{estado:string,dias:int,orden:int}
     */
    public function plazo(CarbonImmutable $hoy, CarbonImmutable $fechaEstimada): array
    {
        $faltan = $this->dias->entre($hoy, $fechaEstimada);
        if ($hoy->toDateString() === $fechaEstimada->toDateString()) {
            return ['estado' => 'vence_hoy', 'dias' => 0, 'orden' => 1];
        }
        if ($fechaEstimada->lessThan($hoy->startOfDay())) {
            // Atraso en días hábiles (al menos 1 aunque la fecha haya caído en un día no hábil)
            return ['estado' => 'vencido', 'dias' => -max(1, abs($faltan)), 'orden' => 0];
        }
        if ($faltan <= self::DIAS_PROXIMO) {
            return ['estado' => 'proximo', 'dias' => max(1, $faltan), 'orden' => 2];
        }

        return ['estado' => 'en_plazo', 'dias' => $faltan, 'orden' => 3];
    }

    /**
     * Tareas de cada pedido con su etapa, ordenadas como en el producto.
     *
     * @param list<int> $ids
     * @return array<int, list<object>>
     */
    private function tareasDe(array $ids): array
    {
        $tareas = [];
        foreach (array_chunk($ids, 900) as $lote) {
            DB::table('responsables_etapas AS re')
                ->join('etapas_productos AS ep', 'ep.id', '=', 're.etapa_producto_id')
                ->join('etapas AS e', 'e.id', '=', 'ep.etapa_id')
                ->whereIn('re.pedido_id', $lote)
                ->orderBy('re.pedido_id')->orderBy('ep.producto_id')->orderBy('ep.orden')->orderBy('re.id')
                ->get(['re.pedido_id', 're.user_id', 're.estado', 'ep.etapa_id', 'e.nombre AS etapa'])
                ->each(function ($fila) use (&$tareas) {
                    $tareas[(int) $fila->pedido_id][] = $fila;
                });
        }

        return $tareas;
    }

    /**
     * Etapas completadas, totales y la etapa en la que está el pedido ahora.
     *
     * @param list<object> $tareas
     * @return array{completadas:int,total:int,actual:?string}
     */
    private function progreso(array $tareas): array
    {
        $completadas = count(array_filter($tareas, fn($t) => $t->estado === 'completado'));
        $actual = null;
        foreach (['en_progreso', 'pendiente', 'bloqueada'] as $estado) {
            foreach ($tareas as $tarea) {
                if ($tarea->estado === $estado) {
                    $actual = $tarea->etapa;
                    break 2;
                }
            }
        }

        return ['completadas' => $completadas, 'total' => count($tareas), 'actual' => $actual];
    }

    /**
     * Encargados de cada pedido: los operarios habilitados en las categorías de las etapas que le
     * faltan y los que tienen tomada alguna de esas tareas. No cuenta a los administradores.
     * Si ya no le falta ninguna etapa, se toman todas.
     *
     * @param array<int, list<object>> $tareasPorPedido
     * @return array<int, list<array{id:int,nombre:string}>>
     */
    private function encargadosDe(array $tareasPorPedido): array
    {
        $operarios = $this->operarios();

        $usuariosPorEtapa = DB::table('categoria_etapa AS ce')
            ->join('categoria_user AS cu', 'cu.categoria_id', '=', 'ce.categoria_id')
            ->get(['ce.etapa_id', 'cu.user_id'])
            ->groupBy('etapa_id')
            ->map(fn($filas) => $filas->pluck('user_id')->map(fn($id) => (int) $id)->unique()->all());

        $resultado = [];
        foreach ($tareasPorPedido as $pedidoId => $tareas) {
            $pendientes = array_filter($tareas, fn($t) => $t->estado !== 'completado');
            $ids = [];
            foreach ($pendientes ?: $tareas as $tarea) {
                foreach ($usuariosPorEtapa->get($tarea->etapa_id, []) as $userId) {
                    $ids[$userId] = true;
                }
                if ($tarea->user_id !== null) {
                    $ids[(int) $tarea->user_id] = true;
                }
            }
            $lista = [];
            foreach (array_keys($ids) as $userId) {
                if (isset($operarios[$userId])) {
                    $lista[] = ['id' => $userId, 'nombre' => $operarios[$userId]];
                }
            }
            $resultado[$pedidoId] = $lista;
        }

        return $resultado;
    }

    /**
     * Usuarios que trabajan en producción: los que tienen alguna categoría asignada o rol de
     * operario/diseño, sin los administradores.
     *
     * @return array<int, string> id => nombre
     */
    private function operarios(): array
    {
        return DB::table('users AS u')
            ->leftJoin('roles AS r', 'r.id', '=', 'u.role_id')
            ->where(fn($q) => $q->whereNull('r.slug')->orWhere('r.slug', '!=', 'admin'))
            ->where(fn($q) => $q->whereIn('u.id', DB::table('categoria_user')->select('user_id'))
                ->orWhereIn('r.slug', ['operario', 'operator', 'disenador', 'disenadora']))
            ->orderBy('u.name')
            ->pluck('u.name', 'u.id')
            ->mapWithKeys(fn($nombre, $id) => [(int) $id => (string) $nombre])
            ->all();
    }

    /**
     * Total pagado por pedido.
     *
     * @param list<int> $ids
     * @return array<int, float>
     */
    private function pagadoPorPedido(array $ids): array
    {
        $pagado = [];
        foreach (array_chunk($ids, 900) as $lote) {
            DB::table('pagos')
                ->whereIn('pedido_id', $lote)
                ->where('estado', 'pagado')
                ->groupBy('pedido_id')
                ->selectRaw('pedido_id, SUM(monto) AS total')
                ->get()
                ->each(function ($fila) use (&$pagado) {
                    $pagado[(int) $fila->pedido_id] = (float) $fila->total;
                });
        }

        return $pagado;
    }

    /**
     * URL de portada/miniatura de cada pedido en bloque (sin N+1):
     * 1. Imagen principal del pedido (`pedido_imagenes.es_principal = true`), o su primera por `orden`.
     * 2. Si no tiene, imagen principal del primer producto del pedido que tenga una (`producto_imagenes`),
     *    o la primera imagen por `orden` del primer producto.
     *
     * @param list<int> $pedidoIds
     * @param array<int, list<array{producto_id:int,nombre:string,familia_id:?int,cantidad:int}>> $productosPorPedido
     * @return array<int, ?string>
     */
    private function imagenesDe(array $pedidoIds, array $productosPorPedido): array
    {
        $porPedido = [];
        foreach (array_chunk($pedidoIds, 900) as $lote) {
            DB::table('pedido_imagenes')
                ->whereIn('pedido_id', $lote)
                ->whereNotNull('url')
                ->where('url', '!=', '')
                ->orderByDesc('es_principal')
                ->orderBy('orden')
                ->orderBy('id')
                ->get(['pedido_id', 'url'])
                ->each(function ($fila) use (&$porPedido) {
                    $pid = (int) $fila->pedido_id;
                    if (!isset($porPedido[$pid])) {
                        $porPedido[$pid] = (string) $fila->url;
                    }
                });
        }

        $productoIds = [];
        foreach ($pedidoIds as $pedidoId) {
            if (isset($porPedido[$pedidoId])) {
                continue;
            }
            foreach ($productosPorPedido[$pedidoId] ?? [] as $linea) {
                $productoIds[$linea['producto_id']] = true;
            }
        }

        $principalProducto = [];
        $primeraProducto = [];
        foreach (array_chunk(array_keys($productoIds), 900) as $lote) {
            DB::table('producto_imagenes')
                ->whereIn('producto_id', $lote)
                ->whereNotNull('url')
                ->where('url', '!=', '')
                ->orderByDesc('es_principal')
                ->orderBy('orden')
                ->orderBy('id')
                ->get(['producto_id', 'url', 'es_principal'])
                ->each(function ($fila) use (&$principalProducto, &$primeraProducto) {
                    $prodId = (int) $fila->producto_id;
                    if (!isset($primeraProducto[$prodId])) {
                        $primeraProducto[$prodId] = (string) $fila->url;
                    }
                    if ($fila->es_principal && !isset($principalProducto[$prodId])) {
                        $principalProducto[$prodId] = (string) $fila->url;
                    }
                });
        }

        $resultado = [];
        foreach ($pedidoIds as $pedidoId) {
            if (isset($porPedido[$pedidoId])) {
                $resultado[$pedidoId] = $porPedido[$pedidoId];
                continue;
            }

            $url = null;
            $lineas = $productosPorPedido[$pedidoId] ?? [];
            foreach ($lineas as $linea) {
                if (isset($principalProducto[$linea['producto_id']])) {
                    $url = $principalProducto[$linea['producto_id']];
                    break;
                }
            }
            if ($url === null && !empty($lineas)) {
                $url = $primeraProducto[$lineas[0]['producto_id']] ?? null;
            }
            $resultado[$pedidoId] = $url;
        }

        return $resultado;
    }

    /**
     * Cantidad de cada producto en su pedido (suma de líneas), por clave "pedido:producto".
     *
     * @param iterable<object> $filas
     * @return array<string, int>
     */
    private function cantidades(iterable $filas): array
    {
        $pedidoIds = [];
        foreach ($filas as $fila) {
            $pedidoIds[(int) $fila->pedido_id] = true;
        }
        $resultado = [];
        foreach ($this->registro->productosDe(array_keys($pedidoIds)) as $pedidoId => $lineas) {
            foreach ($lineas as $linea) {
                $clave = $pedidoId . ':' . $linea['producto_id'];
                $resultado[$clave] = ($resultado[$clave] ?? 0) + $linea['cantidad'];
            }
        }

        return $resultado;
    }
}
