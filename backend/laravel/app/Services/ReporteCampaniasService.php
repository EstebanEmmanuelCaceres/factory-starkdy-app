<?php

namespace App\Services;

use App\Models\LeadAtribucion;
use App\Models\MetaAnuncio;
use App\Models\MetaCampania;
use App\Models\MetaInsightDiario;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\User;
use App\Models\WhatsappNumero;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Genera el reporte de rendimiento de campañas Meta Ads, cruzando inversión diaria
 * (meta_insights_diarios), leads de WhatsApp (lead_atribuciones) y ventas/cobros (pedidos/pagos).
 */
class ReporteCampaniasService
{
    private const ETIQUETAS_CANAL = [
        'ctwa' => 'Click-to-WhatsApp (sin campaña)',
        'organico' => 'Orgánico',
        'tiendanube' => 'Tiendanube',
        'mercadolibre' => 'MercadoLibre',
        'local' => 'Local',
        'recomendacion' => 'Recomendación',
        'otro' => 'Otro',
    ];

    /**
     * @return array{
     *     desde: string,
     *     hasta: string,
     *     agrupar: string,
     *     ultima_sincronizacion_meta: string|null,
     *     totales: array<string, mixed>,
     *     filas: array<int, array<string, mixed>>,
     *     sin_dato: array{pedidos: int, facturado: float, cobrado: float}
     * }
     */
    public function generar(string $desde, string $hasta, string $agrupar = 'campania'): array
    {
        $desdeCarbon = Carbon::parse($desde)->startOfDay();
        $hastaCarbon = Carbon::parse($hasta)->endOfDay();
        $desdeStr = $desdeCarbon->toDateString();
        $hastaStr = $hastaCarbon->toDateString();

        // Catálogos de referencia
        $campaniasMap = MetaCampania::query()->pluck('nombre', 'id')->all();
        $anuncios = MetaAnuncio::query()->select('id', 'nombre', 'meta_campania_id')->get()->keyBy('id');
        $numeros = WhatsappNumero::query()->select('id', 'numero', 'nombre', 'vendedor_id')->get()->keyBy('id');
        $usuariosMap = User::query()->pluck('name', 'id')->all();

        // 1. Insights diarios de Meta en el rango
        $insights = MetaInsightDiario::query()
            ->whereBetween('fecha', [$desdeStr, $hastaStr])
            ->selectRaw('meta_ad_id, SUM(gasto) as gasto, SUM(conversaciones_iniciadas) as conversaciones')
            ->groupBy('meta_ad_id')
            ->get();

        $gastoTotal = 0.0;
        $conversacionesTotal = 0;
        foreach ($insights as $ins) {
            $gastoTotal += (float) $ins->gasto;
            $conversacionesTotal += (int) $ins->conversaciones;
        }

        // 2. Leads (atribuciones) recibidos en el rango
        $atribuciones = LeadAtribucion::query()
            ->whereBetween('recibido_at', [$desdeCarbon, $hastaCarbon])
            ->whereIn('canal', [LeadAtribucion::CANAL_CTWA, LeadAtribucion::CANAL_ORGANICO])
            ->select('id', 'canal', 'meta_ad_id', 'whatsapp_numero_id')
            ->get();

        $leadsCtwaTotal = 0;
        $leadsOrganicoTotal = 0;
        foreach ($atribuciones as $atr) {
            if ($atr->canal === LeadAtribucion::CANAL_CTWA) {
                $leadsCtwaTotal++;
            } elseif ($atr->canal === LeadAtribucion::CANAL_ORGANICO) {
                $leadsOrganicoTotal++;
            }
        }

        // 3. Pedidos de venta no cancelados en el rango (excluye reposiciones, igual que MetricaController)
        $pedidos = Pedido::query()
            ->ventas()
            ->whereBetween('created_at', [$desdeCarbon, $hastaCarbon])
            ->whereDoesntHave('ultimoEstado', fn ($q) => $q->where('estado', 'cancelado'))
            ->select([
                'pedidos.id',
                'pedidos.user_id',
                'pedidos.precio',
                'pedidos.lead_atribucion_id',
                'pedidos.atribucion_tipo',
                'pedidos.canal_marketing',
                'pedidos.meta_campania_id',
            ])
            ->addSelect([
                'total_cobrado' => Pago::selectRaw('COALESCE(SUM(monto), 0)')
                    ->whereColumn('pagos.pedido_id', 'pedidos.id')
                    ->where('estado', 'pagado'),
            ])
            ->toBase()
            ->get();

        // Lookup de lead_atribuciones referenciadas por pedidos (pueden haberse recibido antes de $desde)
        $atribucionIdsDePedidos = $pedidos->pluck('lead_atribucion_id')->filter()->unique()->values()->all();
        $atribucionesPedidosMap = $atribucionIdsDePedidos !== []
            ? LeadAtribucion::query()
                ->whereIn('id', $atribucionIdsDePedidos)
                ->select('id', 'canal', 'meta_ad_id', 'whatsapp_numero_id')
                ->get()
                ->keyBy('id')
            : collect();

        $pedidosAtribuidos = collect();
        $sinDato = ['pedidos' => 0, 'facturado' => 0.0, 'cobrado' => 0.0];

        foreach ($pedidos as $pedido) {
            $precio = (float) ($pedido->precio ?? 0);
            $cobrado = (float) ($pedido->total_cobrado ?? 0);
            $esSinDato = $pedido->atribucion_tipo === null || $pedido->atribucion_tipo === 'sin_dato';

            if ($esSinDato) {
                $sinDato['pedidos']++;
                $sinDato['facturado'] += $precio;
                $sinDato['cobrado'] += $cobrado;
            } else {
                $pedidosAtribuidos->push($pedido);
            }
        }

        $sinDato['facturado'] = round($sinDato['facturado'], 2);
        $sinDato['cobrado'] = round($sinDato['cobrado'], 2);

        $facturadoTotal = round((float) $pedidosAtribuidos->sum(fn ($p) => (float) ($p->precio ?? 0)), 2);
        $cobradoTotal = round((float) $pedidosAtribuidos->sum(fn ($p) => (float) ($p->total_cobrado ?? 0)), 2);
        $cantidadAtribuidos = $pedidosAtribuidos->count();
        $totalPedidosRango = $cantidadAtribuidos + $sinDato['pedidos'];

        // 4. Armado de filas según el criterio de agrupación
        $grupos = match ($agrupar) {
            'anuncio' => $this->agruparPorAnuncio($insights, $atribuciones, $pedidosAtribuidos, $atribucionesPedidosMap, $anuncios),
            'numero' => $this->agruparPorNumero($atribuciones, $pedidosAtribuidos, $atribucionesPedidosMap, $numeros),
            'vendedor' => $this->agruparPorVendedor($atribuciones, $pedidosAtribuidos, $numeros, $usuariosMap),
            default => $this->agruparPorCampania($insights, $atribuciones, $pedidosAtribuidos, $anuncios, $campaniasMap),
        };

        $filas = array_values(array_map([$this, 'finalizarFila'], $grupos));
        usort($filas, function (array $a, array $b): int {
            return ($b['facturado'] <=> $a['facturado'])
                ?: (($b['gasto'] ?? -1) <=> ($a['gasto'] ?? -1))
                ?: ($b['leads_ctwa'] <=> $a['leads_ctwa'])
                ?: strcmp((string) $a['nombre'], (string) $b['nombre']);
        });

        $ultimaSync = MetaInsightDiario::query()->max('updated_at');

        return [
            'desde' => $desdeStr,
            'hasta' => $hastaStr,
            'agrupar' => $agrupar,
            'ultima_sincronizacion_meta' => $ultimaSync ? Carbon::parse($ultimaSync)->toIso8601String() : null,
            'totales' => [
                'gasto' => round($gastoTotal, 2),
                'conversaciones_meta' => $conversacionesTotal,
                'leads_ctwa' => $leadsCtwaTotal,
                'leads_organico' => $leadsOrganicoTotal,
                'pedidos' => $cantidadAtribuidos,
                'facturado' => $facturadoTotal,
                'cobrado' => $cobradoTotal,
                'costo_por_pedido' => $cantidadAtribuidos > 0 ? round($gastoTotal / $cantidadAtribuidos, 2) : null,
                'roas' => $gastoTotal > 0 ? round($facturadoTotal / $gastoTotal, 2) : null,
                'tasa_conversion' => $leadsCtwaTotal > 0 ? round($cantidadAtribuidos / $leadsCtwaTotal, 4) : null,
                'pedidos_sin_dato' => $sinDato['pedidos'],
                'porcentaje_sin_dato' => $totalPedidosRango > 0
                    ? round(($sinDato['pedidos'] / $totalPedidosRango) * 100, 2)
                    : 0.0,
            ],
            'filas' => $filas,
            'sin_dato' => $sinDato,
        ];
    }

    /**
     * @param  Collection<int, object>  $insights
     * @param  Collection<int, LeadAtribucion>  $atribuciones
     * @param  Collection<int, object>  $pedidos
     * @param  Collection<string, MetaAnuncio>  $anuncios
     * @param  array<string, string>  $campaniasMap
     * @return array<string, array<string, mixed>>
     */
    private function agruparPorCampania(
        Collection $insights,
        Collection $atribuciones,
        Collection $pedidos,
        Collection $anuncios,
        array $campaniasMap
    ): array {
        $grupos = [];

        $asegurar = function (string $id, string $nombre, bool $conGastoMeta = true) use (&$grupos): void {
            if (!isset($grupos[$id])) {
                $grupos[$id] = $this->filaVacia($id, $nombre, $conGastoMeta);
            }
        };

        foreach ($insights as $ins) {
            $campaniaId = $anuncios->get($ins->meta_ad_id)?->meta_campania_id;
            $key = $campaniaId ? (string) $campaniaId : 'sin_campania';
            $nombre = $campaniaId ? ($campaniasMap[$campaniaId] ?? $campaniaId) : 'Sin campaña';

            $asegurar($key, $nombre, true);
            $grupos[$key]['gasto'] += (float) $ins->gasto;
            $grupos[$key]['conversaciones_meta'] += (int) $ins->conversaciones;
        }

        foreach ($atribuciones as $atr) {
            if ($atr->canal === LeadAtribucion::CANAL_CTWA) {
                $campaniaId = $atr->meta_ad_id ? $anuncios->get($atr->meta_ad_id)?->meta_campania_id : null;
                $key = $campaniaId ? (string) $campaniaId : 'sin_campania';
                $nombre = $campaniaId ? ($campaniasMap[$campaniaId] ?? $campaniaId) : 'Sin campaña';

                $asegurar($key, $nombre, true);
                $grupos[$key]['leads_ctwa']++;
            } elseif ($atr->canal === LeadAtribucion::CANAL_ORGANICO) {
                $asegurar('organico', self::ETIQUETAS_CANAL['organico'], false);
                $grupos['organico']['leads_organico']++;
            }
        }

        foreach ($pedidos as $pedido) {
            if (!empty($pedido->meta_campania_id)) {
                $key = (string) $pedido->meta_campania_id;
                $nombre = $campaniasMap[$key] ?? $key;
                $asegurar($key, $nombre, true);
            } elseif ($pedido->canal_marketing === LeadAtribucion::CANAL_ORGANICO) {
                $key = 'organico';
                $asegurar($key, self::ETIQUETAS_CANAL['organico'], false);
            } elseif ($pedido->canal_marketing === LeadAtribucion::CANAL_CTWA) {
                $key = 'sin_campania';
                $asegurar($key, 'Sin campaña', true);
            } else {
                $canal = (string) ($pedido->canal_marketing ?: 'otro');
                $key = "canal:{$canal}";
                $nombre = self::ETIQUETAS_CANAL[$canal] ?? ucfirst($canal);
                $asegurar($key, $nombre, false);
            }

            $grupos[$key]['pedidos']++;
            $grupos[$key]['facturado'] += (float) ($pedido->precio ?? 0);
            $grupos[$key]['cobrado'] += (float) ($pedido->total_cobrado ?? 0);
        }

        return $grupos;
    }

    /**
     * @param  Collection<int, object>  $insights
     * @param  Collection<int, LeadAtribucion>  $atribuciones
     * @param  Collection<int, object>  $pedidos
     * @param  Collection<int, LeadAtribucion>  $atribucionesPedidosMap
     * @param  Collection<string, MetaAnuncio>  $anuncios
     * @return array<string, array<string, mixed>>
     */
    private function agruparPorAnuncio(
        Collection $insights,
        Collection $atribuciones,
        Collection $pedidos,
        Collection $atribucionesPedidosMap,
        Collection $anuncios
    ): array {
        $grupos = [];

        $asegurar = function (string $id, string $nombre, bool $conGastoMeta = true) use (&$grupos): void {
            if (!isset($grupos[$id])) {
                $grupos[$id] = $this->filaVacia($id, $nombre, $conGastoMeta);
            }
        };

        foreach ($insights as $ins) {
            $adId = (string) $ins->meta_ad_id;
            $nombre = $anuncios->get($adId)?->nombre ?? $adId;
            $asegurar($adId, $nombre, true);
            $grupos[$adId]['gasto'] += (float) $ins->gasto;
            $grupos[$adId]['conversaciones_meta'] += (int) $ins->conversaciones;
        }

        foreach ($atribuciones as $atr) {
            if ($atr->canal === LeadAtribucion::CANAL_CTWA && !empty($atr->meta_ad_id)) {
                $adId = (string) $atr->meta_ad_id;
                $nombre = $anuncios->get($adId)?->nombre ?? $adId;
                $asegurar($adId, $nombre, true);
                $grupos[$adId]['leads_ctwa']++;
            } else {
                $asegurar('sin_anuncio', 'Sin anuncio', false);
                if ($atr->canal === LeadAtribucion::CANAL_CTWA) {
                    $grupos['sin_anuncio']['leads_ctwa']++;
                } else {
                    $grupos['sin_anuncio']['leads_organico']++;
                }
            }
        }

        foreach ($pedidos as $pedido) {
            $atr = $pedido->lead_atribucion_id ? $atribucionesPedidosMap->get($pedido->lead_atribucion_id) : null;
            if ($atr && !empty($atr->meta_ad_id)) {
                $key = (string) $atr->meta_ad_id;
                $nombre = $anuncios->get($key)?->nombre ?? $key;
                $asegurar($key, $nombre, true);
            } else {
                $key = 'sin_anuncio';
                $asegurar($key, 'Sin anuncio', false);
            }

            $grupos[$key]['pedidos']++;
            $grupos[$key]['facturado'] += (float) ($pedido->precio ?? 0);
            $grupos[$key]['cobrado'] += (float) ($pedido->total_cobrado ?? 0);
        }

        return $grupos;
    }

    /**
     * Agrupación por número de WhatsApp.
     * No existe relación 1:1 entre gasto de anuncios Meta y un número puntual de WhatsApp,
     * por lo que `gasto`, `conversaciones_meta`, `costo_por_pedido` y `roas` se devuelven en `null`.
     *
     * @param  Collection<int, LeadAtribucion>  $atribuciones
     * @param  Collection<int, object>  $pedidos
     * @param  Collection<int, LeadAtribucion>  $atribucionesPedidosMap
     * @param  Collection<int, WhatsappNumero>  $numeros
     * @return array<string, array<string, mixed>>
     */
    private function agruparPorNumero(
        Collection $atribuciones,
        Collection $pedidos,
        Collection $atribucionesPedidosMap,
        Collection $numeros
    ): array {
        $grupos = [];

        $asegurar = function (int|string $id, string $nombre) use (&$grupos): void {
            $key = (string) $id;
            if (!isset($grupos[$key])) {
                $grupos[$key] = $this->filaVacia($id, $nombre, false);
            }
        };

        $resolverNumero = function (?int $numeroId) use ($numeros): array {
            if ($numeroId !== null && $numeros->has($numeroId)) {
                $num = $numeros->get($numeroId);

                return [$num->id, $num->nombre ?: $num->numero];
            }

            return ['sin_numero', 'Sin número WhatsApp'];
        };

        foreach ($atribuciones as $atr) {
            [$id, $nombre] = $resolverNumero($atr->whatsapp_numero_id);
            $asegurar($id, $nombre);
            $key = (string) $id;

            if ($atr->canal === LeadAtribucion::CANAL_CTWA) {
                $grupos[$key]['leads_ctwa']++;
            } else {
                $grupos[$key]['leads_organico']++;
            }
        }

        foreach ($pedidos as $pedido) {
            $atr = $pedido->lead_atribucion_id ? $atribucionesPedidosMap->get($pedido->lead_atribucion_id) : null;
            [$id, $nombre] = $resolverNumero($atr?->whatsapp_numero_id);
            $asegurar($id, $nombre);
            $key = (string) $id;

            $grupos[$key]['pedidos']++;
            $grupos[$key]['facturado'] += (float) ($pedido->precio ?? 0);
            $grupos[$key]['cobrado'] += (float) ($pedido->total_cobrado ?? 0);
        }

        return $grupos;
    }

    /**
     * Agrupación por vendedor.
     * Los leads se asignan al vendedor configurado en el número de WhatsApp que recibió el mensaje;
     * los pedidos al vendedor dueño del pedido (`pedidos.user_id`).
     * No existe relación 1:1 entre gasto de anuncios Meta y un vendedor, por lo que
     * `gasto`, `conversaciones_meta`, `costo_por_pedido` y `roas` se devuelven en `null`.
     *
     * @param  Collection<int, LeadAtribucion>  $atribuciones
     * @param  Collection<int, object>  $pedidos
     * @param  Collection<int, WhatsappNumero>  $numeros
     * @param  array<int, string>  $usuariosMap
     * @return array<string, array<string, mixed>>
     */
    private function agruparPorVendedor(
        Collection $atribuciones,
        Collection $pedidos,
        Collection $numeros,
        array $usuariosMap
    ): array {
        $grupos = [];

        $asegurar = function (int|string $id, string $nombre) use (&$grupos): void {
            $key = (string) $id;
            if (!isset($grupos[$key])) {
                $grupos[$key] = $this->filaVacia($id, $nombre, false);
            }
        };

        $resolverVendedor = function (?int $vendedorId) use ($usuariosMap): array {
            if ($vendedorId !== null && isset($usuariosMap[$vendedorId])) {
                return [$vendedorId, $usuariosMap[$vendedorId]];
            }

            return ['sin_vendedor', 'Sin vendedor'];
        };

        foreach ($atribuciones as $atr) {
            $vendedorId = $atr->whatsapp_numero_id ? $numeros->get($atr->whatsapp_numero_id)?->vendedor_id : null;
            [$id, $nombre] = $resolverVendedor($vendedorId);
            $asegurar($id, $nombre);
            $key = (string) $id;

            if ($atr->canal === LeadAtribucion::CANAL_CTWA) {
                $grupos[$key]['leads_ctwa']++;
            } else {
                $grupos[$key]['leads_organico']++;
            }
        }

        foreach ($pedidos as $pedido) {
            [$id, $nombre] = $resolverVendedor($pedido->user_id ? (int) $pedido->user_id : null);
            $asegurar($id, $nombre);
            $key = (string) $id;

            $grupos[$key]['pedidos']++;
            $grupos[$key]['facturado'] += (float) ($pedido->precio ?? 0);
            $grupos[$key]['cobrado'] += (float) ($pedido->total_cobrado ?? 0);
        }

        return $grupos;
    }

    /**
     * @return array<string, mixed>
     */
    private function filaVacia(int|string $id, string $nombre, bool $conGastoMeta): array
    {
        return [
            'id' => $id,
            'nombre' => $nombre,
            'gasto' => $conGastoMeta ? 0.0 : null,
            'conversaciones_meta' => $conGastoMeta ? 0 : null,
            'leads_ctwa' => 0,
            'leads_organico' => 0,
            'pedidos' => 0,
            'facturado' => 0.0,
            'cobrado' => 0.0,
        ];
    }

    /**
     * @param  array<string, mixed>  $fila
     * @return array<string, mixed>
     */
    private function finalizarFila(array $fila): array
    {
        $gasto = $fila['gasto'] !== null ? round((float) $fila['gasto'], 2) : null;
        $facturado = round((float) $fila['facturado'], 2);
        $cobrado = round((float) $fila['cobrado'], 2);
        $pedidos = (int) $fila['pedidos'];
        $leadsCtwa = (int) $fila['leads_ctwa'];

        return [
            'id' => $fila['id'],
            'nombre' => $fila['nombre'],
            'gasto' => $gasto,
            'conversaciones_meta' => $fila['conversaciones_meta'],
            'leads_ctwa' => $leadsCtwa,
            'leads_organico' => (int) $fila['leads_organico'],
            'pedidos' => $pedidos,
            'facturado' => $facturado,
            'cobrado' => $cobrado,
            'costo_por_pedido' => ($gasto !== null && $pedidos > 0) ? round($gasto / $pedidos, 2) : null,
            'roas' => ($gasto !== null && $gasto > 0) ? round($facturado / $gasto, 2) : null,
            'tasa_conversion' => $leadsCtwa > 0 ? round($pedidos / $leadsCtwa, 4) : null,
        ];
    }
}
