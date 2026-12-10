'use client'

import type { ReactNode } from 'react'
import type { Confianza, EstadoPlazo } from '@/lib/produccion'

// ── Formatos ─────────────────────────────────────────────────────

/** dd/mm de una fecha ISO o Y-m-d (las Y-m-d se leen como fecha local, sin corrimiento de zona) */
export function fmtFecha(valor: string | null | undefined): string {
  if (!valor) return '—'
  const soloFecha = /^\d{4}-\d{2}-\d{2}$/.test(valor)
  const d = soloFecha ? new Date(`${valor}T12:00:00`) : new Date(valor)
  if (Number.isNaN(d.getTime())) return '—'
  return d.toLocaleDateString('es-AR', { day: '2-digit', month: '2-digit' })
}

/** Número con coma decimal y sin decimales si es entero: 8,2 · 9 */
export function fmtNum(n: number | null | undefined, decimales = 1): string {
  if (n === null || n === undefined || Number.isNaN(n)) return '—'
  return n.toLocaleString('es-AR', { minimumFractionDigits: 0, maximumFractionDigits: decimales })
}

export function fmtMoneda(n: number | null | undefined): string {
  if (n === null || n === undefined) return '—'
  return '$' + Math.round(n).toLocaleString('es-AR')
}

/** 45 m · 1 h 20 m · 2 d 3 h */
export function fmtMinutos(min: number | null | undefined): string {
  if (min === null || min === undefined) return '—'
  const m = Math.max(0, Math.round(min))
  if (m < 60) return `${m} m`
  if (m < 1440) {
    const h = Math.floor(m / 60)
    const resto = m % 60
    return resto ? `${h} h ${String(resto).padStart(2, '0')} m` : `${h} h`
  }
  const d = Math.floor(m / 1440)
  const h = Math.floor((m % 1440) / 60)
  return h ? `${d} d ${h} h` : `${d} d`
}

export function haceCuanto(iso: string | null | undefined, ahora: number = Date.now()): string {
  if (!iso) return '—'
  const min = (ahora - new Date(iso).getTime()) / 60000
  if (min < 1) return 'recién'
  return `hace ${fmtMinutos(min)}`
}

/** Y-m-d en hora local */
export function toYmd(d: Date): string {
  const y = d.getFullYear()
  const m = String(d.getMonth() + 1).padStart(2, '0')
  const dd = String(d.getDate()).padStart(2, '0')
  return `${y}-${m}-${dd}`
}

// ── Piezas visuales ──────────────────────────────────────────────

export function Card({ children, className = '' }: { children: ReactNode; className?: string }) {
  return <section className={`bg-slate-900 border border-slate-800 rounded-[20px] p-5 ${className}`}>{children}</section>
}

export function CardTitle({ title, hint, children }: { title: string; hint?: ReactNode; children?: ReactNode }) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 className="text-lg font-bold text-white m-0">{title}</h2>
        {hint && <p className="text-[13px] text-slate-400 mt-1 mb-0">{hint}</p>}
      </div>
      {children}
    </div>
  )
}

const KPI_TONOS = {
  neutro: { borde: 'border-slate-800', label: 'text-slate-400', valor: 'text-white' },
  rojo: { borde: 'border-rose-500/45', label: 'text-rose-300', valor: 'text-rose-300' },
  naranja: { borde: 'border-orange-500/45', label: 'text-orange-300', valor: 'text-orange-300' },
  amarillo: { borde: 'border-slate-800', label: 'text-amber-200', valor: 'text-white' },
  verde: { borde: 'border-slate-800', label: 'text-green-300', valor: 'text-white' },
  celeste: { borde: 'border-blue-300/45', label: 'text-blue-300', valor: 'text-white' },
}

export function KpiCard({
  label,
  valor,
  sufijo,
  detalle,
  tono = 'neutro',
  marca,
}: {
  label: string
  valor: ReactNode
  sufijo?: string
  detalle?: ReactNode
  tono?: keyof typeof KPI_TONOS
  marca?: string
}) {
  const t = KPI_TONOS[tono]
  return (
    <div className={`bg-slate-900 border ${t.borde} rounded-[20px] p-[18px] min-w-0`}>
      <div className={`flex items-center gap-2 text-xs font-bold uppercase tracking-[0.06em] ${t.label}`}>
        {marca && <span className="w-2.5 h-2.5 rounded-[3px]" style={{ background: marca }} />}
        {label}
      </div>
      <div className={`font-mono text-[34px] font-bold mt-1.5 leading-tight ${t.valor}`}>
        {valor}
        {sufijo && <span className="text-base text-slate-400 font-sans font-normal"> {sufijo}</span>}
      </div>
      {detalle && <div className="text-[13px] text-slate-400 mt-0.5">{detalle}</div>}
    </div>
  )
}

const PLAZO = {
  vencido: { clase: 'bg-rose-500/15 text-rose-300', texto: (d: number) => `Vencido · ${Math.abs(d)} d háb.` },
  vence_hoy: { clase: 'bg-orange-500/15 text-orange-300', texto: () => 'Vence hoy' },
  proximo: { clase: 'bg-yellow-500/15 text-amber-200', texto: (d: number) => `Próximo · ${d} d háb.` },
  en_plazo: { clase: 'bg-green-500/15 text-green-300', texto: (d: number) => `En plazo · ${d} d háb.` },
} as const

export function PlazoChip({ estado, dias }: { estado: EstadoPlazo; dias: number }) {
  const p = PLAZO[estado]
  if (estado === 'vencido') {
    return (
      <span
        className={`inline-flex flex-col items-center justify-center px-3 py-1 rounded-2xl text-xs font-bold leading-tight text-center whitespace-nowrap ${p.clase}`}
      >
        <span>Vencido</span>
        <span className="text-[11px] font-semibold opacity-90">{Math.abs(dias)} d háb.</span>
      </span>
    )
  }
  return <span className={`inline-block px-2.5 py-1 rounded-full text-xs font-bold whitespace-nowrap ${p.clase}`}>{p.texto(dias)}</span>
}

const CONFIANZA = {
  alta: { clase: 'bg-green-500/15 text-green-300', texto: 'Alta' },
  media: { clase: 'bg-yellow-500/15 text-amber-200', texto: 'Media' },
  baja: { clase: 'bg-slate-800 text-slate-300', texto: 'Baja' },
} as const

export function ConfianzaChip({ nivel }: { nivel: Confianza }) {
  const c = CONFIANZA[nivel]
  return <span className={`inline-block px-2.5 py-1 rounded-full text-xs font-bold ${c.clase}`}>{c.texto}</span>
}

export function Avatar({ nombre, apagado = false }: { nombre: string; apagado?: boolean }) {
  return (
    <span
      className={`w-9 h-9 rounded-full flex items-center justify-center font-bold text-sm shrink-0 ${
        apagado ? 'bg-slate-800 text-slate-300' : 'text-white bg-gradient-to-br from-[#D41515] to-[#991B1B]'
      }`}
      aria-hidden="true"
    >
      {(nombre.trim()[0] || '?').toUpperCase()}
    </span>
  )
}

/** Botones segmentados (7 d · 30 d · 90 d, Por familia · Por producto) */
export function Segmentado<T extends string | number>({
  opciones,
  valor,
  onChange,
  etiqueta,
}: {
  opciones: { valor: T; texto: string }[]
  valor: T
  onChange: (v: T) => void
  etiqueta: string
}) {
  return (
    <div role="group" aria-label={etiqueta} className="flex flex-wrap gap-1 bg-slate-950 border border-slate-800 rounded-xl p-1">
      {opciones.map((o) => (
        <button
          key={String(o.valor)}
          type="button"
          aria-pressed={o.valor === valor}
          onClick={() => onChange(o.valor)}
          className={`h-9 px-3 rounded-[9px] text-[13px] transition cursor-pointer ${
            o.valor === valor ? 'bg-slate-800 text-white font-bold' : 'text-slate-300 hover:text-white'
          }`}
        >
          {o.texto}
        </button>
      ))}
    </div>
  )
}

export function Buscador({ valor, onChange, placeholder }: { valor: string; onChange: (v: string) => void; placeholder: string }) {
  return (
    <label className="flex-[1_1_240px] flex items-center gap-2 bg-slate-950 border border-slate-700 rounded-xl px-3 h-11 text-slate-400">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
        <circle cx="11" cy="11" r="7" />
        <path d="M20 20l-3.5-3.5" />
      </svg>
      <input
        type="text"
        value={valor}
        onChange={(e) => onChange(e.target.value)}
        placeholder={placeholder}
        aria-label={placeholder}
        className="flex-1 min-w-0 bg-transparent border-none text-white text-sm outline-none placeholder:text-slate-500"
      />
    </label>
  )
}

export function Selector({
  etiqueta,
  valor,
  onChange,
  opciones,
  todos,
}: {
  etiqueta: string
  valor: string
  onChange: (v: string) => void
  opciones: { valor: string; texto: string }[]
  todos: string
}) {
  return (
    <label className="flex items-center gap-2 text-[13px] text-slate-400">
      {etiqueta}
      <select
        value={valor}
        onChange={(e) => onChange(e.target.value)}
        className="h-11 max-w-[260px] bg-slate-950 text-white border border-slate-700 rounded-xl px-3 text-sm"
      >
        <option value="">{todos}</option>
        {opciones.map((o) => (
          <option key={o.valor} value={o.valor}>
            {o.texto}
          </option>
        ))}
      </select>
    </label>
  )
}

export function Cargando({ texto = 'Cargando…' }: { texto?: string }) {
  return <div className="text-slate-400 text-sm py-10 text-center animate-pulse">{texto}</div>
}

export function SinDatosReintento({
  texto = 'No se pudieron cargar los datos.',
  onReintentar,
}: {
  texto?: string
  onReintentar: () => void
}) {
  return (
    <div className="bg-slate-900 border border-slate-800 rounded-[20px] px-6 py-10 text-center flex flex-col items-center gap-3">
      <p className="text-slate-400 text-sm m-0">{texto}</p>
      <button
        type="button"
        onClick={onReintentar}
        className="h-10 px-4 rounded-xl bg-slate-800 hover:bg-slate-700 border border-slate-700 text-sm font-semibold text-white cursor-pointer"
      >
        Reintentar
      </button>
    </div>
  )
}

export function ErrorAviso({ mensaje }: { mensaje: string }) {
  return (
    <div className="bg-rose-500/10 border border-rose-500/20 text-rose-200 px-5 py-4 rounded-xl text-sm font-semibold">{mensaje}</div>
  )
}

/** Clases comunes de las tablas */
export const th = 'px-3 py-2.5 text-xs font-bold text-slate-400 uppercase tracking-[0.05em] border-b border-slate-800'
export const td = 'px-3 py-3 align-middle border-b border-slate-800'
