'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { useRouter } from 'next/navigation'
import { type User } from '@/lib/auth'
import {
  emitOpenNotificacionEntity,
  fetchNoLeidasInfo,
  fetchNotificaciones,
  formatTiempoRelativo,
  getNotificacionTipoUi,
  marcarNotificacionLeida,
  marcarTodasNotificacionesLeidas,
  NOTIFICACIONES_UPDATED_EVENT,
  type NotificacionItem,
} from '@/lib/notificaciones'
import { useTabNotificationBadge } from '@/hooks/useTabNotificationBadge'

const POLLING_MS = 30_000
const DROPDOWN_LIMIT = 5

interface NotificacionesBellProps {
  user: User | null
  pageTitle?: string
}

export default function NotificacionesBell({ user, pageTitle }: NotificacionesBellProps) {
  const router = useRouter()
  const isAdmin = user?.role === 'admin'
  const authenticated = Boolean(user)

  const [tiposHabilitados, setTiposHabilitados] = useState<string[]>(
    () => user?.notificaciones_habilitadas ?? []
  )
  const [noLeidas, setNoLeidas] = useState(0)
  const [isOpen, setIsOpen] = useState(false)
  const [loadingList, setLoadingList] = useState(false)
  const [items, setItems] = useState<NotificacionItem[]>([])
  const containerRef = useRef<HTMLDivElement | null>(null)

  // Sincronizar tipos habilitados si /auth/me refresca el usuario
  useEffect(() => {
    if (Array.isArray(user?.notificaciones_habilitadas)) {
      setTiposHabilitados(user.notificaciones_habilitadas)
    }
  }, [user?.notificaciones_habilitadas])

  const hasAccess = authenticated && (isAdmin || tiposHabilitados.length > 0 || noLeidas > 0)

  useTabNotificationBadge(hasAccess ? noLeidas : 0, pageTitle)

  const refreshCount = useCallback(async () => {
    if (!authenticated) return
    try {
      const info = await fetchNoLeidasInfo()
      setNoLeidas(info.no_leidas)
      setTiposHabilitados(info.tipos_habilitados)
    } catch {
      // Silencioso para no interrumpir la navegación si hay un corte momentáneo
    }
  }, [authenticated])

  const loadDropdownAndMarkRead = useCallback(async () => {
    if (!authenticated) return
    setLoadingList(true)
    try {
      const res = await fetchNotificaciones({ limit: DROPDOWN_LIMIT })
      setTiposHabilitados(res.tipos_habilitados)

      const tieneNoLeidas = res.no_leidas > 0 || res.data.some((n) => !n.leida)
      if (tieneNoLeidas) {
        // Al abrir el panel, marcar automáticamente todas las notificaciones no leídas como leídas
        const nowIso = new Date().toISOString()
        setItems(
          res.data.map((n) =>
            n.leida ? n : { ...n, leida: true, leida_at: n.leida_at ?? nowIso }
          )
        )
        setNoLeidas(0)
        try {
          await marcarTodasNotificacionesLeidas()
        } catch {
          // Si falla el backend, restaurar el estado real devuelto
          setItems(res.data)
          setNoLeidas(res.no_leidas)
        }
      } else {
        setItems(res.data)
        setNoLeidas(0)
      }
    } catch {
      // Mantiene el último estado conocido
    } finally {
      setLoadingList(false)
    }
  }, [authenticated])

  // Polling liviano cada 30s + al recuperar foco de la pestaña
  useEffect(() => {
    if (!authenticated) {
      setNoLeidas(0)
      setTiposHabilitados([])
      return
    }

    refreshCount()
    const intervalId = setInterval(refreshCount, POLLING_MS)

    const onVisibility = () => {
      if (document.visibilityState === 'visible') {
        refreshCount()
      }
    }
    const onExternalUpdate = (ev: Event) => {
      const custom = ev as CustomEvent<{ noLeidas?: number }>
      if (typeof custom.detail?.noLeidas === 'number') {
        setNoLeidas(custom.detail.noLeidas)
      } else {
        refreshCount()
      }
    }

    document.addEventListener('visibilitychange', onVisibility)
    window.addEventListener(NOTIFICACIONES_UPDATED_EVENT, onExternalUpdate)

    return () => {
      clearInterval(intervalId)
      document.removeEventListener('visibilitychange', onVisibility)
      window.removeEventListener(NOTIFICACIONES_UPDATED_EVENT, onExternalUpdate)
    }
  }, [authenticated, refreshCount])

  // Cerrar dropdown al hacer clic afuera o apretar Escape
  useEffect(() => {
    if (!isOpen) return

    const onMouseDown = (e: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
        setIsOpen(false)
      }
    }
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setIsOpen(false)
    }

    document.addEventListener('mousedown', onMouseDown)
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('mousedown', onMouseDown)
      document.removeEventListener('keydown', onKeyDown)
    }
  }, [isOpen])

  if (!hasAccess) return null

  const handleToggle = () => {
    const next = !isOpen
    setIsOpen(next)
    if (next) {
      loadDropdownAndMarkRead()
    }
  }

  const handleItemClick = async (item: NotificacionItem) => {
    if (!item.leida) {
      try {
        const res = await marcarNotificacionLeida(item.id)
        setItems((prev) =>
          prev.map((n) => (n.id === item.id ? { ...n, leida: true, leida_at: res.data.leida_at } : n))
        )
        setNoLeidas(res.no_leidas)
      } catch {
        // Ignorar fallo puntual al marcar
      }
    }

    setIsOpen(false)
    const openedModal = emitOpenNotificacionEntity(item)
    if (!openedModal) {
      const destino = item.tipo === 'cobro_registrado' ? '/dashboard/cobros' : '/dashboard/pedidos'
      router.push(destino)
    }
  }

  return (
    <div ref={containerRef} className="relative">
      <button
        type="button"
        onClick={handleToggle}
        className="relative p-2 rounded-xl text-slate-300 hover:text-white bg-slate-950/60 border border-slate-800 hover:bg-slate-800 transition flex items-center justify-center"
        aria-label="Notificaciones"
        aria-expanded={isOpen}
        title={noLeidas > 0 ? `${noLeidas} notificación(es) sin leer` : 'Notificaciones'}
      >
        <svg
          width="18"
          height="18"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          strokeWidth="2"
          strokeLinecap="round"
          strokeLinejoin="round"
        >
          <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9" />
          <path d="M13.73 21a2 2 0 0 1-3.46 0" />
        </svg>

        {noLeidas > 0 && (
          <span className="absolute -top-1 -right-1 min-w-[18px] h-[18px] px-1 rounded-full bg-rose-500 text-white text-[10px] font-bold flex items-center justify-center ring-2 ring-slate-900">
            {noLeidas > 99 ? '99+' : noLeidas}
          </span>
        )}
      </button>

      {isOpen && (
        <div className="absolute right-0 mt-2 w-80 sm:w-96 bg-slate-900 border border-slate-800 rounded-xl shadow-2xl overflow-hidden z-50">
          {/* Cabecera del desplegable */}
          <div className="px-4 py-3 border-b border-slate-800 flex items-center justify-between bg-slate-950/60">
            <div className="flex items-center gap-2">
              <span className="text-xs font-bold uppercase tracking-wider text-slate-200">
                Notificaciones
              </span>
            </div>

            {isAdmin && (
              <button
                type="button"
                onClick={() => {
                  setIsOpen(false)
                  router.push('/dashboard/notificaciones?tab=configuracion')
                }}
                className="inline-flex items-center gap-1 text-[11px] font-semibold text-slate-400 hover:text-white transition"
                title="Configurar notificaciones por rol y usuario"
              >
                <svg
                  width="13"
                  height="13"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  strokeWidth="2"
                  strokeLinecap="round"
                  strokeLinejoin="round"
                  aria-hidden="true"
                >
                  <circle cx="12" cy="12" r="3" />
                  <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
                </svg>
                <span>Configurar</span>
              </button>
            )}
          </div>

          {/* Lista compacta (últimas 5) */}
          <div className="divide-y divide-slate-800/80 max-h-96 overflow-y-auto">
            {loadingList ? (
              <div className="py-8 flex items-center justify-center text-slate-400 text-xs gap-2">
                <div className="animate-spin rounded-full h-4 w-4 border-2 border-blue-500 border-t-transparent" />
                Cargando...
              </div>
            ) : items.length === 0 ? (
              <div className="py-8 px-4 text-center text-xs text-slate-500">
                No hay notificaciones todavía.
              </div>
            ) : (
              items.map((item) => {
                const ui = getNotificacionTipoUi(item.tipo, item.entidad_tipo)
                return (
                  <button
                    key={item.id}
                    type="button"
                    onClick={() => handleItemClick(item)}
                    className={`w-full text-left px-4 py-3 hover:bg-slate-800/60 transition flex items-start gap-3 cursor-pointer ${
                      !item.leida ? 'bg-blue-500/5' : ''
                    }`}
                  >
                    <span
                      className={`mt-0.5 w-7 h-7 rounded-lg flex items-center justify-center text-xs shrink-0 border ${ui.iconContainerClass}`}
                      title={ui.label}
                    >
                      {ui.icon}
                    </span>

                    <div className="min-w-0 flex-1">
                      <div className="flex items-center justify-between gap-2">
                        <span
                          className={`text-xs truncate ${
                            !item.leida ? 'font-bold text-white' : 'font-medium text-slate-300'
                          }`}
                        >
                          {item.titulo}
                        </span>
                        {!item.leida && (
                          <span className="w-2 h-2 rounded-full bg-rose-500 shrink-0" />
                        )}
                      </div>
                      <p className="text-[11px] text-slate-400 line-clamp-2 mt-0.5 leading-snug">
                        {item.mensaje}
                      </p>
                      <div className="mt-1 flex items-center gap-2">
                        <span
                          className={`px-1.5 py-0.5 rounded text-[9px] font-semibold border ${ui.badgeClass}`}
                        >
                          {ui.label}
                        </span>
                        <span className="text-[10px] text-slate-500">
                          {formatTiempoRelativo(item.created_at)}
                        </span>
                      </div>
                    </div>
                  </button>
                )
              })
            )}
          </div>

          {/* Pie con enlace al módulo completo */}
          <div className="border-t border-slate-800 bg-slate-950/60 p-2">
            <button
              type="button"
              onClick={() => {
                setIsOpen(false)
                router.push('/dashboard/notificaciones')
              }}
              className="w-full py-2 text-center text-xs font-semibold text-blue-400 hover:text-blue-300 hover:bg-slate-800/70 rounded-lg transition"
            >
              Ver más notificaciones ➔
            </button>
          </div>
        </div>
      )}
    </div>
  )
}
