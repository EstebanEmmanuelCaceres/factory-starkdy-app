'use client'

import { Suspense, useCallback, useEffect, useState } from 'react'
import { useRouter, useSearchParams } from 'next/navigation'
import { getStoredUser, type User } from '@/lib/auth'
import NotificacionesConfigPanel from '@/components/NotificacionesConfigPanel'
import {
  emitOpenNotificacionEntity,
  fetchNotificaciones,
  formatTiempoRelativo,
  getNotificacionTipoUi,
  marcarNotificacionLeida,
  marcarTodasNotificacionesLeidas,
  NOTIFICACIONES_UPDATED_EVENT,
  type NotificacionItem,
} from '@/lib/notificaciones'

type ActiveTab = 'bandeja' | 'configuracion'

function NotificacionesContent() {
  const router = useRouter()
  const searchParams = useSearchParams()
  const [user, setUser] = useState<User | null>(null)
  const [checkedAuth, setCheckedAuth] = useState(false)

  const [items, setItems] = useState<NotificacionItem[]>([])
  const [noLeidas, setNoLeidas] = useState(0)
  const [soloNoLeidas, setSoloNoLeidas] = useState(false)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [markingAll, setMarkingAll] = useState(false)

  useEffect(() => {
    const stored = getStoredUser()
    if (!stored) {
      router.push('/login')
      return
    }
    setUser(stored)
    setCheckedAuth(true)
  }, [router])

  const isAdmin = user?.role === 'admin'
  const tabParam = searchParams.get('tab')
  const [activeTab, setActiveTab] = useState<ActiveTab>('bandeja')

  // Solo el rol admin puede acceder a la pestaña de configuración; para el resto se ignora cualquier parámetro
  useEffect(() => {
    if (!checkedAuth) return
    if (isAdmin && tabParam === 'configuracion') {
      setActiveTab('configuracion')
    } else if (!isAdmin) {
      setActiveTab('bandeja')
    }
  }, [checkedAuth, isAdmin, tabParam])

  const loadData = useCallback(async () => {
    if (!checkedAuth) return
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
  }, [checkedAuth, soloNoLeidas])

  useEffect(() => {
    if (activeTab === 'bandeja') {
      loadData()
    }
  }, [activeTab, loadData])

  // Sincronizar si la campanita marcó notificaciones como leídas mientras estamos en esta página
  useEffect(() => {
    const onExternalUpdate = () => {
      if (activeTab === 'bandeja') {
        loadData()
      }
    }
    window.addEventListener(NOTIFICACIONES_UPDATED_EVENT, onExternalUpdate)
    return () => window.removeEventListener(NOTIFICACIONES_UPDATED_EVENT, onExternalUpdate)
  }, [activeTab, loadData])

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

  const handleAbrirDetalle = async (item: NotificacionItem) => {
    if (!item.leida) {
      await handleMarcarLeida(item)
    }
    const opened = emitOpenNotificacionEntity(item)
    if (!opened) {
      router.push(item.tipo === 'cobro_registrado' ? '/dashboard/cobros' : '/dashboard/pedidos')
    }
  }

  const handleSelectTab = (tab: ActiveTab) => {
    if (tab === 'configuracion' && !isAdmin) return
    setActiveTab(tab)
    const nextUrl =
      tab === 'configuracion'
        ? '/dashboard/notificaciones?tab=configuracion'
        : '/dashboard/notificaciones'
    router.replace(nextUrl, { scroll: false })
  }

  if (!checkedAuth) {
    return (
      <div className="flex items-center justify-center min-h-[40vh]">
        <div className="animate-pulse text-slate-400 text-sm">Cargando...</div>
      </div>
    )
  }

  return (
    <div className="dashboard-container">
      {/* Pestañas visibles únicamente para administradores */}
      {isAdmin && (
        <div className="mb-5 flex items-center gap-2 border-b border-slate-800 pb-3">
          <button
            type="button"
            onClick={() => handleSelectTab('bandeja')}
            className={`px-4 py-2 rounded-xl text-xs font-semibold transition ${
              activeTab === 'bandeja'
                ? 'bg-blue-600 text-white shadow-sm'
                : 'bg-slate-900 text-slate-400 hover:text-white border border-slate-800'
            }`}
          >
            Mis notificaciones
          </button>
          <button
            type="button"
            onClick={() => handleSelectTab('configuracion')}
            className={`px-4 py-2 rounded-xl text-xs font-semibold transition ${
              activeTab === 'configuracion'
                ? 'bg-blue-600 text-white shadow-sm'
                : 'bg-slate-900 text-slate-400 hover:text-white border border-slate-800'
            }`}
          >
            Configuración por rol y usuario
          </button>
        </div>
      )}

      {isAdmin && activeTab === 'configuracion' ? (
        <NotificacionesConfigPanel currentUser={user} />
      ) : (
        <>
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
                const ui = getNotificacionTipoUi(item.tipo, item.entidad_tipo)
                const origenTN = item.metadata?.origen === 'tiendanube'

                return (
                  <div
                    key={item.id}
                    onClick={() => handleAbrirDetalle(item)}
                    role="button"
                    tabIndex={0}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault()
                        handleAbrirDetalle(item)
                      }
                    }}
                    className={`p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 transition cursor-pointer ${
                      !item.leida ? 'bg-blue-500/5 hover:bg-blue-500/10' : 'hover:bg-slate-950/40'
                    }`}
                  >
                    <div className="flex items-start gap-3 min-w-0">
                      <span
                        className={`mt-0.5 w-9 h-9 rounded-lg flex items-center justify-center text-base shrink-0 border ${ui.iconContainerClass}`}
                        title={ui.label}
                      >
                        {ui.icon}
                      </span>

                      <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                          {!item.leida && (
                            <span className="w-2 h-2 rounded-full bg-rose-500 shrink-0" />
                          )}
                          <h3 className={`text-sm ${!item.leida ? 'font-bold text-white' : 'font-semibold text-slate-300'}`}>
                            {item.titulo}
                          </h3>
                          <span
                            className={`px-1.5 py-0.5 rounded text-[10px] font-bold border ${ui.badgeClass}`}
                          >
                            {ui.label}
                          </span>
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

                    <div
                      className="flex items-center gap-2 shrink-0 self-end sm:self-center"
                      onClick={(e) => e.stopPropagation()}
                    >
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
                        onClick={() => handleAbrirDetalle(item)}
                        className="px-2.5 py-1.5 rounded-lg text-xs font-semibold text-blue-400 hover:text-blue-300 bg-slate-800/80 hover:bg-slate-800 transition"
                      >
                        {ui.actionLabel}
                      </button>
                    </div>
                  </div>
                )
              })}
            </div>
          )}
        </>
      )}
    </div>
  )
}

export default function NotificacionesPage() {
  return (
    <Suspense
      fallback={
        <div className="flex items-center justify-center min-h-[40vh]">
          <div className="animate-pulse text-slate-400 text-sm">Cargando notificaciones...</div>
        </div>
      }
    >
      <NotificacionesContent />
    </Suspense>
  )
}
