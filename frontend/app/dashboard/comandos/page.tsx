'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import RoleGuard from '@/components/RoleGuard'
import {
  desconectarMercadoLibre,
  ejecutarComandoJson,
  ejecutarImportarCsv,
  fetchComandosEstado,
  getMercadoLibreAuthUrl,
  getMercadoLibreEstado,
  type ComandoEjecucionResult,
  type ComandoNombre,
  type ComandosEstadoResponse,
  type MercadoLibreEstadoResponse,
  type PlataformaIntegracion,
  type SchedulerJobInfo,
} from '@/lib/comandos'

interface LogEntry extends ComandoEjecucionResult {
  id: string
  timestamp: string
  resumen: string
  plataforma: PlataformaIntegracion
}

interface MlBannerState {
  type: 'success' | 'error'
  message: string
}

const DEFAULT_TN_SCHEDULER: SchedulerJobInfo[] = [
  {
    comando: 'tiendanube:sincronizar',
    plataforma: 'tiendanube',
    frecuencia: 'Cada 30 minutos',
    descripcion: 'Importa ventas pagadas y cancelaciones de las últimas 24 h.',
  },
  {
    comando: 'tiendanube:sincronizar-productos',
    plataforma: 'tiendanube',
    frecuencia: 'Todos los días a las 12:00 (Argentina)',
    descripcion: 'Sincroniza el catálogo visible de productos y variantes.',
  },
]

const DEFAULT_ML_SCHEDULER: SchedulerJobInfo[] = [
  {
    comando: 'mercadolibre:sincronizar',
    plataforma: 'mercadolibre',
    frecuencia: 'Cada 30 minutos',
    descripcion: 'Importa ventas pagadas y cancelaciones recientes de Mercado Libre.',
  },
  {
    comando: 'mercadolibre:renovar-token',
    plataforma: 'mercadolibre',
    frecuencia: 'Cada 4 horas',
    descripcion: 'Renueva preventivamente el token OAuth para mantener activa la conexión.',
  },
]

function formatDuration(ms: number): string {
  if (ms < 1000) return `${ms} ms`
  return `${(ms / 1000).toFixed(2)} s`
}

function formatDateTime(iso: string | null | undefined): string {
  if (!iso) return 'Sin dato'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('es-AR', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function isTokenExpired(iso: string | null | undefined): boolean {
  if (!iso) return false
  const ms = new Date(iso).getTime()
  return !Number.isNaN(ms) && ms <= Date.now()
}

function inferPlataforma(job: SchedulerJobInfo): PlataformaIntegracion {
  if (job.plataforma) return job.plataforma
  return job.comando.startsWith('mercadolibre:') ? 'mercadolibre' : 'tiendanube'
}

export default function ComandosPage() {
  const [activeTab, setActiveTab] = useState<PlataformaIntegracion>('tiendanube')

  // Estado Tiendanube + scheduler general
  const [estadoData, setEstadoData] = useState<ComandosEstadoResponse | null>(null)
  const [loadingEstado, setLoadingEstado] = useState(true)
  const [estadoError, setEstadoError] = useState('')

  // Estado Mercado Libre OAuth
  const [mlEstado, setMlEstado] = useState<MercadoLibreEstadoResponse | null>(null)
  const [loadingMlEstado, setLoadingMlEstado] = useState(true)
  const [mlEstadoError, setMlEstadoError] = useState('')
  const [mlActionLoading, setMlActionLoading] = useState<'connect' | 'disconnect' | null>(null)
  const [mlBanner, setMlBanner] = useState<MlBannerState | null>(null)

  // Comando actualmente en ejecución (null si ninguno)
  const [runningCmd, setRunningCmd] = useState<ComandoNombre | null>(null)

  // Historial de ejecuciones en consola
  const [logs, setLogs] = useState<LogEntry[]>([])
  const [copiedId, setCopiedId] = useState<string | null>(null)
  const consoleRef = useRef<HTMLDivElement | null>(null)

  // ── Tiendanube forms ───────────────────────────────────────────
  // 1. tiendanube:sincronizar-productos
  const [prodPorPagina, setProdPorPagina] = useState(100)
  const [prodIncluirOcultos, setProdIncluirOcultos] = useState(false)
  const [prodReemplazar, setProdReemplazar] = useState(false)

  // 2. tiendanube:sincronizar
  const [ventasHoras, setVentasHoras] = useState(24)
  const [ventasPorPagina, setVentasPorPagina] = useState(100)

  // 3. tiendanube:importar
  const [ordenId, setOrdenId] = useState('')

  // 4. tiendanube:webhooks
  const [webhookAccion, setWebhookAccion] = useState<'listar' | 'registrar' | 'borrar'>('listar')
  const [webhookId, setWebhookId] = useState('')

  // 5. tiendanube:importar-csv
  const [csvFile, setCsvFile] = useState<File | null>(null)
  const [csvIncluirOcultos, setCsvIncluirOcultos] = useState(false)
  const [csvReemplazar, setCsvReemplazar] = useState(false)
  const csvInputRef = useRef<HTMLInputElement | null>(null)

  // ── Mercado Libre forms ────────────────────────────────────────
  // 1. mercadolibre:sincronizar
  const [mlVentasHoras, setMlVentasHoras] = useState(24)
  const [mlVentasPorPagina, setMlVentasPorPagina] = useState(50)

  // 2. mercadolibre:importar
  const [mlOrdenId, setMlOrdenId] = useState('')

  const loadMlEstado = useCallback(async () => {
    setLoadingMlEstado(true)
    setMlEstadoError('')
    try {
      const data = await getMercadoLibreEstado()
      setMlEstado(data)
    } catch (err: unknown) {
      setMlEstadoError(
        err instanceof Error ? err.message : 'No se pudo consultar el estado de Mercado Libre.'
      )
    } finally {
      setLoadingMlEstado(false)
    }
  }, [])

  // Leer query params de retorno OAuth (?ml=connected | ?ml=error&reason=...)
  useEffect(() => {
    if (typeof window === 'undefined') return
    const params = new URLSearchParams(window.location.search)
    const mlStatus = params.get('ml')
    if (mlStatus === 'connected') {
      setActiveTab('mercadolibre')
      setMlBanner({
        type: 'success',
        message: 'Cuenta de Mercado Libre conectada correctamente. Ya podés sincronizar órdenes.',
      })
      window.history.replaceState({}, '', window.location.pathname)
    } else if (mlStatus === 'error') {
      const reason = params.get('reason')
      setActiveTab('mercadolibre')
      setMlBanner({
        type: 'error',
        message: reason
          ? `No se pudo conectar Mercado Libre: ${reason}`
          : 'Ocurrió un error al completar la autorización OAuth con Mercado Libre.',
      })
      window.history.replaceState({}, '', window.location.pathname)
    }
  }, [])

  useEffect(() => {
    let active = true
    ;(async () => {
      try {
        const data = await fetchComandosEstado()
        if (active) setEstadoData(data)
      } catch (err: unknown) {
        if (active) {
          setEstadoError(
            err instanceof Error ? err.message : 'No se pudo consultar el estado de la integración.'
          )
        }
      } finally {
        if (active) setLoadingEstado(false)
      }
    })()

    loadMlEstado()

    return () => {
      active = false
    }
  }, [loadMlEstado])

  const pushLog = (
    result: ComandoEjecucionResult,
    resumen: string,
    plataforma: PlataformaIntegracion
  ) => {
    const entry: LogEntry = {
      ...result,
      id: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
      timestamp: new Date().toLocaleTimeString('es-AR', {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
      }),
      resumen,
      plataforma: result.plataforma ?? plataforma,
    }
    setLogs((prev) => [entry, ...prev])
    setTimeout(() => {
      consoleRef.current?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
    }, 50)
  }

  const runAction = async (
    comando: ComandoNombre,
    resumen: string,
    plataforma: PlataformaIntegracion,
    executor: () => Promise<ComandoEjecucionResult>
  ) => {
    if (runningCmd) return
    setRunningCmd(comando)
    const start = performance.now()
    try {
      const res = await executor()
      pushLog(res, resumen, plataforma)
    } catch (err: unknown) {
      pushLog(
        {
          ok: false,
          comando,
          plataforma,
          exit_code: 1,
          output: err instanceof Error ? err.message : 'Error inesperado al ejecutar el comando.',
          duracion_ms: Math.round(performance.now() - start),
        },
        resumen,
        plataforma
      )
    } finally {
      setRunningCmd(null)
    }
  }

  // ── Handlers Tiendanube ────────────────────────────────────────
  const handleSincronizarProductos = async (e: React.FormEvent) => {
    e.preventDefault()
    if (
      prodReemplazar &&
      !window.confirm(
        'Activaste la opción "--reemplazar". Los productos locales que no estén en Tiendanube serán dados de baja lógica. ¿Continuar?'
      )
    ) {
      return
    }
    const flags = [
      `--por-pagina=${prodPorPagina}`,
      prodIncluirOcultos ? '--incluir-ocultos' : null,
      prodReemplazar ? '--reemplazar' : null,
    ]
      .filter(Boolean)
      .join(' ')

    await runAction(
      'tiendanube:sincronizar-productos',
      `tiendanube:sincronizar-productos ${flags}`,
      'tiendanube',
      () =>
        ejecutarComandoJson({
          comando: 'tiendanube:sincronizar-productos',
          por_pagina: prodPorPagina,
          incluir_ocultos: prodIncluirOcultos,
          reemplazar: prodReemplazar,
        })
    )
  }

  const handleSincronizarVentas = async (e: React.FormEvent) => {
    e.preventDefault()
    const resumen = `tiendanube:sincronizar --horas=${ventasHoras} --por-pagina=${ventasPorPagina}`
    await runAction('tiendanube:sincronizar', resumen, 'tiendanube', () =>
      ejecutarComandoJson({
        comando: 'tiendanube:sincronizar',
        horas: ventasHoras,
        por_pagina: ventasPorPagina,
      })
    )
  }

  const handleImportarOrden = async (e: React.FormEvent) => {
    e.preventDefault()
    const cleanId = ordenId.trim()
    if (!cleanId) return
    await runAction('tiendanube:importar', `tiendanube:importar ${cleanId}`, 'tiendanube', () =>
      ejecutarComandoJson({
        comando: 'tiendanube:importar',
        orden: cleanId,
      })
    )
  }

  const handleWebhooks = async (e: React.FormEvent) => {
    e.preventDefault()
    const cleanId = webhookId.trim()
    if (webhookAccion === 'borrar') {
      if (!cleanId) return
      if (!window.confirm(`¿Seguro que querés borrar el webhook #${cleanId} en Tiendanube?`)) {
        return
      }
    }
    const resumen =
      webhookAccion === 'borrar'
        ? `tiendanube:webhooks borrar ${cleanId}`
        : `tiendanube:webhooks ${webhookAccion}`

    await runAction('tiendanube:webhooks', resumen, 'tiendanube', () =>
      ejecutarComandoJson({
        comando: 'tiendanube:webhooks',
        accion: webhookAccion,
        id: webhookAccion === 'borrar' ? cleanId : undefined,
      })
    )
  }

  const handleImportarCsv = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!csvFile) return
    if (
      csvReemplazar &&
      !window.confirm(
        'Activaste la opción "--reemplazar". Los productos activos que no estén en el CSV serán dados de baja lógica. ¿Continuar?'
      )
    ) {
      return
    }
    const flags = [
      csvFile.name,
      csvIncluirOcultos ? '--incluir-ocultos' : null,
      csvReemplazar ? '--reemplazar' : null,
    ]
      .filter(Boolean)
      .join(' ')

    await runAction('tiendanube:importar-csv', `tiendanube:importar-csv ${flags}`, 'tiendanube', () =>
      ejecutarImportarCsv({
        archivo: csvFile,
        incluir_ocultos: csvIncluirOcultos,
        reemplazar: csvReemplazar,
      })
    )
  }

  // ── Handlers Mercado Libre OAuth & Comandos ────────────────────
  const handleConectarMercadoLibre = async () => {
    if (mlActionLoading) return
    setMlActionLoading('connect')
    setMlBanner(null)
    try {
      const { url } = await getMercadoLibreAuthUrl()
      window.location.href = url
    } catch (err: unknown) {
      setMlBanner({
        type: 'error',
        message:
          err instanceof Error
            ? err.message
            : 'No se pudo generar la URL de autorización de Mercado Libre.',
      })
      setMlActionLoading(null)
    }
  }

  const handleDesconectarMercadoLibre = async () => {
    if (mlActionLoading) return
    const confirmed = window.confirm(
      '¿Seguro que querés desconectar la cuenta de Mercado Libre? Dejarán de sincronizarse automáticamente las órdenes hasta que vuelvas a conectar.'
    )
    if (!confirmed) return

    setMlActionLoading('disconnect')
    setMlBanner(null)
    try {
      const res = await desconectarMercadoLibre()
      setMlBanner({
        type: 'success',
        message: res.message || 'Cuenta de Mercado Libre desconectada correctamente.',
      })
      await loadMlEstado()
    } catch (err: unknown) {
      setMlBanner({
        type: 'error',
        message:
          err instanceof Error
            ? err.message
            : 'No se pudo desconectar la cuenta de Mercado Libre.',
      })
    } finally {
      setMlActionLoading(null)
    }
  }

  const handleMlSincronizarVentas = async (e: React.FormEvent) => {
    e.preventDefault()
    const resumen = `mercadolibre:sincronizar --horas=${mlVentasHoras} --por-pagina=${mlVentasPorPagina}`
    await runAction('mercadolibre:sincronizar', resumen, 'mercadolibre', () =>
      ejecutarComandoJson({
        comando: 'mercadolibre:sincronizar',
        horas: mlVentasHoras,
        por_pagina: mlVentasPorPagina,
      })
    )
  }

  const handleMlImportarOrden = async (e: React.FormEvent) => {
    e.preventDefault()
    const cleanId = mlOrdenId.trim()
    if (!cleanId) return
    await runAction('mercadolibre:importar', `mercadolibre:importar ${cleanId}`, 'mercadolibre', () =>
      ejecutarComandoJson({
        comando: 'mercadolibre:importar',
        orden: cleanId,
      })
    )
  }

  const handleMlRenovarToken = async () => {
    await runAction(
      'mercadolibre:renovar-token',
      'mercadolibre:renovar-token',
      'mercadolibre',
      () =>
        ejecutarComandoJson({
          comando: 'mercadolibre:renovar-token',
        })
    )
    await loadMlEstado()
  }

  const handleCopyOutput = async (entry: LogEntry) => {
    try {
      await navigator.clipboard.writeText(entry.output)
      setCopiedId(entry.id)
      setTimeout(() => setCopiedId(null), 2000)
    } catch {
      // ignore clipboard errors
    }
  }

  const isBusy = runningCmd !== null

  // Scheduler jobs filtrados por plataforma con fallback sensato
  const schedulerAll = estadoData?.scheduler ?? []
  const tnSchedulerJobs =
    schedulerAll.filter((j) => inferPlataforma(j) === 'tiendanube').length > 0
      ? schedulerAll.filter((j) => inferPlataforma(j) === 'tiendanube')
      : DEFAULT_TN_SCHEDULER
  const mlSchedulerFromApi =
    estadoData?.scheduler_mercadolibre && estadoData.scheduler_mercadolibre.length > 0
      ? estadoData.scheduler_mercadolibre
      : schedulerAll.filter((j) => inferPlataforma(j) === 'mercadolibre')
  const mlSchedulerJobs =
    mlSchedulerFromApi.length > 0 ? mlSchedulerFromApi : DEFAULT_ML_SCHEDULER

  const mlTokenVencido = isTokenExpired(mlEstado?.cuenta?.expires_at)

  return (
    <RoleGuard allowedRoles={['admin']}>
      <div className="space-y-6 pb-10">
        {/* Banner de resultado OAuth Mercado Libre */}
        {mlBanner && (
          <div
            role="status"
            className={`flex items-start justify-between gap-3 rounded-2xl border px-4 py-3 text-xs sm:text-sm ${
              mlBanner.type === 'success'
                ? 'bg-emerald-500/10 border-emerald-500/40 text-emerald-300'
                : 'bg-red-500/10 border-red-500/40 text-red-300'
            }`}
          >
            <div className="flex items-start gap-2.5">
              <span aria-hidden="true" className="text-base leading-none mt-0.5">
                {mlBanner.type === 'success' ? '✅' : '⚠️'}
              </span>
              <p className="font-medium leading-relaxed">{mlBanner.message}</p>
            </div>
            <button
              type="button"
              onClick={() => setMlBanner(null)}
              className="text-slate-400 hover:text-white transition shrink-0 px-1.5 py-0.5 rounded-lg hover:bg-white/5"
              aria-label="Cerrar aviso"
            >
              ✕
            </button>
          </div>
        )}

        {/* Selector de plataforma (Tabs) */}
        <div className="flex flex-wrap items-center justify-between gap-3 bg-slate-900/90 border border-slate-800 rounded-2xl p-2">
          <div className="flex flex-wrap items-center gap-2" role="tablist" aria-label="Integraciones">
            <button
              type="button"
              role="tab"
              aria-selected={activeTab === 'tiendanube'}
              onClick={() => setActiveTab('tiendanube')}
              className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs sm:text-sm font-semibold transition cursor-pointer ${
                activeTab === 'tiendanube'
                  ? 'bg-sky-500/20 text-sky-300 border border-sky-500/40 shadow-sm'
                  : 'text-slate-400 hover:text-white hover:bg-slate-800/60 border border-transparent'
              }`}
            >
              <span aria-hidden="true">☁️</span>
              <span>Tiendanube</span>
              {!loadingEstado && (
                <span
                  className={`w-2 h-2 rounded-full ${
                    estadoData?.estado.api_configurada ? 'bg-emerald-400' : 'bg-amber-400'
                  }`}
                  title={estadoData?.estado.api_configurada ? 'API Configurada' : 'Sin credenciales'}
                />
              )}
            </button>

            <button
              type="button"
              role="tab"
              aria-selected={activeTab === 'mercadolibre'}
              onClick={() => setActiveTab('mercadolibre')}
              className={`inline-flex items-center gap-2 px-4 py-2 rounded-xl text-xs sm:text-sm font-semibold transition cursor-pointer ${
                activeTab === 'mercadolibre'
                  ? 'bg-yellow-400/20 text-yellow-300 border border-yellow-400/50 shadow-sm'
                  : 'text-slate-400 hover:text-white hover:bg-slate-800/60 border border-transparent'
              }`}
            >
              <span aria-hidden="true">🤝</span>
              <span>Mercado Libre</span>
              {!loadingMlEstado && (
                <span
                  className={`w-2 h-2 rounded-full ${
                    mlEstado?.conectado
                      ? 'bg-emerald-400'
                      : mlEstado?.configurado
                      ? 'bg-amber-400'
                      : 'bg-slate-500'
                  }`}
                  title={
                    mlEstado?.conectado
                      ? 'Conectado'
                      : mlEstado?.configurado
                      ? 'Configurado, sin conectar'
                      : 'Sin configurar'
                  }
                />
              )}
            </button>
          </div>

          <span className="text-[11px] text-slate-400 px-2 hidden sm:inline">
            Panel de comandos Artisan y estado OAuth
          </span>
        </div>

        {/* ══════════════════════════════════════════════════════════════
            TAB 1: TIENDANUBE
           ══════════════════════════════════════════════════════════════ */}
        {activeTab === 'tiendanube' && (
          <>
            {/* Encabezado y estado de integración Tiendanube */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
              {/* Estado de credenciales */}
              <div className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between">
                <div className="flex items-center justify-between gap-2 mb-3">
                  <h2 className="text-sm font-semibold text-white">Estado Tiendanube</h2>
                  {loadingEstado ? (
                    <span className="text-xs text-slate-400">Verificando...</span>
                  ) : estadoData?.estado.api_configurada ? (
                    <span className="inline-flex items-center gap-1.5 text-xs font-medium px-2.5 py-0.5 rounded-full bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
                      <span className="w-1.5 h-1.5 rounded-full bg-emerald-400" />
                      API Configurada
                    </span>
                  ) : (
                    <span className="inline-flex items-center gap-1.5 text-xs font-medium px-2.5 py-0.5 rounded-full bg-amber-500/15 text-amber-400 border border-amber-500/30">
                      <span className="w-1.5 h-1.5 rounded-full bg-amber-400" />
                      Sin credenciales
                    </span>
                  )}
                </div>

                {estadoError ? (
                  <p className="text-xs text-red-400">{estadoError}</p>
                ) : (
                  <dl className="space-y-1.5 text-xs">
                    <div className="flex justify-between gap-2">
                      <dt className="text-slate-400">Store ID</dt>
                      <dd className="text-slate-200 font-mono">
                        {estadoData?.estado.store_id ?? 'No configurado'}
                      </dd>
                    </div>
                    <div className="flex justify-between gap-2">
                      <dt className="text-slate-400">Client Secret (Webhooks)</dt>
                      <dd
                        className={
                          estadoData?.estado.client_secret_configurado
                            ? 'text-emerald-400'
                            : 'text-amber-400'
                        }
                      >
                        {estadoData?.estado.client_secret_configurado
                          ? 'Configurado'
                          : 'No configurado'}
                      </dd>
                    </div>
                    <div className="flex justify-between gap-2">
                      <dt className="text-slate-400 shrink-0">Webhook URL</dt>
                      <dd
                        className="text-slate-300 font-mono truncate max-w-[200px]"
                        title={estadoData?.estado.webhook_url ?? 'No configurada'}
                      >
                        {estadoData?.estado.webhook_url ?? 'No configurada'}
                      </dd>
                    </div>
                  </dl>
                )}
              </div>

              {/* Tareas automáticas del scheduler (Tiendanube) */}
              <div className="lg:col-span-2 bg-slate-900/90 border border-slate-800 rounded-2xl p-5">
                <div className="flex items-center justify-between gap-2 mb-3">
                  <h2 className="text-sm font-semibold text-white">
                    Tareas programadas Tiendanube (Scheduler)
                  </h2>
                  <span className="text-[11px] text-slate-400 bg-slate-950/70 px-2.5 py-0.5 rounded-full border border-slate-800">
                    Automático en segundo plano
                  </span>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  {tnSchedulerJobs.map((job) => (
                    <div
                      key={job.comando}
                      className="bg-slate-950/60 border border-slate-800/80 rounded-xl p-3 space-y-1"
                    >
                      <div className="flex items-center justify-between gap-2">
                        <code className="text-xs font-mono text-sky-400">{job.comando}</code>
                        <span className="text-[11px] font-medium text-emerald-400 bg-emerald-500/10 border border-emerald-500/20 px-2 py-0.5 rounded-md whitespace-nowrap">
                          {job.frecuencia}
                        </span>
                      </div>
                      <p className="text-xs text-slate-400">{job.descripcion}</p>
                    </div>
                  ))}
                </div>
              </div>
            </div>

            {/* Grilla de comandos ejecutables Tiendanube */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-5">
              {/* 1. Sincronizar productos */}
              <form
                onSubmit={handleSincronizarProductos}
                className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4"
              >
                <div className="space-y-4">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">Sincronizar Productos</h3>
                      <code className="text-[11px] font-mono text-sky-400 bg-sky-500/10 border border-sky-500/20 px-2 py-0.5 rounded-md">
                        tiendanube:sincronizar-productos
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Trae el catálogo completo de productos y variantes desde la API de Tiendanube,
                      creando o actualizando precios, SKUs y atributos.
                    </p>
                  </div>

                  <div className="space-y-3">
                    <div>
                      <label
                        htmlFor="prod-por-pagina"
                        className="block text-xs font-medium text-slate-300 mb-1"
                      >
                        Productos por página (1 – 200)
                      </label>
                      <input
                        id="prod-por-pagina"
                        type="number"
                        min={1}
                        max={200}
                        value={prodPorPagina}
                        onChange={(e) =>
                          setProdPorPagina(Math.min(200, Math.max(1, Number(e.target.value) || 100)))
                        }
                        className="w-full sm:w-40 bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white focus:outline-none focus:border-sky-500"
                      />
                    </div>

                    <label className="flex items-start gap-2.5 cursor-pointer select-none">
                      <input
                        type="checkbox"
                        checked={prodIncluirOcultos}
                        onChange={(e) => setProdIncluirOcultos(e.target.checked)}
                        className="mt-0.5 h-4 w-4 rounded border-slate-700 bg-slate-950 text-sky-500 focus:ring-sky-500"
                      />
                      <span className="text-xs text-slate-300">
                        <span className="font-medium text-white">Incluir productos ocultos</span>{' '}
                        <code className="text-slate-400">(--incluir-ocultos)</code>
                        <span className="block text-slate-400">
                          Importa también productos no publicados en la tienda.
                        </span>
                      </span>
                    </label>

                    <label className="flex items-start gap-2.5 cursor-pointer select-none">
                      <input
                        type="checkbox"
                        checked={prodReemplazar}
                        onChange={(e) => setProdReemplazar(e.target.checked)}
                        className="mt-0.5 h-4 w-4 rounded border-slate-700 bg-slate-950 text-amber-500 focus:ring-amber-500"
                      />
                      <span className="text-xs text-slate-300">
                        <span className="font-medium text-amber-400">Reemplazar catálogo</span>{' '}
                        <code className="text-slate-400">(--reemplazar)</code>
                        <span className="block text-slate-400">
                          Da de baja lógica los productos locales que no estén en Tiendanube.
                        </span>
                      </span>
                    </label>
                  </div>
                </div>

                <button
                  type="submit"
                  disabled={isBusy}
                  className="w-full py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-sky-600 hover:bg-sky-500 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                >
                  {runningCmd === 'tiendanube:sincronizar-productos' ? (
                    <>
                      <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                      Sincronizando productos...
                    </>
                  ) : (
                    'Ejecutar sincronización de productos'
                  )}
                </button>
              </form>

              {/* 2. Sincronizar ventas */}
              <form
                onSubmit={handleSincronizarVentas}
                className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4"
              >
                <div className="space-y-4">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">Sincronizar Ventas</h3>
                      <code className="text-[11px] font-mono text-sky-400 bg-sky-500/10 border border-sky-500/20 px-2 py-0.5 rounded-md">
                        tiendanube:sincronizar
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Importa las órdenes pagadas y cancelaciones modificadas en las últimas horas.
                      Es idempotente: no duplica pedidos existentes.
                    </p>
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                      <label
                        htmlFor="ventas-horas"
                        className="block text-xs font-medium text-slate-300 mb-1"
                      >
                        Ventana hacia atrás (horas)
                      </label>
                      <input
                        id="ventas-horas"
                        type="number"
                        min={1}
                        max={8760}
                        value={ventasHoras}
                        onChange={(e) =>
                          setVentasHoras(Math.min(8760, Math.max(1, Number(e.target.value) || 24)))
                        }
                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white focus:outline-none focus:border-sky-500"
                      />
                      <p className="text-[11px] text-slate-500 mt-1">
                        Ej: 24 (1 día), 168 (1 semana).
                      </p>
                    </div>

                    <div>
                      <label
                        htmlFor="ventas-por-pagina"
                        className="block text-xs font-medium text-slate-300 mb-1"
                      >
                        Órdenes por página (1 – 200)
                      </label>
                      <input
                        id="ventas-por-pagina"
                        type="number"
                        min={1}
                        max={200}
                        value={ventasPorPagina}
                        onChange={(e) =>
                          setVentasPorPagina(
                            Math.min(200, Math.max(1, Number(e.target.value) || 100))
                          )
                        }
                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white focus:outline-none focus:border-sky-500"
                      />
                    </div>
                  </div>
                </div>

                <button
                  type="submit"
                  disabled={isBusy}
                  className="w-full py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-sky-600 hover:bg-sky-500 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                >
                  {runningCmd === 'tiendanube:sincronizar' ? (
                    <>
                      <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                      Sincronizando ventas...
                    </>
                  ) : (
                    'Ejecutar sincronización de ventas'
                  )}
                </button>
              </form>

              {/* 3. Importar una orden puntual */}
              <form
                onSubmit={handleImportarOrden}
                className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4"
              >
                <div className="space-y-4">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">Importar Orden Puntual</h3>
                      <code className="text-[11px] font-mono text-sky-400 bg-sky-500/10 border border-sky-500/20 px-2 py-0.5 rounded-md">
                        tiendanube:importar
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Importa una orden específica de Tiendanube usando su ID interno (útil para
                      recuperar o probar un pedido puntual).
                    </p>
                  </div>

                  <div>
                    <label
                      htmlFor="orden-id"
                      className="block text-xs font-medium text-slate-300 mb-1"
                    >
                      ID de la orden en Tiendanube
                    </label>
                    <input
                      id="orden-id"
                      type="text"
                      required
                      placeholder="Ej: 1584920312"
                      value={ordenId}
                      onChange={(e) => setOrdenId(e.target.value)}
                      className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white placeholder:text-slate-600 focus:outline-none focus:border-sky-500"
                    />
                  </div>
                </div>

                <button
                  type="submit"
                  disabled={isBusy || !ordenId.trim()}
                  className="w-full py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                >
                  {runningCmd === 'tiendanube:importar' ? (
                    <>
                      <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                      Importando orden...
                    </>
                  ) : (
                    'Importar orden'
                  )}
                </button>
              </form>

              {/* 4. Gestionar Webhooks */}
              <form
                onSubmit={handleWebhooks}
                className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4"
              >
                <div className="space-y-4">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">Gestionar Webhooks</h3>
                      <code className="text-[11px] font-mono text-sky-400 bg-sky-500/10 border border-sky-500/20 px-2 py-0.5 rounded-md">
                        tiendanube:webhooks
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Lista, registra o borra los webhooks en Tiendanube (órdenes y productos) usando
                      la URL configurada en el entorno.
                    </p>
                  </div>

                  <div className="space-y-3">
                    <div>
                      <label
                        htmlFor="webhook-accion"
                        className="block text-xs font-medium text-slate-300 mb-1"
                      >
                        Acción
                      </label>
                      <select
                        id="webhook-accion"
                        value={webhookAccion}
                        onChange={(e) =>
                          setWebhookAccion(e.target.value as 'listar' | 'registrar' | 'borrar')
                        }
                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white focus:outline-none focus:border-sky-500"
                      >
                        <option value="listar">listar — Ver webhooks registrados</option>
                        <option value="registrar">registrar — Registrar eventos faltantes</option>
                        <option value="borrar">borrar — Eliminar un webhook por ID</option>
                      </select>
                    </div>

                    {webhookAccion === 'borrar' && (
                      <div>
                        <label
                          htmlFor="webhook-id"
                          className="block text-xs font-medium text-slate-300 mb-1"
                        >
                          ID del webhook a borrar
                        </label>
                        <input
                          id="webhook-id"
                          type="text"
                          required
                          placeholder="Ej: 987654"
                          value={webhookId}
                          onChange={(e) => setWebhookId(e.target.value)}
                          className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white placeholder:text-slate-600 focus:outline-none focus:border-red-500"
                        />
                      </div>
                    )}
                  </div>
                </div>

                <button
                  type="submit"
                  disabled={isBusy || (webhookAccion === 'borrar' && !webhookId.trim())}
                  className={`w-full py-2.5 px-4 rounded-xl text-sm font-semibold text-white disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer ${
                    webhookAccion === 'borrar'
                      ? 'bg-red-600 hover:bg-red-500'
                      : 'bg-emerald-600 hover:bg-emerald-500'
                  }`}
                >
                  {runningCmd === 'tiendanube:webhooks' ? (
                    <>
                      <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                      Ejecutando webhooks...
                    </>
                  ) : webhookAccion === 'listar' ? (
                    'Listar webhooks'
                  ) : webhookAccion === 'registrar' ? (
                    'Registrar webhooks'
                  ) : (
                    'Borrar webhook'
                  )}
                </button>
              </form>

              {/* 5. Importar productos desde CSV */}
              <form
                onSubmit={handleImportarCsv}
                className="lg:col-span-2 bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4"
              >
                <div className="space-y-4">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">
                        Importar Catálogo desde CSV
                      </h3>
                      <code className="text-[11px] font-mono text-sky-400 bg-sky-500/10 border border-sky-500/20 px-2 py-0.5 rounded-md">
                        tiendanube:importar-csv
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Subí el archivo CSV exportado desde el panel de Tiendanube para importar
                      productos y variantes masivamente.
                    </p>
                  </div>

                  <div className="grid grid-cols-1 md:grid-cols-2 gap-4 items-start">
                    <div>
                      <label
                        htmlFor="csv-file"
                        className="block text-xs font-medium text-slate-300 mb-1"
                      >
                        Archivo CSV de Tiendanube (máx. 20 MB)
                      </label>
                      <input
                        ref={csvInputRef}
                        id="csv-file"
                        type="file"
                        accept=".csv,.txt"
                        onChange={(e) => setCsvFile(e.target.files?.[0] ?? null)}
                        className="block w-full text-xs text-slate-300 file:mr-3 file:py-2 file:px-3.5 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-slate-800 file:text-white hover:file:bg-slate-700 bg-slate-950 border border-slate-800 rounded-xl p-1.5 cursor-pointer"
                      />
                      {csvFile && (
                        <div className="mt-1.5 flex items-center justify-between text-[11px] text-slate-400">
                          <span className="truncate">
                            {csvFile.name} ({(csvFile.size / 1024).toFixed(1)} KB)
                          </span>
                          <button
                            type="button"
                            onClick={() => {
                              setCsvFile(null)
                              if (csvInputRef.current) csvInputRef.current.value = ''
                            }}
                            className="text-red-400 hover:text-red-300 ml-2 shrink-0"
                          >
                            Quitar
                          </button>
                        </div>
                      )}
                    </div>

                    <div className="space-y-2.5 pt-1">
                      <label className="flex items-start gap-2.5 cursor-pointer select-none">
                        <input
                          type="checkbox"
                          checked={csvIncluirOcultos}
                          onChange={(e) => setCsvIncluirOcultos(e.target.checked)}
                          className="mt-0.5 h-4 w-4 rounded border-slate-700 bg-slate-950 text-sky-500 focus:ring-sky-500"
                        />
                        <span className="text-xs text-slate-300">
                          <span className="font-medium text-white">Incluir productos ocultos</span>{' '}
                          <code className="text-slate-400">(--incluir-ocultos)</code>
                        </span>
                      </label>

                      <label className="flex items-start gap-2.5 cursor-pointer select-none">
                        <input
                          type="checkbox"
                          checked={csvReemplazar}
                          onChange={(e) => setCsvReemplazar(e.target.checked)}
                          className="mt-0.5 h-4 w-4 rounded border-slate-700 bg-slate-950 text-amber-500 focus:ring-amber-500"
                        />
                        <span className="text-xs text-slate-300">
                          <span className="font-medium text-amber-400">Reemplazar catálogo</span>{' '}
                          <code className="text-slate-400">(--reemplazar)</code>
                          <span className="block text-slate-400">
                            Da de baja lógica los productos activos que no figuren en el CSV.
                          </span>
                        </span>
                      </label>
                    </div>
                  </div>
                </div>

                <div className="flex justify-end">
                  <button
                    type="submit"
                    disabled={isBusy || !csvFile}
                    className="w-full sm:w-auto py-2.5 px-6 rounded-xl text-sm font-semibold text-white bg-violet-600 hover:bg-violet-500 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                  >
                    {runningCmd === 'tiendanube:importar-csv' ? (
                      <>
                        <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                        Importando CSV...
                      </>
                    ) : (
                      'Importar productos desde CSV'
                    )}
                  </button>
                </div>
              </form>
            </div>
          </>
        )}

        {/* ══════════════════════════════════════════════════════════════
            TAB 2: MERCADO LIBRE
           ══════════════════════════════════════════════════════════════ */}
        {activeTab === 'mercadolibre' && (
          <>
            {/* Estado OAuth + Scheduler Mercado Libre */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
              {/* Tarjeta Conexión Mercado Libre (OAuth) */}
              <div className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4">
                <div className="space-y-3">
                  <div className="flex items-center justify-between gap-2 flex-wrap">
                    <div className="flex items-center gap-2">
                      <span aria-hidden="true">🤝</span>
                      <h2 className="text-sm font-semibold text-white">
                        Conexión Mercado Libre (OAuth)
                      </h2>
                    </div>

                    {loadingMlEstado ? (
                      <span className="text-xs text-slate-400">Verificando...</span>
                    ) : mlEstado?.conectado ? (
                      <span className="inline-flex items-center gap-1.5 text-xs font-medium px-2.5 py-0.5 rounded-full bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
                        <span className="w-1.5 h-1.5 rounded-full bg-emerald-400" />
                        Conectado
                      </span>
                    ) : mlEstado?.configurado ? (
                      <span className="inline-flex items-center gap-1.5 text-xs font-medium px-2.5 py-0.5 rounded-full bg-amber-500/15 text-amber-400 border border-amber-500/30">
                        <span className="w-1.5 h-1.5 rounded-full bg-amber-400" />
                        Sin conectar
                      </span>
                    ) : (
                      <span className="inline-flex items-center gap-1.5 text-xs font-medium px-2.5 py-0.5 rounded-full bg-slate-700/50 text-slate-300 border border-slate-600/60">
                        <span className="w-1.5 h-1.5 rounded-full bg-slate-400" />
                        Sin configurar
                      </span>
                    )}
                  </div>

                  {mlEstadoError ? (
                    <p className="text-xs text-red-400">{mlEstadoError}</p>
                  ) : (
                    <dl className="space-y-1.5 text-xs">
                      <div className="flex justify-between gap-2">
                        <dt className="text-slate-400">Credenciales App (.env)</dt>
                        <dd
                          className={
                            mlEstado?.configurado ? 'text-emerald-400' : 'text-amber-400'
                          }
                        >
                          {mlEstado?.configurado ? 'Configuradas' : 'Pendientes'}
                        </dd>
                      </div>

                      {mlEstado?.cuenta ? (
                        <>
                          <div className="flex justify-between gap-2">
                            <dt className="text-slate-400">Cuenta / Nickname</dt>
                            <dd className="text-white font-semibold">
                              {mlEstado.cuenta.nickname ?? 'Sin nickname'}
                            </dd>
                          </div>
                          <div className="flex justify-between gap-2">
                            <dt className="text-slate-400">Seller ID / Sitio</dt>
                            <dd className="text-slate-200 font-mono">
                              {mlEstado.cuenta.ml_user_id} ({mlEstado.cuenta.site_id})
                            </dd>
                          </div>
                          <div className="flex justify-between gap-2">
                            <dt className="text-slate-400">Vencimiento token</dt>
                            <dd
                              className={
                                mlTokenVencido
                                  ? 'text-amber-400 font-medium'
                                  : 'text-slate-200'
                              }
                            >
                              {formatDateTime(mlEstado.cuenta.expires_at)}
                              {mlTokenVencido && ' (expirado)'}
                            </dd>
                          </div>
                        </>
                      ) : (
                        <p className="text-xs text-slate-400 pt-1">
                          {mlEstado?.configurado
                            ? 'Conectá la cuenta de vendedor de Mercado Libre para recibir webhooks y sincronizar órdenes automáticamente.'
                            : 'Configurá MERCADOLIBRE_APP_ID, MERCADOLIBRE_CLIENT_SECRET y MERCADOLIBRE_REDIRECT_URI en el backend para habilitar OAuth.'}
                        </p>
                      )}
                    </dl>
                  )}

                  {mlEstado?.cuenta?.ultimo_error && (
                    <div className="rounded-xl bg-red-950/30 border border-red-500/30 p-2.5 text-xs text-red-300">
                      <span className="font-semibold block text-red-400 mb-0.5">
                        Último error registrado:
                      </span>
                      <span className="break-words">{mlEstado.cuenta.ultimo_error}</span>
                    </div>
                  )}
                </div>

                {/* Botones de conexión OAuth */}
                <div className="flex flex-wrap items-center gap-2 pt-1">
                  <button
                    type="button"
                    onClick={handleConectarMercadoLibre}
                    disabled={loadingMlEstado || !mlEstado?.configurado || mlActionLoading !== null}
                    className="flex-1 min-w-[180px] py-2.5 px-4 rounded-xl text-xs sm:text-sm font-bold text-slate-950 bg-yellow-400 hover:bg-yellow-300 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                  >
                    {mlActionLoading === 'connect' ? (
                      <>
                        <span className="w-4 h-4 border-2 border-slate-900/30 border-t-slate-950 rounded-full animate-spin" />
                        Redirigiendo...
                      </>
                    ) : mlEstado?.conectado ? (
                      'Reconectar con Mercado Libre'
                    ) : (
                      'Conectar con Mercado Libre'
                    )}
                  </button>

                  {mlEstado?.conectado && (
                    <button
                      type="button"
                      onClick={handleDesconectarMercadoLibre}
                      disabled={mlActionLoading !== null || isBusy}
                      className="py-2.5 px-4 rounded-xl text-xs sm:text-sm font-semibold text-red-300 bg-red-500/10 hover:bg-red-500/20 border border-red-500/30 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                    >
                      {mlActionLoading === 'disconnect' ? (
                        <>
                          <span className="w-3.5 h-3.5 border-2 border-red-300/30 border-t-red-300 rounded-full animate-spin" />
                          Desconectando...
                        </>
                      ) : (
                        'Desconectar'
                      )}
                    </button>
                  )}

                  <button
                    type="button"
                    onClick={loadMlEstado}
                    disabled={loadingMlEstado}
                    className="py-2.5 px-3 rounded-xl text-xs font-medium text-slate-300 bg-slate-950 hover:bg-slate-800 border border-slate-800 disabled:opacity-50 transition cursor-pointer"
                    title="Actualizar estado de conexión"
                  >
                    ↻
                  </button>
                </div>
              </div>

              {/* Tareas automáticas del scheduler (Mercado Libre) */}
              <div className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between">
                <div>
                  <div className="flex items-center justify-between gap-2 mb-3">
                    <h2 className="text-sm font-semibold text-white">
                      Tareas programadas Mercado Libre (Scheduler)
                    </h2>
                    <span className="text-[11px] text-slate-400 bg-slate-950/70 px-2.5 py-0.5 rounded-full border border-slate-800">
                      Automático en segundo plano
                    </span>
                  </div>
                  <div className="space-y-3">
                    {mlSchedulerJobs.map((job) => (
                      <div
                        key={job.comando}
                        className="bg-slate-950/60 border border-slate-800/80 rounded-xl p-3 space-y-1"
                      >
                        <div className="flex items-center justify-between gap-2 flex-wrap">
                          <code className="text-xs font-mono text-yellow-300">{job.comando}</code>
                          <span className="text-[11px] font-medium text-emerald-400 bg-emerald-500/10 border border-emerald-500/20 px-2 py-0.5 rounded-md whitespace-nowrap">
                            {job.frecuencia}
                          </span>
                        </div>
                        <p className="text-xs text-slate-400">{job.descripcion}</p>
                      </div>
                    ))}
                  </div>
                </div>

                <p className="text-[11px] text-slate-500 mt-3">
                  Los pedidos importados desde Mercado Libre se marcan automáticamente con{' '}
                  <span className="text-yellow-300/90 font-medium">prioridad alta</span>.
                </p>
              </div>
            </div>

            {/* Grilla de comandos ejecutables Mercado Libre */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-5">
              {/* 1. Sincronizar ventas ML */}
              <form
                onSubmit={handleMlSincronizarVentas}
                className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4"
              >
                <div className="space-y-4">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">Sincronizar Ventas</h3>
                      <code className="text-[11px] font-mono text-yellow-300 bg-yellow-400/15 border border-yellow-400/30 px-2 py-0.5 rounded-md">
                        mercadolibre:sincronizar
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Importa órdenes pagadas y cancelaciones recientes desde Mercado Libre.
                      Consolida packs en un único pedido sin duplicados.
                    </p>
                  </div>

                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                      <label
                        htmlFor="ml-ventas-horas"
                        className="block text-xs font-medium text-slate-300 mb-1"
                      >
                        Ventana (horas)
                      </label>
                      <input
                        id="ml-ventas-horas"
                        type="number"
                        min={1}
                        max={8760}
                        value={mlVentasHoras}
                        onChange={(e) =>
                          setMlVentasHoras(
                            Math.min(8760, Math.max(1, Number(e.target.value) || 24))
                          )
                        }
                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white focus:outline-none focus:border-yellow-400"
                      />
                    </div>

                    <div>
                      <label
                        htmlFor="ml-ventas-por-pagina"
                        className="block text-xs font-medium text-slate-300 mb-1"
                      >
                        Por página (1 – 50)
                      </label>
                      <input
                        id="ml-ventas-por-pagina"
                        type="number"
                        min={1}
                        max={50}
                        value={mlVentasPorPagina}
                        onChange={(e) =>
                          setMlVentasPorPagina(
                            Math.min(50, Math.max(1, Number(e.target.value) || 50))
                          )
                        }
                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white focus:outline-none focus:border-yellow-400"
                      />
                    </div>
                  </div>
                </div>

                <button
                  type="submit"
                  disabled={isBusy || !mlEstado?.conectado}
                  className="w-full py-2.5 px-4 rounded-xl text-sm font-bold text-slate-950 bg-yellow-400 hover:bg-yellow-300 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                >
                  {runningCmd === 'mercadolibre:sincronizar' ? (
                    <>
                      <span className="w-4 h-4 border-2 border-slate-900/30 border-t-slate-950 rounded-full animate-spin" />
                      Sincronizando ventas...
                    </>
                  ) : (
                    'Ejecutar sincronización'
                  )}
                </button>
              </form>

              {/* 2. Importar orden puntual ML */}
              <form
                onSubmit={handleMlImportarOrden}
                className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4"
              >
                <div className="space-y-4">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">Importar Orden Puntual</h3>
                      <code className="text-[11px] font-mono text-yellow-300 bg-yellow-400/15 border border-yellow-400/30 px-2 py-0.5 rounded-md">
                        mercadolibre:importar
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Importa una orden específica de Mercado Libre por su ID numérico (útil para
                      recuperar o verificar un pedido puntual).
                    </p>
                  </div>

                  <div>
                    <label
                      htmlFor="ml-orden-id"
                      className="block text-xs font-medium text-slate-300 mb-1"
                    >
                      ID de la orden en Mercado Libre
                    </label>
                    <input
                      id="ml-orden-id"
                      type="text"
                      required
                      placeholder="Ej: 20000084920312"
                      value={mlOrdenId}
                      onChange={(e) => setMlOrdenId(e.target.value)}
                      className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-white placeholder:text-slate-600 focus:outline-none focus:border-yellow-400"
                    />
                  </div>
                </div>

                <button
                  type="submit"
                  disabled={isBusy || !mlEstado?.conectado || !mlOrdenId.trim()}
                  className="w-full py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-indigo-600 hover:bg-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                >
                  {runningCmd === 'mercadolibre:importar' ? (
                    <>
                      <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                      Importando orden...
                    </>
                  ) : (
                    'Importar orden'
                  )}
                </button>
              </form>

              {/* 3. Renovar Token OAuth */}
              <div className="bg-slate-900/90 border border-slate-800 rounded-2xl p-5 flex flex-col justify-between gap-4">
                <div className="space-y-3">
                  <div>
                    <div className="flex items-center justify-between gap-2 flex-wrap">
                      <h3 className="text-base font-semibold text-white">Renovar Token OAuth</h3>
                      <code className="text-[11px] font-mono text-yellow-300 bg-yellow-400/15 border border-yellow-400/30 px-2 py-0.5 rounded-md">
                        mercadolibre:renovar-token
                      </code>
                    </div>
                    <p className="text-xs text-slate-400 mt-1">
                      Fuerza la rotación del access token y refresh token de la cuenta conectada. El
                      sistema también lo ejecuta automáticamente cada 4 horas.
                    </p>
                  </div>
                </div>

                <button
                  type="button"
                  onClick={handleMlRenovarToken}
                  disabled={isBusy || !mlEstado?.conectado}
                  className="w-full py-2.5 px-4 rounded-xl text-sm font-semibold text-white bg-emerald-600 hover:bg-emerald-500 disabled:opacity-50 disabled:cursor-not-allowed transition flex items-center justify-center gap-2 cursor-pointer"
                >
                  {runningCmd === 'mercadolibre:renovar-token' ? (
                    <>
                      <span className="w-4 h-4 border-2 border-white/30 border-t-white rounded-full animate-spin" />
                      Renovando token...
                    </>
                  ) : (
                    'Renovar token ahora'
                  )}
                </button>
              </div>
            </div>
          </>
        )}

        {/* Consola de salida / Historial (compartida) */}
        <div
          ref={consoleRef}
          className="bg-slate-950 border border-slate-800 rounded-2xl overflow-hidden"
        >
          <div className="flex items-center justify-between px-5 py-3 border-b border-slate-800 bg-slate-900/70">
            <div className="flex items-center gap-2">
              <span className="w-2.5 h-2.5 rounded-full bg-sky-400" />
              <h2 className="text-sm font-semibold text-white">Consola de salida</h2>
              {logs.length > 0 && (
                <span className="text-[11px] text-slate-400 bg-slate-800 px-2 py-0.5 rounded-full">
                  {logs.length} {logs.length === 1 ? 'ejecución' : 'ejecuciones'}
                </span>
              )}
            </div>
            {logs.length > 0 && (
              <button
                type="button"
                onClick={() => setLogs([])}
                className="text-xs text-slate-400 hover:text-white transition cursor-pointer"
              >
                Limpiar historial
              </button>
            )}
          </div>

          <div className="p-4 space-y-3 max-h-[420px] overflow-y-auto">
            {logs.length === 0 ? (
              <p className="text-xs text-slate-500 font-mono py-4 text-center">
                Todavía no ejecutaste ningún comando en esta sesión. La salida aparecerá aquí.
              </p>
            ) : (
              logs.map((entry) => (
                <div
                  key={entry.id}
                  className={`rounded-xl border p-3.5 space-y-2 ${
                    entry.ok
                      ? 'bg-slate-900/70 border-slate-800'
                      : 'bg-red-950/20 border-red-500/30'
                  }`}
                >
                  <div className="flex items-center justify-between gap-2 flex-wrap">
                    <div className="flex items-center gap-2 flex-wrap">
                      <span
                        className={`text-[10px] font-bold uppercase px-2 py-0.5 rounded-md ${
                          entry.ok
                            ? 'bg-emerald-500/15 text-emerald-400 border border-emerald-500/30'
                            : 'bg-red-500/15 text-red-400 border border-red-500/30'
                        }`}
                      >
                        {entry.ok ? 'OK' : `Error (${entry.exit_code})`}
                      </span>
                      <span
                        className={`text-[10px] font-bold px-2 py-0.5 rounded-md border ${
                          entry.plataforma === 'mercadolibre'
                            ? 'bg-yellow-400/20 text-yellow-300 border-yellow-400/40'
                            : 'bg-sky-500/15 text-sky-300 border-sky-500/30'
                        }`}
                      >
                        {entry.plataforma === 'mercadolibre' ? '🤝 ML' : '☁️ TN'}
                      </span>
                      <code className="text-xs font-mono text-slate-200">
                        $ php artisan {entry.resumen}
                      </code>
                    </div>
                    <div className="flex items-center gap-3 text-[11px] text-slate-400">
                      <span>{formatDuration(entry.duracion_ms)}</span>
                      <span>{entry.timestamp}</span>
                      <button
                        type="button"
                        onClick={() => handleCopyOutput(entry)}
                        className="text-sky-400 hover:text-sky-300 transition cursor-pointer"
                      >
                        {copiedId === entry.id ? 'Copiado' : 'Copiar'}
                      </button>
                    </div>
                  </div>
                  <pre className="text-xs font-mono text-slate-300 whitespace-pre-wrap break-words bg-slate-950/90 border border-slate-800/80 rounded-lg p-3 overflow-x-auto">
                    {entry.output}
                  </pre>
                </div>
              ))
            )}
          </div>
        </div>
      </div>
    </RoleGuard>
  )
}
