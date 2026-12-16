import api from './api'

export type PlataformaIntegracion = 'tiendanube' | 'mercadolibre'

export type ComandoNombre =
  | 'tiendanube:sincronizar-productos'
  | 'tiendanube:sincronizar'
  | 'tiendanube:importar'
  | 'tiendanube:webhooks'
  | 'tiendanube:importar-csv'
  | 'mercadolibre:sincronizar'
  | 'mercadolibre:importar'
  | 'mercadolibre:renovar-token'

export interface ComandoDefinicion {
  comando: ComandoNombre
  plataforma?: PlataformaIntegracion
  descripcion?: string
}

export interface SchedulerJobInfo {
  comando: string
  plataforma?: PlataformaIntegracion
  frecuencia: string
  descripcion: string
}

export interface ComandosEstadoResponse {
  estado: {
    api_configurada: boolean
    store_id: string | null
    webhook_url: string | null
    client_secret_configurado: boolean
  }
  comandos?: ComandoDefinicion[]
  scheduler: SchedulerJobInfo[]
  scheduler_mercadolibre?: SchedulerJobInfo[]
}

export interface ComandoEjecucionResult {
  ok: boolean
  comando: ComandoNombre
  plataforma?: PlataformaIntegracion
  exit_code: number
  output: string
  duracion_ms: number
  message?: string
}

export interface MercadoLibreCuentaResumen {
  ml_user_id: string
  nickname: string | null
  site_id: string
  expires_at: string | null
  ultimo_error: string | null
}

export interface MercadoLibreEstadoResponse {
  configurado: boolean
  conectado: boolean
  cuenta: MercadoLibreCuentaResumen | null
}

export async function fetchComandosEstado(): Promise<ComandosEstadoResponse> {
  const { data } = await api.get<ComandosEstadoResponse>('/admin/comandos')
  return data
}

export async function ejecutarComandoJson(
  payload: Record<string, unknown> & { comando: ComandoNombre }
): Promise<ComandoEjecucionResult> {
  const { data } = await api.post<ComandoEjecucionResult>('/admin/comandos/ejecutar', payload, {
    timeout: 180000,
  })
  return data
}

export async function ejecutarImportarCsv(params: {
  archivo: File
  incluir_ocultos: boolean
  reemplazar: boolean
}): Promise<ComandoEjecucionResult> {
  const formData = new FormData()
  formData.append('comando', 'tiendanube:importar-csv')
  formData.append('archivo', params.archivo)
  formData.append('incluir_ocultos', params.incluir_ocultos ? '1' : '0')
  formData.append('reemplazar', params.reemplazar ? '1' : '0')

  const { data } = await api.post<ComandoEjecucionResult>('/admin/comandos/ejecutar', formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
    timeout: 180000,
  })
  return data
}

// ── Mercado Libre OAuth ──────────────────────────────────────────

export async function getMercadoLibreEstado(): Promise<MercadoLibreEstadoResponse> {
  const { data } = await api.get<MercadoLibreEstadoResponse>('/admin/mercadolibre/estado')
  return data
}

export async function getMercadoLibreAuthUrl(): Promise<{ url: string }> {
  const { data } = await api.get<{ url: string }>('/admin/mercadolibre/auth-url')
  return data
}

export async function desconectarMercadoLibre(): Promise<{ message: string }> {
  const { data } = await api.delete<{ message: string }>('/admin/mercadolibre/desconectar')
  return data
}
