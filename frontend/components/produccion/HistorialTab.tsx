'use client'

import { useEffect, useMemo, useState } from 'react'
import type { FamiliaProducto, HistorialData, PedidoHistorial } from '@/lib/produccion'
import { Buscador, Card, CardTitle, Cargando, KpiCard, Segmentado, Selector, SinDatosReintento, fmtFecha, fmtNum, td, th, toYmd } from './ui'

const COLOR_DISENO = '#FB923C'
const COLOR_PRODUCCION = '#93C5FD'
const FILAS_POR_PAGINA = 30

export type PeriodoHistorial = 'hoy' | '7' | '30' | '90' | 'custom'

export function rangoDePeriodo(periodo: Exclude<PeriodoHistorial, 'custom'>): { desde: string; hasta: string } {
  const hoy = new Date()
  const dias = periodo === 'hoy' ? 0 : Number(periodo) - 1
  const desde = new Date(hoy)
  desde.setDate(desde.getDate() - dias)
  return { desde: toYmd(desde), hasta: toYmd(hoy) }
}

interface Props {
  datos: HistorialData | null
  cargando: boolean
  onReintentar: () => void
  familias: FamiliaProducto[]
  periodo: PeriodoHistorial
  desde: string
  hasta: string
  onPeriodo: (p: PeriodoHistorial) => void
  onFechas: (desde: string, hasta: string) => void
}

function promedio(valores: number[]): number | null {
  return valores.length ? valores.reduce((a, b) => a + b, 0) / valores.length : null
}

/** Lunes de la semana de una fecha ISO o Y-m-d (retorna Y-m-d local) */
function lunesDe(iso: string): string {
  const soloFecha = /^\d{4}-\d{2}-\d{2}$/.test(iso)
  const d = soloFecha ? new Date(`${iso}T12:00:00`) : new Date(iso)
  const dia = (d.getDay() + 6) % 7
  d.setDate(d.getDate() - dia)
  return toYmd(d)
}

export default function HistorialTab({ datos, cargando, onReintentar, familias, periodo, desde, hasta, onPeriodo, onFechas }: Props) {
  const [busqueda, setBusqueda] = useState('')
  const [familia, setFamilia] = useState('')
  const [usuario, setUsuario] = useState('')
  const [soloFueraDePlazo, setSoloFueraDePlazo] = useState(false)
  const [visibles, setVisibles] = useState(FILAS_POR_PAGINA)

  useEffect(() => {
    setVisibles(FILAS_POR_PAGINA)
  }, [busqueda, familia, usuario, soloFueraDePlazo, desde, hasta])

  const pedidos = useMemo(() => datos?.pedidos ?? [], [datos])

  const opcionesUsuario = useMemo(() => {
    const mapa = new Map<number, string>()
    pedidos.forEach((p) => p.usuarios.forEach((u) => mapa.set(u.id, u.nombre)))
    return Array.from(mapa, ([id, nombre]) => ({ valor: String(id), texto: nombre })).sort((a, b) => a.texto.localeCompare(b.texto, 'es'))
  }, [pedidos])

  const filtrados = useMemo(() => {
    const q = busqueda.trim().toLowerCase()
    return pedidos.filter((p) => {
      if (familia && !p.familia_ids.includes(Number(familia))) return false
      if (usuario && !p.usuarios.some((u) => String(u.id) === usuario)) return false
      if (soloFueraDePlazo && p.diferencia <= 0) return false
      if (q) {
        const texto = [p.cliente, p.codigo ?? '', ...p.productos.map((l) => l.nombre)].join(' ').toLowerCase()
        if (!texto.includes(q)) return false
      }
      return true
    })
  }, [pedidos, busqueda, familia, usuario, soloFueraDePlazo])

  const resumen = useMemo(() => {
    const conTramos = filtrados.filter((p) => p.dias_diseno !== null && p.dias_produccion !== null)
    return {
      total: promedio(filtrados.map((p) => p.dias_total)),
      diseno: promedio(conTramos.map((p) => p.dias_diseno as number)),
      produccion: promedio(conTramos.map((p) => p.dias_produccion as number)),
    }
  }, [filtrados])

  const semanas = useMemo(() => {
    const grupos = new Map<string, PedidoHistorial[]>()
    filtrados.forEach((p) => {
      const lunes = lunesDe(p.completado)
      grupos.set(lunes, [...(grupos.get(lunes) ?? []), p])
    })
    return Array.from(grupos, ([lunes, lista]) => {
      const conTramos = lista.filter((p) => p.dias_diseno !== null && p.dias_produccion !== null)
      return {
        lunes,
        pedidos: lista.length,
        total: promedio(lista.map((p) => p.dias_total)) ?? 0,
        diseno: promedio(conTramos.map((p) => p.dias_diseno as number)),
        produccion: promedio(conTramos.map((p) => p.dias_produccion as number)),
      }
    }).sort((a, b) => a.lunes.localeCompare(b.lunes))
  }, [filtrados])
  const maxSemana = Math.max(1, ...semanas.map((s) => Math.max(s.total, (s.diseno ?? 0) + (s.produccion ?? 0))))
  const maxTotal = Math.max(1, ...filtrados.map((p) => p.dias_total))

  return (
    <div className="flex flex-col gap-5">
      <section aria-label="Filtros" className="flex flex-wrap items-center gap-2.5 bg-slate-900 border border-slate-800 rounded-2xl p-3">
        <Segmentado
          etiqueta="Período"
          valor={periodo}
          onChange={onPeriodo}
          opciones={[
            { valor: 'hoy', texto: 'Hoy' },
            { valor: '7', texto: '7 d' },
            { valor: '30', texto: '30 d' },
            { valor: '90', texto: '90 d' },
            { valor: 'custom', texto: 'Elegir fechas' },
          ]}
        />
        {periodo === 'custom' && (
          <div className="flex items-center gap-2 text-[13px] text-slate-400">
            <label className="flex items-center gap-2">
              Desde
              <input
                type="date"
                value={desde}
                max={hasta}
                onChange={(e) => e.target.value && onFechas(e.target.value, hasta)}
                className="h-11 bg-slate-950 text-white border border-slate-700 rounded-xl px-3 text-sm [color-scheme:dark]"
              />
            </label>
            <label className="flex items-center gap-2">
              Hasta
              <input
                type="date"
                value={hasta}
                min={desde}
                onChange={(e) => e.target.value && onFechas(desde, e.target.value)}
                className="h-11 bg-slate-950 text-white border border-slate-700 rounded-xl px-3 text-sm [color-scheme:dark]"
              />
            </label>
          </div>
        )}
        <Buscador valor={busqueda} onChange={setBusqueda} placeholder="Buscar cliente, producto o código PD-" />
        <Selector
          etiqueta="Familia"
          valor={familia}
          onChange={setFamilia}
          opciones={familias.map((f) => ({ valor: String(f.id), texto: f.nombre }))}
          todos="Todas"
        />
        <Selector etiqueta="Encargado" valor={usuario} onChange={setUsuario} opciones={opcionesUsuario} todos="Todos" />
        <label className="flex items-center gap-2 text-[13px] text-slate-300 px-1.5">
          <input
            type="checkbox"
            checked={soloFueraDePlazo}
            onChange={(e) => setSoloFueraDePlazo(e.target.checked)}
            className="w-[18px] h-[18px] accent-[#D41515]"
          />
          Solo fuera de plazo
        </label>
      </section>

      {!datos ? (
        cargando ? (
          <Cargando texto="Cargando historial…" />
        ) : (
          <SinDatosReintento texto="No se pudo cargar el historial de producción." onReintentar={onReintentar} />
        )
      ) : (
        <>
          <section aria-label="Indicadores" className={`grid gap-3 grid-cols-[repeat(auto-fit,minmax(220px,1fr))] ${cargando ? 'opacity-60' : ''}`}>
            <KpiCard label="Completados" valor={filtrados.length} detalle={`${fmtFecha(datos.desde)} al ${fmtFecha(datos.hasta)}`} />
            <KpiCard label="Total promedio" valor={fmtNum(resumen.total)} sufijo="d háb." detalle="de pendiente a completado" />
            <KpiCard
              label="Esperando diseño"
              valor={fmtNum(resumen.diseno)}
              sufijo="d háb."
              tono="naranja"
              marca={COLOR_DISENO}
              detalle="pendiente → listo para producción"
            />
            <KpiCard
              label="En producción"
              valor={fmtNum(resumen.produccion)}
              sufijo="d háb."
              tono="celeste"
              marca={COLOR_PRODUCCION}
              detalle="listo para producción → completado"
            />
          </section>

          <Card className="flex flex-col gap-3.5">
            <CardTitle title="Demora promedio por semana" hint="Días hábiles, agrupado por semana en que se completó el pedido">
              <div className="flex flex-wrap gap-[18px] text-[13px] text-slate-300">
                <span className="flex items-center gap-2">
                  <span className="w-3 h-3 rounded-[3px]" style={{ background: COLOR_DISENO }} />
                  Pendiente → listo (falta subir el diseño)
                </span>
                <span className="flex items-center gap-2">
                  <span className="w-3 h-3 rounded-[3px]" style={{ background: COLOR_PRODUCCION }} />
                  Listo → completado (fábrica)
                </span>
              </div>
            </CardTitle>
            <div className="flex flex-col gap-2.5">
              {semanas.length === 0 && <p className="text-sm text-slate-400 m-0">Sin pedidos completados en el período.</p>}
              {semanas.map((s) => (
                <div key={s.lunes} className="grid grid-cols-[96px_minmax(0,1fr)_64px] items-center gap-3">
                  <div>
                    <div className="text-sm font-semibold text-white">Sem. {fmtFecha(s.lunes)}</div>
                    <div className="text-xs text-slate-400">{s.pedidos} pedidos</div>
                  </div>
                  {s.diseno !== null && s.produccion !== null ? (
                    <div className="flex gap-[3px] h-[26px]">
                      <div
                        className="h-[26px] rounded-md flex items-center justify-center text-xs font-bold font-mono text-orange-950 overflow-hidden"
                        style={{ width: `${(s.diseno / maxSemana) * 100}%`, background: COLOR_DISENO }}
                      >
                        {s.diseno >= 0.8 ? fmtNum(s.diseno) : ''}
                      </div>
                      <div
                        className="h-[26px] rounded-md flex items-center justify-center text-xs font-bold font-mono text-slate-900 overflow-hidden"
                        style={{ width: `${(s.produccion / maxSemana) * 100}%`, background: COLOR_PRODUCCION }}
                      >
                        {s.produccion >= 0.8 ? fmtNum(s.produccion) : ''}
                      </div>
                    </div>
                  ) : (
                    <div className="h-[26px] rounded-md bg-slate-600" style={{ width: `${(s.total / maxSemana) * 100}%` }} title="Sin fecha de listo para producción" />
                  )}
                  <div className="text-right font-mono font-bold text-white">{fmtNum(s.total)} d</div>
                </div>
              ))}
            </div>
          </Card>

          <Card className="flex flex-col gap-3.5">
            <CardTitle
              title="Detalle por pedido"
              hint={`Últimos completados · mostrando ${Math.min(visibles, filtrados.length)} de ${filtrados.length} · los tiempos se cuentan en días hábiles`}
            />
            <div className="overflow-x-auto">
              <table className="w-full min-w-[980px] text-sm border-separate border-spacing-0">
                <thead>
                  <tr>
                    <th scope="col" className={`${th} text-left w-[12%]`}>Pedido</th>
                    <th scope="col" className={`${th} text-left w-[19%]`}>Productos</th>
                    <th scope="col" className={`${th} text-center w-[7%]`}>Creado</th>
                    <th scope="col" className={`${th} text-center w-[8%]`}>Listo p/ prod.</th>
                    <th scope="col" className={`${th} text-center w-[8%]`}>Completado</th>
                    <th scope="col" className={`${th} text-right w-[8%] !text-orange-300`}>Diseño</th>
                    <th scope="col" className={`${th} text-right w-[8%] !text-blue-300`}>Producción</th>
                    <th scope="col" className={`${th} text-right w-[6%]`}>Total</th>
                    <th scope="col" className={`${th} text-left w-[13%]`}>Desglose</th>
                    <th scope="col" className={`${th} text-left w-[11%]`}>vs P75</th>
                  </tr>
                </thead>
                <tbody>
                  {filtrados.slice(0, visibles).map((p) => (
                    <FilaHistorial key={p.id} p={p} maxTotal={maxTotal} />
                  ))}
                  {filtrados.length === 0 && (
                    <tr>
                      <td colSpan={10} className="px-3 py-10 text-center text-slate-400">
                        No hay pedidos completados con estos filtros.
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
        </>
      )}
    </div>
  )
}

function FilaHistorial({ p, maxTotal }: { p: PedidoHistorial; maxTotal: number }) {
  const primero = p.productos[0]
  const extra = p.productos.length - 1
  const fuera = p.diferencia > 0
  const tieneTramos = p.dias_diseno !== null && p.dias_produccion !== null

  return (
    <tr className="hover:bg-[#111B30]">
      <td className={td}>
        <div className="font-semibold text-white">{p.cliente}</div>
        <div className="text-xs text-slate-400 mt-0.5 font-mono">{p.codigo ?? `#${p.id}`}</div>
      </td>
      <td className={td}>
        <div className="text-slate-200">{primero ? `${primero.nombre} (x${primero.cantidad})` : '—'}</div>
        {extra > 0 && <div className="text-xs text-slate-400 mt-0.5">+{extra} {extra === 1 ? 'producto' : 'productos'}</div>}
      </td>
      <td className={`${td} text-center font-mono text-slate-300`}>{fmtFecha(p.creado)}</td>
      <td className={`${td} text-center font-mono text-slate-300`}>{fmtFecha(p.listo)}</td>
      <td className={`${td} text-center font-mono text-slate-300`}>{fmtFecha(p.completado)}</td>
      <td className={`${td} text-right font-mono ${(p.dias_diseno ?? 0) >= 4 ? 'text-orange-300' : 'text-slate-300'}`}>
        {p.dias_diseno !== null ? `${p.dias_diseno} d` : '—'}
      </td>
      <td className={`${td} text-right font-mono text-slate-300`}>{p.dias_produccion !== null ? `${p.dias_produccion} d` : '—'}</td>
      <td className={`${td} text-right font-mono font-bold text-white`}>{p.dias_total} d</td>
      <td className={td}>
        {tieneTramos ? (
          <div className="flex gap-0.5 h-2.5">
            <div className="h-2.5 rounded-[3px]" style={{ width: `${((p.dias_diseno as number) / maxTotal) * 100}%`, background: COLOR_DISENO }} />
            <div className="h-2.5 rounded-[3px]" style={{ width: `${((p.dias_produccion as number) / maxTotal) * 100}%`, background: COLOR_PRODUCCION }} />
          </div>
        ) : (
          <div className="h-2.5 rounded-[3px] bg-slate-600" style={{ width: `${(p.dias_total / maxTotal) * 100}%` }} title="Sin fecha de listo para producción" />
        )}
      </td>
      <td className={td}>
        <span
          className={`inline-block px-2.5 py-1 rounded-full text-xs font-bold whitespace-nowrap ${
            fuera ? 'bg-rose-500/15 text-rose-300' : 'bg-green-500/15 text-green-300'
          }`}
          title={`Plazo estimado: ${p.p75} días hábiles`}
        >
          {p.diferencia > 0 ? `+${p.diferencia} d` : p.diferencia < 0 ? `${p.diferencia} d` : 'en P75'}
        </span>
      </td>
    </tr>
  )
}
