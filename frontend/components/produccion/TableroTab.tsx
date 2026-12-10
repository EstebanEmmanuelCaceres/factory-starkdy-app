'use client'

import { useEffect, useMemo, useState } from 'react'
import PedidoThumbnail from '@/components/PedidoThumbnail'
import type { ActividadData, EstadoPlazo, FamiliaProducto, MovimientoData, PedidoActivo, TableroData } from '@/lib/produccion'
import MovimientoChart, { COLOR_ENVIADOS, COLOR_NUEVOS } from './MovimientoChart'
import {
  Avatar,
  Buscador,
  Card,
  CardTitle,
  Cargando,
  KpiCard,
  PlazoChip,
  Segmentado,
  Selector,
  SinDatosReintento,
  fmtFecha,
  fmtMinutos,
  fmtMoneda,
  haceCuanto,
  td,
  th,
} from './ui'

const FILAS_POR_PAGINA = 30
const TAREAS_EN_LISTA = 20

type FiltroPlazo = '' | EstadoPlazo

interface Props {
  tablero: TableroData | null
  movimiento: MovimientoData | null
  actividad: ActividadData | null
  cargando: boolean
  onReintentar: () => void
  onOpenPedido: (pedidoId: number) => void
  loadingPedidoId: number | null
  familias: FamiliaProducto[]
  diasMovimiento: 7 | 30 | 90
  onDiasMovimiento: (d: 7 | 30 | 90) => void
  ahora: number
}

function textoProducto(t: { producto: string; cantidad: number | null }) {
  return t.cantidad ? `${t.producto} x${t.cantidad}` : t.producto
}

export default function TableroTab({
  tablero,
  movimiento,
  actividad,
  cargando,
  onReintentar,
  onOpenPedido,
  loadingPedidoId,
  familias,
  diasMovimiento,
  onDiasMovimiento,
  ahora,
}: Props) {
  const [busqueda, setBusqueda] = useState('')
  const [encargado, setEncargado] = useState('')
  const [familia, setFamilia] = useState('')
  const [plazo, setPlazo] = useState<FiltroPlazo>('')
  const [soloConSaldo, setSoloConSaldo] = useState(false)
  const [visibles, setVisibles] = useState(FILAS_POR_PAGINA)

  useEffect(() => {
    setVisibles(FILAS_POR_PAGINA)
  }, [busqueda, encargado, familia, plazo, soloConSaldo])

  const pedidos = useMemo(() => tablero?.pedidos ?? [], [tablero])
  const conSaldos = tablero?.con_saldos ?? false

  const opcionesEncargado = useMemo(() => {
    const mapa = new Map<number, string>()
    pedidos.forEach((p) => p.encargados.forEach((e) => mapa.set(e.id, e.nombre)))
    return Array.from(mapa, ([id, nombre]) => ({ valor: String(id), texto: nombre })).sort((a, b) => a.texto.localeCompare(b.texto, 'es'))
  }, [pedidos])

  // Filtros que también mueven los indicadores (el de plazo no, así los contadores siguen sirviendo)
  const base = useMemo(() => {
    const q = busqueda.trim().toLowerCase()
    return pedidos.filter((p) => {
      if (encargado && !p.encargados.some((e) => String(e.id) === encargado)) return false
      if (familia && !p.familia_ids.includes(Number(familia))) return false
      if (soloConSaldo && !(p.saldo && p.saldo > 0)) return false
      if (q) {
        const texto = [p.cliente, p.codigo ?? '', ...p.productos.map((l) => l.nombre)].join(' ').toLowerCase()
        if (!texto.includes(q)) return false
      }
      return true
    })
  }, [pedidos, busqueda, encargado, familia, soloConSaldo])

  const filtrados = useMemo(() => (plazo ? base.filter((p) => p.plazo.estado === plazo) : base), [base, plazo])

  const conteo = useMemo(() => {
    const c = { vencido: 0, vence_hoy: 0, proximo: 0, en_plazo: 0, saldo: 0, conSaldo: 0, sinSaldo: 0, maxAtraso: 0 }
    base.forEach((p) => {
      c[p.plazo.estado]++
      if (p.plazo.estado === 'vencido') c.maxAtraso = Math.max(c.maxAtraso, Math.abs(p.plazo.dias))
      if (p.saldo && p.saldo > 0) {
        c.saldo += p.saldo
        c.conSaldo++
      } else {
        c.sinSaldo++
      }
    })
    return c
  }, [base])

  const carga = useMemo(() => {
    const mapa = new Map<number, { id: number; nombre: string; activos: number; vencidos: number }>()
    base.forEach((p) =>
      p.encargados.forEach((e) => {
        const fila = mapa.get(e.id) ?? { id: e.id, nombre: e.nombre, activos: 0, vencidos: 0 }
        fila.activos++
        if (p.plazo.estado === 'vencido') fila.vencidos++
        mapa.set(e.id, fila)
      })
    )
    return Array.from(mapa.values()).sort((a, b) => b.activos - a.activos)
  }, [base])
  const maxCarga = Math.max(1, ...carga.map((c) => c.activos))

  if (!tablero) {
    return cargando ? (
      <Cargando texto="Cargando pedidos en producción…" />
    ) : (
      <SinDatosReintento texto="No se pudo cargar el tablero de producción." onReintentar={onReintentar} />
    )
  }

  const total = base.length
  const pct = (n: number) => (total ? Math.round((n * 100) / total) : 0)
  const chips: { valor: FiltroPlazo; texto: string; color: string }[] = [
    { valor: '', texto: `Todos ${total}`, color: '' },
    { valor: 'vencido', texto: `Vencidos ${conteo.vencido}`, color: 'text-rose-300' },
    { valor: 'vence_hoy', texto: `Vence hoy ${conteo.vence_hoy}`, color: 'text-orange-300' },
    { valor: 'proximo', texto: `Próximos ${conteo.proximo}`, color: 'text-amber-200' },
    { valor: 'en_plazo', texto: `En plazo ${conteo.en_plazo}`, color: 'text-green-300' },
  ]

  const balance = movimiento ? movimiento.totales.nuevos - movimiento.totales.enviados : 0

  // Lista de tareas: en curso, operarios sin tarea y completadas hasta llegar a 20
  const enCurso = actividad?.en_curso ?? []
  const sinTarea = actividad?.sin_tarea ?? []
  const lugarCompletadas = Math.max(0, TAREAS_EN_LISTA - enCurso.length - sinTarea.length)
  const completadas = (actividad?.completadas ?? []).slice(0, Math.max(lugarCompletadas, 5))

  return (
    <div className="flex flex-col gap-5">
      <section aria-label="Filtros" className="flex flex-wrap items-center gap-2.5 bg-slate-900 border border-slate-800 rounded-2xl p-3">
        <Buscador valor={busqueda} onChange={setBusqueda} placeholder="Buscar cliente, producto o código PD-" />
        <Selector etiqueta="Encargado" valor={encargado} onChange={setEncargado} opciones={opcionesEncargado} todos="Todos" />
        <Selector
          etiqueta="Familia"
          valor={familia}
          onChange={setFamilia}
          opciones={familias.map((f) => ({ valor: String(f.id), texto: f.nombre }))}
          todos="Todas"
        />
        <div role="group" aria-label="Estado del plazo" className="flex flex-wrap gap-1.5">
          {chips.map((c) => (
            <button
              key={c.valor || 'todos'}
              type="button"
              aria-pressed={plazo === c.valor}
              onClick={() => setPlazo(c.valor)}
              className={`h-11 px-3.5 rounded-xl border text-[13px] cursor-pointer transition ${
                plazo === c.valor ? 'border-white bg-white text-slate-950 font-bold' : `border-slate-700 bg-transparent font-semibold ${c.color || 'text-slate-200'}`
              }`}
            >
              {c.texto}
            </button>
          ))}
        </div>
        {conSaldos && (
          <label className="flex items-center gap-2 text-[13px] text-slate-300 px-1.5">
            <input type="checkbox" checked={soloConSaldo} onChange={(e) => setSoloConSaldo(e.target.checked)} className="w-[18px] h-[18px] accent-[#D41515]" />
            Solo con saldo
          </label>
        )}
      </section>

      <section
        aria-label="Indicadores"
        className={`grid gap-3 grid-cols-2 sm:grid-cols-3 ${conSaldos ? 'xl:grid-cols-[repeat(5,minmax(0,1fr))_minmax(0,1.5fr)]' : 'xl:grid-cols-5'}`}
      >
        <KpiCard label="En producción" valor={total} detalle="pedidos activos" />
        <KpiCard
          label="Vencidos"
          valor={conteo.vencido}
          tono="rojo"
          detalle={conteo.vencido ? `hasta ${conteo.maxAtraso} días háb. de atraso` : 'ninguno atrasado'}
        />
        <KpiCard
          label="Vence hoy"
          valor={conteo.vence_hoy}
          tono="naranja"
          detalle={new Date(ahora).toLocaleDateString('es-AR', { weekday: 'long', day: '2-digit', month: '2-digit' })}
        />
        <KpiCard label="Próximos" valor={conteo.proximo} tono="amarillo" detalle="vencen en ≤ 2 días háb." />
        <KpiCard label="En plazo" valor={conteo.en_plazo} tono="verde" detalle={`${pct(conteo.en_plazo)} % del total`} />
        {conSaldos && (
          <div className="rounded-[20px] p-[18px] bg-gradient-to-br from-[#D41515] to-[#7F1D1D] min-w-0">
            <div className="text-xs font-bold uppercase tracking-[0.06em] text-red-100">Saldo en producción</div>
            <div className="font-mono text-[26px] font-bold mt-2 text-white whitespace-nowrap">{fmtMoneda(conteo.saldo)}</div>
            <div className="text-[13px] text-red-100 mt-0.5">
              {conteo.conSaldo} pedidos con saldo · {conteo.sinSaldo} pagos
            </div>
          </div>
        )}
      </section>

      <Card className="flex flex-col gap-3.5">
        <CardTitle title="Carga por operario" hint="Pedidos activos asignados · en rojo, los vencidos" />
        {carga.length === 0 ? (
          <p className="text-sm text-slate-400 m-0">Sin encargados asignados.</p>
        ) : (
          <div className="grid gap-x-7 gap-y-3 grid-cols-[repeat(auto-fit,minmax(220px,1fr))]">
            {carga.map((c) => (
              <div key={c.id} className="flex flex-col gap-1.5">
                <div className="flex justify-between text-sm">
                  <span className="font-semibold text-white">{c.nombre}</span>
                  <span className="font-mono text-slate-300">
                    {c.activos} <span className="text-rose-300">· {c.vencidos} venc.</span>
                  </span>
                </div>
                <div className="h-2 rounded-full bg-slate-800 flex overflow-hidden">
                  <div className="h-2 bg-rose-500" style={{ width: `${(c.vencidos / maxCarga) * 100}%` }} />
                  <div className="h-2 bg-slate-500" style={{ width: `${((c.activos - c.vencidos) / maxCarga) * 100}%` }} />
                </div>
              </div>
            ))}
          </div>
        )}
      </Card>

      <div className="flex flex-wrap gap-4 items-stretch">
        <Card className="flex-[999_1_620px] min-w-0 flex flex-col gap-3.5">
          <CardTitle
            title="Pedidos nuevos vs enviados por día"
            hint={movimiento ? `Días hábiles · ${fmtFecha(movimiento.desde)} al ${fmtFecha(movimiento.hasta)}` : 'Cargando…'}
          >
            <Segmentado
              etiqueta="Período del gráfico"
              valor={diasMovimiento}
              onChange={onDiasMovimiento}
              opciones={[
                { valor: 7, texto: '7 d' },
                { valor: 30, texto: '30 d' },
                { valor: 90, texto: '90 d' },
              ]}
            />
          </CardTitle>
          {movimiento && (
            <>
              <div className="flex flex-wrap gap-6">
                <div className="flex items-center gap-2.5">
                  <span className="w-3 h-3 rounded-[3px]" style={{ background: COLOR_NUEVOS }} />
                  <span className="text-[13px] text-slate-300">Nuevos</span>
                  <span className="font-mono font-bold">{movimiento.totales.nuevos}</span>
                </div>
                <div className="flex items-center gap-2.5">
                  <span className="w-3 h-3 rounded-[3px]" style={{ background: COLOR_ENVIADOS }} />
                  <span className="text-[13px] text-slate-300">Enviados</span>
                  <span className="font-mono font-bold">{movimiento.totales.enviados}</span>
                </div>
                <div className="flex items-center gap-2.5">
                  <span className="text-[13px] text-slate-300">Balance</span>
                  <span className={`font-mono font-bold ${balance > 0 ? 'text-orange-300' : 'text-green-300'}`}>
                    {balance > 0 ? `+${balance}` : balance}
                  </span>
                  <span className="text-[13px] text-slate-400">
                    {balance > 0 ? 'entran más de los que salen' : balance < 0 ? 'salen más de los que entran' : 'entran y salen igual'}
                  </span>
                </div>
              </div>
              <MovimientoChart datos={movimiento} />
            </>
          )}
        </Card>

        <Card className="flex-[1_1_320px] min-w-0 flex flex-col gap-3">
          <div className="flex items-baseline justify-between gap-2">
            <h2 className="text-lg font-bold text-white m-0">Últimas {TAREAS_EN_LISTA} tareas</h2>
            <span className="text-[13px] text-slate-400">{enCurso.length} en curso</span>
          </div>
          <div className="relative flex-1 min-h-[340px]">
            <div className="absolute inset-0 overflow-y-auto pr-1 flex flex-col gap-2">
              {!actividad && <Cargando />}
              {enCurso.map((t) => (
                <div key={`c${t.id}`} className="flex items-center gap-3 px-3 py-2.5 bg-slate-950 border border-slate-800 rounded-2xl">
                  <Avatar nombre={t.usuario} />
                  <div className="flex-1 min-w-0">
                    <div className="flex items-baseline justify-between gap-2">
                      <span className="text-sm font-semibold text-white truncate">
                        {t.usuario} · {t.etapa}
                      </span>
                      <span className="font-mono text-[13px] text-orange-300 shrink-0">{fmtMinutos(t.minutos_en_curso)}</span>
                    </div>
                    <div className="text-xs text-slate-400 truncate">
                      {t.cliente} · {textoProducto(t)}
                    </div>
                    {t.ultima && <div className="text-[11px] text-slate-400">última tarea: {fmtMinutos(t.ultima.minutos)}</div>}
                  </div>
                </div>
              ))}
              {sinTarea.map((s) => (
                <div key={`s${s.usuario_id}`} className="flex items-center gap-3 px-3 py-2.5 bg-slate-950 border border-dashed border-slate-700 rounded-2xl">
                  <Avatar nombre={s.usuario} apagado />
                  <div className="flex-1 min-w-0">
                    <div className="text-sm font-semibold text-slate-300 truncate">{s.usuario} · sin tarea iniciada</div>
                    <div className="text-xs text-slate-400 truncate">
                      {s.ultima ? `última completada ${haceCuanto(s.ultima.fin, ahora)}` : 'sin tareas en los últimos 30 días'}
                    </div>
                    {s.ultima && <div className="text-[11px] text-slate-400">duró {fmtMinutos(s.ultima.minutos)}</div>}
                  </div>
                </div>
              ))}
              {completadas.length > 0 && <div className="text-xs font-bold uppercase tracking-[0.06em] text-slate-400 mt-1">Completadas</div>}
              {completadas.map((t) => (
                <div key={`f${t.id}`} className="flex items-center gap-3 px-3 py-2 border-b border-slate-800 last:border-b-0">
                  <Avatar nombre={t.usuario} apagado />
                  <div className="flex-1 min-w-0">
                    <div className="flex items-baseline justify-between gap-2">
                      <span className="text-[13px] font-semibold text-white truncate">
                        {t.usuario} · {t.etapa}
                      </span>
                      <span
                        className="font-mono text-[13px] text-slate-200 shrink-0"
                        title={t.inicio_real ? 'Desde que tocó Iniciar' : 'Desde que terminó la etapa anterior'}
                      >
                        {t.inicio_real ? '' : '≈ '}
                        {fmtMinutos(t.minutos)}
                      </span>
                    </div>
                    <div className="text-xs text-slate-400 truncate">
                      {t.cliente} · {textoProducto(t)}
                    </div>
                    <div className="text-[11px] text-slate-400">terminó {haceCuanto(t.fin, ahora)}</div>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </Card>
      </div>

      <Card className="flex flex-col gap-3.5">
        <CardTitle
          title="Pedidos en producción"
          hint={`Ordenado por urgencia · mostrando ${Math.min(visibles, filtrados.length)} de ${filtrados.length}`}
        />
        <div className="overflow-x-auto">
          <table className="w-full min-w-[1000px] text-sm border-separate border-spacing-0">
            <thead>
              <tr>
                <th scope="col" className={`${th} text-left w-[22%]`}>Cliente</th>
                <th scope="col" className={`${th} text-left w-[20%]`}>Productos</th>
                <th scope="col" className={`${th} text-left w-[12%]`}>Encargados</th>
                <th scope="col" className={`${th} text-left w-[11%]`}>Etapas</th>
                {conSaldos && <th scope="col" className={`${th} text-right w-[8%]`}>Falta pagar</th>}
                <th scope="col" className={`${th} text-center w-[8%]`}>Estimado</th>
                <th scope="col" className={`${th} text-center w-[8%]`}>Completar</th>
                <th scope="col" className={`${th} text-left w-[11%]`}>Plazo</th>
              </tr>
            </thead>
            <tbody>
              {filtrados.slice(0, visibles).map((p) => (
                <FilaPedido
                  key={p.id}
                  p={p}
                  conSaldos={conSaldos}
                  onOpenPedido={onOpenPedido}
                  isLoading={loadingPedidoId === p.id}
                />
              ))}
              {filtrados.length === 0 && (
                <tr>
                  <td colSpan={conSaldos ? 8 : 7} className="px-3 py-10 text-center text-slate-400">
                    No hay pedidos con estos filtros.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
        {filtrados.length > visibles && (
          <button
            type="button"
            onClick={() => setVisibles((v) => v + FILAS_POR_PAGINA)}
            className="self-center h-11 px-5 rounded-xl bg-slate-800 hover:bg-slate-700 border border-slate-700 text-sm font-semibold text-white cursor-pointer"
          >
            Mostrar {Math.min(FILAS_POR_PAGINA, filtrados.length - visibles)} más
          </button>
        )}
      </Card>
    </div>
  )
}

function FilaPedido({
  p,
  conSaldos,
  onOpenPedido,
  isLoading,
}: {
  p: PedidoActivo
  conSaldos: boolean
  onOpenPedido: (pedidoId: number) => void
  isLoading: boolean
}) {
  const primero = p.productos[0]
  const extra = p.productos.length - 1
  const encargados = p.encargados.slice(0, 3).map((e) => e.nombre).join(', ')
  const masEncargados = p.encargados.length - 3
  const pct = p.etapas.total ? (p.etapas.completadas / p.etapas.total) * 100 : 0

  return (
    <tr
      role="button"
      tabIndex={0}
      aria-label={`Ver detalle del pedido de ${p.cliente}`}
      onClick={() => onOpenPedido(p.id)}
      onKeyDown={(e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault()
          onOpenPedido(p.id)
        }
      }}
      className={`group cursor-pointer hover:bg-[#111B30] focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-500 transition-colors ${
        isLoading ? 'opacity-60' : ''
      }`}
    >
      <td className={td}>
        <div className="flex items-center gap-3 min-w-0">
          <PedidoThumbnail url={p.imagen_url} alt={p.cliente} className="w-16 h-11" compact />
          <div className="min-w-0">
            <div className="font-semibold text-white truncate">{p.cliente}</div>
            <div className="text-xs text-slate-400 mt-0.5">creado {fmtFecha(p.creado)}</div>
          </div>
        </div>
      </td>
      <td className={td}>
        <div className="text-slate-200">{primero ? `${primero.nombre} (x${primero.cantidad})` : '—'}</div>
        {extra > 0 && <div className="text-xs text-slate-400 mt-0.5">+{extra} {extra === 1 ? 'producto' : 'productos'}</div>}
      </td>
      <td className={`${td} text-slate-300`}>
        {encargados || '—'}
        {masEncargados > 0 && ` +${masEncargados}`}
      </td>
      <td className={td}>
        <div className="flex items-center gap-2">
          <div className="flex-1 h-1.5 rounded-full bg-slate-800 overflow-hidden">
            <div className="h-1.5 rounded-full bg-red-400" style={{ width: `${Math.min(100, Math.max(0, pct))}%` }} />
          </div>
          <span className="font-mono text-xs text-slate-300">
            {p.etapas.completadas}/{p.etapas.total}
          </span>
        </div>
        <div className="text-xs text-slate-400 mt-1">{p.etapas.actual ?? (p.etapas.total ? 'Todas completas' : 'Sin etapas')}</div>
      </td>
      {conSaldos && (
        <td className={`${td} text-right font-mono ${p.saldo ? 'text-white' : 'text-slate-400'}`}>{fmtMoneda(p.saldo ?? 0)}</td>
      )}
      <td className={`${td} text-center`} title={`Según ${p.estimacion.base}`}>
        <div className="font-mono font-bold text-white">{p.estimacion.dias} d</div>
        <div className="text-xs text-slate-400">
          rango {p.estimacion.rango[0] === p.estimacion.rango[1] ? p.estimacion.rango[1] : `${p.estimacion.rango[0]}–${p.estimacion.rango[1]}`}
        </div>
      </td>
      <td className={`${td} text-center`}>
        <div className="font-mono font-bold text-white">{fmtFecha(p.fecha_estimada)}</div>
        <div className="text-xs text-slate-400">{p.dias_transcurridos} d transc.</div>
      </td>
      <td className={td}>
        <PlazoChip estado={p.plazo.estado} dias={p.plazo.dias} />
      </td>
    </tr>
  )
}
