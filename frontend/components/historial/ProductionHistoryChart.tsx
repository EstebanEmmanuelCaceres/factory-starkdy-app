'use client'

import { useMemo, useState } from 'react'
import { BarChart3, Calendar, Filter, Layers, X } from 'lucide-react'
import type { ResponsableEtapa } from '@/lib/responsable_etapas'
import {
  OTHERS_COLOR,
  formatFullDate,
  formatShortDate,
  getIsoWeekStartKey,
  getTaskCompletionDateKey,
  getTaskTypeName,
} from './helpers'

interface ProductionHistoryChartProps {
  tasks: ResponsableEtapa[]
  colorMap: Map<string, string>
  selectedTaskType: string
  onSelectTaskType: (taskType: string) => void
  loading?: boolean
}

type Granularity = 'day' | 'week'

const MAX_STACK_SERIES = 8
const OTHERS_KEY = 'Otros'

interface BucketItem {
  key: string
  label: string
  fullLabel: string
  total: number
  counts: Record<string, number>
}

export default function ProductionHistoryChart({
  tasks,
  colorMap,
  selectedTaskType,
  onSelectTaskType,
  loading = false,
}: ProductionHistoryChartProps) {
  const [granularity, setGranularity] = useState<Granularity>('day')
  const [hoveredBucketIdx, setHoveredBucketIdx] = useState<number | null>(null)
  const [hiddenTypes, setHiddenTypes] = useState<string[]>([])

  // Desglose total por tipo de tarea (ordenado de mayor a menor)
  const typeBreakdown = useMemo(() => {
    const map = new Map<string, number>()
    for (const task of tasks) {
      const typeName = getTaskTypeName(task)
      map.set(typeName, (map.get(typeName) || 0) + 1)
    }

    const total = tasks.length
    return Array.from(map.entries())
      .map(([name, count]) => ({
        name,
        count,
        pct: total > 0 ? Math.round((count / total) * 1000) / 10 : 0,
        color: colorMap.get(name) || OTHERS_COLOR,
      }))
      .sort((a, b) => b.count - a.count || a.name.localeCompare(b.name, 'es'))
  }, [tasks, colorMap])

  // Series para las barras apiladas (top 8 tipos + "Otros" si hay más)
  const { stackSeries, otherTypeNames } = useMemo(() => {
    const top = typeBreakdown.slice(0, MAX_STACK_SERIES).map((item) => item.name)
    const rest = typeBreakdown.slice(MAX_STACK_SERIES).map((item) => item.name)
    const series = rest.length > 0 ? [...top, OTHERS_KEY] : top
    return { stackSeries: series, otherTypeNames: new Set(rest) }
  }, [typeBreakdown])

  const visibleSeries = useMemo(
    () => stackSeries.filter((s) => !hiddenTypes.includes(s)),
    [stackSeries, hiddenTypes]
  )

  const getSeriesColor = (seriesName: string) => {
    if (seriesName === OTHERS_KEY) return OTHERS_COLOR
    return colorMap.get(seriesName) || OTHERS_COLOR
  }

  // Agrupación por día o semana
  const buckets: BucketItem[] = useMemo(() => {
    const bucketMap = new Map<string, Record<string, number>>()

    for (const task of tasks) {
      const dateKey = getTaskCompletionDateKey(task)
      if (!dateKey) continue

      const bucketKey = granularity === 'week' ? getIsoWeekStartKey(dateKey) : dateKey
      const rawType = getTaskTypeName(task)
      const seriesKey = otherTypeNames.has(rawType) ? OTHERS_KEY : rawType

      if (!bucketMap.has(bucketKey)) {
        bucketMap.set(bucketKey, {})
      }
      const counts = bucketMap.get(bucketKey)!
      counts[seriesKey] = (counts[seriesKey] || 0) + 1
    }

    const sortedKeys = Array.from(bucketMap.keys()).sort()

    return sortedKeys.map((key) => {
      const counts = bucketMap.get(key) || {}
      let total = 0
      for (const s of visibleSeries) {
        total += counts[s] || 0
      }

      const shortDate = formatShortDate(key)
      const fullDate = formatFullDate(key)
      return {
        key,
        label: granularity === 'week' ? `Sem ${shortDate}` : shortDate,
        fullLabel: granularity === 'week' ? `Semana del ${fullDate}` : fullDate,
        total,
        counts,
      }
    })
  }, [tasks, granularity, otherTypeNames, visibleSeries])

  // Escala entera limpia para el eje Y
  const { maxY, yTicks } = useMemo(() => {
    const rawMax = buckets.reduce((max, b) => Math.max(max, b.total), 0)
    if (rawMax <= 0) {
      return { maxY: 4, yTicks: [0, 1, 2, 3, 4] }
    }
    const targetTicks = 4
    const roughStep = Math.ceil(rawMax / targetTicks)
    const niceStep =
      roughStep <= 1
        ? 1
        : roughStep <= 2
          ? 2
          : roughStep <= 5
            ? 5
            : Math.ceil(roughStep / 5) * 5
    const top = Math.max(niceStep * targetTicks, Math.ceil(rawMax / niceStep) * niceStep)
    const ticks: number[] = []
    for (let v = 0; v <= top; v += niceStep) {
      ticks.push(v)
    }
    return { maxY: top, yTicks: ticks }
  }, [buckets])

  const toggleSeriesVisibility = (seriesName: string) => {
    setHiddenTypes((prev) =>
      prev.includes(seriesName) ? prev.filter((item) => item !== seriesName) : [...prev, seriesName]
    )
  }

  // Dimensiones SVG
  const width = 820
  const height = 310
  const padding = { top: 26, right: 20, bottom: 44, left: 46 }
  const chartWidth = width - padding.left - padding.right
  const chartHeight = height - padding.top - padding.bottom

  const numBuckets = buckets.length
  const slotWidth = numBuckets > 0 ? chartWidth / numBuckets : chartWidth
  const barWidth = Math.max(8, Math.min(44, slotWidth * 0.64))

  const getY = (val: number) => {
    if (maxY <= 0) return padding.top + chartHeight
    return padding.top + chartHeight - (val / maxY) * chartHeight
  }

  const xLabelStep = numBuckets > 24 ? 4 : numBuckets > 14 ? 2 : 1
  const hoveredBucket = hoveredBucketIdx !== null ? buckets[hoveredBucketIdx] : null

  return (
    <section className="bg-slate-900 border border-slate-800 rounded-2xl shadow-xl overflow-hidden">
      {/* Cabecera del Gráfico */}
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 px-6 py-5 border-b border-slate-800/80">
        <div className="flex items-start gap-3">
          <div className="flex items-center justify-center w-10 h-10 rounded-xl bg-blue-500/10 border border-blue-500/20 text-blue-400 shrink-0">
            <BarChart3 className="w-5 h-5" />
          </div>
          <div>
            <div className="flex flex-wrap items-center gap-2">
              <h2 className="text-lg font-bold text-white tracking-tight">
                Tareas Terminadas por Tipo
              </h2>
              <span className="text-xs bg-slate-800 text-blue-300 border border-slate-700 px-2.5 py-0.5 rounded-full font-mono font-bold">
                {tasks.length} {tasks.length === 1 ? 'tarea' : 'tareas'}
              </span>
              <span className="text-xs bg-slate-800/80 text-emerald-300 border border-slate-700/80 px-2.5 py-0.5 rounded-full font-semibold">
                {typeBreakdown.length} {typeBreakdown.length === 1 ? 'tipo' : 'tipos'}
              </span>
              {selectedTaskType && (
                <button
                  type="button"
                  onClick={() => onSelectTaskType('')}
                  className="inline-flex items-center gap-1 text-xs bg-blue-500/15 hover:bg-blue-500/25 text-blue-300 border border-blue-500/30 px-2.5 py-0.5 rounded-full font-semibold transition cursor-pointer"
                  title="Quitar filtro de tipo de tarea"
                >
                  <Filter className="w-3 h-3" />
                  <span>{selectedTaskType}</span>
                  <X className="w-3 h-3" />
                </button>
              )}
            </div>
            <p className="text-xs text-slate-400 mt-0.5">
              Evolución de producción completada apilada por etapa y distribución porcentual según los filtros activos.
            </p>
          </div>
        </div>

        {/* Selector de granularidad */}
        <div className="flex items-center bg-slate-950 border border-slate-800 rounded-xl p-1 gap-1 self-start md:self-auto">
          <button
            type="button"
            onClick={() => setGranularity('day')}
            className={`px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center gap-1.5 cursor-pointer ${
              granularity === 'day'
                ? 'bg-blue-600 text-white shadow'
                : 'text-slate-400 hover:text-white hover:bg-slate-800/60'
            }`}
          >
            <Calendar className="w-3.5 h-3.5" />
            <span>Por Día</span>
          </button>
          <button
            type="button"
            onClick={() => setGranularity('week')}
            className={`px-3 py-1.5 rounded-lg text-xs font-bold transition flex items-center gap-1.5 cursor-pointer ${
              granularity === 'week'
                ? 'bg-blue-600 text-white shadow'
                : 'text-slate-400 hover:text-white hover:bg-slate-800/60'
            }`}
          >
            <Layers className="w-3.5 h-3.5" />
            <span>Por Semana</span>
          </button>
        </div>
      </div>

      {/* Cuerpo: Gráfico de barras apiladas + Desglose por tipo */}
      <div className="relative p-6">
        {loading && (
          <div className="absolute inset-0 bg-slate-900/75 backdrop-blur-sm z-20 flex flex-col items-center justify-center gap-2">
            <div className="animate-spin rounded-full h-8 w-8 border-2 border-blue-500 border-t-transparent" />
            <span className="text-xs text-slate-400 font-medium">Actualizando gráfico...</span>
          </div>
        )}

        {tasks.length === 0 ? (
          <div className="py-16 text-center text-slate-500 text-sm">
            No hay tareas terminadas para graficar con los filtros actuales.
          </div>
        ) : (
          <div className="grid grid-cols-1 xl:grid-cols-12 gap-6 items-start">
            {/* Columna izquierda: Barras apiladas por fecha */}
            <div className="xl:col-span-8 space-y-3">
              <div className="w-full overflow-x-auto bg-slate-950/60 border border-slate-800/80 rounded-xl p-3">
                <div className="min-w-[540px]">
                  <svg
                    viewBox={`0 0 ${width} ${height}`}
                    className="w-full h-auto select-none"
                    onMouseLeave={() => setHoveredBucketIdx(null)}
                    role="img"
                    aria-label="Gráfico de barras apiladas de tareas terminadas por fecha y tipo"
                  >
                    {/* Grilla horizontal y eje Y */}
                    {yTicks.map((tick) => {
                      const yPos = getY(tick)
                      return (
                        <g key={`y-${tick}`}>
                          <line
                            x1={padding.left}
                            y1={yPos}
                            x2={width - padding.right}
                            y2={yPos}
                            stroke="#334155"
                            strokeDasharray={tick === 0 ? 'none' : '4 4'}
                            strokeWidth="1"
                            strokeOpacity={tick === 0 ? '0.9' : '0.5'}
                          />
                          <text
                            x={padding.left - 10}
                            y={yPos + 4}
                            textAnchor="end"
                            fontSize="11"
                            fill="#94a3b8"
                            fontFamily="monospace"
                            fontWeight="600"
                          >
                            {tick}
                          </text>
                        </g>
                      )
                    })}

                    {/* Barras apiladas */}
                    {buckets.map((bucket, bIdx) => {
                      const centerX = padding.left + bIdx * slotWidth + slotWidth / 2
                      const barX = centerX - barWidth / 2
                      const isHovered = hoveredBucketIdx === bIdx

                      let cumulative = 0
                      const segments = visibleSeries
                        .map((seriesName) => {
                          const val = bucket.counts[seriesName] || 0
                          if (val <= 0) return null
                          const yBottom = getY(cumulative)
                          cumulative += val
                          const yTop = getY(cumulative)
                          return {
                            seriesName,
                            val,
                            yTop,
                            segHeight: Math.max(1, yBottom - yTop),
                            color: getSeriesColor(seriesName),
                          }
                        })
                        .filter((seg): seg is NonNullable<typeof seg> => seg !== null)

                      const showXLabel = bIdx % xLabelStep === 0 || bIdx === numBuckets - 1

                      return (
                        <g key={bucket.key}>
                          {/* Resaltado de columna al hacer hover */}
                          {isHovered && (
                            <rect
                              x={padding.left + bIdx * slotWidth}
                              y={padding.top}
                              width={slotWidth}
                              height={chartHeight}
                              fill="#3b82f6"
                              fillOpacity="0.08"
                              rx="4"
                            />
                          )}

                          {/* Segmentos apilados */}
                          {segments.map((seg, sIdx) => {
                            const isTop = sIdx === segments.length - 1
                            return (
                              <rect
                                key={`${bucket.key}-${seg.seriesName}`}
                                x={barX}
                                y={seg.yTop}
                                width={barWidth}
                                height={seg.segHeight}
                                fill={seg.color}
                                fillOpacity={hoveredBucketIdx === null || isHovered ? 0.92 : 0.45}
                                rx={isTop ? 3 : 0}
                                className="transition-opacity duration-150"
                              />
                            )
                          })}

                          {/* Total sobre la barra */}
                          {bucket.total > 0 && (numBuckets <= 20 || isHovered) && (
                            <text
                              x={centerX}
                              y={Math.max(padding.top - 6, getY(bucket.total) - 6)}
                              textAnchor="middle"
                              fontSize="11"
                              fill={isHovered ? '#ffffff' : '#cbd5e1'}
                              fontFamily="monospace"
                              fontWeight="700"
                            >
                              {bucket.total}
                            </text>
                          )}

                          {/* Etiqueta Eje X */}
                          {showXLabel && (
                            <text
                              x={centerX}
                              y={padding.top + chartHeight + 22}
                              textAnchor="middle"
                              fontSize="10.5"
                              fill={isHovered ? '#ffffff' : '#94a3b8'}
                              fontFamily="monospace"
                              fontWeight={isHovered ? '700' : '500'}
                            >
                              {bucket.label}
                            </text>
                          )}

                          {/* Zona interactiva invisible */}
                          <rect
                            x={padding.left + bIdx * slotWidth}
                            y={padding.top}
                            width={slotWidth}
                            height={chartHeight + 28}
                            fill="transparent"
                            className="cursor-pointer"
                            onMouseEnter={() => setHoveredBucketIdx(bIdx)}
                          />
                        </g>
                      )
                    })}
                  </svg>
                </div>
              </div>

              {/* Detalle interactivo del período bajo el cursor */}
              <div className="min-h-[46px] px-4 py-2.5 bg-slate-950/90 border border-slate-800 rounded-xl flex flex-wrap items-center justify-between gap-3 text-xs">
                {hoveredBucket ? (
                  <>
                    <div className="flex items-center gap-2">
                      <Calendar className="w-3.5 h-3.5 text-blue-400" />
                      <span className="font-bold text-white">{hoveredBucket.fullLabel}</span>
                      <span className="bg-blue-500/15 text-blue-300 border border-blue-500/30 px-2 py-0.5 rounded-md font-mono font-bold">
                        Total: {hoveredBucket.total}
                      </span>
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                      {visibleSeries
                        .filter((s) => (hoveredBucket.counts[s] || 0) > 0)
                        .map((s) => (
                          <span key={s} className="inline-flex items-center gap-1.5">
                            <span
                              className="w-2.5 h-2.5 rounded-full shrink-0"
                              style={{ backgroundColor: getSeriesColor(s) }}
                            />
                            <span className="text-slate-300">{s}:</span>
                            <span className="font-mono font-bold text-white">
                              {hoveredBucket.counts[s]}
                            </span>
                          </span>
                        ))}
                    </div>
                  </>
                ) : (
                  <span className="text-slate-400">
                    Pasá el cursor sobre una barra para ver el detalle exacto de tareas terminadas por tipo.
                  </span>
                )}
              </div>

              {/* Leyenda interactiva */}
              <div className="flex flex-wrap items-center gap-2 pt-1">
                <span className="text-[11px] font-bold uppercase tracking-wider text-slate-400 mr-1">
                  Series:
                </span>
                {stackSeries.map((seriesName) => {
                  const isHidden = hiddenTypes.includes(seriesName)
                  const color = getSeriesColor(seriesName)
                  return (
                    <button
                      key={seriesName}
                      type="button"
                      onClick={() => toggleSeriesVisibility(seriesName)}
                      className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg border text-xs font-semibold transition cursor-pointer ${
                        isHidden
                          ? 'bg-slate-950/40 border-slate-800 text-slate-500 opacity-50 line-through'
                          : 'bg-slate-950 border-slate-800 hover:border-slate-700 text-slate-200'
                      }`}
                      title={isHidden ? `Mostrar ${seriesName}` : `Ocultar ${seriesName}`}
                    >
                      <span
                        className="w-2.5 h-2.5 rounded-full shrink-0"
                        style={{ backgroundColor: isHidden ? '#64748b' : color }}
                      />
                      <span>{seriesName}</span>
                    </button>
                  )
                })}
                {hiddenTypes.length > 0 && (
                  <button
                    type="button"
                    onClick={() => setHiddenTypes([])}
                    className="text-xs text-blue-400 hover:text-blue-300 font-semibold px-2 py-1 cursor-pointer"
                  >
                    Mostrar todas
                  </button>
                )}
              </div>
            </div>

            {/* Columna derecha: Desglose por Tipo de Tarea */}
            <div className="xl:col-span-4 bg-slate-950/60 border border-slate-800/80 rounded-xl p-4 space-y-3">
              <div className="flex items-center justify-between">
                <h3 className="text-xs font-bold uppercase tracking-wider text-slate-300">
                  Desglose por Tipo de Tarea
                </h3>
                <span className="text-[11px] text-slate-500">Clic para filtrar</span>
              </div>

              <div className="space-y-2.5 max-h-[340px] overflow-y-auto pr-1">
                {typeBreakdown.map((item) => {
                  const isSelected = selectedTaskType === item.name
                  return (
                    <button
                      key={item.name}
                      type="button"
                      onClick={() => onSelectTaskType(isSelected ? '' : item.name)}
                      className={`w-full text-left p-2.5 rounded-xl border transition cursor-pointer ${
                        isSelected
                          ? 'bg-blue-500/15 border-blue-500/50 shadow-sm'
                          : 'bg-slate-900/70 border-slate-800/80 hover:border-slate-700 hover:bg-slate-900'
                      }`}
                    >
                      <div className="flex items-center justify-between gap-2 text-xs mb-1.5">
                        <div className="flex items-center gap-2 min-w-0">
                          <span
                            className="w-2.5 h-2.5 rounded-full shrink-0"
                            style={{ backgroundColor: item.color }}
                          />
                          <span className="font-bold text-slate-100 truncate">{item.name}</span>
                        </div>
                        <div className="flex items-center gap-2 shrink-0 font-mono">
                          <span className="font-extrabold text-white">{item.count}</span>
                          <span className="text-[11px] text-slate-400 w-11 text-right">
                            {item.pct.toFixed(1)}%
                          </span>
                        </div>
                      </div>
                      <div className="w-full h-1.5 bg-slate-800 rounded-full overflow-hidden">
                        <div
                          className="h-full rounded-full transition-all duration-300"
                          style={{
                            width: `${Math.max(2, item.pct)}%`,
                            backgroundColor: item.color,
                          }}
                        />
                      </div>
                    </button>
                  )
                })}
              </div>
            </div>
          </div>
        )}
      </div>
    </section>
  )
}
