'use client'

import { Suspense, useCallback, useEffect, useRef, useState } from 'react'
import { useRouter, useSearchParams } from 'next/navigation'
import RoleGuard from '@/components/RoleGuard'
import PedidoDetailModal from '@/components/PedidoDetailModal'
import TableroTab from '@/components/produccion/TableroTab'
import TiemposTab from '@/components/produccion/TiemposTab'
import HistorialTab, { rangoDePeriodo, type PeriodoHistorial } from '@/components/produccion/HistorialTab'
import { ErrorAviso, haceCuanto } from '@/components/produccion/ui'
import { getPedido, type Pedido } from '@/lib/pedidos'
import {
  fetchActividad,
  fetchFamiliasProducto,
  fetchHistorialProduccion,
  fetchMovimiento,
  fetchTablero,
  fetchTiempos,
  updateConfiguracionProduccion,
  type ActividadData,
  type FamiliaProducto,
  type HistorialData,
  type MovimientoData,
  type TableroData,
  type TiemposData,
} from '@/lib/produccion'

type Tab = 'tablero' | 'tiempos' | 'historial'

const TABS: { id: Tab; texto: string; subtitulo: string }[] = [
  { id: 'tablero', texto: 'Tablero', subtitulo: 'Pedidos en curso, plazos estimados y movimiento diario' },
  { id: 'tiempos', texto: 'Tiempos', subtitulo: 'Cuánto tarda cada producto, familia y etapa' },
  { id: 'historial', texto: 'Historial', subtitulo: 'Cuánto tardó cada pedido completado, separando diseño y fábrica' },
]

/** Cada cuánto se actualiza el tablero (ms) */
const REFRESCO_MS = 30_000

function mensajeError(err: unknown, porDefecto: string): string {
  return err instanceof Error && err.message ? err.message : porDefecto
}

function ProduccionPage() {
  const router = useRouter()
  const searchParams = useSearchParams()
  const tabParam = searchParams.get('tab')
  const tab: Tab = tabParam === 'tiempos' || tabParam === 'historial' ? tabParam : 'tablero'

  const [ahora, setAhora] = useState(() => Date.now())
  const [error, setError] = useState('')
  const [familias, setFamilias] = useState<FamiliaProducto[]>([])

  // Tablero
  const [tablero, setTablero] = useState<TableroData | null>(null)
  const [actividad, setActividad] = useState<ActividadData | null>(null)
  const [movimiento, setMovimiento] = useState<MovimientoData | null>(null)
  const [diasMovimiento, setDiasMovimiento] = useState<7 | 30 | 90>(30)
  const [actualizadoAt, setActualizadoAt] = useState<number | null>(null)
  const [actualizando, setActualizando] = useState(false)
  const diasMovimientoRef = useRef(diasMovimiento)
  diasMovimientoRef.current = diasMovimiento
  const tableroReqRef = useRef(0)
  const movimientoReqRef = useRef(0)

  // Tiempos
  const [tiempos, setTiempos] = useState<TiemposData | null>(null)
  const [cargandoTiempos, setCargandoTiempos] = useState(false)
  const tiemposReqRef = useRef(0)

  // Historial
  const [periodo, setPeriodo] = useState<PeriodoHistorial>('30')
  const [rango, setRango] = useState(() => rangoDePeriodo('30'))
  const [historial, setHistorial] = useState<HistorialData | null>(null)
  const [cargandoHistorial, setCargandoHistorial] = useState(false)
  const historialReqRef = useRef(0)

  // Modal de detalle de pedido
  const [selectedPedido, setSelectedPedido] = useState<Pedido | null>(null)
  const [loadingPedidoId, setLoadingPedidoId] = useState<number | null>(null)
  const loadingPedidoRef = useRef(false)
  const pedidoChangedRef = useRef(false)

  const irA = (id: Tab) => {
    setError('')
    router.replace(id === 'tablero' ? '/dashboard/produccion' : `/dashboard/produccion?tab=${id}`, { scroll: false })
  }

  useEffect(() => {
    fetchFamiliasProducto().then(setFamilias).catch(() => setFamilias([]))
  }, [])

  // El reloj de "hace X" solo se usa en Tablero y Tiempos; evitar re-renders innecesarios en Historial
  useEffect(() => {
    if (tab === 'historial') return
    setAhora(Date.now())
    const reloj = setInterval(() => setAhora(Date.now()), 5_000)
    return () => clearInterval(reloj)
  }, [tab])

  const cargarTablero = useCallback(async () => {
    const reqId = ++tableroReqRef.current
    const movReqId = ++movimientoReqRef.current
    setActualizando(true)
    try {
      const [t, a, m] = await Promise.all([fetchTablero(), fetchActividad(), fetchMovimiento(diasMovimientoRef.current)])
      if (reqId !== tableroReqRef.current) return
      setTablero(t)
      setActividad(a)
      if (movReqId === movimientoReqRef.current) setMovimiento(m)
      setActualizadoAt(Date.now())
      setError('')
    } catch (err) {
      if (reqId === tableroReqRef.current) {
        setError(mensajeError(err, 'No se pudo actualizar el tablero de producción'))
      }
    } finally {
      if (reqId === tableroReqRef.current) setActualizando(false)
    }
  }, [])

  // Tablero en vivo: se actualiza cada 30 s mientras la pestaña del navegador está visible
  useEffect(() => {
    if (tab !== 'tablero') return
    cargarTablero()
    const intervalo = setInterval(() => {
      if (document.visibilityState === 'visible') cargarTablero()
    }, REFRESCO_MS)
    const alVolver = () => {
      if (document.visibilityState === 'visible') cargarTablero()
    }
    document.addEventListener('visibilitychange', alVolver)
    return () => {
      clearInterval(intervalo)
      document.removeEventListener('visibilitychange', alVolver)
    }
  }, [tab, cargarTablero])

  const cambiarDiasMovimiento = (dias: 7 | 30 | 90) => {
    setDiasMovimiento(dias)
    const reqId = ++movimientoReqRef.current
    fetchMovimiento(dias)
      .then((m) => {
        if (reqId !== movimientoReqRef.current) return
        setMovimiento(m)
        setError('')
      })
      .catch((err) => {
        if (reqId === movimientoReqRef.current) {
          setError(mensajeError(err, 'No se pudo cargar el movimiento diario'))
        }
      })
  }

  const cargarTiempos = useCallback(async () => {
    const reqId = ++tiemposReqRef.current
    setCargandoTiempos(true)
    try {
      const data = await fetchTiempos()
      if (reqId !== tiemposReqRef.current) return
      setTiempos(data)
      setError('')
    } catch (err) {
      if (reqId === tiemposReqRef.current) {
        setError(mensajeError(err, 'No se pudieron calcular los tiempos de producción'))
      }
    } finally {
      if (reqId === tiemposReqRef.current) setCargandoTiempos(false)
    }
  }, [])

  useEffect(() => {
    if (tab === 'tiempos' && !tiempos) cargarTiempos()
  }, [tab, tiempos, cargarTiempos])

  const cargarHistorial = useCallback(async (desde: string, hasta: string) => {
    const reqId = ++historialReqRef.current
    setCargandoHistorial(true)
    try {
      const data = await fetchHistorialProduccion({ desde, hasta })
      if (reqId !== historialReqRef.current) return
      setHistorial(data)
      setError('')
    } catch (err) {
      if (reqId === historialReqRef.current) {
        setError(mensajeError(err, 'No se pudo cargar el historial de producción'))
      }
    } finally {
      if (reqId === historialReqRef.current) setCargandoHistorial(false)
    }
  }, [])

  useEffect(() => {
    if (tab === 'historial') cargarHistorial(rango.desde, rango.hasta)
  }, [tab, rango, cargarHistorial])

  const cambiarPeriodo = (p: PeriodoHistorial) => {
    setPeriodo(p)
    if (p !== 'custom') setRango(rangoDePeriodo(p))
  }

  const actualizarAhora = () => {
    if (tab === 'tablero') cargarTablero()
    else if (tab === 'tiempos') cargarTiempos()
    else cargarHistorial(rango.desde, rango.hasta)
  }

  const abrirPedido = useCallback(async (pedidoId: number) => {
    if (loadingPedidoRef.current) return
    loadingPedidoRef.current = true
    setLoadingPedidoId(pedidoId)
    try {
      const fullPedido = await getPedido(pedidoId)
      pedidoChangedRef.current = false
      setSelectedPedido(fullPedido)
      setError('')
    } catch (err) {
      setError(mensajeError(err, 'No se pudo cargar el detalle del pedido'))
    } finally {
      loadingPedidoRef.current = false
      setLoadingPedidoId(null)
    }
  }, [])

  const cerrarPedido = useCallback(() => {
    setSelectedPedido(null)
    if (pedidoChangedRef.current) {
      pedidoChangedRef.current = false
      cargarTablero()
    }
  }, [cargarTablero])

  const guardarDiasVencimiento = useCallback(
    async (dias: number) => {
      await updateConfiguracionProduccion(dias)
      await cargarTablero()
    },
    [cargarTablero],
  )

  const subtitulo = TABS.find((t) => t.id === tab)?.subtitulo ?? ''

  return (
    <div className="max-w-[1360px] mx-auto text-white flex flex-col gap-5">
      <header className="flex flex-wrap items-center justify-between gap-4">
        <div className="flex items-center gap-3.5">
          <div className="w-12 h-12 rounded-2xl bg-[#D41515]/15 border border-[#D41515]/35 flex items-center justify-center text-red-400 shrink-0">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
              <path d="M3 3v18h18" />
              <path d="M7 15l4-4 3 3 5-6" />
            </svg>
          </div>
          <div>
            <h1 className="m-0 text-[30px] font-extrabold tracking-tight">Producción</h1>
            <p className="mt-0.5 mb-0 text-sm text-slate-400">{subtitulo}</p>
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2.5">
          <nav aria-label="Secciones" className="flex gap-1 bg-slate-900 border border-slate-800 rounded-[14px] p-1">
            {TABS.map((t) => (
              <button
                key={t.id}
                type="button"
                aria-current={tab === t.id ? 'page' : undefined}
                onClick={() => irA(t.id)}
                className={`px-4 py-2.5 rounded-[10px] text-sm cursor-pointer transition ${
                  tab === t.id ? 'bg-[#D41515] text-white font-bold' : 'text-slate-300 font-semibold hover:text-white'
                }`}
              >
                {t.texto}
              </button>
            ))}
          </nav>
          {tab === 'tablero' && (
            <div className="flex items-center gap-2 px-3.5 py-2.5 rounded-xl bg-green-600/10 border border-green-600/35 text-[13px] text-green-300 font-semibold">
              <span className="w-2 h-2 rounded-full bg-green-500 shadow-[0_0_0_4px_rgba(34,197,94,0.2)]" />
              En vivo · {actualizadoAt ? `actualizado ${haceCuanto(new Date(actualizadoAt).toISOString(), ahora)}` : 'cargando'}
            </div>
          )}
          <button
            type="button"
            aria-label="Actualizar ahora"
            onClick={actualizarAhora}
            disabled={actualizando || cargandoTiempos || cargandoHistorial}
            className="w-11 h-11 rounded-xl bg-slate-800 border border-slate-700 text-slate-200 flex items-center justify-center cursor-pointer hover:bg-slate-700 disabled:opacity-60 disabled:cursor-wait"
          >
            <svg
              width="18"
              height="18"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              strokeWidth="2"
              strokeLinecap="round"
              aria-hidden="true"
              className={actualizando || cargandoTiempos || cargandoHistorial ? 'animate-spin' : ''}
            >
              <path d="M21 12a9 9 0 1 1-3-6.7L21 8" />
              <path d="M21 3v5h-5" />
            </svg>
          </button>
        </div>
      </header>

      {error && <ErrorAviso mensaje={error} />}

      {tab === 'tablero' && (
        <TableroTab
          tablero={tablero}
          movimiento={movimiento}
          actividad={actividad}
          cargando={actualizando}
          onReintentar={cargarTablero}
          onOpenPedido={abrirPedido}
          loadingPedidoId={loadingPedidoId}
          familias={familias}
          diasMovimiento={diasMovimiento}
          onDiasMovimiento={cambiarDiasMovimiento}
          onGuardarDiasVencimiento={guardarDiasVencimiento}
          ahora={ahora}
        />
      )}
      {tab === 'tiempos' && (
        <TiemposTab
          datos={tiempos}
          cargando={cargandoTiempos}
          onReintentar={cargarTiempos}
          familias={familias}
          ahora={ahora}
        />
      )}
      {tab === 'historial' && (
        <HistorialTab
          datos={historial}
          cargando={cargandoHistorial}
          onReintentar={() => cargarHistorial(rango.desde, rango.hasta)}
          familias={familias}
          periodo={periodo}
          desde={rango.desde}
          hasta={rango.hasta}
          onPeriodo={cambiarPeriodo}
          onFechas={(desde, hasta) => setRango({ desde, hasta })}
        />
      )}
      <PedidoDetailModal
        pedido={selectedPedido}
        isOpen={!!selectedPedido}
        onClose={cerrarPedido}
        onUpdatePedido={(updated) => {
          pedidoChangedRef.current = true
          setSelectedPedido(updated)
        }}
      />
    </div>
  )
}

export default function Page() {
  return (
    <RoleGuard allowedRoles={['admin', 'supervisor', 'encargado', 'operario', 'operator', 'disenador', 'disenadora']}>
      <Suspense fallback={null}>
        <ProduccionPage />
      </Suspense>
    </RoleGuard>
  )
}
