import api from './api'

// ── Tipos de la API /produccion ──────────────────────────────────

export type EstadoPlazo = 'vencido' | 'vence_hoy' | 'proximo' | 'en_plazo'
export type Confianza = 'alta' | 'media' | 'baja'

export interface LineaProducto {
  id: number
  nombre: string
  cantidad: number
  familia_id: number | null
}

export interface PersonaRef {
  id: number
  nombre: string
}

export interface Estimacion {
  dias: number
  rango: [number, number]
  fuente: 'producto' | 'familia' | 'global' | 'sin_datos'
  base: string
  confianza: Confianza
}

export interface PedidoActivo {
  id: number
  codigo: string | null
  imagen_url: string | null
  cliente: string
  tipo: string | null
  prioridad: string | null
  estado: string
  creado: string
  productos: LineaProducto[]
  familia_ids: number[]
  encargados: PersonaRef[]
  etapas: { completadas: number; total: number; actual: string | null }
  saldo: number | null
  estimacion: Estimacion
  fecha_estimada: string
  dias_transcurridos: number
  plazo: { estado: EstadoPlazo; dias: number; orden: number }
}

export interface TableroData {
  pedidos: PedidoActivo[]
  con_saldos: boolean
  generado_at: string
}

export interface MovimientoData {
  desde: string
  hasta: string
  dias: { fecha: string; nuevos: number; enviados: number }[]
  totales: { nuevos: number; enviados: number }
}

export interface TareaActividad {
  id: number
  pedido_id: number
  usuario_id: number | null
  usuario: string
  etapa: string
  cliente: string
  producto: string
  cantidad: number | null
  fin: string | null
  minutos: number | null
  inicio_real: boolean | null
}

export interface TareaEnCurso {
  id: number
  pedido_id: number
  usuario_id: number | null
  usuario: string
  etapa: string
  cliente: string
  producto: string
  cantidad: number | null
  inicio: string | null
  minutos_en_curso: number | null
  ultima: TareaActividad | null
}

export interface ActividadData {
  en_curso: TareaEnCurso[]
  sin_tarea: { usuario_id: number; usuario: string; ultima: TareaActividad | null }[]
  completadas: TareaActividad[]
}

export interface ResumenDias {
  n: number
  min: number
  promedio: number
  mediana: number
  p75: number
  max: number
  rango: [number, number]
  confianza: Confianza
}

export interface FilaTiempoFamilia extends ResumenDias {
  id: number
  nombre: string
}

export interface FilaTiempoProducto extends ResumenDias {
  id: number
  nombre: string
  familia_id: number | null
  familia: string | null
}

export interface FilaTiempoEtapa {
  etapa: string
  tareas: number
  con_inicio_pct: number
  n: number
  promedio: number
  mediana: number
  p75: number
  max: number
}

export interface TiemposData {
  ventana: { dias: number; desde: string; hasta: string }
  calculado_at: string
  pedidos: number
  global: ResumenDias | null
  familias: FilaTiempoFamilia[]
  productos: FilaTiempoProducto[]
  etapas: { todas: FilaTiempoEtapa[]; por_familia: Record<string, FilaTiempoEtapa[]> }
}

export interface PedidoHistorial {
  id: number
  codigo: string | null
  cliente: string
  tipo: string | null
  productos: LineaProducto[]
  familia_ids: number[]
  usuarios: PersonaRef[]
  creado: string
  listo: string | null
  completado: string
  dias_diseno: number | null
  dias_produccion: number | null
  dias_total: number
  p75: number
  diferencia: number
}

export interface HistorialData {
  desde: string
  hasta: string
  pedidos: PedidoHistorial[]
}

export interface FamiliaProducto {
  id: number
  nombre: string
}

// ── Llamadas ──────────────────────────────────────────────────────

type Envoltorio<T> = { status: string; data: T }

export async function fetchTablero(): Promise<TableroData> {
  const { data } = await api.get<Envoltorio<TableroData>>('/produccion/tablero')
  return data.data
}

export async function fetchMovimiento(dias: 7 | 30 | 90): Promise<MovimientoData> {
  const { data } = await api.get<Envoltorio<MovimientoData>>('/produccion/movimiento', { params: { dias } })
  return data.data
}

export async function fetchActividad(): Promise<ActividadData> {
  const { data } = await api.get<Envoltorio<ActividadData>>('/produccion/actividad')
  return data.data
}

export async function fetchTiempos(): Promise<TiemposData> {
  const { data } = await api.get<Envoltorio<TiemposData>>('/produccion/tiempos')
  return data.data
}

export async function fetchHistorialProduccion(params: { desde?: string; hasta?: string }): Promise<HistorialData> {
  const { data } = await api.get<Envoltorio<HistorialData>>('/produccion/historial', { params })
  return data.data
}

export async function fetchFamiliasProducto(): Promise<FamiliaProducto[]> {
  const { data } = await api.get<Envoltorio<FamiliaProducto[]>>('/familias-producto')
  return data.data
}
