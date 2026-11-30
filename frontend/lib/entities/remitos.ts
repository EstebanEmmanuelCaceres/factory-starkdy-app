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

  const url = URL.createObjectURL(data)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = `remito-${codigoPedido}.pdf`
  document.body.appendChild(enlace)
  enlace.click()
  enlace.remove()
  URL.revokeObjectURL(url)
}
