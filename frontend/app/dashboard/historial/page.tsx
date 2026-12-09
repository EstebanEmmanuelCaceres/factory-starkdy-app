'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'
import {
  CheckCircle2,
  Clock,
  ClipboardList,
  Filter,
  Layers,
  Package,
  RefreshCw,
  Search,
  User as UserIcon,
  X,
} from 'lucide-react'
import RoleGuard from '@/components/RoleGuard'
import ProductionHistoryChart from '@/components/historial/ProductionHistoryChart'
import ProductionHistoryTable from '@/components/historial/ProductionHistoryTable'
import {
  buildTaskTypeColorMap,
  formatDuration,
  getClientName,
  getOperatorName,
  getOrderCode,
  getProductName,
  getTaskCategories,
  getTaskDurationMinutes,
  getTaskTypeName,
} from '@/components/historial/helpers'
import { fetchOperarioHistorial } from '@/lib/operario_tasks'
import { fetchResponsablesEtapas, type ResponsableEtapa } from '@/lib/responsable_etapas'
import { fetchUsers, getStoredUser, type User } from '@/lib/auth'

type DatePreset = 'all' | 'today' | '7d' | '30d' | 'month'

function toDateInputValue(date: Date): string {
  const y = date.getFullYear()
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

export default function HistorialPage() {
  const [historial, setHistorial] = useState<ResponsableEtapa[]>([])
  const [operarios, setOperarios] = useState<User[]>([])
  const [currentUser, setCurrentUser] = useState<User | null>(null)

  // Filtros de servidor (requieren recarga)
  const [selectedUserId, setSelectedUserId] = useState<number | null>(null)
  const [fechaDesde, setFechaDesde] = useState('')
  const [fechaHasta, setFechaHasta] = useState('')
  const [activePreset, setActivePreset] = useState<DatePreset>('all')

  // Filtros instantáneos en cliente (sincronizan KPIs, gráfico y tabla)
  const [searchQuery, setSearchQuery] = useState('')
  const [selectedTaskType, setSelectedTaskType] = useState('')
  const [selectedCategory, setSelectedCategory] = useState('')

  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const loadData = useCallback(
    async (override?: {
      userId?: number | null
      desde?: string
      hasta?: string
    }) => {
      setLoading(true)
      setError('')
      try {
        const user = getStoredUser()
        setCurrentUser(user)

        const targetUserId = override && 'userId' in override ? override.userId ?? null : selectedUserId
        const targetDesde = override && 'desde' in override ? override.desde ?? '' : fechaDesde
        const targetHasta = override && 'hasta' in override ? override.hasta ?? '' : fechaHasta

        const usersPromise = operarios.length > 0 ? Promise.resolve(operarios) : fetchUsers()

        const filters: {
          user_id?: number
          estado: string
          fecha_desde?: string
          fecha_hasta?: string
        } = {
          estado: 'completado',
        }
        if (targetUserId) filters.user_id = targetUserId
        if (targetDesde) filters.fecha_desde = targetDesde
        if (targetHasta) filters.fecha_hasta = targetHasta

        let tasksPromise: Promise<ResponsableEtapa[]>
        if (user && ['admin', 'supervisor', 'encargado'].includes(user.role)) {
          tasksPromise = fetchResponsablesEtapas(filters)
        } else if (targetUserId && targetUserId !== user?.id) {
          tasksPromise = fetchResponsablesEtapas(filters)
        } else {
          tasksPromise = fetchOperarioHistorial({
            fecha_desde: targetDesde || undefined,
            fecha_hasta: targetHasta || undefined,
          })
        }

        const [usersData, tasksData] = await Promise.all([usersPromise, tasksPromise])
        setOperarios(usersData)
        setHistorial(tasksData.filter((t) => t.estado === 'completado'))
      } catch (err: unknown) {
        setError(err instanceof Error ? err.message : 'Error al cargar el historial de producción')
      } finally {
        setLoading(false)
      }
    },
    [selectedUserId, fechaDesde, fechaHasta, operarios]
  )

  useEffect(() => {
    loadData()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // Mapa de colores estable por tipo de tarea para todo el período cargado
  const taskTypeColorMap = useMemo(() => buildTaskTypeColorMap(historial), [historial])

  // Opciones dinámicas de Tipo de Tarea y Categoría
  const taskTypeOptions = useMemo(() => {
    const counts = new Map<string, number>()
    for (const t of historial) {
      const name = getTaskTypeName(t)
      counts.set(name, (counts.get(name) || 0) + 1)
    }
    return Array.from(counts.entries())
      .map(([name, count]) => ({ name, count }))
      .sort((a, b) => b.count - a.count || a.name.localeCompare(b.name, 'es'))
  }, [historial])

  const categoryOptions = useMemo(() => {
    const map = new Map<string, number>()
    for (const t of historial) {
      for (const cat of getTaskCategories(t)) {
        map.set(cat.nombre, (map.get(cat.nombre) || 0) + 1)
      }
    }
    return Array.from(map.entries())
      .map(([name, count]) => ({ name, count }))
      .sort((a, b) => b.count - a.count || a.name.localeCompare(b.name, 'es'))
  }, [historial])

  // Datos filtrados compartidos entre KPIs, gráfico y tabla
  const filteredTasks = useMemo(() => {
    const q = searchQuery.trim().toLowerCase()

    return historial.filter((task) => {
      if (selectedTaskType && getTaskTypeName(task) !== selectedTaskType) {
        return false
      }

      if (selectedCategory) {
        const cats = getTaskCategories(task)
        if (!cats.some((c) => c.nombre === selectedCategory)) {
          return false
        }
      }

      if (q) {
        const haystack = [
          getOrderCode(task),
          String(task.pedido?.id ?? task.pedido_id ?? ''),
          getClientName(task),
          task.pedido?.cliente?.nombre_cliente || '',
          getProductName(task),
          getTaskTypeName(task),
          getOperatorName(task),
          ...getTaskCategories(task).map((c) => c.nombre),
        ]
          .join(' ')
          .toLowerCase()

        if (!haystack.includes(q)) {
          return false
        }
      }

      return true
    })
  }, [historial, searchQuery, selectedTaskType, selectedCategory])

  // KPIs calculados sobre los datos filtrados
  const summary = useMemo(() => {
    const totalTasks = filteredTasks.length
    const distinctOrders = new Set<number>()
    const distinctOperators = new Set<string>()
    const typeCounts = new Map<string, number>()
    let totalUnits = 0
    let timedCount = 0
    let totalDurationMin = 0

    for (const task of filteredTasks) {
      const orderId = task.pedido?.id ?? task.pedido_id
      if (orderId) distinctOrders.add(orderId)

      const opName = getOperatorName(task)
      if (opName && opName !== 'Sin asignar') distinctOperators.add(opName)

      const typeName = getTaskTypeName(task)
      typeCounts.set(typeName, (typeCounts.get(typeName) || 0) + 1)

      if (typeof task.cantidad_producto === 'number' && task.cantidad_producto > 0) {
        totalUnits += task.cantidad_producto
      }

      const dur = getTaskDurationMinutes(task)
      if (dur !== null) {
        timedCount += 1
        totalDurationMin += dur
      }
    }

    let topTypeName = '—'
    let topTypeCount = 0
    typeCounts.forEach((count, name) => {
      if (count > topTypeCount) {
        topTypeName = name
        topTypeCount = count
      }
    })

    const avgDurationMin = timedCount > 0 ? Math.round(totalDurationMin / timedCount) : null

    return {
      totalTasks,
      totalUnits,
      distinctTypes: typeCounts.size,
      topTypeName,
      topTypeCount,
      distinctOrders: distinctOrders.size,
      distinctOperators: distinctOperators.size,
      avgDurationMin,
      timedCount,
    }
  }, [filteredTasks])

  const applyDatePreset = (preset: DatePreset) => {
    setActivePreset(preset)
    const now = new Date()
    const todayStr = toDateInputValue(now)

    let nextDesde = ''
    let nextHasta = ''

    if (preset === 'today') {
      nextDesde = todayStr
      nextHasta = todayStr
    } else if (preset === '7d') {
      const start = new Date(now)
      start.setDate(start.getDate() - 6)
      nextDesde = toDateInputValue(start)
      nextHasta = todayStr
    } else if (preset === '30d') {
      const start = new Date(now)
      start.setDate(start.getDate() - 29)
      nextDesde = toDateInputValue(start)
      nextHasta = todayStr
    } else if (preset === 'month') {
      const start = new Date(now.getFullYear(), now.getMonth(), 1)
      nextDesde = toDateInputValue(start)
      nextHasta = todayStr
    }

    setFechaDesde(nextDesde)
    setFechaHasta(nextHasta)
    loadData({ desde: nextDesde, hasta: nextHasta })
  }

  const handleUserSelectChange = (userIdStr: string) => {
    const newId = userIdStr ? parseInt(userIdStr, 10) : null
    setSelectedUserId(newId)
    loadData({ userId: newId })
  }

  const handleDesdeChange = (val: string) => {
    setActivePreset('all')
    setFechaDesde(val)
    loadData({ desde: val })
  }

  const handleHastaChange = (val: string) => {
    setActivePreset('all')
    setFechaHasta(val)
    loadData({ hasta: val })
  }

  const hasActiveFilters = Boolean(
    searchQuery.trim() ||
      selectedTaskType ||
      selectedCategory ||
      selectedUserId ||
      fechaDesde ||
      fechaHasta
  )

  const handleResetAllFilters = () => {
    const needsReload = Boolean(selectedUserId || fechaDesde || fechaHasta)
    setSearchQuery('')
    setSelectedTaskType('')
    setSelectedCategory('')
    setSelectedUserId(null)
    setFechaDesde('')
    setFechaHasta('')
    setActivePreset('all')
    if (needsReload) {
      loadData({ userId: null, desde: '', hasta: '' })
    }
  }

  return (
    <RoleGuard
      allowedRoles={[
        'admin',
        'supervisor',
        'encargado',
        'operario',
        'operator',
        'disenador',
        'disenadora',
      ]}
    >
      <main className="page-content p-6 max-w-7xl mx-auto text-white space-y-6">
        {error && (
          <div className="bg-rose-500/10 border border-rose-500/20 text-rose-200 px-5 py-4 rounded-xl flex items-center gap-3 text-sm font-semibold">
            <span>⚠️</span>
            <span>{error}</span>
          </div>
        )}

        {/* Encabezado Principal */}
        <header className="bg-slate-900 border border-slate-800 p-6 rounded-2xl shadow-xl flex flex-col lg:flex-row lg:items-center justify-between gap-5">
          <div className="flex items-start gap-3.5">
            <div className="flex items-center justify-center w-12 h-12 rounded-2xl bg-blue-500/10 border border-blue-500/20 text-blue-400 shrink-0">
              <ClipboardList className="w-6 h-6" />
            </div>
            <div>
              <h1 className="text-2xl sm:text-3xl font-extrabold text-white tracking-tight">
                Historial de Producción
              </h1>
              <p className="text-sm text-slate-400 mt-1">
                Seguimiento de tareas finalizadas, volumen completado por tipo de etapa y tiempos de ejecución.
              </p>
            </div>
          </div>

          {/* Atajos rápidos de período + Sincronizar */}
          <div className="flex flex-wrap items-center gap-2">
            <div className="flex items-center bg-slate-950 border border-slate-800 rounded-xl p-1 gap-1">
              {(
                [
                  { id: 'today', label: 'Hoy' },
                  { id: '7d', label: '7 días' },
                  { id: '30d', label: '30 días' },
                  { id: 'month', label: 'Este mes' },
                  { id: 'all', label: 'Todo' },
                ] as { id: DatePreset; label: string }[]
              ).map((preset) => (
                <button
                  key={preset.id}
                  type="button"
                  onClick={() => applyDatePreset(preset.id)}
                  className={`px-2.5 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer ${
                    activePreset === preset.id
                      ? 'bg-blue-600 text-white shadow'
                      : 'text-slate-400 hover:text-white hover:bg-slate-800/70'
                  }`}
                >
                  {preset.label}
                </button>
              ))}
            </div>

            <button
              type="button"
              onClick={() => loadData()}
              disabled={loading}
              className="inline-flex items-center gap-2 bg-slate-800 hover:bg-slate-700 disabled:opacity-50 text-white text-xs font-bold px-3.5 py-2.5 rounded-xl border border-slate-700 transition cursor-pointer"
              title="Actualizar datos desde el servidor"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} />
              <span>Actualizar</span>
            </button>
          </div>
        </header>

        {/* Tarjetas de Métricas Resumen (KPIs) */}
        <section className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <div className="bg-slate-900 border border-slate-800 rounded-2xl p-5 shadow-lg">
            <div className="flex items-center justify-between text-slate-400 text-xs font-bold uppercase tracking-wider">
              <span>Tareas Terminadas</span>
              <CheckCircle2 className="w-4 h-4 text-emerald-400" />
            </div>
            <div className="mt-2 flex items-baseline gap-2">
              <span className="text-3xl font-black text-white font-mono">
                {summary.totalTasks}
              </span>
              {summary.totalTasks !== historial.length && (
                <span className="text-xs text-slate-400 font-mono">
                  de {historial.length}
                </span>
              )}
            </div>
            <p className="text-xs text-slate-400 mt-1.5">
              {summary.totalUnits > 0
                ? `${summary.totalUnits.toLocaleString('es-AR')} unidades en pedidos asociados`
                : 'Etapas finalizadas en el filtro actual'}
            </p>
          </div>

          <div className="bg-slate-900 border border-slate-800 rounded-2xl p-5 shadow-lg">
            <div className="flex items-center justify-between text-slate-400 text-xs font-bold uppercase tracking-wider">
              <span>Tipos de Tarea</span>
              <Layers className="w-4 h-4 text-blue-400" />
            </div>
            <div className="mt-2 flex items-baseline gap-2">
              <span className="text-3xl font-black text-white font-mono">
                {summary.distinctTypes}
              </span>
              <span className="text-xs text-slate-400">etapas distintas</span>
            </div>
            <p className="text-xs text-slate-400 mt-1.5 truncate" title={summary.topTypeName}>
              {summary.topTypeCount > 0 ? (
                <>
                  Principal: <span className="text-slate-200 font-semibold">{summary.topTypeName}</span>{' '}
                  <span className="font-mono text-blue-300">({summary.topTypeCount})</span>
                </>
              ) : (
                'Sin tareas registradas'
              )}
            </p>
          </div>

          <div className="bg-slate-900 border border-slate-800 rounded-2xl p-5 shadow-lg">
            <div className="flex items-center justify-between text-slate-400 text-xs font-bold uppercase tracking-wider">
              <span>Pedidos y Equipo</span>
              <Package className="w-4 h-4 text-purple-400" />
            </div>
            <div className="mt-2 flex items-baseline gap-2">
              <span className="text-3xl font-black text-white font-mono">
                {summary.distinctOrders}
              </span>
              <span className="text-xs text-slate-400">
                {summary.distinctOrders === 1 ? 'pedido' : 'pedidos'}
              </span>
            </div>
            <p className="text-xs text-slate-400 mt-1.5">
              {summary.distinctOperators}{' '}
              {summary.distinctOperators === 1 ? 'operario activo' : 'operarios activos'}
            </p>
          </div>

          <div className="bg-slate-900 border border-slate-800 rounded-2xl p-5 shadow-lg">
            <div className="flex items-center justify-between text-slate-400 text-xs font-bold uppercase tracking-wider">
              <span>Duración Promedio</span>
              <Clock className="w-4 h-4 text-amber-400" />
            </div>
            <div className="mt-2 flex items-baseline gap-2">
              <span className="text-3xl font-black text-white font-mono">
                {formatDuration(summary.avgDurationMin)}
              </span>
            </div>
            <p className="text-xs text-slate-400 mt-1.5">
              {summary.timedCount > 0
                ? `Calculado sobre ${summary.timedCount} ${summary.timedCount === 1 ? 'tarea cronometrada' : 'tareas cronometradas'}`
                : 'Sin tiempos de inicio registrados'}
            </p>
          </div>
        </section>

        {/* Barra de Filtros Completa */}
        <section className="bg-slate-900 border border-slate-800 rounded-2xl p-4 shadow-lg space-y-3">
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-slate-400">
              <Filter className="w-3.5 h-3.5 text-blue-400" />
              <span>Filtros</span>
            </div>
            {hasActiveFilters && (
              <button
                type="button"
                onClick={handleResetAllFilters}
                className="inline-flex items-center gap-1 text-xs font-semibold text-rose-300 hover:text-rose-200 transition cursor-pointer"
              >
                <X className="w-3.5 h-3.5" />
                <span>Limpiar filtros</span>
              </button>
            )}
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3">
            {/* Buscador libre */}
            <div className="lg:col-span-4 relative">
              <label className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">
                Buscar
              </label>
              <div className="relative">
                <Search className="w-4 h-4 text-slate-500 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  type="text"
                  value={searchQuery}
                  onChange={(e) => setSearchQuery(e.target.value)}
                  placeholder="Pedido, cliente, producto, etapa u operario..."
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-xl pl-9 pr-8 py-2 text-xs text-white placeholder:text-slate-500 focus:outline-none transition"
                />
                {searchQuery && (
                  <button
                    type="button"
                    onClick={() => setSearchQuery('')}
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-500 hover:text-white cursor-pointer"
                    aria-label="Borrar búsqueda"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                )}
              </div>
            </div>

            {/* Tipo de tarea / Etapa */}
            <div className={categoryOptions.length > 0 ? 'lg:col-span-2' : 'lg:col-span-3'}>
              <label className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">
                Tipo de Tarea
              </label>
              <select
                value={selectedTaskType}
                onChange={(e) => setSelectedTaskType(e.target.value)}
                className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-xl px-3 py-2 text-xs font-semibold text-white focus:outline-none cursor-pointer"
              >
                <option value="">Todos los tipos ({taskTypeOptions.length})</option>
                {taskTypeOptions.map((opt) => (
                  <option key={opt.name} value={opt.name}>
                    {opt.name} ({opt.count})
                  </option>
                ))}
              </select>
            </div>

            {/* Categoría (solo si existen categorías cargadas en las etapas) */}
            {categoryOptions.length > 0 && (
              <div className="lg:col-span-2">
                <label className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">
                  Categoría
                </label>
                <select
                  value={selectedCategory}
                  onChange={(e) => setSelectedCategory(e.target.value)}
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-xl px-3 py-2 text-xs font-semibold text-white focus:outline-none cursor-pointer"
                >
                  <option value="">Todas ({categoryOptions.length})</option>
                  {categoryOptions.map((opt) => (
                    <option key={opt.name} value={opt.name}>
                      {opt.name} ({opt.count})
                    </option>
                  ))}
                </select>
              </div>
            )}

            {/* Operario */}
            <div className={categoryOptions.length > 0 ? 'lg:col-span-2' : 'lg:col-span-2'}>
              <label className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">
                Operario
              </label>
              <div className="relative">
                <UserIcon className="w-3.5 h-3.5 text-slate-500 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                <select
                  value={selectedUserId || ''}
                  onChange={(e) => handleUserSelectChange(e.target.value)}
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-xl pl-8 pr-2.5 py-2 text-xs font-semibold text-blue-300 focus:outline-none cursor-pointer"
                >
                  <option value="" className="bg-slate-900 text-white">
                    {currentUser &&
                    (currentUser.role === 'operario' || currentUser.role === 'operator')
                      ? `${currentUser.name} (Mi Perfil)`
                      : 'Todos los operarios'}
                  </option>
                  {operarios
                    .filter((op) => op.id !== currentUser?.id)
                    .map((op) => (
                      <option key={op.id} value={op.id} className="bg-slate-900 text-white">
                        {op.name}
                      </option>
                    ))}
                </select>
              </div>
            </div>

            {/* Rango de fechas */}
            <div className={categoryOptions.length > 0 ? 'lg:col-span-2' : 'lg:col-span-3'}>
              <label className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">
                Rango de Fechas
              </label>
              <div className="grid grid-cols-2 gap-1.5">
                <input
                  type="date"
                  value={fechaDesde}
                  onChange={(e) => handleDesdeChange(e.target.value)}
                  aria-label="Fecha desde"
                  title="Desde"
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-xl px-2 py-2 text-xs text-white focus:outline-none cursor-pointer"
                />
                <input
                  type="date"
                  value={fechaHasta}
                  onChange={(e) => handleHastaChange(e.target.value)}
                  aria-label="Fecha hasta"
                  title="Hasta"
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-xl px-2 py-2 text-xs text-white focus:outline-none cursor-pointer"
                />
              </div>
            </div>
          </div>
        </section>

        {/* Gráfico de Tareas Terminadas y Desglose por Tipo */}
        <ProductionHistoryChart
          tasks={filteredTasks}
          colorMap={taskTypeColorMap}
          selectedTaskType={selectedTaskType}
          onSelectTaskType={(typeName) => setSelectedTaskType(typeName)}
          loading={loading}
        />

        {/* Tabla Detallada de Historial de Producción */}
        <ProductionHistoryTable
          tasks={filteredTasks}
          colorMap={taskTypeColorMap}
          loading={loading}
          onSelectTaskType={(typeName) =>
            setSelectedTaskType((prev) => (prev === typeName ? '' : typeName))
          }
          onResetFilters={handleResetAllFilters}
          hasActiveFilters={hasActiveFilters}
        />
      </main>
    </RoleGuard>
  )
}
