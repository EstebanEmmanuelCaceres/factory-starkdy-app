'use client'

import { CANAL_MARKETING_LABELS, type CanalMarketing, type Pedido } from '@/lib/pedidos'

interface PedidoOrigenBadgeProps {
  pedido: Pick<Pedido, 'origen' | 'canal_marketing' | 'meta_campania' | 'meta_campania_id' | 'atribucion_tipo'>
  className?: string
  showSinDato?: boolean
}

const CANAL_STYLES: Record<CanalMarketing, string> = {
  ctwa: 'bg-indigo-500/15 text-indigo-300 border-indigo-500/30',
  organico: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
  tiendanube_web: 'bg-sky-500/15 text-sky-300 border-sky-500/30',
  local: 'bg-amber-500/15 text-amber-300 border-amber-500/30',
  recomendacion: 'bg-pink-500/15 text-pink-300 border-pink-500/30',
  otro: 'bg-slate-500/15 text-slate-300 border-slate-500/30',
}

export default function PedidoOrigenBadge({
  pedido,
  className = '',
  showSinDato = false,
}: PedidoOrigenBadgeProps) {
  const isTiendanube = pedido.origen === 'tiendanube'
  const canal = pedido.canal_marketing ?? null
  const campaniaNombre = pedido.meta_campania?.nombre ?? null

  // Evitar duplicar "Tiendanube" + "Tiendanube Web" cuando ambos indican Tiendanube
  const mostrarCanal = Boolean(canal) && !(isTiendanube && canal === 'tiendanube_web')
  const mostrarSinDato = showSinDato && !canal && !isTiendanube

  if (!isTiendanube && !mostrarCanal && !campaniaNombre && !mostrarSinDato) {
    return null
  }

  return (
    <div className={`flex flex-wrap items-center gap-1 ${className}`}>
      {isTiendanube && (
        <span
          className="inline-flex items-center gap-1 rounded-md border border-sky-500/40 bg-sky-500/15 px-1.5 py-0.5 text-[10px] font-bold text-sky-300"
          title="Pedido importado desde Tiendanube"
        >
          <span aria-hidden="true">☁️</span>
          <span>Tiendanube</span>
        </span>
      )}

      {mostrarCanal && canal && (
        <span
          className={`inline-flex items-center gap-1 rounded-md border px-1.5 py-0.5 text-[10px] font-semibold ${CANAL_STYLES[canal]}`}
          title={
            campaniaNombre
              ? `${CANAL_MARKETING_LABELS[canal]} — Campaña: ${campaniaNombre}`
              : CANAL_MARKETING_LABELS[canal]
          }
        >
          <span className="truncate max-w-[140px]">
            {canal === 'ctwa' ? 'Meta Ads' : CANAL_MARKETING_LABELS[canal]}
          </span>
        </span>
      )}

      {campaniaNombre && (
        <span
          className="inline-flex items-center rounded-md border border-violet-500/30 bg-violet-500/10 px-1.5 py-0.5 text-[10px] font-medium text-violet-300 max-w-[160px]"
          title={`Campaña: ${campaniaNombre}`}
        >
          <span className="truncate">{campaniaNombre}</span>
        </span>
      )}

      {mostrarSinDato && (
        <span className="inline-flex items-center rounded-md border border-slate-700/80 bg-slate-800/60 px-1.5 py-0.5 text-[10px] font-medium text-slate-400">
          {CANAL_MARKETING_LABELS.sin_dato}
        </span>
      )}
    </div>
  )
}
