import api from './api'
import type { ValoresAtributos } from './entities/atributos'
import { type Cliente } from './clientes'
import { type Product } from './products'
import { type User } from './auth'
import { type OrderImage } from './entities/orderImages'

export interface Pago {
  id: number
  pedido_id: number
  registrado_por: number
  medio: string
  estado: string
  monto: number
  moneda: string
  referencia_externa: string | null
  comprobante_url: string | null
  pagado_at: string | null
  tipo_cobro: 'seña' | 'parcial' | 'saldo' | 'unico'
  vendedor_id: number | null
  medio_pago: string | null
  observaciones: string | null
  fecha_pago: string | null
  created_at: string
  updated_at: string
  vendedor?: User
}

// Imagen adjunta a un comentario: es una imagen del pedido, así que también está en la galería
export type ImagenComentario = Pick<OrderImage, 'id' | 'url'>

export interface ComentarioPedido {
  id: number
  pedido_id: number
  user_id: number
  cuerpo: string
  created_at: string
  updated_at: string
  user?: Pick<User, 'id' | 'name'>
  imagenes?: ImagenComentario[]
}

// Progreso de producción: % de etapas completadas por producto y promedio del pedido
export interface ProgresoProducto {
  producto_id: number
  nombre: string
  etapas_totales: number
  etapas_completadas: number
  porcentaje: number | null // null si el producto no tiene etapas
}

export interface ProgresoPedido {
  pedido_id: number
  codigo: string
  estado: string
  porcentaje: number
  productos: ProgresoProducto[]
}

export type CanalMarketing =
  | 'ctwa'
  | 'organico'
  | 'tiendanube'
  | 'mercadolibre'
  | 'local'
  | 'recomendacion'
  | 'otro'

export interface EtapaActualPedido {
  id: number
  etapa_producto_id: number | null
  etapa_id: number | null
  nombre: string
  estado: string
  orden: number | null
  producto_id: number | null
  producto_nombre: string | null
  categoria_id?: number | null
  categoria_nombre?: string | null
  categorias?: { id: number; nombre: string }[]
  es_mi_categoria?: boolean
  puede_operar?: boolean
}

export type AtribucionTipo = 'auto' | 'manual' | 'sin_dato'

export interface MetaCampaniaResumen {
  id: string
  nombre: string
  estado?: string | null
}

export interface LeadAtribucionResumen {
  id: number
  canal: string
  meta_ad_id: string | null
  headline: string | null
  recibido_at: string
}

export const CANAL_MARKETING_LABELS: Record<CanalMarketing | 'sin_dato', string> = {
  ctwa: 'Meta Ads (WhatsApp)',
  organico: 'WhatsApp orgánico',
  tiendanube: 'Tiendanube',
  mercadolibre: 'MercadoLibre',
  local: 'Local',
  recomendacion: 'Recomendación',
  otro: 'Otro',
  sin_dato: 'Sin dato',
}

export const ATRIBUCION_TIPO_LABELS: Record<AtribucionTipo, string> = {
  auto: 'Automática',
  manual: 'Manual',
  sin_dato: 'Sin dato',
}

export const CANAL_MARKETING_OPTIONS: { value: CanalMarketing; label: string }[] = [
  { value: 'ctwa', label: CANAL_MARKETING_LABELS.ctwa },
  { value: 'organico', label: CANAL_MARKETING_LABELS.organico },
  { value: 'tiendanube', label: CANAL_MARKETING_LABELS.tiendanube },
  { value: 'mercadolibre', label: CANAL_MARKETING_LABELS.mercadolibre },
  { value: 'local', label: CANAL_MARKETING_LABELS.local },
  { value: 'recomendacion', label: CANAL_MARKETING_LABELS.recomendacion },
  { value: 'otro', label: CANAL_MARKETING_LABELS.otro },
]

export interface Pedido {
  id: number
  cliente_id: number
  user_id: number
  codigo: string
  estado: string
  prioridad: 'normal' | 'alta'
  fecha_entrega: string | null
  precio: number | null
  comentario?: string | null
  descripcion?: string | null
  tipo_pago?: 'unico' | 'parcial'
  // Origen del pedido: 'manual', 'tiendanube' o 'mercadolibre'
  origen?: string
  tiendanube_order_id?: string | null
  mercadolibre_order_id?: string | null
  mercadolibre_pack_id?: string | null
  // Atribución de marketing (Meta Ads / WhatsApp / manual)
  canal_marketing?: CanalMarketing | null
  meta_campania_id?: string | null
  atribucion_tipo?: AtribucionTipo | null
  meta_campania?: { id: string; nombre: string } | null
  lead_atribucion?: LeadAtribucionResumen | null
  // Etapa actual y etapas activas (para listado de pedidos / operarios)
  productos_count?: number
  etapa_actual?: EtapaActualPedido | null
  etapas_activas?: EtapaActualPedido[]
  // 'reposicion' = pedido que se vuelve a hacer porque el original llegó mal (ver lib/entities/reposiciones)
  tipo?: 'venta' | 'reposicion'
  pedido_origen_id?: number | null
  motivo_reposicion?: string | null
  pedido_origen?: { id: number; codigo: string } | null
  // true si ya se generó el remito en PDF (listado y detalle); el botón dice "Generar" o "Descargar" según esto
  remito_exists?: boolean
  // true si el pedido ya tiene su guía de envío en PDF cargada (listado y detalle)
  guia_exists?: boolean
  // Fecha en la que el pedido pasó a estado enviado / enviado_faltante (ISO string o null)
  fecha_envio?: string | null
  created_at: string
  updated_at: string
  cliente?: Cliente
  user?: User
  vendedor?: User
  // Una entrada por línea: un producto puede repetirse con distintos atributos
  productos?: (Product & { pivot?: LineaPedidoPivot })[]
  progreso?: ProgresoPedido
  pago?: Pago
  pagos?: Pago[]
  monto_pagado?: number
  saldo_pendiente?: number
  porcentaje_pagado?: number
  estado_pago?: 'sin_pago' | 'parcial' | 'pagado'
  comentarios?: ComentarioPedido[]
  tareas?: any[]
  imagenes?: OrderImage[]
  imagen_principal?: OrderImage
}

// Datos de la línea del pedido (pedido_productos)
/**
 * Determina si un pedido tiene su pago totalmente completado o si está pendiente.
 */
export function isPedidoPagoCompletado(pedido: Pedido): boolean {
  if (pedido.estado_pago === 'pagado') {
    return true
  }
  if (pedido.estado_pago === 'sin_pago' || pedido.estado_pago === 'parcial') {
    return false
  }
  const precio = Number(pedido.precio) || 0
  let paid = 0
  if (Array.isArray(pedido.pagos)) {
    paid = pedido.pagos
      .filter((p: any) => p.estado === 'pagado')
      .reduce((sum: number, p: any) => sum + Number(p.monto || 0), 0)
  } else if (pedido.pago && (pedido.pago as any).estado === 'pagado') {
    paid = Number((pedido.pago as any).monto || 0)
  } else if (pedido.monto_pagado !== undefined && pedido.monto_pagado !== null) {
    paid = Number(pedido.monto_pagado)
  }
  return precio > 0 && paid >= precio
}

export interface LineaPedidoPivot {
  id?: number
  cantidad: number
  atributos?: ValoresAtributos
}

export interface LineaPedidoInput {
  id: number              // id del producto
  cantidad: number
  atributos?: ValoresAtributos
}

export interface CreatePedidoInput {
  cliente_id?: number | null
  cliente?: any
  codigo: string
  prioridad: 'normal' | 'alta'
  fecha_entrega?: string | null
  precio?: number | null
  comentario?: string | null
  descripcion?: string | null
  tipo_pago?: 'unico' | 'parcial'
  origen?: string | null
  canal_marketing?: CanalMarketing | null
  meta_campania_id?: string | null
  monto_pago_inicial?: number | null
  medio_pago_inicial?: string | null
  observaciones_pago_inicial?: string | null
  comprobante_url_pago_inicial?: string | null
  productos?: LineaPedidoInput[]
  // Solo los responsables de cada etapa: las etapas se configuran en el producto, no en el pedido
  asignaciones?: { etapa_id?: number; user_id: number | null }[]
}

export interface UpdatePedidoInput {
  cliente_id?: number
  user_id?: number // vendedor del pedido, solo admin
  codigo?: string
  estado?: string
  prioridad?: 'normal' | 'alta'
  fecha_entrega?: string | null
  precio?: number | null
  comentario?: string | null
  descripcion?: string | null
  tipo_pago?: 'unico' | 'parcial'
  origen?: string | null
  canal_marketing?: CanalMarketing | null
  meta_campania_id?: string | null
  productos?: LineaPedidoInput[]
  // Solo los responsables de cada etapa: las etapas se configuran en el producto, no en el pedido
  asignaciones?: { etapa_id?: number; user_id: number | null }[]
}

export interface PedidoFilters {
  search?: string
  prioridad?: string
  estado?: string
  user_id?: string | number
  fecha_desde?: string
  fecha_hasta?: string
  pago_estado?: string
  origen?: string
  canal_marketing?: string
  meta_campania_id?: string
  atribucion_tipo?: string
}

export async function fetchPedidos(filters?: PedidoFilters): Promise<Pedido[]> {
  const { data } = await api.get<{ status: string; data: Pedido[] }>('/pedidos', { params: filters })
  return data.data
}

export async function createPedido(input: CreatePedidoInput): Promise<Pedido> {
  const { data } = await api.post<{ status: string; data: Pedido }>('/pedidos', input)
  return data.data
}

export async function getPedido(id: number): Promise<Pedido> {
  const { data } = await api.get<{ status: string; data: Pedido }>(`/pedidos/${id}`)
  return data.data
}

// Progreso de todos los pedidos en progreso (el listado y el detalle ya lo traen en 'progreso')
export async function fetchPedidosProgreso(): Promise<ProgresoPedido[]> {
  const { data } = await api.get<{ status: string; data: ProgresoPedido[] }>('/pedidos/progreso')
  return data.data
}

export async function getPedidoProgreso(id: number): Promise<ProgresoPedido> {
  const { data } = await api.get<{ status: string; data: ProgresoPedido }>(`/pedidos/${id}/progreso`)
  return data.data
}

// Completa en una sola petición todas las etapas pendientes de un producto del pedido
export async function completarEtapasProducto(pedidoId: number, productoId: number): Promise<{
  completadas: number
  estado: string
  progreso: ProgresoPedido
}> {
  const { data } = await api.post<{
    status: string
    data: { completadas: number; estado: string; progreso: ProgresoPedido }
  }>(`/pedidos/${pedidoId}/productos/${productoId}/completar-etapas`)
  return data.data
}

// Aplica al pedido las etapas que el producto tiene configuradas hoy (solo admin, en cualquier estado del pedido)
export async function regenerarEtapasProducto(pedidoId: number, productoId: number): Promise<{
  actualizado: boolean
  estado: string
  message: string
}> {
  const { data } = await api.post<{
    status: string
    message: string
    data: { actualizado: boolean; estado: string }
  }>(`/pedidos/${pedidoId}/productos/${productoId}/regenerar-etapas`)
  return { ...data.data, message: data.message }
}

export async function updatePedido(id: number, input: UpdatePedidoInput): Promise<Pedido> {
  const { data } = await api.patch<{ status: string; data: Pedido }>(`/pedidos/${id}`, input)
  return data.data
}

export async function deletePedido(id: number): Promise<void> {
  await api.delete(`/pedidos/${id}`)
}

export async function generatePedidoTasks(id: number): Promise<void> {
  await api.post(`/pedidos/${id}/generar-tareas`)
}

// ── Llamadas API de Pagos ───────────────────────────────────────
export async function fetchPedidoPagos(pedidoId: number): Promise<Pago[]> {
  const { data } = await api.get<{ status: string; data: Pago[] }>(`/pedidos/${pedidoId}/pagos`)
  return data.data
}

export async function createPedidoPago(pedidoId: number, input: {
  monto: number
  medio_pago: string
  tipo_cobro: 'seña' | 'parcial' | 'saldo' | 'unico'
  observaciones?: string
  fecha_pago?: string
  comprobante_url?: string | null
}): Promise<{ status: string; message: string; data: Pago; pedido: Pedido }> {
  const { data } = await api.post<{ status: string; message: string; data: Pago; pedido: Pedido }>(`/pedidos/${pedidoId}/pagos`, input)
  return data
}

export async function updatePedidoPago(pagoId: number, input: {
  monto?: number
  medio_pago?: string
  tipo_cobro?: 'seña' | 'parcial' | 'saldo' | 'unico'
  observaciones?: string
  fecha_pago?: string
  estado?: 'pendiente' | 'pagado' | 'anulado'
}): Promise<{ status: string; message: string; data: Pago; pedido: Pedido }> {
  const { data } = await api.patch<{ status: string; message: string; data: Pago; pedido: Pedido }>(`/pagos/${pagoId}`, input)
  return data
}

// destroy hace anulación lógica, pasándole el ID de pago
export async function deletePedidoPago(pagoId: number): Promise<{ status: string; message: string; data: Pago; pedido: Pedido }> {
  const { data } = await api.delete<{ status: string; message: string; data: Pago; pedido: Pedido }>(`/pagos/${pagoId}`)
  return data
}

// ── Llamadas API de Comentarios ─────────────────────────────────
export async function fetchPedidoComentarios(pedidoId: number): Promise<ComentarioPedido[]> {
  const { data } = await api.get<{ status: string; data: ComentarioPedido[] }>(`/pedidos/${pedidoId}/comentarios`)
  return data.data
}

// Las imágenes vuelven completas para sumarlas a las del pedido (galería y portada)
export async function createPedidoComentario(
  pedidoId: number,
  cuerpo: string,
  imagenes: File[] = [],
  mencionados?: number[],
): Promise<ComentarioPedido & { imagenes: OrderImage[] }> {
  const form = new FormData()
  if (cuerpo.trim()) form.append('cuerpo', cuerpo.trim())
  imagenes.forEach((file) => form.append('imagenes[]', file))
  if (mencionados && mencionados.length > 0) {
    Array.from(new Set(mencionados)).forEach((id) => form.append('mencionados[]', String(id)))
  }
  const { data } = await api.post<{ status: string; data: ComentarioPedido & { imagenes: OrderImage[] } }>(
    `/pedidos/${pedidoId}/comentarios`,
    form,
    { headers: { 'Content-Type': 'multipart/form-data' } },
  )
  return data.data
}

export async function updatePedidoComentario(
  pedidoId: number,
  comentarioId: number,
  cuerpo: string,
  mencionados?: number[],
): Promise<Pick<ComentarioPedido, 'id' | 'cuerpo' | 'updated_at'>> {
  const payload: { cuerpo: string; mencionados?: number[] } = { cuerpo }
  if (mencionados && mencionados.length > 0) {
    payload.mencionados = Array.from(new Set(mencionados))
  }
  const { data } = await api.patch<{ status: string; data: Pick<ComentarioPedido, 'id' | 'cuerpo' | 'updated_at'> }>(
    `/pedidos/${pedidoId}/comentarios/${comentarioId}`,
    payload,
  )
  return data.data
}

// Borrado lógico: el comentario deja de listarse, sus imágenes quedan en la galería
export async function deletePedidoComentario(pedidoId: number, comentarioId: number): Promise<void> {
  await api.delete(`/pedidos/${pedidoId}/comentarios/${comentarioId}`)
}

// Cambia el estado de varios pedidos en una sola petición (solo admin)
export async function cambiarEstadoPedidos(ids: number[], estado: string): Promise<{ ids: number[]; estado: string }> {
  const { data } = await api.patch<{ status: string; data: { ids: number[]; estado: string } }>('/pedidos/estado', { ids, estado })
  return data.data
}

export async function fetchCompletadosPorCobrar(): Promise<Pedido[]> {
  const { data } = await api.get<{ status: string; data: Pedido[] }>('/pedidos/completados-por-cobrar')
  return data.data
}

// Pedido completado al que le faltan datos de envío del cliente (GET /pedidos/completados-sin-datos)
export interface PedidoSinDatos {
  id: number
  codigo: string
  created_at: string | null
  cliente: { id: number; nombre_cliente: string; nombre_empresa: string | null } | null
  vendedor: { id: number; name: string } | null
  datos_faltantes: { clave: string; etiqueta: string }[]
}

export async function fetchCompletadosSinDatos(): Promise<PedidoSinDatos[]> {
  const { data } = await api.get<{ status: string; data: PedidoSinDatos[] }>('/pedidos/completados-sin-datos')
  return data.data
}

export async function fetchPedidosDespacho(): Promise<Pedido[]> {
  const { data } = await api.get<{ status: string; data: Pedido[] }>('/pedidos/despacho')
  return data.data
}

// ── Atribución de marketing y campañas de Meta ──────────────────
export async function fetchCampanias(): Promise<MetaCampaniaResumen[]> {
  const { data } = await api.get<{ status: string; data: MetaCampaniaResumen[] }>('/meta/campanias')
  return data.data
}

export async function actualizarAtribucion(
  pedidoId: number,
  payload: { canal_marketing: CanalMarketing; meta_campania_id?: string | null },
): Promise<Pedido> {
  const { data } = await api.patch<{ status: string; data: Pedido }>(
    `/pedidos/${pedidoId}/atribucion`,
    payload,
  )
  return data.data
}
