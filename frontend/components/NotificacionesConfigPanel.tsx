'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'
import { getStoredUser, ROLE_COLORS, type User } from '@/lib/auth'
import {
  emitNotificacionesUpdated,
  fetchNotificacionesConfig,
  updateUsuarioNotificacionesConfig,
  type NotificacionTipoConfig,
  type NotificacionUsuarioConfig,
} from '@/lib/notificaciones'

function getInitials(name: string): string {
  if (!name) return '?'
  return name
    .split(' ')
    .slice(0, 2)
    .map((n) => n[0])
    .join('')
    .toUpperCase()
}

interface NotificacionesConfigPanelProps {
  currentUser?: User | null
}

/**
 * Panel exclusivo para administradores: permite activar/desactivar qué tipos de
 * notificaciones recibe cada usuario del sistema.
 * Para cualquier otro rol no renderiza nada ni consulta la API admin.
 */
export default function NotificacionesConfigPanel({ currentUser }: NotificacionesConfigPanelProps) {
  const effectiveUser = currentUser ?? getStoredUser()
  const isAdmin = effectiveUser?.role === 'admin'

  const [tipos, setTipos] = useState<NotificacionTipoConfig[]>([])
  const [usuarios, setUsuarios] = useState<NotificacionUsuarioConfig[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [toast, setToast] = useState('')
  const [search, setSearch] = useState('')
  const [roleFilter, setRoleFilter] = useState<string>('')
  const [savingKeys, setSavingKeys] = useState<Record<string, boolean>>({})

  const loadConfig = useCallback(async () => {
    if (!isAdmin) return
    setLoading(true)
    setError('')
    try {
      const res = await fetchNotificacionesConfig()
      setTipos(res.tipos)
      setUsuarios(res.usuarios)
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al cargar la configuración de notificaciones')
    } finally {
      setLoading(false)
    }
  }, [isAdmin])

  useEffect(() => {
    if (isAdmin) {
      loadConfig()
    }
  }, [isAdmin, loadConfig])

  useEffect(() => {
    if (!toast) return
    const timer = setTimeout(() => setToast(''), 3000)
    return () => clearTimeout(timer)
  }, [toast])

  const rolesDisponibles = useMemo(() => {
    const map = new Map<string, string>()
    usuarios.forEach((u) => {
      if (u.role?.slug) {
        map.set(u.role.slug, u.role.name || u.role.slug)
      }
    })
    return Array.from(map.entries()).map(([slug, name]) => ({ slug, name }))
  }, [usuarios])

  const filteredUsuarios = useMemo(() => {
    const q = search.trim().toLowerCase()
    return usuarios.filter((u) => {
      if (roleFilter && u.role?.slug !== roleFilter) return false
      if (!q) return true
      return (
        u.name.toLowerCase().includes(q) ||
        u.email.toLowerCase().includes(q) ||
        (u.role?.name ?? '').toLowerCase().includes(q)
      )
    })
  }, [usuarios, search, roleFilter])

  if (!isAdmin) return null

  const handleToggle = async (targetUser: NotificacionUsuarioConfig, tipo: string) => {
    const key = `${targetUser.id}:${tipo}`
    if (savingKeys[key]) return

    const prevValue = Boolean(targetUser.config?.[tipo])
    const nextValue = !prevValue

    setSavingKeys((prev) => ({ ...prev, [key]: true }))
    setError('')

    // Actualización optimista
    setUsuarios((prev) =>
      prev.map((u) =>
        u.id === targetUser.id
          ? { ...u, config: { ...u.config, [tipo]: nextValue } }
          : u
      )
    )

    try {
      const updated = await updateUsuarioNotificacionesConfig(targetUser.id, {
        [tipo]: nextValue,
      })
      setUsuarios((prev) =>
        prev.map((u) => (u.id === targetUser.id ? updated : u))
      )
      setToast(`Configuración actualizada para ${targetUser.name}.`)

      // Si el admin cambió su propia configuración, refrescar la campanita
      if (effectiveUser && targetUser.id === effectiveUser.id) {
        emitNotificacionesUpdated()
      }
    } catch (err: unknown) {
      // Revertir en caso de error
      setUsuarios((prev) =>
        prev.map((u) =>
          u.id === targetUser.id
            ? { ...u, config: { ...u.config, [tipo]: prevValue } }
            : u
        )
      )
      setError(
        err instanceof Error ? err.message : 'No se pudo actualizar la configuración de notificaciones.'
      )
    } finally {
      setSavingKeys((prev) => {
        const next = { ...prev }
        delete next[key]
        return next
      })
    }
  }

  const handleToggleAllForUser = async (targetUser: NotificacionUsuarioConfig, enable: boolean) => {
    const batchKey = `${targetUser.id}:all`
    if (savingKeys[batchKey] || tipos.length === 0) return

    const prevConfig = { ...targetUser.config }
    const nextConfig: Record<string, boolean> = {}
    tipos.forEach((t) => {
      nextConfig[t.tipo] = enable
    })

    setSavingKeys((prev) => ({ ...prev, [batchKey]: true }))
    setError('')
    setUsuarios((prev) =>
      prev.map((u) => (u.id === targetUser.id ? { ...u, config: { ...u.config, ...nextConfig } } : u))
    )

    try {
      const updated = await updateUsuarioNotificacionesConfig(targetUser.id, nextConfig)
      setUsuarios((prev) => prev.map((u) => (u.id === targetUser.id ? updated : u)))
      setToast(
        enable
          ? `Todas las notificaciones activadas para ${targetUser.name}.`
          : `Todas las notificaciones desactivadas para ${targetUser.name}.`
      )
      if (effectiveUser && targetUser.id === effectiveUser.id) {
        emitNotificacionesUpdated()
      }
    } catch (err: unknown) {
      setUsuarios((prev) =>
        prev.map((u) => (u.id === targetUser.id ? { ...u, config: prevConfig } : u))
      )
      setError(
        err instanceof Error ? err.message : 'No se pudo actualizar la configuración de notificaciones.'
      )
    } finally {
      setSavingKeys((prev) => {
        const next = { ...prev }
        delete next[batchKey]
        return next
      })
    }
  }

  return (
    <div className="space-y-4">
      {/* Descripción y filtros */}
      <div className="bg-slate-900 border border-slate-800 rounded-xl p-4 shadow-md space-y-4">
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <h2 className="text-sm font-bold text-white">
              Gestión de notificaciones por usuario
            </h2>
            <p className="text-xs text-slate-400 mt-0.5">
              Definí qué tipos de notificaciones recibe cada usuario. Los cambios se aplican de inmediato.
            </p>
          </div>
          <button
            type="button"
            onClick={loadConfig}
            disabled={loading}
            className="self-start sm:self-auto px-3 py-1.5 rounded-lg text-xs font-semibold bg-slate-950 hover:bg-slate-800 text-slate-300 border border-slate-800 disabled:opacity-50 transition"
          >
            Actualizar
          </button>
        </div>

        <div className="flex flex-col sm:flex-row gap-3">
          <input
            type="text"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Buscar usuario por nombre o email..."
            className="flex-1 px-3.5 py-2 bg-slate-950 border border-slate-800 rounded-xl text-xs text-slate-200 placeholder:text-slate-500 focus:outline-none focus:border-blue-500 transition"
          />
          <select
            value={roleFilter}
            onChange={(e) => setRoleFilter(e.target.value)}
            className="sm:w-52 px-3.5 py-2 bg-slate-950 border border-slate-800 rounded-xl text-xs text-slate-200 focus:outline-none focus:border-blue-500 transition"
          >
            <option value="">Todos los roles</option>
            {rolesDisponibles.map((r) => (
              <option key={r.slug} value={r.slug}>
                {r.name}
              </option>
            ))}
          </select>
        </div>
      </div>

      {toast && (
        <div className="bg-emerald-500/10 border border-emerald-500/25 text-emerald-300 px-4 py-2.5 rounded-xl text-xs font-medium">
          {toast}
        </div>
      )}

      {error && (
        <div className="bg-rose-500/10 border border-rose-500/25 text-rose-400 px-4 py-3 rounded-xl text-xs">
          {error}
        </div>
      )}

      {/* Contenido */}
      {loading ? (
        <div className="py-16 flex flex-col items-center justify-center text-slate-400 gap-3 bg-slate-900 border border-slate-800 rounded-xl">
          <div className="animate-spin rounded-full h-7 w-7 border-2 border-blue-500 border-t-transparent" />
          <span className="text-xs">Cargando configuración de usuarios...</span>
        </div>
      ) : filteredUsuarios.length === 0 ? (
        <div className="py-16 text-center text-xs text-slate-400 bg-slate-900 border border-slate-800 rounded-xl">
          No se encontraron usuarios con esos filtros.
        </div>
      ) : (
        <div className="bg-slate-900 border border-slate-800 rounded-xl overflow-hidden shadow-md">
          <div className="overflow-x-auto">
            <table className="w-full text-left border-collapse">
              <thead>
                <tr className="border-b border-slate-800 bg-slate-950/60">
                  <th className="py-3 px-4 text-[11px] font-bold uppercase tracking-wider text-slate-400">
                    Usuario
                  </th>
                  <th className="py-3 px-4 text-[11px] font-bold uppercase tracking-wider text-slate-400">
                    Rol
                  </th>
                  {tipos.map((t) => (
                    <th
                      key={t.tipo}
                      className="py-3 px-4 text-center text-[11px] font-bold uppercase tracking-wider text-slate-400"
                      title={t.descripcion}
                    >
                      <div>{t.label}</div>
                      <div className="text-[10px] font-normal normal-case tracking-normal text-slate-500 mt-0.5 max-w-[180px] mx-auto">
                        {t.descripcion}
                      </div>
                    </th>
                  ))}
                  <th className="py-3 px-4 text-right text-[11px] font-bold uppercase tracking-wider text-slate-400">
                    Acciones
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-800/80">
                {filteredUsuarios.map((u) => {
                  const roleSlug = u.role?.slug ?? 'user'
                  const roleColor = ROLE_COLORS[roleSlug] ?? '#3B82F6'
                  const allEnabled = tipos.length > 0 && tipos.every((t) => Boolean(u.config?.[t.tipo]))
                  const batchBusy = Boolean(savingKeys[`${u.id}:all`])

                  return (
                    <tr key={u.id} className="hover:bg-slate-950/40 transition">
                      <td className="py-3.5 px-4">
                        <div className="flex items-center gap-3">
                          <div
                            className="w-8 h-8 rounded-full flex items-center justify-center text-xs font-bold text-white shrink-0"
                            style={{
                              background: `linear-gradient(135deg, ${roleColor}, rgba(15,23,42,0.85))`,
                            }}
                          >
                            {getInitials(u.name)}
                          </div>
                          <div className="min-w-0">
                            <div className="text-xs font-semibold text-white truncate">
                              {u.name}
                            </div>
                            <div className="text-[11px] text-slate-400 truncate">
                              {u.email}
                            </div>
                          </div>
                        </div>
                      </td>

                      <td className="py-3.5 px-4">
                        <span
                          className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold border"
                          style={{
                            color: roleColor,
                            borderColor: `${roleColor}40`,
                            backgroundColor: `${roleColor}15`,
                          }}
                        >
                          {u.role?.name ?? 'Sin rol'}
                        </span>
                      </td>

                      {tipos.map((t) => {
                        const checked = Boolean(u.config?.[t.tipo])
                        const busy = Boolean(savingKeys[`${u.id}:${t.tipo}`]) || batchBusy
                        return (
                          <td key={t.tipo} className="py-3.5 px-4 text-center">
                            <button
                              type="button"
                              role="switch"
                              aria-checked={checked}
                              aria-label={`${t.label} para ${u.name}`}
                              disabled={busy}
                              onClick={() => handleToggle(u, t.tipo)}
                              className={`relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500/60 disabled:opacity-50 ${
                                checked ? 'bg-blue-600' : 'bg-slate-700'
                              }`}
                            >
                              <span
                                className={`inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform ${
                                  checked ? 'translate-x-6' : 'translate-x-1'
                                }`}
                              />
                            </button>
                          </td>
                        )
                      })}

                      <td className="py-3.5 px-4 text-right">
                        <button
                          type="button"
                          disabled={batchBusy}
                          onClick={() => handleToggleAllForUser(u, !allEnabled)}
                          className="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-slate-950 hover:bg-slate-800 text-slate-300 hover:text-white border border-slate-800 disabled:opacity-50 transition"
                        >
                          {allEnabled ? 'Desactivar todas' : 'Activar todas'}
                        </button>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </div>
  )
}
