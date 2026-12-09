'use client'

import { useState } from 'react'
import type { ValoresAtributos } from '@/lib/entities/atributos'
import type { Product } from '@/lib/products'
import { acortarValorAtributo, resumenAtributos } from './helpers'

interface AtributosLineaResumenProps {
  product?: Pick<Product, 'atributos'> | null
  valores?: ValoresAtributos
  className?: string
}

const CHIP_BASE = 'max-w-full rounded-md border border-slate-700/60 bg-slate-800/50 px-1.5 py-0.5 text-[11px] text-slate-300'

// Muestra los atributos elegidos en una línea como "Etiqueta: valor".
// Los valores largos o con descripción/marketing (ej. "Flexible · curvas...") se muestran cortos y se expanden al hacer clic.
// Usa elementos en línea para poder ir dentro de un <span> (ej. la tabla de pedidos).
export const AtributosLineaResumen = ({ product, valores, className = '' }: AtributosLineaResumenProps) => {
  const [expandidos, setExpandidos] = useState<Record<string, boolean>>({})
  const items = resumenAtributos(product, valores)
  if (items.length === 0) return null

  return (
    <span role="list" className={`flex flex-wrap gap-1 ${className}`}>
      {items.map(({ clave, etiqueta, valor }) => {
        const { corto, acortado } = acortarValorAtributo(valor)

        if (!acortado) {
          return (
            <span
              role="listitem"
              key={clave}
              className={`${CHIP_BASE} truncate`}
              title={`${etiqueta}: ${valor}`}
            >
              <span className="text-slate-500">{etiqueta}:</span> {valor}
            </span>
          )
        }

        const estaExpandido = !!expandidos[clave]
        return (
          <span role="listitem" key={clave} className="inline-flex max-w-full">
            <button
              type="button"
              aria-expanded={estaExpandido}
              onClick={(e) => {
                e.preventDefault()
                e.stopPropagation()
                setExpandidos((prev) => ({ ...prev, [clave]: !prev[clave] }))
              }}
              className={`${CHIP_BASE} cursor-pointer text-left transition hover:border-slate-500/80 hover:bg-slate-800 ${
                estaExpandido ? 'whitespace-normal break-words border-slate-600/80 bg-slate-800/80' : 'truncate'
              }`}
              title={estaExpandido ? 'Clic para contraer' : `${etiqueta}: ${valor} (clic para ver completo)`}
            >
              <span className="text-slate-500">{etiqueta}:</span>{' '}
              {estaExpandido ? (
                valor
              ) : (
                <>
                  {corto}
                  <span className="ml-0.5 text-slate-500" aria-hidden="true">…</span>
                </>
              )}
            </button>
          </span>
        )
      })}
    </span>
  )
}
