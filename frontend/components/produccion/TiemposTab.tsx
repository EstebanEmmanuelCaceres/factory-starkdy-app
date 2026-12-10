'use client'

import { useEffect, useMemo, useRef, useState } from 'react'
import type { FamiliaProducto, ResumenDias, TiemposData } from '@/lib/produccion'
import { Buscador, Card, CardTitle, Cargando, ConfianzaChip, Segmentado, Selector, SinDatosReintento, fmtFecha, fmtNum, haceCuanto, td, th } from './ui'

type Vista = 'familia' | 'producto'

interface FilaVista extends ResumenDias {
  id: number
  nombre: string
  familia?: string | null
}

export default function TiemposTab({
  datos,
  cargando,
  onReintentar,
  familias,
  ahora,
}: {
  datos: TiemposData | null
  cargando: boolean
  onReintentar: () => void
  familias: FamiliaProducto[]
  ahora: number
}) {
  const [vista, setVista] = useState<Vista>('familia')
  const [busqueda, setBusqueda] = useState('')
  const [familiaEtapas, setFamiliaEtapas] = useState('')
  const [ayudaPos, setAyudaPos] = useState<{ top: number; right: number } | null>(null)
  const ayudaBtnRef = useRef<HTMLButtonElement | null>(null)
  const ayudaPopoverRef = useRef<HTMLDivElement | null>(null)
  const ayudaAbierta = ayudaPos !== null

  useEffect(() => {
    if (!ayudaAbierta) return
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setAyudaPos(null)
    }
    const onMouseDown = (e: MouseEvent) => {
      const target = e.target as Node | null
      if (ayudaBtnRef.current?.contains(target) || ayudaPopoverRef.current?.contains(target)) return
      setAyudaPos(null)
    }
    const cerrar = () => setAyudaPos(null)
    document.addEventListener('keydown', onKeyDown)
    document.addEventListener('mousedown', onMouseDown)
    window.addEventListener('scroll', cerrar, true)
    window.addEventListener('resize', cerrar)
    return () => {
      document.removeEventListener('keydown', onKeyDown)
      document.removeEventListener('mousedown', onMouseDown)
      window.removeEventListener('scroll', cerrar, true)
      window.removeEventListener('resize', cerrar)
    }
  }, [ayudaAbierta])

  const toggleAyuda = () => {
    if (ayudaAbierta) {
      setAyudaPos(null)
      return
    }
    const rect = ayudaBtnRef.current?.getBoundingClientRect()
    if (!rect) return
    setAyudaPos({
      top: rect.bottom + 8,
      right: Math.max(12, window.innerWidth - rect.right),
    })
  }

  const filas: FilaVista[] = useMemo(() => {
    if (!datos) return []
    const lista: FilaVista[] = vista === 'familia' ? datos.familias : datos.productos
    const q = busqueda.trim().toLowerCase()
    if (!q) return lista
    return lista.filter((f) => `${f.nombre} ${f.familia ?? ''}`.toLowerCase().includes(q))
  }, [datos, vista, busqueda])

  const etapas = useMemo(() => {
    if (!datos) return []
    return familiaEtapas ? datos.etapas.por_familia[familiaEtapas] ?? [] : datos.etapas.todas
  }, [datos, familiaEtapas])

  if (!datos) {
    return cargando ? (
      <Cargando texto="Calculando tiempos…" />
    ) : (
      <SinDatosReintento texto="No se pudieron cargar los tiempos de producción." onReintentar={onReintentar} />
    )
  }

  const maxP75 = Math.max(1, ...filas.map((f) => f.p75))
  const esProducto = vista === 'producto'

  return (
    <div className="flex flex-col gap-5">
      <section
        aria-label="Base del cálculo"
        className="flex flex-wrap items-center gap-x-6 gap-y-2.5 bg-slate-900 border border-slate-800 rounded-2xl px-[18px] py-3.5 text-sm text-slate-300"
      >
        <span>
          <span className="text-slate-400">Ventana</span> <strong className="text-white">últimos {datos.ventana.dias} días</strong> ({fmtFecha(datos.ventana.desde)} –{' '}
          {fmtFecha(datos.ventana.hasta)})
        </span>
        <span>
          <span className="text-slate-400">Fin</span> <strong className="text-white">pedido completado</strong>
        </span>
        <span>
          <span className="text-slate-400">Días</span> <strong className="text-white">hábiles</strong> (lun a vie, sin feriados)
        </span>
        <span>
          <span className="text-slate-400">Pedidos</span> <strong className="text-white">{datos.pedidos}</strong>
        </span>
        <span>
          <span className="text-slate-400">Recalculado</span> <strong className="text-white">{haceCuanto(datos.calculado_at, ahora)}</strong>
        </span>
        <span className="flex-1" />
        <Buscador valor={busqueda} onChange={setBusqueda} placeholder={esProducto ? 'Buscar producto o familia' : 'Buscar familia'} />
        <Segmentado
          etiqueta="Agrupar por"
          valor={vista}
          onChange={setVista}
          opciones={[
            { valor: 'familia', texto: 'Por familia' },
            { valor: 'producto', texto: 'Por producto' },
          ]}
        />
      </section>

      <Card className="flex flex-col gap-3.5">
        <CardTitle
          title={esProducto ? 'Tiempo hasta completado, por producto' : 'Tiempo hasta completado, por familia'}
          hint="Días hábiles · P75 = plazo que se promete"
        />
        <div className="overflow-x-auto">
          <table className="w-full min-w-[820px] text-sm border-separate border-spacing-0">
            <thead>
              <tr>
                <th scope="col" className={`${th} text-left ${esProducto ? 'w-[24%]' : 'w-[27%]'}`}>{esProducto ? 'Producto' : 'Familia'}</th>
                {esProducto && <th scope="col" className={`${th} text-left w-[14%]`}>Familia</th>}
                <th scope="col" className={`${th} text-right w-[7%]`}>Pedidos</th>
                <th scope="col" className={`${th} text-right w-[6%]`}>Mín</th>
                <th scope="col" className={`${th} text-right w-[7%]`}>Prom.</th>
                <th scope="col" className={`${th} text-right w-[8%]`}>Mediana</th>
                <th scope="col" className={`${th} text-left w-[15%]`}>P75</th>
                <th scope="col" className={`${th} text-right w-[6%]`}>Máx</th>
                <th scope="col" className={`${th} text-left w-[10%]`}>Rango</th>
                <th scope="col" className={`${th} text-left w-[11%]`}>
                  <span className="relative inline-flex items-center gap-1.5">
                    Confianza
                    <button
                      ref={ayudaBtnRef}
                      type="button"
                      aria-label="Qué significa la confianza"
                      aria-expanded={ayudaAbierta}
                      onClick={toggleAyuda}
                      className="w-5 h-5 rounded-full border border-slate-600 text-slate-300 text-[11px] leading-none cursor-pointer hover:bg-slate-800"
                    >
                      ?
                    </button>
                  </span>
                </th>
              </tr>
            </thead>
            <tbody>
              {filas.map((f) => (
                <tr key={f.id} className="hover:bg-[#111B30]">
                  <th scope="row" className={`${td} text-left font-semibold text-white`}>
                    {f.nombre}
                  </th>
                  {esProducto && <td className={`${td} text-slate-400`}>{f.familia ?? '—'}</td>}
                  <td className={`${td} text-right font-mono text-slate-300`}>{f.n}</td>
                  <td className={`${td} text-right font-mono text-slate-300`}>{f.min}</td>
                  <td className={`${td} text-right font-mono text-slate-300`}>{fmtNum(f.promedio)}</td>
                  <td className={`${td} text-right font-mono text-slate-300`}>{fmtNum(f.mediana)}</td>
                  <td className={td}>
                    <div className="flex items-center gap-2">
                      <div className="flex-1 h-1.5 rounded-full bg-slate-800">
                        <div className="h-1.5 rounded-full bg-red-400" style={{ width: `${(f.p75 / maxP75) * 100}%` }} />
                      </div>
                      <span className="font-mono font-bold min-w-[22px] text-right text-white">{f.p75}</span>
                    </div>
                  </td>
                  <td className={`${td} text-right font-mono text-slate-300`}>{f.max}</td>
                  <td className={`${td} text-slate-200`}>{f.rango[0] === f.rango[1] ? `${f.rango[1]} d` : `${f.rango[0]} a ${f.rango[1]} d`}</td>
                  <td className={td}>
                    <ConfianzaChip nivel={f.confianza} />
                  </td>
                </tr>
              ))}
              {filas.length === 0 && (
                <tr>
                  <td colSpan={esProducto ? 10 : 9} className="px-3 py-10 text-center text-slate-400">
                    Sin pedidos completados en la ventana.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </Card>

      <Card className="flex flex-col gap-3.5">
        <CardTitle
          title="Demora promedio por etapa"
          hint={`Días hábiles que tarda cada etapa, últimos ${datos.ventana.dias} días. Si no se tocó “Iniciar”, se cuenta desde que terminó la etapa anterior.`}
        >
          <Selector
            etiqueta="Familia"
            valor={familiaEtapas}
            onChange={setFamiliaEtapas}
            opciones={familias.map((f) => ({ valor: String(f.id), texto: f.nombre }))}
            todos="Todas"
          />
        </CardTitle>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[760px] text-sm border-separate border-spacing-0">
            <thead>
              <tr>
                <th scope="col" className={`${th} text-left w-[24%]`}>Etapa</th>
                <th scope="col" className={`${th} text-right w-[10%]`}>Tareas</th>
                <th scope="col" className={`${th} text-left w-[22%]`}>Con “Iniciar”</th>
                <th scope="col" className={`${th} text-right w-[14%] text-white`}>Promedio</th>
                <th scope="col" className={`${th} text-right w-[10%]`}>Mediana</th>
                <th scope="col" className={`${th} text-right w-[10%]`}>P75</th>
                <th scope="col" className={`${th} text-right w-[10%]`}>Máx</th>
              </tr>
            </thead>
            <tbody>
              {etapas.map((e) => (
                <tr key={e.etapa} className="hover:bg-[#111B30]">
                  <th scope="row" className={`${td} text-left font-semibold text-white`}>
                    {e.etapa}
                  </th>
                  <td className={`${td} text-right font-mono text-slate-300`}>{e.tareas}</td>
                  <td className={td}>
                    <div className="flex items-center gap-2">
                      <div className="flex-1 h-2 rounded-full bg-slate-700 overflow-hidden">
                        <div className="h-2 bg-blue-300" style={{ width: `${e.con_inicio_pct}%` }} />
                      </div>
                      <span className="font-mono text-xs text-slate-300 w-9 text-right">{e.con_inicio_pct}%</span>
                    </div>
                  </td>
                  <td className={`${td} text-right`}>
                    <span className="inline-block font-mono font-bold text-white bg-slate-800 rounded-lg px-2.5 py-1">{fmtNum(e.promedio)} d</span>
                  </td>
                  <td className={`${td} text-right font-mono text-slate-300`}>{fmtNum(e.mediana)}</td>
                  <td className={`${td} text-right font-mono text-slate-300`}>{fmtNum(e.p75)}</td>
                  <td className={`${td} text-right font-mono text-slate-300`}>{fmtNum(e.max)}</td>
                </tr>
              ))}
              {etapas.length === 0 && (
                <tr>
                  <td colSpan={7} className="px-3 py-10 text-center text-slate-400">
                    Sin tareas completadas para esta familia.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </Card>
      {ayudaPos && (
        <div
          ref={ayudaPopoverRef}
          role="dialog"
          aria-label="Qué tan confiable es el P75"
          style={{ top: ayudaPos.top, right: ayudaPos.right }}
          className="fixed z-50 w-72 max-w-[calc(100vw-24px)] text-left bg-slate-950 border border-slate-700 rounded-xl p-3.5 shadow-2xl text-[13px] text-slate-300 flex flex-col gap-2"
        >
          <strong className="text-white text-sm">Qué tan confiable es el P75</strong>
          <span>Depende de cuántos pedidos completados lo respaldan en los últimos {datos.ventana.dias} días.</span>
          <span>
            <ConfianzaChip nivel="alta" /> 10 pedidos o más. El plazo se puede prometer tranquilo.
          </span>
          <span>
            <ConfianzaChip nivel="media" /> De 4 a 9 pedidos. Sirve de referencia, pero puede moverse.
          </span>
          <span>
            <ConfianzaChip nivel="baja" /> 3 pedidos o menos. Pocos datos: conviene revisar el plazo a mano.
          </span>
        </div>
      )}
    </div>
  )
}
