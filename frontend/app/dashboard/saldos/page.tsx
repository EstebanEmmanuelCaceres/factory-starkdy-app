'use client'

import { useCallback, useEffect, useState } from 'react'
import RoleGuard from '@/components/RoleGuard'
import Modal from '@/components/Modal'
import {
  fetchSaldosPendientes,
  type ClienteSaldoPendiente,
  type PagoSaldoPendiente,
  type SaldosPendientesOrdenarPor,
  type SaldosPendientesResumen,
} from '@/lib/clientes'

const ORDENAR_OPCIONES: { value: SaldosPendientesOrdenarPor; label: string }[] = [
  { value: 'saldo_pendiente', label: 'Saldo pendiente' },
  { value: 'total_pedidos', label: 'Total pedidos' },
  { value: 'total_pagado', label: 'Total pagado' },
  { value: 'porcentaje_pagado', label: '% cobrado' },
  { value: 'ultimo_pedido', label: 'Último pedido' },
  { value: 'nombre_empresa', label: 'Empresa' },
  { value: 'nombre_cliente', label: 'Nombre cliente' },
]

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
  const [ordenarPor, setOrdenarPor] = useState<SaldosPendientesOrdenarPor>('saldo_pendiente')
  const [direccion, setDireccion] = useState<'asc' | 'desc'>('desc')
  const [expandedClienteId, setExpandedClienteId] = useState<number | null>(null)

  // Modal de Historial Completo / Pagos Anteriores
  const [isHistoryModalOpen, setIsHistoryModalOpen] = useState(false)
  const [selectedClienteForHistory, setSelectedClienteForHistory] = useState<ClienteSaldoPendiente | null>(null)

  useEffect(() => {
    const timer = setTimeout(() => setDebouncedSearch(searchQuery.trim()), 300)
    return () => clearTimeout(timer)
  }, [searchQuery])

  const loadData = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const response = await fetchSaldosPendientes({
        search: debouncedSearch || undefined,
        ordenar_por: ordenarPor,
        direccion,
      })
      setClientes(response.data)
      setResumen(response.resumen)
    } catch (err: unknown) {
      const message = err instanceof Error ? err.message : 'Error al cargar los saldos'
      setError(message)
    } finally {
      setLoading(false)
    }
  }, [debouncedSearch, ordenarPor, direccion])

  useEffect(() => {
    loadData()
  }, [loadData])

  const formatTransactionDate = (dateStr: string | null) => {
    if (!dateStr) return '-'
    const isoStr = dateStr.includes(' ') && !dateStr.includes('T') ? dateStr.replace(' ', 'T') : dateStr
    const d = new Date(isoStr)
    if (isNaN(d.getTime())) return dateStr
    return d.toLocaleDateString('es-AR')
  }

  const formatCurrency = (amount: number) => {
    return `$ ${amount.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
  }

  const renderPagoRow = (pago: PagoSaldoPendiente, compact: boolean) => {
    const py = compact ? 'py-2.5' : 'py-3'
    return (
      <tr key={`pago-${pago.id}`} className="hover:bg-slate-900/30">
        <td className={`px-4 ${py} font-mono text-slate-400`}>
          {formatTransactionDate(pago.fecha_pago)}
        </td>
        <td className={`px-4 ${py}`}>
          <span className="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold uppercase bg-emerald-500/10 text-emerald-400 border border-emerald-500/20">
            Cobro
          </span>
          <span className="ml-2 font-semibold text-slate-200">{pago.pedido_codigo}</span>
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
        <td className={`px-4 ${py} text-right font-bold font-mono text-emerald-400`}>
          - {formatCurrency(pago.monto)}
        </td>
      </tr>
    )
  }

  return (
    <div className="dashboard-container">
      {/* Buscador, Ordenamiento y Resumen */}
      <div className="bg-slate-900 border border-slate-800 rounded-xl p-4 mb-6 shadow-md flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-3 flex-grow">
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
              title={direccion === 'desc' ? 'Orden descendente (mayor a menor)' : 'Orden ascendente (menor a mayor)'}
            >
              {direccion === 'desc' ? '↓ Mayor a menor' : '↑ Menor a mayor'}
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

      {/* Listado de Clientes y Saldos */}
      {loading ? (
        <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
          <div className="animate-spin rounded-full h-8 w-8 border-2 border-blue-500 border-t-transparent"></div>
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
        <div className="space-y-4">
          {clientes.map((c) => {
            const isExpanded = expandedClienteId === c.id
            const pct = Math.min(100, Math.round(c.porcentaje_pagado))
            const barColor = pct <= 10 ? 'bg-rose-500' : pct <= 50 ? 'bg-amber-500' : 'bg-emerald-500'

            return (
              <div
                key={c.id}
                className={`bg-slate-900 border transition-all duration-200 rounded-xl overflow-hidden shadow-md ${
                  isExpanded ? 'border-blue-500/50 ring-1 ring-blue-500/30' : 'border-slate-800 hover:border-slate-700'
                }`}
              >
                {/* Cabecera / Ficha Resumen */}
                <div
                  onClick={() => setExpandedClienteId(isExpanded ? null : c.id)}
                  className="p-5 flex flex-col md:flex-row md:items-center justify-between gap-4 cursor-pointer select-none"
                >
                  <div className="flex-grow">
                    <span className="text-xs font-bold uppercase tracking-wider text-blue-400 block mb-0.5">
                      {c.nombre_empresa || 'Empresa no especificada'}
                    </span>
                    <h3 className="text-base font-bold text-white leading-tight">
                      {c.nombre_cliente || 'Cliente sin nombre'}
                    </h3>
                    {c.email && (
                      <span className="text-xs text-slate-400 block mt-1">
                        ✉️ {c.email}
                      </span>
                    )}
                  </div>

                  {/* Fichas de saldos */}
                  <div className="flex flex-col gap-2">
                    <div className="grid grid-cols-3 gap-4 md:gap-8 bg-slate-950/40 p-3 rounded-lg border border-slate-800/70">
                      <div>
                        <span className="text-[10px] text-slate-500 uppercase font-semibold block mb-0.5">Total Pedidos</span>
                        <span className="text-xs md:text-sm font-bold text-white">{formatCurrency(c.total_pedidos)}</span>
                      </div>
                      <div>
                        <span className="text-[10px] text-slate-500 uppercase font-semibold block mb-0.5">Total Pagado</span>
                        <span className="text-xs md:text-sm font-bold text-emerald-400">{formatCurrency(c.total_pagado)}</span>
                      </div>
                      <div>
                        <span className="text-[10px] text-slate-500 uppercase font-semibold block mb-0.5">Saldo Pendiente</span>
                        <span className="text-xs md:text-sm font-bold text-amber-500">
                          {formatCurrency(c.saldo_pendiente)}
                        </span>
                      </div>
                    </div>
                    {/* Barra de progreso de pago del cliente */}
                    {c.total_pedidos > 0 && (
                      <div className="px-1">
                        <div className="flex justify-between text-[9px] font-semibold text-slate-400 mb-1">
                          <span>Cobrado</span>
                          <span>{pct}%</span>
                        </div>
                        <div className="w-full bg-slate-800 rounded-full h-1.5 overflow-hidden">
                          <div
                            className={`h-1.5 rounded-full transition-all duration-300 ${barColor}`}
                            style={{ width: `${pct}%` }}
                          />
                        </div>
                      </div>
                    )}
                  </div>

                  {/* Indicador de Despliegue */}
                  <div className="flex items-center justify-end md:justify-center w-6">
                    <span className={`text-slate-500 text-xs transition-transform duration-200 transform ${isExpanded ? 'rotate-180' : ''}`}>
                      ▼
                    </span>
                  </div>
                </div>

                {/* Historial Desplegable de Saldos */}
                {isExpanded && (() => {
                  const history = c.pagos
                  const displayedHistory = history.slice(0, 5)

                  return (
                    <div className="border-t border-slate-800 bg-slate-950/30 p-5 space-y-4 animate-in fade-in slide-in-from-top-2 duration-200 text-left">
                      <div className="flex items-center justify-between">
                        <h4 className="text-[10px] uppercase font-bold tracking-wider text-slate-500">
                          Últimos Movimientos del Saldo ({displayedHistory.length} de {history.length})
                        </h4>
                      </div>

                      {history.length === 0 ? (
                        <p className="text-xs text-slate-500 italic">Este cliente no registra cobros todavía.</p>
                      ) : (
                        <>
                          <div className="overflow-x-auto rounded-lg border border-slate-800 bg-slate-950/50">
                            <table className="w-full text-left border-collapse text-xs">
                              <thead>
                                <tr className="border-b border-slate-800 bg-slate-950 text-slate-400 font-semibold uppercase tracking-wider">
                                  <th className="px-4 py-3">Fecha</th>
                                  <th className="px-4 py-3">Tipo / Ref</th>
                                  <th className="px-4 py-3">Detalle</th>
                                  <th className="px-4 py-3">Medio / Registrador</th>
                                  <th className="px-4 py-3 text-right">Importe</th>
                                </tr>
                              </thead>
                              <tbody className="divide-y divide-slate-800/70 text-slate-300">
                                {displayedHistory.map((pago) => renderPagoRow(pago, true))}
                              </tbody>
                            </table>
                          </div>

                          {history.length > 5 && (
                            <div className="flex justify-center pt-2">
                              <button
                                type="button"
                                onClick={() => {
                                  setSelectedClienteForHistory(c)
                                  setIsHistoryModalOpen(true)
                                }}
                                className="px-4 py-1.5 bg-slate-800 hover:bg-slate-700 text-blue-400 hover:text-blue-300 font-semibold text-xs rounded-lg transition"
                              >
                                Ver historial completo / Pagos anteriores ➔
                              </button>
                            </div>
                          )}
                        </>
                      )}
                    </div>
                  )
                })()}
              </div>
            )
          })}
        </div>
      )}

      {/* Modal de Historial Completo / Pagos Anteriores */}
      <Modal
        isOpen={isHistoryModalOpen && !!selectedClienteForHistory}
        onClose={() => setIsHistoryModalOpen(false)}
        className="max-w-4xl p-6 relative"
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

            {/* Fichas de saldos en el modal */}
            <div className="grid grid-cols-3 gap-4 p-4 rounded-xl border border-slate-800/80 bg-slate-950/40 mb-6 text-left">
              <div>
                <span className="text-[10px] text-slate-500 uppercase font-bold block mb-1">Total Pedidos (Cargos)</span>
                <span className="text-sm md:text-base font-bold text-white font-mono">
                  {formatCurrency(selectedClienteForHistory.total_pedidos)}
                </span>
              </div>
              <div>
                <span className="text-[10px] text-slate-500 uppercase font-bold block mb-1">Total Cobrado (Abonos)</span>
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

            {/* Listado de Pagos Anteriores (Historial completo) */}
            <div className="space-y-3 text-left">
              <h3 className="text-xs font-bold text-slate-400 uppercase tracking-wider">Historial de Transacciones</h3>
              <div className="overflow-x-auto rounded-lg border border-slate-800 bg-slate-950/20 max-h-[40vh] overflow-y-auto">
                <table className="w-full text-left border-collapse text-xs">
                  <thead className="sticky top-0 z-10">
                    <tr className="border-b border-slate-800 bg-slate-950 text-slate-400 font-semibold uppercase tracking-wider">
                      <th className="px-4 py-3">Fecha</th>
                      <th className="px-4 py-3">Tipo / Ref</th>
                      <th className="px-4 py-3">Detalle</th>
                      <th className="px-4 py-3">Medio de Pago / Registrador</th>
                      <th className="px-4 py-3 text-right">Importe</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-800/70 text-slate-300">
                    {selectedClienteForHistory.pagos.map((pago) => renderPagoRow(pago, false))}
                  </tbody>
                </table>
              </div>
            </div>

            <div className="flex items-center justify-end pt-4 border-t border-slate-800 mt-6">
              <button
                type="button"
                onClick={() => setIsHistoryModalOpen(false)}
                className="px-4 py-2 rounded-lg text-sm text-slate-400 hover:text-white hover:bg-slate-800 transition"
              >
                Cerrar
              </button>
            </div>
          </div>
        )}
      </Modal>
    </div>
  )
}

export default function SaldosPage() {
  return (
    <RoleGuard allowedRoles={['vendedor', 'admin', 'encargado', 'supervisor']}>
      <SaldosContent />
    </RoleGuard>
  )
}
