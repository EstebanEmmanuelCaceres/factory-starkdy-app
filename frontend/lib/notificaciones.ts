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

/** Evento de ventana para sincronizar el contador entre Header y /dashboard/notificaciones */
export const NOTIFICACIONES_UPDATED_EVENT = 'notificaciones:updated'

export function emitNotificacionesUpdated(noLeidas?: number): void {
  if (typeof window === 'undefined') return
  window.dispatchEvent(
    new CustomEvent(NOTIFICACIONES_UPDATED_EVENT, { detail: { noLeidas } })
  )
}

export async function fetchNotificaciones(params?: {
  limit?: number
  solo_no_leidas?: boolean
}): Promise<{ data: NotificacionItem[]; no_leidas: number }> {
  const { data } = await api.get<{
    status: string
    data: NotificacionItem[]
    meta: { no_leidas: number }
  }>('/notificaciones', {
    params: {
      limit: params?.limit,
      solo_no_leidas: params?.solo_no_leidas ? 1 : undefined,
    },
  })

  return {
    data: data.data ?? [],
    no_leidas: data.meta?.no_leidas ?? 0,
  }
}

export async function fetchNoLeidas(): Promise<number> {
  const { data } = await api.get<{ status: string; data: { no_leidas: number } }>(
    '/notificaciones/no-leidas'
  )
  return data.data?.no_leidas ?? 0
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
