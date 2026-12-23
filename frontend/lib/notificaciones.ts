import api from './api'

export type TipoNotificacion =
  | 'pedido_creado'
  | 'cobro_registrado'
  | 'venta_asignada'
  | 'vencimiento_proximo'
  | 'comentario_mencion'
  | string

export interface NotificacionTipoUiMeta {
  label: string
  icon: string
  iconContainerClass: string
  badgeClass: string
  actionLabel: string
}

const NOTIFICACION_TIPO_UI_MAP: Record<string, NotificacionTipoUiMeta> = {
  pedido_creado: {
    label: 'Nuevo pedido',
    icon: '📦',
    iconContainerClass: 'bg-blue-500/10 text-blue-400 border-blue-500/20',
    badgeClass: 'bg-blue-500/15 text-blue-300 border-blue-500/25',
    actionLabel: 'Ver pedido',
  },
  cobro_registrado: {
    label: 'Nuevo cobro',
    icon: '💵',
    iconContainerClass: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20',
    badgeClass: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/25',
    actionLabel: 'Ver cobro',
  },
  venta_asignada: {
    label: 'Venta asignada',
    icon: '🤝',
    iconContainerClass: 'bg-violet-500/10 text-violet-400 border-violet-500/20',
    badgeClass: 'bg-violet-500/15 text-violet-300 border-violet-500/25',
    actionLabel: 'Ver pedido',
  },
  vencimiento_proximo: {
    label: 'Vencimiento próximo',
    icon: '⏰',
    iconContainerClass: 'bg-amber-500/10 text-amber-400 border-amber-500/20',
    badgeClass: 'bg-amber-500/15 text-amber-300 border-amber-500/25',
    actionLabel: 'Ver pedido',
  },
  comentario_mencion: {
    label: 'Mención',
    icon: '💬',
    iconContainerClass: 'bg-cyan-500/10 text-cyan-400 border-cyan-500/20',
    badgeClass: 'bg-cyan-500/15 text-cyan-300 border-cyan-500/25',
    actionLabel: 'Ver pedido',
  },
}

export function getNotificacionTipoUi(
  tipo: TipoNotificacion,
  entidadTipo?: string | null
): NotificacionTipoUiMeta {
  if (NOTIFICACION_TIPO_UI_MAP[tipo]) {
    return NOTIFICACION_TIPO_UI_MAP[tipo]
  }
  if (entidadTipo === 'pago') {
    return NOTIFICACION_TIPO_UI_MAP.cobro_registrado
  }
  return NOTIFICACION_TIPO_UI_MAP.pedido_creado
}

export interface NotificacionActor {
  id: number
  name: string
}

export interface NotificacionMetadata {
  pedido_id?: number
  pedido_codigo?: string
  pago_id?: number
  cobro_id?: number
  empresa_nombre?: string
  cliente_nombre?: string
  monto?: number
  medio_pago?: string
  tipo_cobro?: string
  origen?: string
  comentario_id?: number
  extracto?: string
  fecha_entrega?: string
  [key: string]: unknown
}

export interface NotificacionItem {
  id: number
  notificacion_id: number
  tipo: TipoNotificacion
  titulo: string
  mensaje: string
  entidad_tipo: 'pedido' | 'pago' | string | null
  entidad_id: number | null
  actor: NotificacionActor | null
  metadata: NotificacionMetadata
  leida: boolean
  leida_at: string | null
  created_at: string | null
}

export interface NotificacionTipoConfig {
  tipo: TipoNotificacion
  label: string
  descripcion: string
}

export interface NotificacionRolConfig {
  id: number
  name: string
  slug: string
  config: Record<string, boolean>
}

export interface NotificacionUsuarioConfig {
  id: number
  name: string
  email: string
  role: {
    id: number
    name: string
    slug: string
  } | null
  config: Record<string, boolean>
  overrides?: Record<string, boolean>
}

export interface NotificacionesConfigResponse {
  tipos: NotificacionTipoConfig[]
  roles: NotificacionRolConfig[]
  usuarios: NotificacionUsuarioConfig[]
}

export interface NotificacionOpenEntityDetail {
  tipo: 'pedido' | 'cobro'
  id: number
}

/** Evento de ventana para sincronizar el contador entre Header y /dashboard/notificaciones */
export const NOTIFICACIONES_UPDATED_EVENT = 'notificaciones:updated'

/** Evento global para abrir el modal de pedido o cobro desde cualquier notificación */
export const NOTIFICACION_OPEN_ENTITY_EVENT = 'notificaciones:open-entity'

export function emitNotificacionesUpdated(noLeidas?: number): void {
  if (typeof window === 'undefined') return
  window.dispatchEvent(
    new CustomEvent(NOTIFICACIONES_UPDATED_EVENT, { detail: { noLeidas } })
  )
}

export function getNotificacionCobroId(item: NotificacionItem): number | null {
  const isCobro = item.tipo === 'cobro_registrado' || item.entidad_tipo === 'pago'
  if (!isCobro) return null
  const raw = item.metadata?.cobro_id ?? item.metadata?.pago_id ?? item.entidad_id
  const parsed = Number(raw)
  return Number.isFinite(parsed) && parsed > 0 ? parsed : null
}

export function getNotificacionPedidoId(item: NotificacionItem): number | null {
  const isPedido =
    item.entidad_tipo === 'pedido' ||
    item.tipo === 'pedido_creado' ||
    item.tipo === 'venta_asignada' ||
    item.tipo === 'vencimiento_proximo' ||
    item.tipo === 'comentario_mencion'
  if (!isPedido) return null
  const raw = item.metadata?.pedido_id ?? item.entidad_id
  const parsed = Number(raw)
  return Number.isFinite(parsed) && parsed > 0 ? parsed : null
}

export function emitOpenNotificacionEntity(item: NotificacionItem): boolean {
  if (typeof window === 'undefined') return false

  const cobroId = getNotificacionCobroId(item)
  if (cobroId !== null) {
    window.dispatchEvent(
      new CustomEvent<NotificacionOpenEntityDetail>(NOTIFICACION_OPEN_ENTITY_EVENT, {
        detail: { tipo: 'cobro', id: cobroId },
      })
    )
    return true
  }

  const pedidoId = getNotificacionPedidoId(item)
  if (pedidoId !== null) {
    window.dispatchEvent(
      new CustomEvent<NotificacionOpenEntityDetail>(NOTIFICACION_OPEN_ENTITY_EVENT, {
        detail: { tipo: 'pedido', id: pedidoId },
      })
    )
    return true
  }

  return false
}

export async function fetchNotificaciones(params?: {
  limit?: number
  solo_no_leidas?: boolean
}): Promise<{ data: NotificacionItem[]; no_leidas: number; tipos_habilitados: string[] }> {
  const { data } = await api.get<{
    status: string
    data: NotificacionItem[]
    meta: { no_leidas: number; tipos_habilitados?: string[] }
  }>('/notificaciones', {
    params: {
      limit: params?.limit,
      solo_no_leidas: params?.solo_no_leidas ? 1 : undefined,
    },
  })

  return {
    data: data.data ?? [],
    no_leidas: data.meta?.no_leidas ?? 0,
    tipos_habilitados: data.meta?.tipos_habilitados ?? [],
  }
}

export async function fetchNoLeidasInfo(): Promise<{
  no_leidas: number
  tipos_habilitados: string[]
}> {
  const { data } = await api.get<{
    status: string
    data: { no_leidas: number; tipos_habilitados?: string[] }
  }>('/notificaciones/no-leidas')
  return {
    no_leidas: data.data?.no_leidas ?? 0,
    tipos_habilitados: data.data?.tipos_habilitados ?? [],
  }
}

export async function fetchNoLeidas(): Promise<number> {
  const info = await fetchNoLeidasInfo()
  return info.no_leidas
}

export async function fetchNotificacionesConfig(): Promise<NotificacionesConfigResponse> {
  const { data } = await api.get<{
    status: string
    data: NotificacionesConfigResponse
  }>('/admin/notificaciones/configuracion')
  return {
    tipos: data.data?.tipos ?? [],
    roles: data.data?.roles ?? [],
    usuarios: data.data?.usuarios ?? [],
  }
}

export async function updateRolNotificacionesConfig(
  roleId: number,
  config: Record<string, boolean>
): Promise<NotificacionRolConfig> {
  const { data } = await api.patch<{
    status: string
    message?: string
    data: NotificacionRolConfig
  }>(`/admin/notificaciones/configuracion/roles/${roleId}`, { config })
  return data.data
}

export async function updateUsuarioNotificacionesConfig(
  userId: number,
  config: Record<string, boolean | null>
): Promise<NotificacionUsuarioConfig> {
  const { data } = await api.patch<{
    status: string
    message?: string
    data: NotificacionUsuarioConfig
  }>(`/admin/notificaciones/configuracion/usuarios/${userId}`, { config })
  return data.data
}

export async function resetUsuarioNotificacionesOverrides(
  userId: number
): Promise<NotificacionUsuarioConfig> {
  const { data } = await api.delete<{
    status: string
    message?: string
    data: NotificacionUsuarioConfig
  }>(`/admin/notificaciones/configuracion/usuarios/${userId}/overrides`)
  return data.data
}

export async function marcarNotificacionLeida(
  id: number
): Promise<{ data: NotificacionItem; no_leidas: number }> {
  const { data } = await api.patch<{
    status: string
    data: NotificacionItem
    meta: { no_leidas: number }
  }>(`/notificaciones/${id}/leer`)

  const noLeidas = data.meta?.no_leidas ?? 0
  emitNotificacionesUpdated(noLeidas)
  return { data: data.data, no_leidas: noLeidas }
}

export async function marcarTodasNotificacionesLeidas(): Promise<{
  actualizadas: number
  no_leidas: number
}> {
  const { data } = await api.patch<{
    status: string
    data: { actualizadas: number; no_leidas: number }
  }>('/notificaciones/leer-todas')

  emitNotificacionesUpdated(0)
  return data.data
}

export function formatTiempoRelativo(isoDate: string | null): string {
  if (!isoDate) return ''
  const fecha = new Date(isoDate)
  if (isNaN(fecha.getTime())) return ''

  const diffSeg = Math.floor((Date.now() - fecha.getTime()) / 1000)
  if (diffSeg < 60) return 'Hace instantes'
  const diffMin = Math.floor(diffSeg / 60)
  if (diffMin < 60) return `Hace ${diffMin} min`
  const diffHs = Math.floor(diffMin / 60)
  if (diffHs < 24) return `Hace ${diffHs} h`
  const diffDias = Math.floor(diffHs / 24)
  if (diffDias < 7) return `Hace ${diffDias} d`
  return fecha.toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit', year: '2-digit' })
}
