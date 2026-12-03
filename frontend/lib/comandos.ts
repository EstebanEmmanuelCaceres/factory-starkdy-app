import api from './api'

export type ComandoNombre =
  | 'tiendanube:sincronizar-productos'
  | 'tiendanube:sincronizar'
  | 'tiendanube:importar'
  | 'tiendanube:webhooks'
  | 'tiendanube:importar-csv'

export interface ComandosEstadoResponse {
  estado: {
    api_configurada: boolean
    store_id: string | null
    webhook_url: string | null
    client_secret_configurado: boolean
  }
  scheduler: Array<{
    comando: string
    frecuencia: string
    descripcion: string
  }>
}

export interface ComandoEjecucionResult {
  ok: boolean
  comando: ComandoNombre
  exit_code: number
  output: string
  duracion_ms: number
  message?: string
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
