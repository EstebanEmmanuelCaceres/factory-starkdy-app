import api from '../api'

// Remito en PDF de un pedido completado. Lo genera el backend (RemitoService) una sola vez y queda guardado:
// la primera vez se "genera" y las siguientes solo se "descarga".

// Quiénes pueden: RemitoController::ROLES_PERMITIDOS. Y solo con el pedido completado (RemitoService::ESTADO_REQUERIDO)
export const ROLES_REMITO = ['admin', 'encargado']
export const ESTADO_REMITO = 'completado'

export const puedeVerRemito = (role: string | null | undefined, pedido: { estado: string }) =>
  !!role && ROLES_REMITO.includes(role) && pedido.estado === ESTADO_REMITO

export interface RemitoGenerado {
  id: number
  pedido_id: number
  generado_por: string | null
  generado_at: string
}

// Si el pedido ya tiene remito devuelve el guardado (no lo regenera)
export async function generarRemito(pedidoId: number): Promise<RemitoGenerado> {
  const { data } = await api.post<{ status: string; data: RemitoGenerado }>(`/pedidos/${pedidoId}/remito`)
  return data.data
}

// Baja el PDF guardado y lo descarga en el navegador. El endpoint exige sesión, por eso no es un link directo.
export async function descargarRemito(pedidoId: number, codigoPedido: string): Promise<void> {
  const { data } = await api.get<Blob>(`/pedidos/${pedidoId}/remito`, { responseType: 'blob' })
  dispararDescargaBlob(data, `remito-${codigoPedido}.pdf`)
}

// Genera los remitos faltantes para los pedidos indicados y descarga un único PDF combinado (un remito por página).
export async function descargarRemitosLote(pedidoIds: number[], codigoUnico?: string): Promise<void> {
  const { data } = await api.post<Blob>(
    '/pedidos/remitos/descargar',
    { pedido_ids: pedidoIds },
    { responseType: 'blob', timeout: 120000 }
  )
  const hoy = new Date().toISOString().slice(0, 10)
  const nombre = pedidoIds.length === 1 && codigoUnico ? `remito-${codigoUnico}.pdf` : `remitos-${hoy}.pdf`
  dispararDescargaBlob(data, nombre)
}

function dispararDescargaBlob(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = filename
  document.body.appendChild(enlace)
  enlace.click()
  enlace.remove()
  URL.revokeObjectURL(url)
}
