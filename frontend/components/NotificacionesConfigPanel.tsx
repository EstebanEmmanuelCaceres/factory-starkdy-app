'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'
import { getStoredUser, ROLE_COLORS, type User } from '@/lib/auth'
import {
  emitNotificacionesUpdated,
  fetchNotificacionesConfig,
  getNotificacionTipoUi,
  resetUsuarioNotificacionesOverrides,
  updateRolNotificacionesConfig,
  updateUsuarioNotificacionesConfig,
  type NotificacionRolConfig,
  type NotificacionTipoConfig,
  type NotificacionUsuarioConfig,
} from '@/lib/notificaciones'

type ConfigSubTab = 'roles' | 'usuarios'

function getInitials(name: string): string {
  if (!name) return '?'
  return name
    .split(' ')
    .slice(0, 2)
    .map((n) => n[0])
    .join('')
    .toUpperCase()
}

function hasExplicitOverride(user: NotificacionUsuarioConfig, tipo: string): boolean {
  return Boolean(
    user.overrides && Object.prototype.hasOwnProperty.call(user.overrides, tipo)
  )
}

interface NotificacionesConfigPanelProps {
  currentUser?: User | null
}

/**
 * Panel exclusivo para administradores: permite configurar qué tipos de
 * notificaciones recibe cada rol por defecto y aplicar excepciones por usuario.
 * Para cualquier otro rol no renderiza nada ni consulta la API admin.
 */
export default function NotificacionesConfigPanel({ currentUser }: NotificacionesConfigPanelProps) {
  const effectiveUser = currentUser ?? getStoredUser()
  const isAdmin = effectiveUser?.role === 'admin'

  const [subTab, setSubTab] = useState<ConfigSubTab>('roles')
  const [tipos, setTipos] = useState<NotificacionTipoConfig[]>([])
  const [roles, setRoles] = useState<NotificacionRolConfig[]>([])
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
      setRoles(res.roles)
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
    roles.forEach((r) => {
      if (r.slug) map.set(r.slug, r.name || r.slug)
    })
    usuarios.forEach((u) => {
      if (u.role?.slug && !map.has(u.role.slug)) {
        map.set(u.role.slug, u.role.name || u.role.slug)
      }
    })
    return Array.from(map.entries()).map(([slug, name]) => ({ slug, name }))
  }, [roles, usuarios])

  const roleStats = useMemo(() => {
    const counts = new Map<number, { total: number; customized: number }>()
    usuarios.forEach((u) => {
      const roleId = u.role?.id
      if (!roleId) return
      const current = counts.get(roleId) ?? { total: 0, customized: 0 }
      current.total += 1
      if (u.overrides && Object.keys(u.overrides).length > 0) {
        current.customized += 1
      }
      counts.set(roleId, current)
    })
    return counts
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

  const applyRoleConfigToUsers = (
    list: NotificacionUsuarioConfig[],
    roleId: number,
    changedConfig: Record<string, boolean>
  ): NotificacionUsuarioConfig[] => {
    return list.map((u) => {
      if (u.role?.id !== roleId) return u
      const nextConfig = { ...u.config }
      let changed = false
      for (const [tipo, value] of Object.entries(changedConfig)) {
        if (!hasExplicitOverride(u, tipo)) {
          nextConfig[tipo] = value
          changed = true
        }
      }
      return changed ? { ...u, config: nextConfig } : u
    })
  }

  const didAdminEffectiveConfigChange = (
    roleId: number,
    changedConfig: Record<string, boolean>
  ): boolean => {
    if (!effectiveUser) return false
    const adminRow = usuarios.find((u) => u.id === effectiveUser.id)
    if (!adminRow || adminRow.role?.id !== roleId) return false
    return Object.entries(changedConfig).some(
      ([tipo, nextVal]) =>
        !hasExplicitOverride(adminRow, tipo) && Boolean(adminRow.config?.[tipo]) !== nextVal
    )
  }

  const handleToggleRole = async (targetRole: NotificacionRolConfig, tipo: string) => {
    const key = `role:${targetRole.id}:${tipo}`
    if (savingKeys[key]) return

    const prevValue = Boolean(targetRole.config?.[tipo])
    const nextValue = !prevValue
    const prevRoles = roles
    const prevUsuarios = usuarios
    const adminChanged = didAdminEffectiveConfigChange(targetRole.id, { [tipo]: nextValue })

    setSavingKeys((prev) => ({ ...prev, [key]: true }))
    setError('')

    // Actualización optimista del rol y de los usuarios de ese rol sin override para este tipo
    setRoles((prev) =>
      prev.map((r) =>
        r.id === targetRole.id
          ? { ...r, config: { ...r.config, [tipo]: nextValue } }
          : r
      )
    )
    setUsuarios((prev) => applyRoleConfigToUsers(prev, targetRole.id, { [tipo]: nextValue }))

    try {
      const updated = await updateRolNotificacionesConfig(targetRole.id, {
        [tipo]: nextValue,
      })
      setRoles((prev) => prev.map((r) => (r.id === targetRole.id ? updated : r)))
      setUsuarios((prev) => applyRoleConfigToUsers(prev, targetRole.id, updated.config))
      setToast(`Configuración del rol ${targetRole.name} actualizada.`)

      if (adminChanged) {
        emitNotificacionesUpdated()
      }
    } catch (err: unknown) {
      setRoles(prevRoles)
      setUsuarios(prevUsuarios)
      setError(
        err instanceof Error ? err.message : 'No se pudo actualizar la configuración del rol.'
      )
    } finally {
      setSavingKeys((prev) => {
        const next = { ...prev }
        delete next[key]
        return next
      })
    }
  }

  const handleToggleAllForRole = async (targetRole: NotificacionRolConfig, enable: boolean) => {
    const batchKey = `role:${targetRole.id}:all`
    if (savingKeys[batchKey] || tipos.length === 0) return

    const prevRoles = roles
    const prevUsuarios = usuarios
    const nextConfig: Record<string, boolean> = {}
    tipos.forEach((t) => {
      nextConfig[t.tipo] = enable
    })
    const adminChanged = didAdminEffectiveConfigChange(targetRole.id, nextConfig)

    setSavingKeys((prev) => ({ ...prev, [batchKey]: true }))
    setError('')

    setRoles((prev) =>
      prev.map((r) =>
        r.id === targetRole.id ? { ...r, config: { ...r.config, ...nextConfig } } : r
      )
    )
    setUsuarios((prev) => applyRoleConfigToUsers(prev, targetRole.id, nextConfig))

    try {
      const updated = await updateRolNotificacionesConfig(targetRole.id, nextConfig)
      setRoles((prev) => prev.map((r) => (r.id === targetRole.id ? updated : r)))
      setUsuarios((prev) => applyRoleConfigToUsers(prev, targetRole.id, updated.config))
      setToast(
        enable
          ? `Todas las notificaciones activadas para el rol ${targetRole.name}.`
          : `Todas las notificaciones desactivadas para el rol ${targetRole.name}.`
      )
      if (adminChanged) {
        emitNotificacionesUpdated()
      }
    } catch (err: unknown) {
      setRoles(prevRoles)
      setUsuarios(prevUsuarios)
      setError(
        err instanceof Error ? err.message : 'No se pudo actualizar la configuración del rol.'
      )
    } finally {
      setSavingKeys((prev) => {
        const next = { ...prev }
        delete next[batchKey]
        return next
      })
    }
  }

  const handleToggleUser = async (targetUser: NotificacionUsuarioConfig, tipo: string) => {
    const key = `user:${targetUser.id}:${tipo}`
    if (savingKeys[key]) return

    const prevUser = targetUser
    const nextValue = !Boolean(targetUser.config?.[tipo])

    setSavingKeys((prev) => ({ ...prev, [key]: true }))
    setError('')

    // Actualización optimista
    setUsuarios((prev) =>
      prev.map((u) =>
        u.id === targetUser.id
          ? {
              ...u,
              config: { ...u.config, [tipo]: nextValue },
              overrides: { ...(u.overrides ?? {}), [tipo]: nextValue },
            }
          : u
      )
    )

    try {
      const updated = await updateUsuarioNotificacionesConfig(targetUser.id, {
        [tipo]: nextValue,
      })
      setUsuarios((prev) => prev.map((u) => (u.id === targetUser.id ? updated : u)))
      setToast(`Configuración actualizada para ${targetUser.name}.`)

      if (effectiveUser && targetUser.id === effectiveUser.id) {
        emitNotificacionesUpdated()
      }
    } catch (err: unknown) {
      setUsuarios((prev) => prev.map((u) => (u.id === targetUser.id ? prevUser : u)))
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

  const handleClearSingleOverride = async (targetUser: NotificacionUsuarioConfig, tipo: string) => {
    const key = `user:${targetUser.id}:${tipo}`
    if (savingKeys[key]) return

    const prevUser = targetUser
    setSavingKeys((prev) => ({ ...prev, [key]: true }))
    setError('')

    try {
      const updated = await updateUsuarioNotificacionesConfig(targetUser.id, {
        [tipo]: null,
      })
      setUsuarios((prev) => prev.map((u) => (u.id === targetUser.id ? updated : u)))
      setToast(`Tipo restablecido al valor del rol para ${targetUser.name}.`)

      if (effectiveUser && targetUser.id === effectiveUser.id) {
        emitNotificacionesUpdated()
      }
    } catch (err: unknown) {
      setUsuarios((prev) => prev.map((u) => (u.id === targetUser.id ? prevUser : u)))
      setError(
        err instanceof Error ? err.message : 'No se pudo restablecer la configuración.'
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
    const batchKey = `user:${targetUser.id}:all`
    if (savingKeys[batchKey] || tipos.length === 0) return

    const prevUser = targetUser
    const nextConfig: Record<string, boolean> = {}
    tipos.forEach((t) => {
      nextConfig[t.tipo] = enable
    })

    setSavingKeys((prev) => ({ ...prev, [batchKey]: true }))
    setError('')
    setUsuarios((prev) =>
      prev.map((u) =>
        u.id === targetUser.id
          ? {
              ...u,
              config: { ...u.config, ...nextConfig },
              overrides: { ...(u.overrides ?? {}), ...nextConfig },
            }
          : u
      )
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
      setUsuarios((prev) => prev.map((u) => (u.id === targetUser.id ? prevUser : u)))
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

  const handleResetUserOverrides = async (targetUser: NotificacionUsuarioConfig) => {
    const resetKey = `user:${targetUser.id}:reset`
    if (savingKeys[resetKey]) return

    setSavingKeys((prev) => ({ ...prev, [resetKey]: true }))
    setError('')

    try {
      const updated = await resetUsuarioNotificacionesOverrides(targetUser.id)
      setUsuarios((prev) => prev.map((u) => (u.id === targetUser.id ? updated : u)))
      setToast(`Configuración de ${targetUser.name} restablecida al rol.`)
      if (effectiveUser && targetUser.id === effectiveUser.id) {
        emitNotificacionesUpdated()
      }
    } catch (err: unknown) {
      setError(
        err instanceof Error ? err.message : 'No se pudieron restablecer las excepciones del usuario.'
      )
    } finally {
      setSavingKeys((prev) => {
        const next = { ...prev }
        delete next[resetKey]
        return next
      })
    }
  }

  return (
    <div className="space-y-4">
      {/* Cabecera, sub-pestañas y filtros */}
      <div className="bg-slate-900 border border-slate-800 rounded-xl p-4 shadow-md space-y-4">
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <h2 className="text-sm font-bold text-white">
              Configuración de notificaciones por rol y usuario
            </h2>
            <p className="text-xs text-slate-400 mt-0.5">
              {subTab === 'roles'
                ? 'Definí las notificaciones por defecto de cada rol. Los usuarios sin excepción personalizada heredan estos valores.'
                : 'Consultá la configuración efectiva de cada usuario y definí excepciones individuales cuando necesites.'}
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

        {/* Sub-tabs Por rol / Por usuario */}
        <div className="flex flex-wrap items-center gap-2 pt-1">
          <button
            type="button"
            onClick={() => setSubTab('roles')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition flex items-center gap-2 ${
              subTab === 'roles'
                ? 'bg-blue-600 text-white shadow-sm'
                : 'bg-slate-950 text-slate-400 hover:text-white border border-slate-800'
            }`}
          >
            <span>Por rol</span>
            {!loading && (
              <span className="px-1.5 py-0.5 rounded-full bg-slate-950/40 text-[10px]">
                {roles.length}
              </span>
            )}
          </button>
          <button
            type="button"
            onClick={() => setSubTab('usuarios')}
            className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition flex items-center gap-2 ${
              subTab === 'usuarios'
                ? 'bg-blue-600 text-white shadow-sm'
                : 'bg-slate-950 text-slate-400 hover:text-white border border-slate-800'
            }`}
          >
            <span>Por usuario</span>
            {!loading && (
              <span className="px-1.5 py-0.5 rounded-full bg-slate-950/40 text-[10px]">
                {usuarios.length}
              </span>
            )}
          </button>
        </div>

        {subTab === 'usuarios' && (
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
        )}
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
          <span className="text-xs">Cargando configuración de notificaciones...</span>
        </div>
      ) : subTab === 'roles' ? (
        roles.length === 0 ? (
          <div className="py-16 text-center text-xs text-slate-400 bg-slate-900 border border-slate-800 rounded-xl">
            No se encontraron roles configurables.
          </div>
        ) : (
          <div className="bg-slate-900 border border-slate-800 rounded-xl overflow-hidden shadow-md">
            <div className="overflow-x-auto">
              <table className="w-full text-left border-collapse">
                <thead>
                  <tr className="border-b border-slate-800 bg-slate-950/60">
                    <th className="py-3 px-4 text-[11px] font-bold uppercase tracking-wider text-slate-400">
                      Rol
                    </th>
                    {tipos.map((t) => {
                      const ui = getNotificacionTipoUi(t.tipo)
                      return (
                        <th
                          key={t.tipo}
                          className="py-3 px-3 text-center text-[11px] font-bold uppercase tracking-wider text-slate-400"
                          title={t.descripcion}
                        >
                          <div className="inline-flex items-center gap-1.5">
                            <span>{ui.icon}</span>
                            <span>{t.label}</span>
                          </div>
                          <div className="text-[10px] font-normal normal-case tracking-normal text-slate-500 mt-0.5 max-w-[160px] mx-auto">
                            {t.descripcion}
                          </div>
                        </th>
                      )
                    })}
                    <th className="py-3 px-4 text-right text-[11px] font-bold uppercase tracking-wider text-slate-400">
                      Acciones
                    </th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-800/80">
                  {roles.map((r) => {
                    const roleColor = ROLE_COLORS[r.slug] ?? '#3B82F6'
                    const allEnabled =
                      tipos.length > 0 && tipos.every((t) => Boolean(r.config?.[t.tipo]))
                    const batchBusy = Boolean(savingKeys[`role:${r.id}:all`])
                    const stats = roleStats.get(r.id) ?? { total: 0, customized: 0 }

                    return (
                      <tr key={r.id} className="hover:bg-slate-950/40 transition">
                        <td className="py-3.5 px-4">
                          <div className="flex flex-col gap-1">
                            <div>
                              <span
                                className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold border"
                                style={{
                                  color: roleColor,
                                  borderColor: `${roleColor}40`,
                                  backgroundColor: `${roleColor}15`,
                                }}
                              >
                                {r.name}
                              </span>
                            </div>
                            <span className="text-[11px] text-slate-500">
                              {stats.total} {stats.total === 1 ? 'usuario' : 'usuarios'}
                              {stats.customized > 0 && (
                                <span className="text-amber-400/90">
                                  {' '}
                                  · {stats.customized} personalizado{stats.customized === 1 ? '' : 's'}
                                </span>
                              )}
                            </span>
                          </div>
                        </td>

                        {tipos.map((t) => {
                          const checked = Boolean(r.config?.[t.tipo])
                          const busy = Boolean(savingKeys[`role:${r.id}:${t.tipo}`]) || batchBusy
                          return (
                            <td key={t.tipo} className="py-3.5 px-3 text-center">
                              <button
                                type="button"
                                role="switch"
                                aria-checked={checked}
                                aria-label={`${t.label} para rol ${r.name}`}
                                disabled={busy}
                                onClick={() => handleToggleRole(r, t.tipo)}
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
                            onClick={() => handleToggleAllForRole(r, !allEnabled)}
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
        )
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
                  {tipos.map((t) => {
                    const ui = getNotificacionTipoUi(t.tipo)
                    return (
                      <th
                        key={t.tipo}
                        className="py-3 px-3 text-center text-[11px] font-bold uppercase tracking-wider text-slate-400"
                        title={t.descripcion}
                      >
                        <div className="inline-flex items-center gap-1.5">
                          <span>{ui.icon}</span>
                          <span>{t.label}</span>
                        </div>
                        <div className="text-[10px] font-normal normal-case tracking-normal text-slate-500 mt-0.5 max-w-[160px] mx-auto">
                          {t.descripcion}
                        </div>
                      </th>
                    )
                  })}
                  <th className="py-3 px-4 text-right text-[11px] font-bold uppercase tracking-wider text-slate-400">
                    Acciones
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-800/80">
                {filteredUsuarios.map((u) => {
                  const roleSlug = u.role?.slug ?? 'user'
                  const roleColor = ROLE_COLORS[roleSlug] ?? '#3B82F6'
                  const allEnabled =
                    tipos.length > 0 && tipos.every((t) => Boolean(u.config?.[t.tipo]))
                  const overrideCount = Object.keys(u.overrides ?? {}).length
                  const hasAnyOverride = overrideCount > 0
                  const batchBusy =
                    Boolean(savingKeys[`user:${u.id}:all`]) ||
                    Boolean(savingKeys[`user:${u.id}:reset`])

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
                            <div className="flex items-center gap-2">
                              <span className="text-xs font-semibold text-white truncate">
                                {u.name}
                              </span>
                              {hasAnyOverride && (
                                <span
                                  className="px-1.5 py-0.5 rounded text-[9px] font-bold uppercase tracking-wide bg-amber-500/15 text-amber-300 border border-amber-500/25 shrink-0"
                                  title="Este usuario tiene excepciones individuales respecto a su rol"
                                >
                                  Personalizado
                                </span>
                              )}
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
                        const isOverridden = hasExplicitOverride(u, t.tipo)
                        const busy = Boolean(savingKeys[`user:${u.id}:${t.tipo}`]) || batchBusy
                        return (
                          <td key={t.tipo} className="py-3.5 px-3 text-center">
                            <div className="flex flex-col items-center gap-1">
                              <button
                                type="button"
                                role="switch"
                                aria-checked={checked}
                                aria-label={`${t.label} para ${u.name}`}
                                disabled={busy}
                                onClick={() => handleToggleUser(u, t.tipo)}
                                className={`relative inline-flex h-6 w-11 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500/60 disabled:opacity-50 ${
                                  checked ? 'bg-blue-600' : 'bg-slate-700'
                                } ${isOverridden ? 'ring-2 ring-amber-400/70 ring-offset-1 ring-offset-slate-900' : ''}`}
                              >
                                <span
                                  className={`inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform ${
                                    checked ? 'translate-x-6' : 'translate-x-1'
                                  }`}
                                />
                              </button>
                              {isOverridden ? (
                                <button
                                  type="button"
                                  disabled={busy}
                                  onClick={() => handleClearSingleOverride(u, t.tipo)}
                                  title="Quitar excepción y volver a heredar del rol"
                                  className="text-[9px] font-semibold text-amber-300/90 hover:text-amber-200 transition disabled:opacity-50"
                                >
                                  Personalizado ✕
                                </button>
                              ) : (
                                <span className="text-[9px] text-slate-600">Del rol</span>
                              )}
                            </div>
                          </td>
                        )
                      })}

                      <td className="py-3.5 px-4 text-right">
                        <div className="flex flex-col sm:flex-row items-end sm:items-center justify-end gap-1.5">
                          {hasAnyOverride && (
                            <button
                              type="button"
                              disabled={batchBusy}
                              onClick={() => handleResetUserOverrides(u)}
                              className="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-amber-500/10 hover:bg-amber-500/20 text-amber-300 border border-amber-500/25 disabled:opacity-50 transition whitespace-nowrap"
                              title="Eliminar todas las excepciones individuales y heredar del rol"
                            >
                              Restablecer a rol
                            </button>
                          )}
                          <button
                            type="button"
                            disabled={batchBusy}
                            onClick={() => handleToggleAllForUser(u, !allEnabled)}
                            className="px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-slate-950 hover:bg-slate-800 text-slate-300 hover:text-white border border-slate-800 disabled:opacity-50 transition whitespace-nowrap"
                          >
                            {allEnabled ? 'Desactivar todas' : 'Activar todas'}
                          </button>
                        </div>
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
