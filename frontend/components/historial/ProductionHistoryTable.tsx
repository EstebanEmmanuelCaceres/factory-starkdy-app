'use client'

import { useMemo, useState } from 'react'
import {
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  Clock,
  Download,
  Flame,
  Package,
  RefreshCw,
} from 'lucide-react'
import Pagination from '@/components/Pagination'
import type { ResponsableEtapa } from '@/lib/responsable_etapas'
import {
  OTHERS_COLOR,
  exportHistorialToCsv,
  formatDateTimeParts,
  formatDuration,
  getClientName,
  getInitials,
  getOperatorName,
  getOrderCode,
  getProductName,
  getTaskCategories,
  getTaskCompletionIso,
  getTaskCompletionTimestamp,
  getTaskDurationMinutes,
  getTaskTypeName,
} from './helpers'

export type SortField =
  | 'pedido'
  | 'cliente'
  | 'producto'
  | 'etapa'
  | 'operario'
  | 'duracion'
  | 'fecha_fin'

type SortDir = 'asc' | 'desc'

interface ProductionHistoryTableProps {
  tasks: ResponsableEtapa[]
  colorMap: Map<string, string>
  loading: boolean
  onSelectTaskType?: (taskType: string) => void
  onResetFilters?: () => void
  hasActiveFilters?: boolean
}

export default function ProductionHistoryTable({
  tasks,
  colorMap,
  loading,
  onSelectTaskType,
  onResetFilters,
  hasActiveFilters = false,
}: ProductionHistoryTableProps) {
  const [sortField, setSortField] = useState<SortField>('fecha_fin')
  const [sortDir, setSortDir] = useState<SortDir>('desc')
  const [currentPage, setCurrentPage] = useState(1)
  const [pageSize, setPageSize] = useState(25)

  const handleSort = (field: SortField) => {
    if (sortField === field) {
      setSortDir((prev) => (prev === 'asc' ? 'desc' : 'asc'))
    } else {
      setSortField(field)
      setSortDir(field === 'fecha_fin' || field === 'duracion' ? 'desc' : 'asc')
    }
    setCurrentPage(1)
  }

  const sortedTasks = useMemo(() => {
    const copy = [...tasks]
    const mult = sortDir === 'asc' ? 1 : -1

    copy.sort((a, b) => {
      let cmp = 0
      switch (sortField) {
        case 'pedido': {
          const idA = a.pedido?.id ?? a.pedido_id ?? 0
          const idB = b.pedido?.id ?? b.pedido_id ?? 0
          cmp = idA - idB
          break
        }
        case 'cliente':
          cmp = getClientName(a).localeCompare(getClientName(b), 'es')
          break
        case 'producto':
          cmp = getProductName(a).localeCompare(getProductName(b), 'es')
          break
        case 'etapa':
          cmp = getTaskTypeName(a).localeCompare(getTaskTypeName(b), 'es')
          break
        case 'operario':
          cmp = getOperatorName(a).localeCompare(getOperatorName(b), 'es')
          break
        case 'duracion': {
          const durA = getTaskDurationMinutes(a) ?? -1
          const durB = getTaskDurationMinutes(b) ?? -1
          cmp = durA - durB
          break
        }
        case 'fecha_fin':
        default:
          cmp = getTaskCompletionTimestamp(a) - getTaskCompletionTimestamp(b)
          break
      }
      if (cmp !== 0) return cmp * mult
      return (b.id - a.id) * mult
    })

    return copy
  }, [tasks, sortField, sortDir])

  // Asegurar página válida cuando cambia la cantidad de registros filtrados
  const totalPages = Math.max(1, Math.ceil(sortedTasks.length / pageSize))
  const safePage = Math.min(currentPage, totalPages)

  const paginatedTasks = useMemo(() => {
    const start = (safePage - 1) * pageSize
    return sortedTasks.slice(start, start + pageSize)
  }, [sortedTasks, safePage, pageSize])

  const renderSortIcon = (field: SortField) => {
    if (sortField !== field) {
      return <ArrowUpDown className="w-3.5 h-3.5 text-slate-500" />
    }
    return sortDir === 'asc' ? (
      <ArrowUp className="w-3.5 h-3.5 text-blue-400" />
    ) : (
      <ArrowDown className="w-3.5 h-3.5 text-blue-400" />
    )
  }

  return (
    <section className="bg-slate-900 border border-slate-800 rounded-2xl overflow-hidden shadow-xl">
      {/* Barra superior de la tabla */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 px-6 py-4 border-b border-slate-800 bg-slate-950/40">
        <div className="flex items-center gap-2.5">
          <h2 className="text-base font-bold text-white">Detalle de Tareas Completadas</h2>
          <span className="text-xs font-mono font-bold bg-slate-800 text-slate-300 border border-slate-700 px-2.5 py-0.5 rounded-full">
            {sortedTasks.length} {sortedTasks.length === 1 ? 'registro' : 'registros'}
          </span>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <div className="flex items-center gap-2 text-xs text-slate-400">
            <span>Mostrar:</span>
            <select
              value={pageSize}
              onChange={(e) => {
                setPageSize(Number(e.target.value))
                setCurrentPage(1)
              }}
              className="bg-slate-950 border border-slate-800 rounded-lg px-2 py-1 text-xs font-semibold text-white focus:outline-none focus:border-blue-500 cursor-pointer"
            >
              <option value={15}>15</option>
              <option value={25}>25</option>
              <option value={50}>50</option>
              <option value={100}>100</option>
            </select>
          </div>

          <button
            type="button"
            disabled={sortedTasks.length === 0}
            onClick={() => exportHistorialToCsv(sortedTasks)}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-800 hover:bg-slate-700 disabled:opacity-40 disabled:cursor-not-allowed text-slate-200 border border-slate-700 text-xs font-semibold transition cursor-pointer"
            title="Exportar la tabla filtrada a CSV"
          >
            <Download className="w-3.5 h-3.5" />
            <span>Exportar CSV</span>
          </button>
        </div>
      </div>

      {/* Contenido */}
      {loading ? (
        <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
          <div className="animate-spin rounded-full h-10 w-10 border-4 border-blue-500 border-t-transparent" />
          <span className="text-sm font-semibold">Cargando historial de producción...</span>
        </div>
      ) : sortedTasks.length === 0 ? (
        <div className="py-16 px-6 flex flex-col items-center justify-center text-center gap-3">
          <div className="w-12 h-12 rounded-2xl bg-slate-800/80 border border-slate-700 flex items-center justify-center text-slate-500">
            <Package className="w-6 h-6" />
          </div>
          <p className="text-slate-400 text-sm max-w-md">
            No se encontraron tareas completadas que coincidan con los filtros seleccionados.
          </p>
          {hasActiveFilters && onResetFilters && (
            <button
              type="button"
              onClick={onResetFilters}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-bold transition cursor-pointer"
            >
              <RefreshCw className="w-3.5 h-3.5" />
              <span>Limpiar filtros</span>
            </button>
          )}
        </div>
      ) : (
        <>
          <div className="overflow-x-auto">
            <table className="w-full text-left border-collapse">
              <thead>
                <tr className="border-b border-slate-800 bg-slate-950/60 text-slate-400 font-bold text-xs uppercase tracking-wider">
                  <th className="px-5 py-3.5">
                    <button
                      type="button"
                      onClick={() => handleSort('pedido')}
                      className="inline-flex items-center gap-1.5 hover:text-white transition cursor-pointer"
                    >
                      <span>Pedido</span>
                      {renderSortIcon('pedido')}
                    </button>
                  </th>
                  <th className="px-5 py-3.5">
                    <button
                      type="button"
                      onClick={() => handleSort('cliente')}
                      className="inline-flex items-center gap-1.5 hover:text-white transition cursor-pointer"
                    >
                      <span>Cliente / Empresa</span>
                      {renderSortIcon('cliente')}
                    </button>
                  </th>
                  <th className="px-5 py-3.5">
                    <button
                      type="button"
                      onClick={() => handleSort('producto')}
                      className="inline-flex items-center gap-1.5 hover:text-white transition cursor-pointer"
                    >
                      <span>Producto</span>
                      {renderSortIcon('producto')}
                    </button>
                  </th>
                  <th className="px-5 py-3.5">
                    <button
                      type="button"
                      onClick={() => handleSort('etapa')}
                      className="inline-flex items-center gap-1.5 hover:text-white transition cursor-pointer"
                    >
                      <span>Tipo de Tarea / Etapa</span>
                      {renderSortIcon('etapa')}
                    </button>
                  </th>
                  <th className="px-5 py-3.5">
                    <button
                      type="button"
                      onClick={() => handleSort('operario')}
                      className="inline-flex items-center gap-1.5 hover:text-white transition cursor-pointer"
                    >
                      <span>Operario</span>
                      {renderSortIcon('operario')}
                    </button>
                  </th>
                  <th className="px-5 py-3.5">
                    <button
                      type="button"
                      onClick={() => handleSort('duracion')}
                      className="inline-flex items-center gap-1.5 hover:text-white transition cursor-pointer"
                    >
                      <span>Duración</span>
                      {renderSortIcon('duracion')}
                    </button>
                  </th>
                  <th className="px-5 py-3.5">
                    <button
                      type="button"
                      onClick={() => handleSort('fecha_fin')}
                      className="inline-flex items-center gap-1.5 hover:text-white transition cursor-pointer"
                    >
                      <span>Finalización</span>
                      {renderSortIcon('fecha_fin')}
                    </button>
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-800/80 text-sm text-slate-200">
                {paginatedTasks.map((reg) => {
                  const taskType = getTaskTypeName(reg)
                  const typeColor = colorMap.get(taskType) || OTHERS_COLOR
                  const categories = getTaskCategories(reg)
                  const durationMin = getTaskDurationMinutes(reg)
                  const { date, time } = formatDateTimeParts(getTaskCompletionIso(reg))
                  const operatorName = getOperatorName(reg)
                  const isHighPriority = reg.pedido?.prioridad === 'alta'
                  const isReposicion = reg.pedido?.tipo === 'reposicion'

                  return (
                    <tr key={reg.id} className="hover:bg-slate-800/40 transition-colors">
                      {/* Pedido */}
                      <td className="px-5 py-3.5 whitespace-nowrap">
                        <div className="flex flex-col gap-1">
                          <span className="font-mono font-bold text-blue-400">
                            {getOrderCode(reg)}
                          </span>
                          {(isHighPriority || isReposicion) && (
                            <div className="flex items-center gap-1">
                              {isHighPriority && (
                                <span className="inline-flex items-center gap-0.5 text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-rose-500/15 text-rose-300 border border-rose-500/30">
                                  <Flame className="w-2.5 h-2.5" />
                                  Alta
                                </span>
                              )}
                              {isReposicion && (
                                <span className="inline-flex items-center text-[10px] font-bold uppercase px-1.5 py-0.5 rounded bg-amber-500/15 text-amber-300 border border-amber-500/30">
                                  Reposición
                                </span>
                              )}
                            </div>
                          )}
                        </div>
                      </td>

                      {/* Cliente / Empresa */}
                      <td className="px-5 py-3.5">
                        <div className="font-semibold text-white max-w-[220px] truncate" title={getClientName(reg)}>
                          {getClientName(reg)}
                        </div>
                        {reg.pedido?.cliente?.nombre_empresa &&
                          reg.pedido?.cliente?.nombre_cliente &&
                          reg.pedido.cliente.nombre_empresa !== reg.pedido.cliente.nombre_cliente && (
                            <div className="text-xs text-slate-400 truncate max-w-[220px]">
                              {reg.pedido.cliente.nombre_cliente}
                            </div>
                          )}
                      </td>

                      {/* Producto + Cantidad */}
                      <td className="px-5 py-3.5">
                        <div className="flex items-center gap-2 flex-wrap">
                          <span className="text-slate-200 font-medium max-w-[220px] truncate" title={getProductName(reg)}>
                            {getProductName(reg)}
                          </span>
                          {typeof reg.cantidad_producto === 'number' && reg.cantidad_producto > 0 && (
                            <span className="text-[11px] font-mono font-bold px-2 py-0.5 rounded-md bg-slate-800 text-emerald-300 border border-slate-700 whitespace-nowrap">
                              × {reg.cantidad_producto} u.
                            </span>
                          )}
                        </div>
                      </td>

                      {/* Tipo de Tarea / Etapa */}
                      <td className="px-5 py-3.5">
                        <div className="flex flex-col items-start gap-1">
                          <button
                            type="button"
                            onClick={() => onSelectTaskType?.(taskType)}
                            className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-bold border transition hover:brightness-110 cursor-pointer"
                            style={{
                              backgroundColor: `${typeColor}18`,
                              borderColor: `${typeColor}45`,
                              color: '#f8fafc',
                            }}
                            title={`Filtrar por "${taskType}"`}
                          >
                            <span
                              className="w-2 h-2 rounded-full shrink-0"
                              style={{ backgroundColor: typeColor }}
                            />
                            <span>{taskType}</span>
                          </button>
                          {categories.length > 0 && (
                            <div className="flex flex-wrap gap-1">
                              {categories.map((cat) => (
                                <span
                                  key={cat.id}
                                  className="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-slate-800/80 text-slate-400 border border-slate-700/70"
                                >
                                  {cat.nombre}
                                </span>
                              ))}
                            </div>
                          )}
                        </div>
                      </td>

                      {/* Operario */}
                      <td className="px-5 py-3.5 whitespace-nowrap">
                        <div className="flex items-center gap-2.5">
                          <div className="w-7 h-7 rounded-full bg-slate-800 border border-slate-700 flex items-center justify-center text-[11px] font-bold text-blue-300 shrink-0">
                            {getInitials(operatorName)}
                          </div>
                          <span className="font-medium text-slate-200">{operatorName}</span>
                        </div>
                      </td>

                      {/* Duración */}
                      <td className="px-5 py-3.5 whitespace-nowrap">
                        {durationMin !== null ? (
                          <span className="inline-flex items-center gap-1.5 text-xs font-mono font-semibold text-slate-200 bg-slate-950 border border-slate-800 px-2.5 py-1 rounded-lg">
                            <Clock className="w-3.5 h-3.5 text-amber-400" />
                            <span>{formatDuration(durationMin)}</span>
                          </span>
                        ) : (
                          <span className="text-xs text-slate-500">—</span>
                        )}
                      </td>

                      {/* Finalización */}
                      <td className="px-5 py-3.5 whitespace-nowrap">
                        <div className="font-mono text-xs font-bold text-slate-200">{date}</div>
                        {time && <div className="font-mono text-[11px] text-slate-400">{time} hs</div>}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>

          <Pagination
            currentPage={safePage}
            totalItems={sortedTasks.length}
            pageSize={pageSize}
            onPageChange={setCurrentPage}
          />
        </>
      )}
    </section>
  )
}
