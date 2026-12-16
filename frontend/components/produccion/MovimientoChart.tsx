'use client'

import type { MovimientoData } from '@/lib/produccion'
import { fmtFecha } from './ui'

export const COLOR_NUEVOS = '#93C5FD'
export const COLOR_ENVIADOS = '#EA580C'

/** Barras agrupadas de pedidos nuevos vs enviados por día */
export default function MovimientoChart({ datos }: { datos: MovimientoData }) {
  const dias = datos.dias
  const W = 1120
  const H = 250
  const x0 = 36
  const x1 = 1110
  const base = 216
  const top = 16

  const maximo = Math.max(5, ...dias.map((d) => Math.max(d.nuevos, d.enviados)))
  const paso = maximo <= 10 ? 2 : maximo <= 25 ? 5 : maximo <= 60 ? 10 : 20
  const tope = Math.ceil(maximo / paso) * paso
  const u = (base - top) / tope
  const marcas: number[] = []
  for (let v = 0; v <= tope; v += paso) marcas.push(v)

  const g = (x1 - x0) / Math.max(1, dias.length)
  const bw = Math.max(3, Math.min(18, g * 0.36))
  // Con muchos días se muestra una etiqueta cada tanto
  const cadaCuanto = Math.max(1, Math.ceil(dias.length / 22))

  return (
    <svg
      viewBox={`0 0 ${W} ${H}`}
      width="100%"
      role="img"
      aria-label={`Pedidos nuevos contra enviados por día, ${fmtFecha(datos.desde)} al ${fmtFecha(datos.hasta)}`}
      className="block"
    >
      {marcas.map((v) => {
        const y = base - v * u
        return (
          <g key={v}>
            <line x1={x0} x2={x1} y1={y} y2={y} stroke="#1E293B" strokeWidth={1} />
            <text x={x0 - 8} y={y + 4} textAnchor="end" fontSize={11} fill="#94A3B8">
              {v}
            </text>
          </g>
        )
      })}
      {dias.map((d, i) => {
        const cx = x0 + g * i + g / 2
        return (
          <g key={d.fecha}>
            <rect x={cx - bw - 1} y={base - d.nuevos * u} width={bw} height={d.nuevos * u} rx={3} fill={COLOR_NUEVOS}>
              <title>{`${fmtFecha(d.fecha)} · ${d.nuevos} nuevos`}</title>
            </rect>
            <rect x={cx + 1} y={base - d.enviados * u} width={bw} height={d.enviados * u} rx={3} fill={COLOR_ENVIADOS}>
              <title>{`${fmtFecha(d.fecha)} · ${d.enviados} enviados`}</title>
            </rect>
            {i % cadaCuanto === 0 && (
              <text x={cx} y={base + 18} textAnchor="middle" fontSize={11} fill="#94A3B8">
                {fmtFecha(d.fecha)}
              </text>
            )}
          </g>
        )
      })}
    </svg>
  )
}
