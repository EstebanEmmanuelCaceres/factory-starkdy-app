import api from '../api'
import { descargarBlob } from '../descargarBlob'

// Guía de envío en PDF de un pedido. Una por pedido: cargar otra reemplaza a la anterior.
// El backend (GuiaService) guarda el archivo en un disco privado y controla quién puede cargarla y bajarla.

// Mismas reglas que GuiaService: cargar, reemplazar y quitar solo admin y encargado
export const ROLES_GESTION_GUIA = ['admin', 'encargado']
// Pueden descargarla: admin, encargado y diseñador/a en cualquier pedido, y el vendedor solo en los suyos
// (esto último lo controla el servidor; el listado del vendedor ya trae solo sus pedidos)
export const ROLES_VEN_GUIA = ['admin', 'encargado', 'disenador', 'disenadora', 'vendedor']

export const GUIA_MAX_MB = 10 // config/guia.php

export const puedeGestionarGuia = (role?: string | null) => !!role && ROLES_GESTION_GUIA.includes(role)
export const puedeVerGuia = (role?: string | null) => !!role && ROLES_VEN_GUIA.includes(role)

export interface GuiaCargada {
  id: number
  pedido_id: number
  subido_por: string | null
  subido_at: string
}

// Carga la guía o reemplaza la que ya había
export async function subirGuia(pedidoId: number, archivo: File): Promise<GuiaCargada> {
  const formData = new FormData()
  formData.append('archivo', archivo)

  const { data } = await api.post<{ status: string; data: GuiaCargada }>(`/pedidos/${pedidoId}/guia`, formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
    timeout: 120000,
  })
  return data.data
}

export async function descargarGuia(pedidoId: number, codigoPedido: string): Promise<void> {
  const { data } = await api.get<Blob>(`/pedidos/${pedidoId}/guia`, { responseType: 'blob' })
  descargarBlob(data, `guia-${codigoPedido}.pdf`)
}

export async function quitarGuia(pedidoId: number): Promise<void> {
  await api.delete(`/pedidos/${pedidoId}/guia`)
}
