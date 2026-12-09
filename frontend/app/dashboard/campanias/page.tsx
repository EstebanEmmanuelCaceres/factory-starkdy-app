'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'
import Link from 'next/link'
import {
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  BarChart3,
  Calendar,
  Check,
  ExternalLink,
  Megaphone,
  Phone,
  RefreshCw,
  Save,
} from 'lucide-react'
import RoleGuard from '@/components/RoleGuard'
import {
  actualizarWhatsappNumero,
  fetchReporteCampanias,
  fetchWhatsappNumeros,
  type AgrupacionCampanias,
  type ReporteCampaniasData,
  type ReporteCampaniasFila,
  type WhatsappNumero,
} from '@/lib/campanias'
import { fetchAdminUsers, type UserManagementItem } from '@/lib/users'

type TabKey = 'rendimiento' | 'numeros'

type SortKey =
  | 'nombre'
  | 'gasto'
  | 'conversaciones_meta'
  | 'leads_ctwa'
  | 'leads_organico'
  | 'pedidos'
  | 'facturado'
  | 'cobrado'
  | 'costo_por_pedido'
  | 'roas'
  | 'tasa_conversion'

type SortDir = 'asc' | 'desc'

interface NumeroDraft {
  nombre: string
  vendedor_id: string
  activo: boolean
}

const AGRUPACION_OPTIONS: { value: AgrupacionCampanias; label: string; colLabel: string }[] = [
  { value: 'campania', label: 'Por campaña', colLabel: 'Campaña' },
  { value: 'anuncio', label: 'Por anuncio', colLabel: 'Anuncio' },
  { value: 'numero', label: 'Por número', colLabel: 'Número' },
  { value: 'vendedor', label: 'Por vendedor', colLabel: 'Vendedor' },
]

function getDefaultMonthRange(): { desde: string; hasta: string } {
  const now = new Date()
  const year = now.getFullYear()
  const month = String(now.getMonth() + 1).padStart(2, '0')
  const day = String(now.getDate()).padStart(2, '0')
  return {
    desde: `${year}-${month}-01`,
    hasta: `${year}-${month}-${day}`,
  }
}

function formatCurrency(val: number | null | undefined): string {
  if (val === null || val === undefined || Number.isNaN(val)) return '—'
  return new Intl.NumberFormat('es-AR', {
    style: 'currency',
    currency: 'ARS',
    maximumFractionDigits: 0,
  }).format(val)
}

function formatInteger(val: number | null | undefined): string {
  if (val === null || val === undefined || Number.isNaN(val)) return '—'
  return val.toLocaleString('es-AR')
}

function formatRoas(val: number | null | undefined): string {
  if (val === null || val === undefined || Number.isNaN(val)) return '—'
  return `${val.toFixed(2)}x`
}

function formatPercent(val: number | null | undefined): string {
  if (val === null || val === undefined || Number.isNaN(val)) return '—'
  return `${val.toFixed(1)}%`
}

function formatRatioPercent(val: number | null | undefined): string {
  if (val === null || val === undefined || Number.isNaN(val)) return '—'
  return `${(val * 100).toFixed(1)}%`
}

function getCampaniaPedidosHref(id: string | number): string {
  const raw = String(id)
  if (raw === 'organico') {
    return '/dashboard/pedidos?canal_marketing=organico'
  }
  if (raw === 'sin_campania') {
    return '/dashboard/pedidos?canal_marketing=ctwa'
  }
  if (raw.startsWith('canal:')) {
    const canal = raw.slice('canal:'.length)
    return `/dashboard/pedidos?canal_marketing=${encodeURIComponent(canal)}`
  }
  return `/dashboard/pedidos?meta_campania_id=${encodeURIComponent(raw)}`
}

function formatSyncTimestamp(iso: string | null | undefined): string {
  if (!iso) return 'Sin sincronización registrada'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return new Intl.DateTimeFormat('es-AR', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(date)
}

function CampaniasContent() {
  const defaultRange = useMemo(() => getDefaultMonthRange(), [])

  const [activeTab, setActiveTab] = useState<TabKey>('rendimiento')

  // ── Estado: Rendimiento de campañas ─────────────────────────────
  const [desde, setDesde] = useState<string>(defaultRange.desde)
  const [hasta, setHasta] = useState<string>(defaultRange.hasta)
  const [agrupar, setAgrupar] = useState<AgrupacionCampanias>('campania')
  const [reporte, setReporte] = useState<ReporteCampaniasData | null>(null)
  const [loadingReporte, setLoadingReporte] = useState<boolean>(true)
  const [errorReporte, setErrorReporte] = useState<string>('')

  const [sortKey, setSortKey] = useState<SortKey>('roas')
  const [sortDir, setSortDir] = useState<SortDir>('desc')

  // ── Estado: Números de WhatsApp ─────────────────────────────────
  const [numeros, setNumeros] = useState<WhatsappNumero[]>([])
  const [usuarios, setUsuarios] = useState<UserManagementItem[]>([])
  const [drafts, setDrafts] = useState<Record<number, NumeroDraft>>({})
  const [loadingNumeros, setLoadingNumeros] = useState<boolean>(true)
  const [errorNumeros, setErrorNumeros] = useState<string>('')
  const [savingById, setSavingById] = useState<Record<number, boolean>>({})
  const [savedById, setSavedById] = useState<Record<number, boolean>>({})
  const [rowErrorById, setRowErrorById] = useState<Record<number, string>>({})

  const loadReporte = useCallback(async () => {
    setLoadingReporte(true)
    setErrorReporte('')
    try {
      const data = await fetchReporteCampanias({
        desde: desde || undefined,
        hasta: hasta || undefined,
        agrupar,
      })
      setReporte(data)
    } catch (err: unknown) {
      setErrorReporte(
        err instanceof Error ? err.message : 'No se pudo cargar el reporte de campañas.'
      )
    } finally {
      setLoadingReporte(false)
    }
  }, [desde, hasta, agrupar])

  useEffect(() => {
    loadReporte()
  }, [loadReporte])

  const buildDrafts = (lista: WhatsappNumero[]): Record<number, NumeroDraft> => {
    const next: Record<number, NumeroDraft> = {}
    lista.forEach((n) => {
      next[n.id] = {
        nombre: n.nombre ?? '',
        vendedor_id: n.vendedor_id !== null ? String(n.vendedor_id) : '',
        activo: Boolean(n.activo),
      }
    })
    return next
  }

  const loadNumerosYUsuarios = useCallback(async () => {
    setLoadingNumeros(true)
    setErrorNumeros('')
    try {
      const [numerosData, usersData] = await Promise.all([
        fetchWhatsappNumeros(),
        fetchAdminUsers().catch(() => [] as UserManagementItem[]),
      ])
      setNumeros(numerosData)
      setDrafts(buildDrafts(numerosData))
      setUsuarios(usersData)
    } catch (err: unknown) {
      setErrorNumeros(
        err instanceof Error ? err.message : 'No se pudieron cargar los números de WhatsApp.'
      )
    } finally {
      setLoadingNumeros(false)
    }
  }, [])

  useEffect(() => {
    loadNumerosYUsuarios()
  }, [loadNumerosYUsuarios])

  const handleResetCurrentMonth = () => {
    const range = getDefaultMonthRange()
    setDesde(range.desde)
    setHasta(range.hasta)
  }

  const handleSort = (key: SortKey) => {
    if (sortKey === key) {
      setSortDir((prev) => (prev === 'desc' ? 'asc' : 'desc'))
    } else {
      setSortKey(key)
      setSortDir(key === 'nombre' ? 'asc' : 'desc')
    }
  }

  const sortedFilas = useMemo(() => {
    const filas = reporte?.filas ?? []
    return [...filas].sort((a, b) => {
      const valA = a[sortKey]
      const valB = b[sortKey]

      const aNull = valA === null || valA === undefined
      const bNull = valB === null || valB === undefined
      if (aNull && bNull) return 0
      if (aNull) return 1
      if (bNull) return -1

      if (typeof valA === 'string' && typeof valB === 'string') {
        const cmp = valA.localeCompare(valB, 'es-AR', { sensitivity: 'base' })
        return sortDir === 'asc' ? cmp : -cmp
      }

      const numA = Number(valA)
      const numB = Number(valB)
      if (numA === numB) return 0
      return sortDir === 'asc' ? numA - numB : numB - numA
    })
  }, [reporte?.filas, sortKey, sortDir])

  const currentColLabel =
    AGRUPACION_OPTIONS.find((opt) => opt.value === agrupar)?.colLabel ?? 'Nombre'

  const sortedUsuarios = useMemo(() => {
    return [...usuarios].sort((a, b) => {
      const aVendedor = a.role === 'vendedor' ? 0 : 1
      const bVendedor = b.role === 'vendedor' ? 0 : 1
      if (aVendedor !== bVendedor) return aVendedor - bVendedor
      return a.name.localeCompare(b.name, 'es-AR', { sensitivity: 'base' })
    })
  }, [usuarios])

  const updateDraft = (id: number, patch: Partial<NumeroDraft>) => {
    setDrafts((prev) => ({
      ...prev,
      [id]: {
        ...(prev[id] ?? { nombre: '', vendedor_id: '', activo: true }),
        ...patch,
      },
    }))
    setSavedById((prev) => (prev[id] ? { ...prev, [id]: false } : prev))
    setRowErrorById((prev) => (prev[id] ? { ...prev, [id]: '' } : prev))
  }

  const isRowDirty = (item: WhatsappNumero): boolean => {
    const draft = drafts[item.id]
    if (!draft) return false
    const origNombre = item.nombre ?? ''
    const origVendedor = item.vendedor_id !== null ? String(item.vendedor_id) : ''
    return (
      draft.nombre.trim() !== origNombre.trim() ||
      draft.vendedor_id !== origVendedor ||
      draft.activo !== Boolean(item.activo)
    )
  }

  const handleSaveNumero = async (item: WhatsappNumero) => {
    const draft = drafts[item.id]
    if (!draft) return

    setSavingById((prev) => ({ ...prev, [item.id]: true }))
    setRowErrorById((prev) => ({ ...prev, [item.id]: '' }))
    setSavedById((prev) => ({ ...prev, [item.id]: false }))

    try {
      const updated = await actualizarWhatsappNumero(item.id, {
        nombre: draft.nombre.trim() === '' ? null : draft.nombre.trim(),
        vendedor_id: draft.vendedor_id === '' ? null : Number(draft.vendedor_id),
        activo: draft.activo,
      })

      setNumeros((prev) => prev.map((n) => (n.id === item.id ? updated : n)))
      setDrafts((prev) => ({
        ...prev,
        [item.id]: {
          nombre: updated.nombre ?? '',
          vendedor_id: updated.vendedor_id !== null ? String(updated.vendedor_id) : '',
          activo: Boolean(updated.activo),
        },
      }))
      setSavedById((prev) => ({ ...prev, [item.id]: true }))
      setTimeout(() => {
        setSavedById((prev) => ({ ...prev, [item.id]: false }))
      }, 2500)
    } catch (err: unknown) {
      setRowErrorById((prev) => ({
        ...prev,
        [item.id]: err instanceof Error ? err.message : 'Error al guardar los cambios.',
      }))
    } finally {
      setSavingById((prev) => ({ ...prev, [item.id]: false }))
    }
  }

  const renderSortIcon = (key: SortKey) => {
    if (sortKey !== key) {
      return <ArrowUpDown className="w-3.5 h-3.5 text-slate-600 inline-block ml-1 shrink-0" />
    }
    return sortDir === 'desc' ? (
      <ArrowDown className="w-3.5 h-3.5 text-blue-400 inline-block ml-1 shrink-0" />
    ) : (
      <ArrowUp className="w-3.5 h-3.5 text-blue-400 inline-block ml-1 shrink-0" />
    )
  }

  const totales = reporte?.totales
  const sinDato = reporte?.sin_dato
  const ultimaSync = reporte?.ultima_sincronizacion_meta ?? null

  return (
    <div className="space-y-6 pb-10">
      {/* Encabezado principal */}
      <div className="bg-slate-900 border border-slate-800 rounded-2xl p-5 sm:p-6 shadow-xl flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div className="flex items-start sm:items-center gap-3.5">
          <div className="flex items-center justify-center w-11 h-11 rounded-xl bg-blue-500/10 border border-blue-500/20 text-blue-400 shrink-0 shadow-inner">
            <Megaphone className="w-5 h-5" />
          </div>
          <div>
            <div className="flex flex-wrap items-center gap-2.5">
              <h1 className="text-lg sm:text-xl font-bold text-white tracking-tight">
                Campañas de Meta
              </h1>
              <span
                className={`inline-flex items-center gap-1.5 text-[11px] font-semibold px-2.5 py-0.5 rounded-full border ${
                  ultimaSync
                    ? 'bg-emerald-500/10 border-emerald-500/25 text-emerald-300'
                    : 'bg-slate-800/80 border-slate-700 text-slate-400'
                }`}
                title={
                  ultimaSync
                    ? `Última sincronización con Meta Ads: ${ultimaSync}`
                    : 'Todavía no se registró una sincronización con Meta Ads'
                }
              >
                <span
                  className={`w-1.5 h-1.5 rounded-full ${
                    ultimaSync ? 'bg-emerald-400' : 'bg-slate-500'
                  }`}
                />
                {ultimaSync
                  ? `Última sinc. Meta: ${formatSyncTimestamp(ultimaSync)}`
                  : 'Sin sincronización registrada'}
              </span>
            </div>
            <p className="text-xs text-slate-400 mt-1">
              Seguimiento de gasto publicitario, atribución CTWA/WhatsApp, ROAS y administración de líneas.
            </p>
          </div>
        </div>

        {/* Selector de pestañas */}
        <div className="flex items-center bg-slate-950 border border-slate-800 rounded-xl p-1 gap-1 self-start lg:self-auto shadow-inner">
          <button
            type="button"
            onClick={() => setActiveTab('rendimiento')}
            className={`px-3.5 py-2 rounded-lg text-xs font-bold transition flex items-center gap-2 cursor-pointer ${
              activeTab === 'rendimiento'
                ? 'bg-blue-600 text-white shadow-md'
                : 'text-slate-400 hover:text-white hover:bg-slate-800/60'
            }`}
          >
            <BarChart3 className="w-3.5 h-3.5" />
            <span>Rendimiento de campañas</span>
          </button>
          <button
            type="button"
            onClick={() => setActiveTab('numeros')}
            className={`px-3.5 py-2 rounded-lg text-xs font-bold transition flex items-center gap-2 cursor-pointer ${
              activeTab === 'numeros'
                ? 'bg-emerald-600 text-white shadow-md'
                : 'text-slate-400 hover:text-white hover:bg-slate-800/60'
            }`}
          >
            <Phone className="w-3.5 h-3.5" />
            <span>Números de WhatsApp</span>
            {!loadingNumeros && (
              <span
                className={`text-[10px] font-mono px-1.5 py-0.5 rounded-full ${
                  activeTab === 'numeros'
                    ? 'bg-white/20 text-white'
                    : 'bg-slate-800 text-slate-300'
                }`}
              >
                {numeros.length}
              </span>
            )}
          </button>
        </div>
      </div>

      {/* ── PESTAÑA 1: RENDIMIENTO DE CAMPAÑAS ─────────────────────── */}
      {activeTab === 'rendimiento' && (
        <div className="space-y-6">
          {/* Barra de filtros */}
          <div className="bg-slate-900 border border-slate-800 rounded-2xl p-4 shadow-lg">
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
              <div>
                <label
                  htmlFor="campanias-desde"
                  className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1"
                >
                  Desde
                </label>
                <input
                  id="campanias-desde"
                  type="date"
                  value={desde}
                  onChange={(e) => setDesde(e.target.value)}
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-2.5 py-1.5 text-xs text-white focus:outline-none transition font-medium"
                />
              </div>

              <div>
                <label
                  htmlFor="campanias-hasta"
                  className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1"
                >
                  Hasta
                </label>
                <input
                  id="campanias-hasta"
                  type="date"
                  value={hasta}
                  onChange={(e) => setHasta(e.target.value)}
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-2.5 py-1.5 text-xs text-white focus:outline-none transition font-medium"
                />
              </div>

              <div>
                <label
                  htmlFor="campanias-agrupar"
                  className="block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1"
                >
                  Agrupación
                </label>
                <select
                  id="campanias-agrupar"
                  value={agrupar}
                  onChange={(e) => setAgrupar(e.target.value as AgrupacionCampanias)}
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-2.5 py-1.5 text-xs text-white focus:outline-none transition font-medium cursor-pointer"
                >
                  {AGRUPACION_OPTIONS.map((opt) => (
                    <option key={opt.value} value={opt.value}>
                      {opt.label}
                    </option>
                  ))}
                </select>
              </div>

              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={handleResetCurrentMonth}
                  className="w-full bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-200 text-xs font-semibold py-1.5 px-3 rounded-lg transition shadow-sm cursor-pointer flex items-center justify-center gap-1.5"
                  title="Restablecer fechas al mes actual"
                >
                  <Calendar className="w-3.5 h-3.5 text-blue-400" />
                  <span>Mes actual</span>
                </button>
                <button
                  type="button"
                  onClick={loadReporte}
                  disabled={loadingReporte}
                  className="p-1.5 bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-300 rounded-lg transition cursor-pointer disabled:opacity-50"
                  title="Actualizar reporte"
                  aria-label="Actualizar reporte"
                >
                  <RefreshCw className={`w-4 h-4 ${loadingReporte ? 'animate-spin' : ''}`} />
                </button>
              </div>
            </div>
          </div>

          {errorReporte && (
            <div className="bg-rose-500/10 border border-rose-500/30 text-rose-300 px-4 py-3 rounded-xl text-xs font-medium">
              ⚠️ {errorReporte}
            </div>
          )}

          {/* 5 KPIs principales */}
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
            <div className="bg-slate-900 border border-slate-800 rounded-2xl p-4 shadow-lg">
              <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                Gasto total
              </div>
              <div className="mt-2 text-xl font-black font-mono text-white tabular-nums">
                {loadingReporte ? '...' : formatCurrency(totales?.gasto)}
              </div>
              <div className="mt-1 text-[11px] text-slate-500">
                Costo/pedido:{' '}
                <span className="font-mono text-slate-300">
                  {loadingReporte ? '...' : formatCurrency(totales?.costo_por_pedido)}
                </span>
              </div>
            </div>

            <div className="bg-slate-900 border border-slate-800 rounded-2xl p-4 shadow-lg">
              <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                Pedidos atribuidos
              </div>
              <div className="mt-2 text-xl font-black font-mono text-blue-400 tabular-nums">
                {loadingReporte ? '...' : formatInteger(totales?.pedidos)}
              </div>
              <div className="mt-1 text-[11px] text-slate-500">
                Leads CTWA:{' '}
                <span className="font-mono text-slate-300">
                  {loadingReporte ? '...' : formatInteger(totales?.leads_ctwa)}
                </span>{' '}
                · Org.:{' '}
                <span className="font-mono text-slate-300">
                  {loadingReporte ? '...' : formatInteger(totales?.leads_organico)}
                </span>
              </div>
            </div>

            <div className="bg-slate-900 border border-slate-800 rounded-2xl p-4 shadow-lg">
              <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                Facturado
              </div>
              <div className="mt-2 text-xl font-black font-mono text-emerald-400 tabular-nums">
                {loadingReporte ? '...' : formatCurrency(totales?.facturado)}
              </div>
              <div className="mt-1 text-[11px] text-slate-500">
                Cobrado:{' '}
                <span className="font-mono text-slate-300">
                  {loadingReporte ? '...' : formatCurrency(totales?.cobrado)}
                </span>
              </div>
            </div>

            <div className="bg-slate-900 border border-slate-800 rounded-2xl p-4 shadow-lg">
              <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                ROAS global
              </div>
              <div
                className={`mt-2 text-xl font-black font-mono tabular-nums ${
                  totales?.roas === null || totales?.roas === undefined
                    ? 'text-slate-400'
                    : totales.roas >= 3
                    ? 'text-emerald-400'
                    : totales.roas >= 1.5
                    ? 'text-amber-400'
                    : 'text-rose-400'
                }`}
              >
                {loadingReporte ? '...' : formatRoas(totales?.roas)}
              </div>
              <div className="mt-1 text-[11px] text-slate-500">
                Conv. global:{' '}
                <span className="font-mono text-slate-300">
                  {loadingReporte ? '...' : formatRatioPercent(totales?.tasa_conversion)}
                </span>
              </div>
            </div>

            <div className="bg-slate-900 border border-amber-500/25 rounded-2xl p-4 shadow-lg">
              <div className="text-[11px] font-bold uppercase tracking-wider text-amber-400">
                % Pedidos sin dato
              </div>
              <div className="mt-2 text-xl font-black font-mono text-amber-300 tabular-nums">
                {loadingReporte ? '...' : formatPercent(totales?.porcentaje_sin_dato)}
              </div>
              <div className="mt-1 text-[11px] text-slate-400">
                {loadingReporte
                  ? '...'
                  : `${formatInteger(totales?.pedidos_sin_dato)} pedidos sin atribución`}
              </div>
            </div>
          </div>

          {/* Tabla ordenable de rendimiento */}
          <div className="bg-slate-900 border border-slate-800 rounded-2xl shadow-xl overflow-hidden">
            <div className="px-5 py-4 border-b border-slate-800 flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 className="text-sm font-bold text-white">
                  Detalle de rendimiento ({AGRUPACION_OPTIONS.find((o) => o.value === agrupar)?.label})
                </h2>
                <p className="text-[11px] text-slate-400">
                  Clickeá cualquier columna para ordenar.
                  {agrupar === 'campania' &&
                    ' Clickeá el nombre de una campaña para ver sus pedidos.'}
                </p>
              </div>
              <span className="text-[11px] font-mono text-slate-400 bg-slate-950 border border-slate-800 px-2.5 py-1 rounded-lg">
                {sortedFilas.length} {sortedFilas.length === 1 ? 'registro' : 'registros'}
              </span>
            </div>

            <div className="relative">
              {loadingReporte && (
                <div className="py-16 flex flex-col items-center justify-center gap-2.5 text-slate-400">
                  <div className="animate-spin rounded-full h-7 w-7 border-2 border-blue-500 border-t-transparent" />
                  <span className="text-xs">Cargando métricas de campañas...</span>
                </div>
              )}

              {!loadingReporte && sortedFilas.length === 0 && (
                <div className="py-14 px-4 text-center text-slate-400 space-y-1">
                  <p className="text-sm font-semibold text-slate-300">
                    No hay datos para el período seleccionado.
                  </p>
                  <p className="text-xs text-slate-500">
                    Probá ampliar el rango de fechas o cambiar el criterio de agrupación.
                  </p>
                </div>
              )}

              {!loadingReporte && sortedFilas.length > 0 && (
                <div className="overflow-x-auto">
                  <table className="w-full text-left border-collapse text-xs">
                    <thead className="bg-slate-950 border-b border-slate-800 text-slate-400 text-[11px] font-bold uppercase tracking-wider">
                      <tr>
                        <th className="pl-5 pr-3 py-3.5 min-w-[210px]">
                          <button
                            type="button"
                            onClick={() => handleSort('nombre')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            {currentColLabel}
                            {renderSortIcon('nombre')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('gasto')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Gasto
                            {renderSortIcon('gasto')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('conversaciones_meta')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Conv. Meta
                            {renderSortIcon('conversaciones_meta')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('leads_ctwa')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Leads CTWA
                            {renderSortIcon('leads_ctwa')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('leads_organico')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Leads Org.
                            {renderSortIcon('leads_organico')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('pedidos')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Pedidos
                            {renderSortIcon('pedidos')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('facturado')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Facturado
                            {renderSortIcon('facturado')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('cobrado')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Cobrado
                            {renderSortIcon('cobrado')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('costo_por_pedido')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Costo/Pedido
                            {renderSortIcon('costo_por_pedido')}
                          </button>
                        </th>
                        <th className="px-3 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('roas')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            ROAS
                            {renderSortIcon('roas')}
                          </button>
                        </th>
                        <th className="pl-3 pr-5 py-3.5 text-right whitespace-nowrap">
                          <button
                            type="button"
                            onClick={() => handleSort('tasa_conversion')}
                            className="inline-flex items-center hover:text-white transition cursor-pointer uppercase"
                          >
                            Conv. %
                            {renderSortIcon('tasa_conversion')}
                          </button>
                        </th>
                      </tr>
                    </thead>

                    <tbody className="divide-y divide-slate-800/60">
                      {sortedFilas.map((fila: ReporteCampaniasFila) => (
                        <tr
                          key={fila.id}
                          className="hover:bg-slate-800/35 transition"
                        >
                          <td className="pl-5 pr-3 py-3 font-semibold text-white">
                            {agrupar === 'campania' ? (
                              <Link
                                href={getCampaniaPedidosHref(fila.id)}
                                className="inline-flex items-center gap-1.5 text-blue-400 hover:text-blue-300 hover:underline transition"
                                title="Ver pedidos de esta campaña o canal"
                              >
                                <span>{fila.nombre}</span>
                                <ExternalLink className="w-3 h-3 shrink-0 opacity-75" />
                              </Link>
                            ) : (
                              <span>{fila.nombre}</span>
                            )}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-200">
                            {formatCurrency(fila.gasto)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-300">
                            {formatInteger(fila.conversaciones_meta)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-300">
                            {formatInteger(fila.leads_ctwa)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-300">
                            {formatInteger(fila.leads_organico)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums font-bold text-blue-300">
                            {formatInteger(fila.pedidos)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums font-semibold text-white">
                            {formatCurrency(fila.facturado)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums text-emerald-300">
                            {formatCurrency(fila.cobrado)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums text-slate-300">
                            {formatCurrency(fila.costo_por_pedido)}
                          </td>
                          <td className="px-3 py-3 text-right font-mono tabular-nums">
                            {fila.roas === null ? (
                              <span className="text-slate-500">—</span>
                            ) : (
                              <span
                                className={`inline-block px-2 py-0.5 rounded-md font-bold border ${
                                  fila.roas >= 3
                                    ? 'bg-emerald-500/15 border-emerald-500/30 text-emerald-300'
                                    : fila.roas >= 1.5
                                    ? 'bg-amber-500/15 border-amber-500/30 text-amber-300'
                                    : 'bg-rose-500/15 border-rose-500/30 text-rose-300'
                                }`}
                              >
                                {formatRoas(fila.roas)}
                              </span>
                            )}
                          </td>
                          <td className="pl-3 pr-5 py-3 text-right font-mono tabular-nums text-slate-300">
                            {formatRatioPercent(fila.tasa_conversion)}
                          </td>
                        </tr>
                      ))}
                    </tbody>

                    {/* Fila destacada "Sin dato" al pie */}
                    {sinDato && (
                      <tfoot className="bg-amber-950/25 border-t-2 border-amber-500/40 text-xs">
                        <tr>
                          <td className="pl-5 pr-3 py-3.5" colSpan={5}>
                            <div className="flex flex-wrap items-center gap-2">
                              <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-amber-500/15 border border-amber-500/30 text-amber-300 font-bold text-[11px] uppercase">
                                Sin dato
                              </span>
                              <span className="text-slate-300">
                                Pedidos sin atribución de campaña en el período
                              </span>
                              <Link
                                href="/dashboard/pedidos?atribucion_tipo=sin_dato"
                                className="inline-flex items-center gap-1 text-amber-400 hover:text-amber-300 font-semibold hover:underline ml-1"
                              >
                                Ver pedidos
                                <ExternalLink className="w-3 h-3" />
                              </Link>
                            </div>
                          </td>
                          <td className="px-3 py-3.5 text-right font-mono tabular-nums font-extrabold text-amber-300">
                            {formatInteger(sinDato.pedidos)}
                          </td>
                          <td className="px-3 py-3.5 text-right font-mono tabular-nums font-extrabold text-white">
                            {formatCurrency(sinDato.facturado)}
                          </td>
                          <td className="px-3 py-3.5 text-right font-mono tabular-nums font-bold text-emerald-300">
                            {formatCurrency(sinDato.cobrado)}
                          </td>
                          <td className="px-3 py-3.5 text-right font-mono text-slate-500">—</td>
                          <td className="px-3 py-3.5 text-right font-mono text-slate-500">—</td>
                          <td className="pl-3 pr-5 py-3.5 text-right font-mono text-slate-500">—</td>
                        </tr>
                      </tfoot>
                    )}
                  </table>
                </div>
              )}

              {/* Si no hay filas pero sí hay pedidos sin dato, mostrar tarjeta destacada */}
              {!loadingReporte && sortedFilas.length === 0 && sinDato && sinDato.pedidos > 0 && (
                <div className="mx-5 mb-5 p-4 rounded-xl bg-amber-950/25 border border-amber-500/35 flex flex-wrap items-center justify-between gap-4 text-xs">
                  <div className="flex flex-wrap items-center gap-2.5">
                    <span className="inline-flex items-center px-2 py-0.5 rounded-md bg-amber-500/15 border border-amber-500/30 text-amber-300 font-bold text-[11px] uppercase">
                      Sin dato
                    </span>
                    <span className="text-slate-300">
                      {formatInteger(sinDato.pedidos)} pedidos · Facturado{' '}
                      <strong className="font-mono text-white">
                        {formatCurrency(sinDato.facturado)}
                      </strong>{' '}
                      · Cobrado{' '}
                      <strong className="font-mono text-emerald-300">
                        {formatCurrency(sinDato.cobrado)}
                      </strong>
                    </span>
                  </div>
                  <Link
                    href="/dashboard/pedidos?atribucion_tipo=sin_dato"
                    className="inline-flex items-center gap-1 text-amber-400 hover:text-amber-300 font-semibold hover:underline"
                  >
                    Ver pedidos sin dato
                    <ExternalLink className="w-3.5 h-3.5" />
                  </Link>
                </div>
              )}
            </div>
          </div>
        </div>
      )}

      {/* ── PESTAÑA 2: NÚMEROS DE WHATSAPP ─────────────────────────── */}
      {activeTab === 'numeros' && (
        <div className="bg-slate-900 border border-slate-800 rounded-2xl shadow-xl overflow-hidden">
          <div className="px-5 py-4 border-b border-slate-800 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 className="text-sm font-bold text-white">Números de WhatsApp detectados</h2>
              <p className="text-[11px] text-slate-400">
                Editá el nombre descriptivo, asigná el vendedor responsable y activá o desactivá cada línea.
              </p>
            </div>
            <button
              type="button"
              onClick={loadNumerosYUsuarios}
              disabled={loadingNumeros}
              className="inline-flex items-center gap-1.5 bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-200 text-xs font-semibold px-3 py-1.5 rounded-lg transition cursor-pointer disabled:opacity-50"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${loadingNumeros ? 'animate-spin' : ''}`} />
              <span>Actualizar</span>
            </button>
          </div>

          {errorNumeros && (
            <div className="m-4 bg-rose-500/10 border border-rose-500/30 text-rose-300 px-4 py-3 rounded-xl text-xs font-medium">
              ⚠️ {errorNumeros}
            </div>
          )}

          {loadingNumeros ? (
            <div className="py-16 flex flex-col items-center justify-center gap-2.5 text-slate-400">
              <div className="animate-spin rounded-full h-7 w-7 border-2 border-emerald-500 border-t-transparent" />
              <span className="text-xs">Cargando números de WhatsApp...</span>
            </div>
          ) : numeros.length === 0 ? (
            <div className="py-14 px-4 text-center text-slate-400 space-y-1">
              <p className="text-sm font-semibold text-slate-300">
                Todavía no se detectaron números de WhatsApp.
              </p>
              <p className="text-xs text-slate-500">
                Los números se registran automáticamente cuando ingresan mensajes por el webhook de WhatsApp.
              </p>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse text-xs">
                <thead className="bg-slate-950 border-b border-slate-800 text-slate-400 text-[11px] font-bold uppercase tracking-wider">
                  <tr>
                    <th className="pl-5 pr-3 py-3.5 min-w-[180px]">Número</th>
                    <th className="px-3 py-3.5 min-w-[220px]">Nombre / Etiqueta</th>
                    <th className="px-3 py-3.5 min-w-[210px]">Vendedor asignado</th>
                    <th className="px-3 py-3.5 min-w-[120px]">Estado</th>
                    <th className="pl-3 pr-5 py-3.5 text-right min-w-[150px]">Acciones</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-800/60">
                  {numeros.map((item) => {
                    const draft = drafts[item.id] ?? {
                      nombre: item.nombre ?? '',
                      vendedor_id: item.vendedor_id !== null ? String(item.vendedor_id) : '',
                      activo: Boolean(item.activo),
                    }
                    const saving = Boolean(savingById[item.id])
                    const saved = Boolean(savedById[item.id])
                    const rowError = rowErrorById[item.id]
                    const dirty = isRowDirty(item)

                    return (
                      <tr key={item.id} className="hover:bg-slate-800/30 transition align-top">
                        <td className="pl-5 pr-3 py-3.5">
                          <div className="font-mono font-bold text-white text-xs">
                            {item.numero}
                          </div>
                          <div
                            className="text-[10px] font-mono text-slate-500 mt-0.5 truncate max-w-[190px]"
                            title={`Phone Number ID: ${item.phone_number_id}`}
                          >
                            ID: {item.phone_number_id}
                          </div>
                        </td>

                        <td className="px-3 py-3">
                          <input
                            type="text"
                            value={draft.nombre}
                            onChange={(e) => updateDraft(item.id, { nombre: e.target.value })}
                            placeholder="Ej: Campaña remeras"
                            aria-label={`Nombre para ${item.numero}`}
                            className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-2.5 py-1.5 text-xs text-white placeholder-slate-500 focus:outline-none transition"
                          />
                        </td>

                        <td className="px-3 py-3">
                          <select
                            value={draft.vendedor_id}
                            onChange={(e) => updateDraft(item.id, { vendedor_id: e.target.value })}
                            aria-label={`Vendedor para ${item.numero}`}
                            className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-2.5 py-1.5 text-xs text-white focus:outline-none transition cursor-pointer"
                          >
                            <option value="">Sin asignar</option>
                            {sortedUsuarios.map((u) => (
                              <option key={u.id} value={String(u.id)}>
                                {u.name} ({u.role_label})
                              </option>
                            ))}
                            {/* Fallback si el vendedor asignado no vino en el listado */}
                            {item.vendedor &&
                              !sortedUsuarios.some((u) => u.id === item.vendedor?.id) && (
                                <option value={String(item.vendedor.id)}>
                                  {item.vendedor.name}
                                  {item.vendedor.apellido ? ` ${item.vendedor.apellido}` : ''}
                                </option>
                              )}
                          </select>
                        </td>

                        <td className="px-3 py-3.5">
                          <button
                            type="button"
                            role="switch"
                            aria-checked={draft.activo}
                            onClick={() => updateDraft(item.id, { activo: !draft.activo })}
                            className="inline-flex items-center gap-2 cursor-pointer select-none"
                          >
                            <span
                              className={`relative inline-flex h-5 w-9 items-center rounded-full transition-colors ${
                                draft.activo ? 'bg-emerald-600' : 'bg-slate-700'
                              }`}
                            >
                              <span
                                className={`inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform ${
                                  draft.activo ? 'translate-x-[18px]' : 'translate-x-1'
                                }`}
                              />
                            </span>
                            <span
                              className={`text-xs font-semibold ${
                                draft.activo ? 'text-emerald-400' : 'text-slate-400'
                              }`}
                            >
                              {draft.activo ? 'Activo' : 'Inactivo'}
                            </span>
                          </button>
                        </td>

                        <td className="pl-3 pr-5 py-3 text-right">
                          <div className="flex flex-col items-end gap-1">
                            <button
                              type="button"
                              onClick={() => handleSaveNumero(item)}
                              disabled={saving || !dirty}
                              className={`inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer disabled:opacity-45 disabled:cursor-not-allowed ${
                                saved
                                  ? 'bg-emerald-600 text-white'
                                  : 'bg-blue-600 hover:bg-blue-500 text-white'
                              }`}
                            >
                              {saving ? (
                                <>
                                  <span className="w-3.5 h-3.5 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                                  <span>Guardando...</span>
                                </>
                              ) : saved ? (
                                <>
                                  <Check className="w-3.5 h-3.5" />
                                  <span>Guardado</span>
                                </>
                              ) : (
                                <>
                                  <Save className="w-3.5 h-3.5" />
                                  <span>Guardar</span>
                                </>
                              )}
                            </button>
                            {rowError && (
                              <span className="text-[11px] text-rose-400 text-right max-w-[200px]">
                                {rowError}
                              </span>
                            )}
                          </div>
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}
    </div>
  )
}

export default function CampaniasPage() {
  return (
    <RoleGuard allowedRoles={['admin']}>
      <CampaniasContent />
    </RoleGuard>
  )
}
