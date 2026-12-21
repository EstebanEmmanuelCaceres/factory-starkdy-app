import api from './api'

export type TipoNotificacion = 'pedido_creado' | 'cobro_registrado' | string

export interface NotificacionActor {
  id: number
  name: string
}

export interface NotificacionMetadata {
  pedido_id?: number
  pedido_codigo?: string
  pago_id?: number
  cobro_id?: number
  cliente_nombre?: string
  monto?: number
  medio_pago?: string
  tipo_cobro?: string
  origen?: string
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
}

export interface NotificacionesConfigResponse {
  tipos: NotificacionTipoConfig[]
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
  const isPedido = item.tipo === 'pedido_creado' || item.entidad_tipo === 'pedido'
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
    usuarios: data.data?.usuarios ?? [],
  }
}

export async function updateUsuarioNotificacionesConfig(
  userId: number,
  config: Record<string, boolean>
): Promise<NotificacionUsuarioConfig> {
  const { data } = await api.patch<{
    status: string
    message?: string
    data: NotificacionUsuarioConfig
  }>(`/admin/notificaciones/configuracion/usuarios/${userId}`, { config })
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
