'use client'

import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import RoleGuard from '@/components/RoleGuard'
import { Modal } from '@/components/Modal/Modal'
import { useModal } from '@/components/Modal/context/ModalContext'
import PedidoDetailModal from '@/components/PedidoDetailModal'
import PaymentModal from '@/components/PaymentModal'
import { fetchUsers, getStoredUser, type User } from '@/lib/auth'
import { getPedido, type Pedido } from '@/lib/pedidos'
import { PEDIDO_STATE_LABELS } from '@/lib/order-status'
import {
  fetchSaldosPendientes,
  type ClienteSaldoPendiente,
  type PagoSaldoPendiente,
  type PedidoSaldoPendiente,
  type SaldosEstadoFiltro,
  type SaldosFechaCampo,
  type SaldosPendientesOrdenarPor,
  type SaldosPendientesResumen,
} from '@/lib/clientes'
import {
  downloadSaldosPedidosCsv,
  type SaldoPedidoExportItem,
} from '@/lib/saldosExport'

const SALDOS_HISTORY_MODAL_ID = 'saldos-history'

const ESTADOS_SALDOS_OPCIONES: { value: SaldosEstadoFiltro; label: string }[] = [
  { value: 'activos', label: 'Estados Activos' },
  { value: 'pendiente', label: PEDIDO_STATE_LABELS.pendiente },
  { value: 'listo_para_produccion', label: PEDIDO_STATE_LABELS.listo_para_produccion },
  { value: 'en_progreso', label: PEDIDO_STATE_LABELS.en_progreso },
  { value: 'completado', label: PEDIDO_STATE_LABELS.completado },
  { value: 'enviado', label: PEDIDO_STATE_LABELS.enviado },
  { value: 'enviado_faltante', label: PEDIDO_STATE_LABELS.enviado_faltante },
]

const ORDENAR_OPCIONES: { value: SaldosPendientesOrdenarPor; label: string }[] = [
  { value: 'saldo_pendiente', label: 'Saldo pendiente' },
  { value: 'ultimo_pedido', label: 'Fecha creación' },
  { value: 'ultima_finalizacion', label: 'Fecha finalización' },
  { value: 'total_pedidos', label: 'Total pedidos' },
  { value: 'total_pagado', label: 'Total pagado' },
  { value: 'porcentaje_pagado', label: '% cobrado' },
  { value: 'nombre_empresa', label: 'Empresa' },
  { value: 'nombre_cliente', label: 'Nombre cliente' },
]

function formatDate(dateStr: string | null): string {
  if (!dateStr) return '—'
  const isoStr = dateStr.includes(' ') && !dateStr.includes('T') ? dateStr.replace(' ', 'T') : dateStr
  const d = new Date(isoStr)
  return isNaN(d.getTime()) ? dateStr : d.toLocaleDateString('es-AR')
}

function formatCurrency(amount: number): string {
  return `$ ${amount.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

function estadoLabel(estado: string): string {
  return (PEDIDO_STATE_LABELS as Record<string, string>)[estado] ?? estado
}

function estadoBadgeClass(estado: string): string {
  if (estado === 'enviado' || estado === 'enviado_faltante') {
    return 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30'
  }
  if (estado === 'completado') {
    return 'bg-sky-500/15 text-sky-300 border-sky-500/30'
  }
  if (estado === 'en_progreso') {
    return 'bg-amber-500/15 text-amber-300 border-amber-500/30'
  }
  return 'bg-slate-800 text-slate-300 border-slate-700'
}

function compareNullableDates(a: string | null, b: string | null, dir: 'asc' | 'desc'): number {
  if (!a && !b) return 0
  if (!a) return 1
  if (!b) return -1
  const diff = new Date(a).getTime() - new Date(b).getTime()
  return dir === 'asc' ? diff : -diff
}

function SortableTh({
  label,
  active,
  direction,
  onClick,
  align = 'left',
}: {
  label: string
  active: boolean
  direction: 'asc' | 'desc'
  onClick: () => void
  align?: 'left' | 'right'
}) {
  return (
    <th className={`px-4 py-3 select-none ${align === 'right' ? 'text-right' : 'text-left'}`}>
      <button
        type="button"
        onClick={onClick}
        className={`inline-flex items-center gap-1 uppercase tracking-wider font-semibold transition cursor-pointer ${
          active ? 'text-blue-400' : 'text-slate-400 hover:text-slate-200'
        }`}
      >
        <span>{label}</span>
        <span className="text-[10px] leading-none">
          {active ? (direction === 'asc' ? '▲' : '▼') : '⇅'}
        </span>
      </button>
    </th>
  )
}

function TriStateCheckbox({
  checked,
  indeterminate = false,
  disabled = false,
  onChange,
  ariaLabel,
}: {
  checked: boolean
  indeterminate?: boolean
  disabled?: boolean
  onChange: () => void
  ariaLabel: string
}) {
  const ref = useRef<HTMLInputElement>(null)

  useEffect(() => {
    if (ref.current) {
      ref.current.indeterminate = indeterminate
    }
  }, [indeterminate])

  return (
    <input
      ref={ref}
      type="checkbox"
      checked={checked}
      disabled={disabled}
      onChange={onChange}
      onClick={(e) => e.stopPropagation()}
      aria-label={ariaLabel}
      className="h-4 w-4 rounded border-slate-600 bg-slate-950 accent-blue-500 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed align-middle"
    />
  )
}

function SaldosContent() {
  const [clientes, setClientes] = useState<ClienteSaldoPendiente[]>([])
  const [resumen, setResumen] = useState<SaldosPendientesResumen>({
    total_clientes: 0,
    total_pedidos: 0,
    total_pagado: 0,
    total_saldo_pendiente: 0,
  })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [searchQuery, setSearchQuery] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [vendedores, setVendedores] = useState<User[]>([])
  const [selectedVendedorId, setSelectedVendedorId] = useState('')
  const [selectedEstado, setSelectedEstado] = useState<SaldosEstadoFiltro | ''>('')
  const [ordenarPor, setOrdenarPor] = useState<SaldosPendientesOrdenarPor>('saldo_pendiente')
  const [direccion, setDireccion] = useState<'asc' | 'desc'>('desc')
  const [campoFecha, setCampoFecha] = useState<SaldosFechaCampo>('creacion')
  const [fechaDesde, setFechaDesde] = useState('')
  const [fechaHasta, setFechaHasta] = useState('')
  const [selectedPedidoIds, setSelectedPedidoIds] = useState<Set<number>>(new Set())
  const [expandedClienteId, setExpandedClienteId] = useState<number | null>(null)

  // Orden local por fecha dentro del desplegable (pedidos y cobros)
  const [pedidosSort, setPedidosSort] = useState<{ field: 'created_at' | 'fecha_finalizacion'; dir: 'asc' | 'desc' }>({
    field: 'created_at',
    dir: 'desc',
  })
  const [pagosSortDir, setPagosSortDir] = useState<'asc' | 'desc'>('desc')

  // Modal de historial (usa ModalContext de components/Modal)
  const historyModal = useModal(SALDOS_HISTORY_MODAL_ID)
  const [selectedClienteForHistory, setSelectedClienteForHistory] = useState<ClienteSaldoPendiente | null>(null)

  // Modal de detalle de pedido (usa PedidoDetailModal -> ModalContext)
  const [selectedPedido, setSelectedPedido] = useState<Pedido | null>(null)
  const [loadingPedidoId, setLoadingPedidoId] = useState<number | null>(null)

  // Modal de carga de cobros (PaymentModal)
  const [selectedPedidoForPayment, setSelectedPedidoForPayment] = useState<Pedido | null>(null)
  const [loadingPaymentPedidoId, setLoadingPaymentPedidoId] = useState<number | null>(null)

  const currentUser = getStoredUser()
  const isVendedor = currentUser?.role === 'vendedor'
  const canFilterByVendedor = !isVendedor
  const canEditPedido = ['admin', 'encargado', 'supervisor'].includes(currentUser?.role ?? '')
  const canRegisterPayment = ['admin', 'encargado', 'vendedor'].includes(currentUser?.role ?? '')

  useEffect(() => {
    if (!canFilterByVendedor) return
    fetchUsers()
      .then((users) => setVendedores(users.filter((u) => u.role === 'vendedor')))
      .catch(console.error)
  }, [canFilterByVendedor])

  useEffect(() => {
    const timer = setTimeout(() => setDebouncedSearch(searchQuery.trim()), 300)
    return () => clearTimeout(timer)
  }, [searchQuery])

  const hasDateFilter = Boolean(fechaDesde || fechaHasta)
  const isDateRangeInvalid = Boolean(fechaDesde && fechaHasta && fechaHasta < fechaDesde)

  const loadData = useCallback(async () => {
    if (isDateRangeInvalid) return
    setLoading(true)
    setError('')
    try {
      const response = await fetchSaldosPendientes({
        search: debouncedSearch || undefined,
        vendedor_id: canFilterByVendedor && selectedVendedorId ? Number(selectedVendedorId) : undefined,
        estado: selectedEstado || undefined,
        ordenar_por: ordenarPor,
        direccion,
        fecha_desde: fechaDesde || undefined,
        fecha_hasta: fechaHasta || undefined,
        campo_fecha: hasDateFilter ? campoFecha : undefined,
      })
      setClientes(response.data)
      setResumen(response.resumen)

      const validIds = new Set(response.data.flatMap((c) => c.pedidos.map((p) => p.id)))
      setSelectedPedidoIds((prev) => {
        if (prev.size === 0) return prev
        const next = new Set<number>()
        prev.forEach((id) => {
          if (validIds.has(id)) next.add(id)
        })
        return next.size === prev.size ? prev : next
      })
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al cargar los saldos')
    } finally {
      setLoading(false)
    }
  }, [
    debouncedSearch,
    canFilterByVendedor,
    selectedVendedorId,
    selectedEstado,
    ordenarPor,
    direccion,
    fechaDesde,
    fechaHasta,
    campoFecha,
    hasDateFilter,
    isDateRangeInvalid,
  ])

  useEffect(() => {
    loadData()
  }, [loadData])

  const allVisiblePedidoIds = useMemo(
    () => clientes.flatMap((c) => c.pedidos.map((p) => p.id)),
    [clientes]
  )
  const selectedCount = selectedPedidoIds.size
  const allVisibleSelected =
    allVisiblePedidoIds.length > 0 && selectedCount === allVisiblePedidoIds.length
  const someVisibleSelected =
    selectedCount > 0 && selectedCount < allVisiblePedidoIds.length

  const handleToggleAllPedidos = () => {
    if (allVisibleSelected) {
      setSelectedPedidoIds(new Set())
    } else {
      setSelectedPedidoIds(new Set(allVisiblePedidoIds))
    }
  }

  const handleToggleClientePedidos = (cliente: ClienteSaldoPendiente) => {
    const clientePedidoIds = cliente.pedidos.map((p) => p.id)
    if (clientePedidoIds.length === 0) return

    setSelectedPedidoIds((prev) => {
      const allClienteSelected = clientePedidoIds.every((id) => prev.has(id))
      const next = new Set(prev)
      if (allClienteSelected) {
        clientePedidoIds.forEach((id) => next.delete(id))
      } else {
        clientePedidoIds.forEach((id) => next.add(id))
      }
      return next
    })
  }

  const handleTogglePedido = (pedidoId: number) => {
    setSelectedPedidoIds((prev) => {
      const next = new Set(prev)
      if (next.has(pedidoId)) {
        next.delete(pedidoId)
      } else {
        next.add(pedidoId)
      }
      return next
    })
  }

  const handleClearDates = () => {
    setFechaDesde('')
    setFechaHasta('')
  }

  const handleExportSelected = () => {
    if (selectedPedidoIds.size === 0) return
    const items: SaldoPedidoExportItem[] = []
    for (const cliente of clientes) {
      for (const pedido of cliente.pedidos) {
        if (selectedPedidoIds.has(pedido.id)) {
          items.push({ cliente, pedido })
        }
      }
    }
    downloadSaldosPedidosCsv(items)
  }

  const handleSortColumn = (campo: SaldosPendientesOrdenarPor) => {
    if (ordenarPor === campo) {
      setDireccion((prev) => (prev === 'desc' ? 'asc' : 'desc'))
    } else {
      setOrdenarPor(campo)
      setDireccion('desc')
    }
  }

  const handleTogglePedidosSort = (field: 'created_at' | 'fecha_finalizacion') => {
    setPedidosSort((prev) =>
      prev.field === field
        ? { field, dir: prev.dir === 'desc' ? 'asc' : 'desc' }
        : { field, dir: 'desc' }
    )
  }

  const handleOpenPedidoModal = async (pedidoId: number) => {
    if (loadingPedidoId !== null) return
    setLoadingPedidoId(pedidoId)
    try {
      const fullPedido = await getPedido(pedidoId)
      setSelectedPedido(fullPedido)
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'No se pudo cargar el detalle del pedido')
    } finally {
      setLoadingPedidoId(null)
    }
  }

  const handleOpenPaymentModal = async (pedidoId: number) => {
    if (loadingPaymentPedidoId !== null) return
    setLoadingPaymentPedidoId(pedidoId)
    try {
      const fullPedido = await getPedido(pedidoId)
      setSelectedPedidoForPayment(fullPedido)
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'No se pudo cargar el pedido para registrar el cobro')
    } finally {
      setLoadingPaymentPedidoId(null)
    }
  }

  const handleOpenHistoryModal = (cliente: ClienteSaldoPendiente) => {
    setSelectedClienteForHistory(cliente)
    historyModal.open()
  }

  const sortPedidos = (pedidos: PedidoSaldoPendiente[]) =>
    [...pedidos].sort((a, b) =>
      compareNullableDates(a[pedidosSort.field], b[pedidosSort.field], pedidosSort.dir)
    )

  const sortPagos = (pagos: PagoSaldoPendiente[]) =>
    [...pagos].sort((a, b) => compareNullableDates(a.fecha_pago, b.fecha_pago, pagosSortDir))

  const renderPagoRow = (pago: PagoSaldoPendiente, compact: boolean) => {
    const py = compact ? 'py-2.5' : 'py-3'
    return (
      <tr key={`pago-${pago.id}`} className="hover:bg-slate-900/30">
        <td className={`px-4 ${py} font-mono text-slate-400 whitespace-nowrap`}>
          {formatDate(pago.fecha_pago)}
        </td>
        <td className={`px-4 ${py} whitespace-nowrap`}>
          <span className="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold uppercase bg-emerald-500/10 text-emerald-400 border border-emerald-500/20">
            Cobro
          </span>
          <button
            type="button"
            onClick={() => handleOpenPedidoModal(pago.pedido_id)}
            disabled={loadingPedidoId === pago.pedido_id}
            className="ml-2 font-semibold text-blue-400 hover:text-blue-300 hover:underline transition cursor-pointer disabled:opacity-50"
            title={`Ver detalle del pedido ${pago.pedido_codigo}`}
          >
            {pago.pedido_codigo}
          </button>
        </td>
        <td className={`px-4 ${py}`}>
          <div className="font-medium text-slate-300">
            Cobro Registrado{pago.tipo_cobro ? ` (${pago.tipo_cobro})` : ''}
          </div>
          {pago.observaciones && (
            <div className="text-[10px] text-slate-500 italic mt-0.5">{pago.observaciones}</div>
          )}
        </td>
        <td className={`px-4 ${py} text-slate-400`}>
          <div>
            <span className="capitalize">{pago.medio_pago || '-'}</span>
            <span className="text-[10px] block text-slate-500">Por: {pago.vendedor_nombre}</span>
          </div>
        </td>
        <td className={`px-4 ${py} text-right font-bold font-mono text-emerald-400 whitespace-nowrap`}>
          - {formatCurrency(pago.monto)}
        </td>
      </tr>
    )
  }

  return (
    <div className="dashboard-container">
      {/* Buscador, Filtros, Ordenamiento y Resumen */}
      <div className="bg-slate-900 border border-slate-800 rounded-xl p-4 mb-6 shadow-md space-y-3">
        <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
          <div className="flex flex-col sm:flex-row sm:flex-wrap items-stretch sm:items-center gap-3 flex-grow">
            <div className="relative w-full sm:w-80">
              <input
                type="text"
                placeholder="Buscar por cliente o empresa..."
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-3.5 py-2 pl-9 text-sm text-white placeholder-slate-500 focus:outline-none transition duration-150"
              />
              <span className="absolute left-3.5 top-2.5 text-slate-500 text-sm">🔍</span>
              {searchQuery && (
                <button
                  type="button"
                  onClick={() => setSearchQuery('')}
                  className="absolute right-3 top-2.5 text-slate-500 hover:text-slate-300 text-sm"
                  aria-label="Limpiar búsqueda"
                >
                  ✕
                </button>
              )}
            </div>

            {canFilterByVendedor && (
              <div className="flex items-center gap-2">
                <label htmlFor="saldos-vendedor" className="text-xs text-slate-400 whitespace-nowrap">
                  Vendedor:
                </label>
                <select
                  id="saldos-vendedor"
                  value={selectedVendedorId}
                  onChange={(e) => setSelectedVendedorId(e.target.value)}
                  className="bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-3 py-2 text-sm text-white focus:outline-none transition cursor-pointer"
                >
                  <option value="">Todos los vendedores</option>
                  {vendedores.map((v) => (
                    <option key={v.id} value={v.id}>
                      {v.name}
                    </option>
                  ))}
                </select>
              </div>
            )}

            <div className="flex items-center gap-2">
              <label htmlFor="saldos-estado" className="text-xs text-slate-400 whitespace-nowrap">
                Estado:
              </label>
              <select
                id="saldos-estado"
                value={selectedEstado}
                onChange={(e) => setSelectedEstado(e.target.value as SaldosEstadoFiltro | '')}
                className="bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-3 py-2 text-sm text-white focus:outline-none transition cursor-pointer"
              >
                <option value="">Todos los estados</option>
                {ESTADOS_SALDOS_OPCIONES.map((op) => (
                  <option key={op.value} value={op.value}>
                    {op.label}
                  </option>
                ))}
              </select>
            </div>

            <div className="flex items-center gap-2">
              <label htmlFor="saldos-ordenar-por" className="text-xs text-slate-400 whitespace-nowrap">
                Ordenar por:
              </label>
              <select
                id="saldos-ordenar-por"
                value={ordenarPor}
                onChange={(e) => setOrdenarPor(e.target.value as SaldosPendientesOrdenarPor)}
                className="bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-3 py-2 text-sm text-white focus:outline-none transition cursor-pointer"
              >
                {ORDENAR_OPCIONES.map((op) => (
                  <option key={op.value} value={op.value}>
                    {op.label}
                  </option>
                ))}
              </select>
              <button
                type="button"
                onClick={() => setDireccion((prev) => (prev === 'desc' ? 'asc' : 'desc'))}
                className="px-3 py-2 bg-slate-950 hover:bg-slate-800 border border-slate-800 rounded-lg text-xs font-semibold text-slate-200 transition whitespace-nowrap"
                title={direccion === 'desc' ? 'Orden descendente' : 'Orden ascendente'}
              >
                {direccion === 'desc' ? '↓ Desc' : '↑ Asc'}
              </button>
            </div>
          </div>

          {!loading && !error && (
            <div className="flex items-center gap-4 text-xs bg-slate-950/60 border border-slate-800 rounded-lg px-3.5 py-2 self-start lg:self-auto">
              <div>
                <span className="text-slate-500 uppercase text-[10px] font-semibold block">Clientes</span>
                <span className="font-bold text-white">{resumen.total_clientes}</span>
              </div>
              <div className="h-6 w-px bg-slate-800" />
              <div>
                <span className="text-slate-500 uppercase text-[10px] font-semibold block">Total Pendiente</span>
                <span className="font-bold text-amber-500 font-mono">
                  {formatCurrency(resumen.total_saldo_pendiente)}
                </span>
              </div>
            </div>
          )}
        </div>

        {/* Rango de fechas y exportación de pedidos seleccionados */}
        <div className="pt-3 border-t border-slate-800/80 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <div className="flex flex-wrap items-center gap-2.5">
            <div className="flex items-center gap-2">
              <label htmlFor="saldos-campo-fecha" className="text-xs text-slate-400 whitespace-nowrap">
                Fecha:
              </label>
              <select
                id="saldos-campo-fecha"
                value={campoFecha}
                onChange={(e) => setCampoFecha(e.target.value as SaldosFechaCampo)}
                className="bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-2.5 py-1.5 text-xs text-white focus:outline-none transition cursor-pointer"
              >
                <option value="creacion">Creación</option>
                <option value="finalizacion">Finalización</option>
              </select>
            </div>

            <div className="flex items-center gap-1.5">
              <label htmlFor="saldos-fecha-desde" className="text-xs text-slate-400 whitespace-nowrap">
                Desde:
              </label>
              <input
                id="saldos-fecha-desde"
                type="date"
                value={fechaDesde}
                onChange={(e) => setFechaDesde(e.target.value)}
                max={fechaHasta || undefined}
                className="bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-2.5 py-1.5 text-xs text-white focus:outline-none transition [color-scheme:dark]"
              />
            </div>

            <div className="flex items-center gap-1.5">
              <label htmlFor="saldos-fecha-hasta" className="text-xs text-slate-400 whitespace-nowrap">
                Hasta:
              </label>
              <input
                id="saldos-fecha-hasta"
                type="date"
                value={fechaHasta}
                onChange={(e) => setFechaHasta(e.target.value)}
                min={fechaDesde || undefined}
                className={`bg-slate-950 border rounded-lg px-2.5 py-1.5 text-xs text-white focus:outline-none transition [color-scheme:dark] ${
                  isDateRangeInvalid
                    ? 'border-amber-500/70 focus:border-amber-400'
                    : 'border-slate-800 focus:border-blue-500'
                }`}
              />
            </div>

            {hasDateFilter && (
              <button
                type="button"
                onClick={handleClearDates}
                className="px-2.5 py-1.5 bg-slate-950 hover:bg-slate-800 border border-slate-800 rounded-lg text-xs text-slate-300 hover:text-white transition cursor-pointer whitespace-nowrap"
              >
                Limpiar
              </button>
            )}

            {isDateRangeInvalid && (
              <span className="text-xs text-amber-400 bg-amber-500/10 border border-amber-500/30 rounded-lg px-2.5 py-1">
                La fecha &quot;Hasta&quot; no puede ser anterior a &quot;Desde&quot;.
              </span>
            )}
          </div>

          <div className="flex items-center gap-2 self-start lg:self-auto">
            {selectedCount > 0 && (
              <button
                type="button"
                onClick={() => setSelectedPedidoIds(new Set())}
                className="px-3 py-1.5 bg-slate-950 hover:bg-slate-800 border border-slate-800 rounded-lg text-xs text-slate-300 hover:text-white transition cursor-pointer whitespace-nowrap"
              >
                Limpiar selección
              </button>
            )}
            <button
              type="button"
              onClick={handleExportSelected}
              disabled={selectedCount === 0}
              className={`inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-xs font-semibold transition whitespace-nowrap ${
                selectedCount > 0
                  ? 'bg-blue-600 hover:bg-blue-500 text-white cursor-pointer shadow-sm'
                  : 'bg-slate-950 border border-slate-800 text-slate-500 cursor-not-allowed'
              }`}
              title={
                selectedCount > 0
                  ? `Exportar ${selectedCount} pedido(s) seleccionado(s) a CSV`
                  : 'Seleccioná al menos un pedido para exportar'
              }
            >
              <span>⬇</span>
              <span>Exportar pedidos ({selectedCount})</span>
            </button>
          </div>
        </div>
      </div>

      {/* Tabla principal de Clientes y Saldos Pendientes */}
      {loading ? (
        <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
          <div className="animate-spin rounded-full h-8 w-8 border-2 border-blue-500 border-t-transparent" />
          <span className="text-sm">Cargando saldos...</span>
        </div>
      ) : error ? (
        <div className="bg-rose-500/10 border border-rose-500/20 text-rose-400 p-4 rounded-xl text-center mb-6">
          {error}
        </div>
      ) : clientes.length === 0 ? (
        <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
          <span className="text-4xl">💵</span>
          <span className="text-sm font-medium text-slate-400">No se encontraron saldos pendientes para mostrar</span>
        </div>
      ) : (
        <div className="bg-slate-900 border border-slate-800 rounded-xl overflow-hidden shadow-md">
          <div className="overflow-x-auto">
            <table className="w-full text-left border-collapse text-xs">
              <thead>
                <tr className="border-b border-slate-800 bg-slate-950/90 text-[11px]">
                  <th className="w-10 px-3 py-3 text-center">
                    <TriStateCheckbox
                      checked={allVisibleSelected}
                      indeterminate={someVisibleSelected}
                      disabled={allVisiblePedidoIds.length === 0}
                      onChange={handleToggleAllPedidos}
                      ariaLabel="Seleccionar todos los pedidos visibles"
                    />
                  </th>
                  <SortableTh
                    label="Cliente / Empresa"
                    active={ordenarPor === 'nombre_empresa' || ordenarPor === 'nombre_cliente'}
                    direction={direccion}
                    onClick={() => handleSortColumn('nombre_empresa')}
                  />
                  <SortableTh
                    label="Creación"
                    active={ordenarPor === 'ultimo_pedido'}
                    direction={direccion}
                    onClick={() => handleSortColumn('ultimo_pedido')}
                  />
                  <SortableTh
                    label="Finalización"
                    active={ordenarPor === 'ultima_finalizacion'}
                    direction={direccion}
                    onClick={() => handleSortColumn('ultima_finalizacion')}
                  />
                  <SortableTh
                    label="Total Pedidos"
                    active={ordenarPor === 'total_pedidos'}
                    direction={direccion}
                    onClick={() => handleSortColumn('total_pedidos')}
                    align="right"
                  />
                  <SortableTh
                    label="Total Pagado"
                    active={ordenarPor === 'total_pagado'}
                    direction={direccion}
                    onClick={() => handleSortColumn('total_pagado')}
                    align="right"
                  />
                  <SortableTh
                    label="Saldo Pendiente"
                    active={ordenarPor === 'saldo_pendiente'}
                    direction={direccion}
                    onClick={() => handleSortColumn('saldo_pendiente')}
                    align="right"
                  />
                  <th className="px-4 py-3 text-right uppercase tracking-wider font-semibold text-slate-400">
                    Acciones
                  </th>
                </tr>
              </thead>

              <tbody className="divide-y divide-slate-800/80">
                {clientes.map((c) => {
                  const isExpanded = expandedClienteId === c.id
                  const pct = Math.min(100, Math.round(c.porcentaje_pagado))
                  const barColor = pct <= 10 ? 'bg-rose-500' : pct <= 50 ? 'bg-amber-500' : 'bg-emerald-500'
                  const pedidoPrincipal = c.pedidos[0] ?? null
                  const pedidosConSaldo = c.pedidos.filter((p) => p.saldo_pendiente > 0)
                  const pedidoFinalizado = c.pedidos.find((p) => p.fecha_finalizacion !== null) ?? null
                  const selectedInCliente = c.pedidos.reduce(
                    (acc, p) => (selectedPedidoIds.has(p.id) ? acc + 1 : acc),
                    0
                  )
                  const allClienteSelected =
                    c.pedidos.length > 0 && selectedInCliente === c.pedidos.length
                  const someClienteSelected =
                    selectedInCliente > 0 && selectedInCliente < c.pedidos.length

                  return (
                    <Fragment key={c.id}>
                      <tr
                        onClick={() => setExpandedClienteId(isExpanded ? null : c.id)}
                        className={`cursor-pointer transition ${
                          isExpanded ? 'bg-blue-500/5' : 'hover:bg-slate-800/40'
                        }`}
                      >
                        <td
                          className="w-10 px-3 py-3.5 text-center"
                          onClick={(e) => e.stopPropagation()}
                        >
                          <TriStateCheckbox
                            checked={allClienteSelected}
                            indeterminate={someClienteSelected}
                            disabled={c.pedidos.length === 0}
                            onChange={() => handleToggleClientePedidos(c)}
                            ariaLabel={`Seleccionar pedidos de ${c.nombre_empresa || c.nombre_cliente}`}
                          />
                        </td>
                        <td className="px-4 py-3.5">
                          <div className="text-[11px] font-bold uppercase tracking-wider text-blue-400">
                            {c.nombre_empresa || 'Empresa no especificada'}
                          </div>
                          <div className="text-sm font-bold text-white leading-tight mt-0.5">
                            {c.nombre_cliente || 'Cliente sin nombre'}
                          </div>
                          {c.email && (
                            <div className="text-[11px] text-slate-400 mt-0.5">✉️ {c.email}</div>
                          )}
                        </td>

                        <td className="px-4 py-3.5 font-mono text-slate-300 whitespace-nowrap">
                          <div>{formatDate(c.ultimo_pedido_at)}</div>
                          {pedidoPrincipal && (
                            <span className="text-[10px] text-slate-500">
                              {pedidoPrincipal.codigo}
                              {c.cantidad_pedidos > 1 ? ` (+${c.cantidad_pedidos - 1})` : ''}
                            </span>
                          )}
                        </td>

                        <td className="px-4 py-3.5 font-mono whitespace-nowrap">
                          {c.ultima_finalizacion_at ? (
                            <div>
                              <span className="text-slate-200">{formatDate(c.ultima_finalizacion_at)}</span>
                              {pedidoFinalizado && (
                                <span
                                  className={`block w-fit mt-1 px-1.5 py-0.5 rounded border text-[9px] font-sans font-semibold uppercase ${estadoBadgeClass(
                                    pedidoFinalizado.estado
                                  )}`}
                                >
                                  {estadoLabel(pedidoFinalizado.estado)}
                                </span>
                              )}
                            </div>
                          ) : (
                            <span className="text-slate-500">—</span>
                          )}
                        </td>

                        <td className="px-4 py-3.5 text-right font-mono font-bold text-white whitespace-nowrap">
                          {formatCurrency(c.total_pedidos)}
                        </td>

                        <td className="px-4 py-3.5 text-right whitespace-nowrap">
                          <div className="font-mono font-bold text-emerald-400">
                            {formatCurrency(c.total_pagado)}
                          </div>
                          {c.total_pedidos > 0 && (
                            <div className="mt-1.5 ml-auto w-24">
                              <div className="w-full bg-slate-800 rounded-full h-1.5 overflow-hidden">
                                <div
                                  className={`h-1.5 rounded-full ${barColor}`}
                                  style={{ width: `${pct}%` }}
                                />
                              </div>
                              <span className="text-[9px] text-slate-400">{pct}%</span>
                            </div>
                          )}
                        </td>

                        <td className="px-4 py-3.5 text-right font-mono font-bold text-amber-500 whitespace-nowrap">
                          {formatCurrency(c.saldo_pendiente)}
                        </td>

                        <td
                          className="px-4 py-3.5 text-right whitespace-nowrap"
                          onClick={(e) => e.stopPropagation()}
                        >
                          <div className="inline-flex items-center gap-2">
                            {canRegisterPayment && pedidosConSaldo.length > 0 && (
                              <button
                                type="button"
                                onClick={() => {
                                  if (pedidosConSaldo.length === 1) {
                                    handleOpenPaymentModal(pedidosConSaldo[0].id)
                                  } else {
                                    setExpandedClienteId(c.id)
                                  }
                                }}
                                disabled={
                                  pedidosConSaldo.length === 1 &&
                                  loadingPaymentPedidoId === pedidosConSaldo[0].id
                                }
                                className="inline-flex h-8 px-2.5 items-center justify-center gap-1 rounded-lg bg-emerald-600/15 hover:bg-emerald-600/25 border border-emerald-500/30 text-emerald-400 hover:text-emerald-300 text-xs font-semibold transition cursor-pointer disabled:opacity-50"
                                title={
                                  pedidosConSaldo.length === 1
                                    ? `Cargar cobro en ${pedidosConSaldo[0].codigo}`
                                    : `Desplegar los ${pedidosConSaldo.length} pedidos con saldo para cargar cobro`
                                }
                              >
                                {pedidosConSaldo.length === 1 &&
                                loadingPaymentPedidoId === pedidosConSaldo[0].id
                                  ? '...'
                                  : '💵 Cobrar'}
                              </button>
                            )}
                            {pedidoPrincipal && (
                              <button
                                type="button"
                                onClick={() => handleOpenPedidoModal(pedidoPrincipal.id)}
                                disabled={loadingPedidoId === pedidoPrincipal.id}
                                className="inline-flex h-8 px-2.5 items-center justify-center gap-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-blue-400 hover:text-blue-300 text-xs font-semibold transition cursor-pointer disabled:opacity-50"
                                title={`Ver pedido ${pedidoPrincipal.codigo}`}
                              >
                                {loadingPedidoId === pedidoPrincipal.id ? '...' : '👁️ Ver'}
                              </button>
                            )}
                            <button
                              type="button"
                              onClick={() => setExpandedClienteId(isExpanded ? null : c.id)}
                              className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-slate-400 hover:text-white hover:bg-slate-800 transition cursor-pointer"
                              aria-label={isExpanded ? 'Contraer detalle' : 'Expandir detalle'}
                            >
                              <span
                                className={`text-xs transition-transform duration-200 ${
                                  isExpanded ? 'rotate-180' : ''
                                }`}
                              >
                                ▼
                              </span>
                            </button>
                          </div>
                        </td>
                      </tr>

                      {/* Detalle desplegable: Pedidos + Últimos Movimientos */}
                      {isExpanded && (() => {
                        const pedidosOrdenados = sortPedidos(c.pedidos)
                        const pagosOrdenados = sortPagos(c.pagos)
                        const displayedHistory = pagosOrdenados.slice(0, 5)

                        return (
                          <tr>
                            <td colSpan={8} className="bg-slate-950/40 p-5 space-y-5">
                              {/* Pedidos del cliente */}
                              <div className="space-y-2">
                                <h4 className="text-[10px] uppercase font-bold tracking-wider text-slate-500">
                                  Pedidos del cliente ({pedidosOrdenados.length})
                                </h4>
                                <div className="overflow-x-auto rounded-lg border border-slate-800 bg-slate-950/50">
                                  <table className="w-full text-left border-collapse text-xs">
                                    <thead>
                                      <tr className="border-b border-slate-800 bg-slate-950 text-[11px]">
                                        <th className="w-10 px-3 py-2.5 text-center">
                                          <TriStateCheckbox
                                            checked={allClienteSelected}
                                            indeterminate={someClienteSelected}
                                            disabled={c.pedidos.length === 0}
                                            onChange={() => handleToggleClientePedidos(c)}
                                            ariaLabel={`Seleccionar todos los pedidos de ${c.nombre_empresa || c.nombre_cliente}`}
                                          />
                                        </th>
                                        <th className="px-4 py-2.5 uppercase tracking-wider font-semibold text-slate-400">
                                          Pedido
                                        </th>
                                        <th className="px-4 py-2.5 uppercase tracking-wider font-semibold text-slate-400">
                                          Estado
                                        </th>
                                        <SortableTh
                                          label="Creación"
                                          active={pedidosSort.field === 'created_at'}
                                          direction={pedidosSort.dir}
                                          onClick={() => handleTogglePedidosSort('created_at')}
                                        />
                                        <SortableTh
                                          label="Finalización"
                                          active={pedidosSort.field === 'fecha_finalizacion'}
                                          direction={pedidosSort.dir}
                                          onClick={() => handleTogglePedidosSort('fecha_finalizacion')}
                                        />
                                        <th className="px-4 py-2.5 text-right uppercase tracking-wider font-semibold text-slate-400">
                                          Total
                                        </th>
                                        <th className="px-4 py-2.5 text-right uppercase tracking-wider font-semibold text-slate-400">
                                          Saldo
                                        </th>
                                        <th className="px-4 py-2.5 text-right uppercase tracking-wider font-semibold text-slate-400">
                                          Acciones
                                        </th>
                                      </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-800/70 text-slate-300">
                                      {pedidosOrdenados.map((p) => (
                                        <tr key={p.id} className="hover:bg-slate-900/40">
                                          <td
                                            className="w-10 px-3 py-2.5 text-center"
                                            onClick={(e) => e.stopPropagation()}
                                          >
                                            <TriStateCheckbox
                                              checked={selectedPedidoIds.has(p.id)}
                                              onChange={() => handleTogglePedido(p.id)}
                                              ariaLabel={`Seleccionar pedido ${p.codigo}`}
                                            />
                                          </td>
                                          <td className="px-4 py-2.5 font-semibold text-white whitespace-nowrap">
                                            {p.codigo}
                                          </td>
                                          <td className="px-4 py-2.5 whitespace-nowrap">
                                            <span
                                              className={`inline-flex px-2 py-0.5 rounded border text-[10px] font-semibold ${estadoBadgeClass(
                                                p.estado
                                              )}`}
                                            >
                                              {estadoLabel(p.estado)}
                                            </span>
                                          </td>
                                          <td className="px-4 py-2.5 font-mono text-slate-300 whitespace-nowrap">
                                            {formatDate(p.created_at)}
                                          </td>
                                          <td className="px-4 py-2.5 font-mono text-slate-300 whitespace-nowrap">
                                            {formatDate(p.fecha_finalizacion)}
                                          </td>
                                          <td className="px-4 py-2.5 text-right font-mono text-slate-200 whitespace-nowrap">
                                            {formatCurrency(p.precio)}
                                          </td>
                                          <td className="px-4 py-2.5 text-right font-mono font-bold whitespace-nowrap">
                                            <span className={p.saldo_pendiente > 0 ? 'text-amber-500' : 'text-emerald-400'}>
                                              {formatCurrency(p.saldo_pendiente)}
                                            </span>
                                          </td>
                                          <td className="px-4 py-2.5 text-right whitespace-nowrap">
                                            <div className="inline-flex items-center gap-1.5">
                                              {canRegisterPayment && p.saldo_pendiente > 0 && (
                                                <button
                                                  type="button"
                                                  onClick={() => handleOpenPaymentModal(p.id)}
                                                  disabled={loadingPaymentPedidoId === p.id}
                                                  className="inline-flex h-7 px-2 items-center justify-center gap-1 rounded-lg bg-emerald-600/15 hover:bg-emerald-600/25 border border-emerald-500/30 text-emerald-400 hover:text-emerald-300 text-xs font-semibold transition cursor-pointer disabled:opacity-50"
                                                  title={`Cargar cobro en ${p.codigo}`}
                                                >
                                                  {loadingPaymentPedidoId === p.id ? '...' : '💵 Cobrar'}
                                                </button>
                                              )}
                                              <button
                                                type="button"
                                                onClick={() => handleOpenPedidoModal(p.id)}
                                                disabled={loadingPedidoId === p.id}
                                                className="inline-flex h-7 px-2 items-center justify-center rounded-lg bg-slate-800 hover:bg-slate-700 text-blue-400 hover:text-blue-300 text-xs font-semibold transition cursor-pointer disabled:opacity-50"
                                                title={`Ver pedido ${p.codigo}`}
                                              >
                                                {loadingPedidoId === p.id ? '...' : '👁️'}
                                              </button>
                                            </div>
                                          </td>
                                        </tr>
                                      ))}
                                    </tbody>
                                  </table>
                                </div>
                              </div>

                              {/* Últimos Cobros */}
                              <div className="space-y-2">
                                <h4 className="text-[10px] uppercase font-bold tracking-wider text-slate-500">
                                  Últimos Movimientos del Saldo ({displayedHistory.length} de {pagosOrdenados.length})
                                </h4>

                                {pagosOrdenados.length === 0 ? (
                                  <p className="text-xs text-slate-500 italic">
                                    Este cliente no registra cobros todavía.
                                  </p>
                                ) : (
                                  <>
                                    <div className="overflow-x-auto rounded-lg border border-slate-800 bg-slate-950/50">
                                      <table className="w-full text-left border-collapse text-xs">
                                        <thead>
                                          <tr className="border-b border-slate-800 bg-slate-950 text-[11px]">
                                            <SortableTh
                                              label="Fecha"
                                              active={true}
                                              direction={pagosSortDir}
                                              onClick={() =>
                                                setPagosSortDir((prev) => (prev === 'desc' ? 'asc' : 'desc'))
                                              }
                                            />
                                            <th className="px-4 py-3 uppercase tracking-wider font-semibold text-slate-400">
                                              Tipo / Ref
                                            </th>
                                            <th className="px-4 py-3 uppercase tracking-wider font-semibold text-slate-400">
                                              Detalle
                                            </th>
                                            <th className="px-4 py-3 uppercase tracking-wider font-semibold text-slate-400">
                                              Medio / Registrador
                                            </th>
                                            <th className="px-4 py-3 text-right uppercase tracking-wider font-semibold text-slate-400">
                                              Importe
                                            </th>
                                          </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-800/70 text-slate-300">
                                          {displayedHistory.map((pago) => renderPagoRow(pago, true))}
                                        </tbody>
                                      </table>
                                    </div>

                                    {pagosOrdenados.length > 5 && (
                                      <div className="flex justify-center pt-2">
                                        <button
                                          type="button"
                                          onClick={() => handleOpenHistoryModal(c)}
                                          className="px-4 py-1.5 bg-slate-800 hover:bg-slate-700 text-blue-400 hover:text-blue-300 font-semibold text-xs rounded-lg transition cursor-pointer"
                                        >
                                          Ver historial completo / Pagos anteriores ➔
                                        </button>
                                      </div>
                                    )}
                                  </>
                                )}
                              </div>
                            </td>
                          </tr>
                        )
                      })()}
                    </Fragment>
                  )
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Modal de Historial Completo usando Modal + ModalContext */}
      <Modal
        id={SALDOS_HISTORY_MODAL_ID}
        onClose={() => historyModal.close()}
        className="max-w-4xl"
      >
        {selectedClienteForHistory && (
          <div>
            <span className="text-xs font-bold uppercase tracking-wider text-blue-400 block mb-0.5 text-left">
              {selectedClienteForHistory.nombre_empresa || 'Empresa no especificada'}
            </span>
            <h2 className="text-xl font-bold text-white mb-1 text-left">
              Historial de Saldos: {selectedClienteForHistory.nombre_cliente}
            </h2>
            <p className="text-xs text-slate-400 mb-5 text-left">
              Registro de cargos por pedidos y cobros históricos registrados.
            </p>

            <div className="grid grid-cols-3 gap-4 p-4 rounded-xl border border-slate-800/80 bg-slate-950/40 mb-6 text-left">
              <div>
                <span className="text-[10px] text-slate-500 uppercase font-bold block mb-1">Total Pedidos</span>
                <span className="text-sm md:text-base font-bold text-white font-mono">
                  {formatCurrency(selectedClienteForHistory.total_pedidos)}
                </span>
              </div>
              <div>
                <span className="text-[10px] text-slate-500 uppercase font-bold block mb-1">Total Cobrado</span>
                <span className="text-sm md:text-base font-bold text-emerald-400 font-mono">
                  {formatCurrency(selectedClienteForHistory.total_pagado)}
                </span>
              </div>
              <div>
                <span className="text-[10px] text-slate-500 uppercase font-bold block mb-1">Saldo Pendiente</span>
                <span className="text-sm md:text-base font-bold font-mono text-amber-500">
                  {formatCurrency(selectedClienteForHistory.saldo_pendiente)}
                </span>
              </div>
            </div>

            <div className="space-y-3 text-left">
              <h3 className="text-xs font-bold text-slate-400 uppercase tracking-wider">Historial de Transacciones</h3>
              <div className="overflow-x-auto rounded-lg border border-slate-800 bg-slate-950/20 max-h-[40vh] overflow-y-auto">
                <table className="w-full text-left border-collapse text-xs">
                  <thead className="sticky top-0 z-10">
                    <tr className="border-b border-slate-800 bg-slate-950 text-[11px]">
                      <SortableTh
                        label="Fecha"
                        active={true}
                        direction={pagosSortDir}
                        onClick={() => setPagosSortDir((prev) => (prev === 'desc' ? 'asc' : 'desc'))}
                      />
                      <th className="px-4 py-3 uppercase tracking-wider font-semibold text-slate-400">Tipo / Ref</th>
                      <th className="px-4 py-3 uppercase tracking-wider font-semibold text-slate-400">Detalle</th>
                      <th className="px-4 py-3 uppercase tracking-wider font-semibold text-slate-400">
                        Medio de Pago / Registrador
                      </th>
                      <th className="px-4 py-3 text-right uppercase tracking-wider font-semibold text-slate-400">
                        Importe
                      </th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-800/70 text-slate-300">
                    {sortPagos(selectedClienteForHistory.pagos).map((pago) => renderPagoRow(pago, false))}
                  </tbody>
                </table>
              </div>
            </div>

            <div className="flex items-center justify-end pt-4 border-t border-slate-800 mt-6">
              <button
                type="button"
                onClick={() => historyModal.close()}
                className="px-4 py-2 rounded-lg text-sm text-slate-400 hover:text-white hover:bg-slate-800 transition cursor-pointer"
              >
                Cerrar
              </button>
            </div>
          </div>
        )}
      </Modal>

      {/* Modal de Detalle del Pedido (usa Modal/Modal.tsx + ModalContext) */}
      <PedidoDetailModal
        pedido={selectedPedido}
        isOpen={!!selectedPedido}
        onClose={() => setSelectedPedido(null)}
        canChangeStatus={canEditPedido}
        canEditDescription={canEditPedido}
        clientShippingOnly={isVendedor}
        onUpdatePedido={(updated) => {
          setSelectedPedido(updated)
          loadData()
        }}
      />

      {/* Modal de Gestión y Carga de Cobros */}
      <PaymentModal
        isOpen={!!selectedPedidoForPayment}
        pedido={selectedPedidoForPayment}
        currentUser={currentUser}
        onClose={() => setSelectedPedidoForPayment(null)}
        onPaymentUpdated={(updated) => {
          if (updated) {
            setSelectedPedidoForPayment(updated)
          }
          loadData()
        }}
      />
    </div>
  )
}

export default function SaldosPage() {
  return (
    <RoleGuard allowedRoles={['vendedor', 'admin', 'encargado', 'encargada', 'supervisor']}>
      <SaldosContent />
    </RoleGuard>
  )
}
