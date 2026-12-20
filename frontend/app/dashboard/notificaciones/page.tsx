'use client'

import { useCallback, useEffect, useState } from 'react'
import { useRouter } from 'next/navigation'
import RoleGuard from '@/components/RoleGuard'
import {
  fetchNotificaciones,
  formatTiempoRelativo,
  marcarNotificacionLeida,
  marcarTodasNotificacionesLeidas,
  type NotificacionItem,
} from '@/lib/notificaciones'

function NotificacionesContent() {
  const router = useRouter()
  const [items, setItems] = useState<NotificacionItem[]>([])
  const [noLeidas, setNoLeidas] = useState(0)
  const [soloNoLeidas, setSoloNoLeidas] = useState(false)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [markingAll, setMarkingAll] = useState(false)

  const loadData = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const res = await fetchNotificaciones({ limit: 100, solo_no_leidas: soloNoLeidas })
      setItems(res.data)
      setNoLeidas(res.no_leidas)
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al cargar las notificaciones')
    } finally {
      setLoading(false)
    }
  }, [soloNoLeidas])

  useEffect(() => {
    loadData()
  }, [loadData])

  const handleMarcarLeida = async (item: NotificacionItem) => {
    if (item.leida) return
    try {
      const res = await marcarNotificacionLeida(item.id)
      setNoLeidas(res.no_leidas)
      setItems((prev) =>
        soloNoLeidas
          ? prev.filter((n) => n.id !== item.id)
          : prev.map((n) =>
              n.id === item.id ? { ...n, leida: true, leida_at: res.data.leida_at } : n
            )
      )
    } catch {
      // Ignorar fallo puntual
    }
  }

  const handleMarcarTodas = async () => {
    if (markingAll || noLeidas === 0) return
    setMarkingAll(true)
    try {
      await marcarTodasNotificacionesLeidas()
      setNoLeidas(0)
      setItems((prev) => (soloNoLeidas ? [] : prev.map((n) => ({ ...n, leida: true }))))
    } finally {
      setMarkingAll(false)
    }
  }

  const handleAbrirDestino = async (item: NotificacionItem) => {
    if (!item.leida) {
      await handleMarcarLeida(item)
    }
    router.push(item.tipo === 'cobro_registrado' ? '/dashboard/cobros' : '/dashboard/pedidos')
  }

  return (
    <div className="dashboard-container">
      {/* Barra superior de filtros y acciones */}
      <div className="bg-slate-900 border border-slate-800 rounded-xl p-4 mb-6 shadow-md flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => setSoloNoLeidas(false)}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition ${
              !soloNoLeidas
                ? 'bg-blue-600 text-white'
                : 'bg-slate-950 text-slate-400 hover:text-white border border-slate-800'
            }`}
          >
            Todas
          </button>
          <button
            type="button"
            onClick={() => setSoloNoLeidas(true)}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition flex items-center gap-2 ${
              soloNoLeidas
                ? 'bg-blue-600 text-white'
                : 'bg-slate-950 text-slate-400 hover:text-white border border-slate-800'
            }`}
          >
            <span>No leídas</span>
            {noLeidas > 0 && (
              <span className="px-1.5 py-0.5 rounded-full bg-rose-500 text-white text-[10px] font-bold">
                {noLeidas}
              </span>
            )}
          </button>
        </div>

        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={loadData}
            className="px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-950 hover:bg-slate-800 text-slate-300 border border-slate-800 transition"
          >
            Actualizar
          </button>
          {noLeidas > 0 && (
            <button
              type="button"
              onClick={handleMarcarTodas}
              disabled={markingAll}
              className="px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-800 hover:bg-slate-700 text-blue-400 hover:text-blue-300 disabled:opacity-50 transition"
            >
              Marcar todas como leídas
            </button>
          )}
        </div>
      </div>

      {/* Listado */}
      {loading ? (
        <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
          <div className="animate-spin rounded-full h-8 w-8 border-2 border-blue-500 border-t-transparent" />
          <span className="text-sm">Cargando notificaciones...</span>
        </div>
      ) : error ? (
        <div className="bg-rose-500/10 border border-rose-500/20 text-rose-400 p-4 rounded-xl text-center">
          {error}
        </div>
      ) : items.length === 0 ? (
        <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-2 bg-slate-900/50 border border-slate-800 rounded-xl">
          <span className="text-3xl">🔔</span>
          <span className="text-sm font-medium">
            {soloNoLeidas ? 'No tenés notificaciones sin leer' : 'Todavía no hay notificaciones'}
          </span>
        </div>
      ) : (
        <div className="bg-slate-900 border border-slate-800 rounded-xl overflow-hidden divide-y divide-slate-800/80 shadow-md">
          {items.map((item) => {
            const isCobro = item.tipo === 'cobro_registrado'
            const origenTN = item.metadata?.origen === 'tiendanube'

            return (
              <div
                key={item.id}
                className={`p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 transition ${
                  !item.leida ? 'bg-blue-500/5' : 'hover:bg-slate-950/30'
                }`}
              >
                <div className="flex items-start gap-3 min-w-0">
                  <span
                    className={`mt-0.5 w-9 h-9 rounded-lg flex items-center justify-center text-base shrink-0 border ${
                      isCobro
                        ? 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20'
                        : 'bg-blue-500/10 text-blue-400 border-blue-500/20'
                    }`}
                  >
                    {isCobro ? '💵' : '📦'}
                  </span>

                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      {!item.leida && (
                        <span className="w-2 h-2 rounded-full bg-rose-500 shrink-0" />
                      )}
                      <h3 className={`text-sm ${!item.leida ? 'font-bold text-white' : 'font-semibold text-slate-300'}`}>
                        {item.titulo}
                      </h3>
                      {origenTN && (
                        <span className="px-1.5 py-0.5 rounded text-[10px] font-bold uppercase bg-indigo-500/15 text-indigo-300 border border-indigo-500/25">
                          Tiendanube
                        </span>
                      )}
                    </div>
                    <p className="text-xs text-slate-400 mt-1">{item.mensaje}</p>
                    <span className="text-[11px] text-slate-500 mt-1 block">
                      {formatTiempoRelativo(item.created_at)}
                    </span>
                  </div>
                </div>

                <div className="flex items-center gap-2 shrink-0 self-end sm:self-center">
                  {!item.leida && (
                    <button
                      type="button"
                      onClick={() => handleMarcarLeida(item)}
                      className="px-2.5 py-1.5 rounded-lg text-xs font-medium text-slate-300 hover:text-white bg-slate-950 hover:bg-slate-800 border border-slate-800 transition"
                    >
                      Marcar leída
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => handleAbrirDestino(item)}
                    className="px-2.5 py-1.5 rounded-lg text-xs font-semibold text-blue-400 hover:text-blue-300 bg-slate-800/80 hover:bg-slate-800 transition"
                  >
                    {isCobro ? 'Ver cobros' : 'Ver pedidos'}
                  </button>
                </div>
              </div>
            )
          })}
        </div>
      )}
    </div>
  )
}

export default function NotificacionesPage() {
  return (
    <RoleGuard allowedRoles={['admin']}>
      <NotificacionesContent />
    </RoleGuard>
  )
}
