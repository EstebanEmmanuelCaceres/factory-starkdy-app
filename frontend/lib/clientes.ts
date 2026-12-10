import api from './api'
import { type Pedido } from './pedidos'

export const CLIENTE_RUBROS = [
  'Automotor',
  'Construcción e industria',
  'Deportes y fitness',
  'Comercio y retail',
  'Gastronomía',
  'Motos',
  'Tecnología y servicios',
  'Oficios y servicios técnicos',
  'Agro',
  'Salud',
  'Transporte y logística',
  'Servicios profesionales',
  'Eventos y entretenimiento',
  'Inmobiliarias',
  'Turismo y hotelería',
  'Belleza y estética',
  'Educación',
  'ONG, política y gobierno',
  'Otro',
] as const

export type ClienteRubro = (typeof CLIENTE_RUBROS)[number]

export interface Cliente {
  id: number
  nombre_cliente: string
  nombre_empresa: string
  rubro: string | null
  email: string | null
  telefono: string | null
  dni: string | null
  direccion: string | null
  provincia: string | null
  cp: string | null
  localidad: string | null
  ingreso: number
  valor_total: number
  saldo: number
  total_pedidos?: number
  saldo_disponible?: number | null
  alcanzo_limite?: boolean
  observaciones: string | null
  created_at: string
  updated_at: string
  pedidos?: Pedido[]
}

export interface CreateClienteInput {
  nombre_cliente: string
  nombre_empresa: string
  rubro: string
  email?: string | null
  telefono: string
  dni?: string | null
  direccion?: string | null
  provincia?: string | null
  cp?: string | null
  localidad?: string | null
  ingreso?: number
  valor_total?: number
  saldo?: number
  observaciones?: string | null
}

export interface UpdateClienteInput {
  nombre_cliente?: string
  nombre_empresa?: string
  rubro?: string | null
  email?: string | null
  telefono?: string
  dni?: string | null
  direccion?: string | null
  provincia?: string | null
  cp?: string | null
  localidad?: string | null
  ingreso?: number
  valor_total?: number
  saldo?: number
  observaciones?: string | null
}

export async function fetchClientes(filters?: { search?: string; nombre_empresa?: string; nombre_cliente?: string; with_pedidos?: boolean }): Promise<Cliente[]> {
  const { data } = await api.get<{ status: string; data: Cliente[] }>('/clientes', { params: filters })
  return data.data
}

export async function createCliente(input: CreateClienteInput): Promise<Cliente> {
  const { data } = await api.post<{ status: string; data: Cliente }>('/clientes', input)
  return data.data
}

export async function getCliente(id: number): Promise<Cliente> {
  const { data } = await api.get<{ status: string; data: Cliente }>(`/clientes/${id}`)
  return data.data
}

export async function updateCliente(id: number, input: UpdateClienteInput): Promise<Cliente> {
  const { data } = await api.patch<{ status: string; data: Cliente }>(`/clientes/${id}`, input)
  return data.data
}

export async function deleteCliente(id: number): Promise<void> {
  await api.delete(`/clientes/${id}`)
}

export async function clientesWithPedidos(filters?: { search?: string }): Promise<Cliente[]> {
  const { data } = await api.get<{ status: string; data: Cliente[] }>(`/clientes-with-pedidos`, { params: filters })
  return data.data
}

export type SaldosPendientesOrdenarPor =
  | 'saldo_pendiente'
  | 'total_pedidos'
  | 'total_pagado'
  | 'porcentaje_pagado'
  | 'nombre_cliente'
  | 'nombre_empresa'
  | 'ultimo_pedido'
  | 'ultima_finalizacion'

export interface PedidoProductoSaldoPendiente {
  nombre: string
  cantidad: number
  atributos?: Record<string, string | number | boolean | null> | null
}

export interface PedidoSaldoPendiente {
  id: number
  codigo: string
  estado: string
  precio: number
  monto_pagado: number
  saldo_pendiente: number
  created_at: string | null
  fecha_finalizacion: string | null
  productos?: PedidoProductoSaldoPendiente[]
  responsables?: string[]
}

export interface PagoSaldoPendiente {
  id: number
  pedido_id: number
  pedido_codigo: string
  monto: number
  tipo_cobro: string
  medio_pago: string
  vendedor_nombre: string
  observaciones: string | null
  fecha_pago: string | null
}

export interface ClienteSaldoPendiente {
  id: number
  nombre_cliente: string
  nombre_empresa: string
  email: string | null
  telefono: string | null
  total_pedidos: number
  total_pagado: number
  saldo_pendiente: number
  porcentaje_pagado: number
  cantidad_pedidos: number
  cantidad_pedidos_pendientes: number
  ultimo_pedido_at: string | null
  ultima_finalizacion_at: string | null
  pedidos: PedidoSaldoPendiente[]
  pagos: PagoSaldoPendiente[]
}

export interface SaldosPendientesResumen {
  total_clientes: number
  total_pedidos: number
  total_pagado: number
  total_saldo_pendiente: number
}

export type SaldosFechaCampo = 'creacion' | 'finalizacion'

export type SaldosEstadoFiltro =
  | 'activos'
  | 'pendiente'
  | 'listo_para_produccion'
  | 'en_progreso'
  | 'completado'
  | 'enviado'
  | 'enviado_faltante'

export interface SaldosPendientesFilters {
  search?: string
  vendedor_id?: number
  ordenar_por?: SaldosPendientesOrdenarPor
  direccion?: 'asc' | 'desc'
  fecha_desde?: string
  fecha_hasta?: string
  campo_fecha?: SaldosFechaCampo
  estado?: SaldosEstadoFiltro
}

export async function fetchSaldosPendientes(
  filters?: SaldosPendientesFilters
): Promise<{ data: ClienteSaldoPendiente[]; resumen: SaldosPendientesResumen }> {
  const { data } = await api.get<{
    status: string
    data: ClienteSaldoPendiente[]
    meta: { resumen: SaldosPendientesResumen }
  }>('/clientes/saldos-pendientes', { params: filters })

  return {
    data: data.data,
    resumen: data.meta?.resumen ?? {
      total_clientes: data.data.length,
      total_pedidos: 0,
      total_pagado: 0,
      total_saldo_pendiente: 0,
    },
  }
}