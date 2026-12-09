import api from './api'

export type AgrupacionCampanias = 'campania' | 'anuncio' | 'numero' | 'vendedor'

export interface ReporteCampaniasFilters {
  desde?: string
  hasta?: string
  agrupar?: AgrupacionCampanias
}

export interface ReporteCampaniasTotales {
  gasto: number | null
  conversaciones_meta: number | null
  leads_ctwa: number
  leads_organico: number
  pedidos: number
  facturado: number
  cobrado: number
  costo_por_pedido: number | null
  roas: number | null
  tasa_conversion: number | null
  pedidos_sin_dato: number
  porcentaje_sin_dato: number
}

export interface ReporteCampaniasFila {
  id: string | number
  nombre: string
  gasto: number | null
  conversaciones_meta: number | null
  leads_ctwa: number
  leads_organico: number
  pedidos: number
  facturado: number
  cobrado: number
  costo_por_pedido: number | null
  roas: number | null
  tasa_conversion: number | null
}

export interface ReporteCampaniasSinDato {
  pedidos: number
  facturado: number
  cobrado: number
}

export interface ReporteCampaniasData {
  desde: string
  hasta: string
  agrupar: AgrupacionCampanias
  ultima_sincronizacion_meta: string | null
  totales: ReporteCampaniasTotales
  filas: ReporteCampaniasFila[]
  sin_dato: ReporteCampaniasSinDato
}

export interface WhatsappNumeroVendedor {
  id: number
  name: string
  apellido?: string | null
}

export interface WhatsappNumero {
  id: number
  phone_number_id: string
  numero: string
  nombre: string | null
  vendedor_id: number | null
  activo: boolean
  vendedor?: WhatsappNumeroVendedor | null
}

export interface ActualizarWhatsappNumeroPayload {
  nombre?: string | null
  vendedor_id?: number | null
  activo?: boolean
}

export async function fetchReporteCampanias(
  filters?: ReporteCampaniasFilters
): Promise<ReporteCampaniasData> {
  const { data } = await api.get<{ status: string; data: ReporteCampaniasData }>(
    '/metricas/campanias',
    { params: filters }
  )
  return data.data
}

export async function fetchWhatsappNumeros(): Promise<WhatsappNumero[]> {
  const { data } = await api.get<{ status: string; data: WhatsappNumero[] }>(
    '/whatsapp-numeros'
  )
  return data.data
}

export async function actualizarWhatsappNumero(
  id: number,
  payload: ActualizarWhatsappNumeroPayload
): Promise<WhatsappNumero> {
  const { data } = await api.patch<{ status: string; data: WhatsappNumero }>(
    `/whatsapp-numeros/${id}`,
    payload
  )
  return data.data
}
