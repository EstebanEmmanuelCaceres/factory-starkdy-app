'use client'

import { useEffect, useId, useRef, useState } from 'react'
import type { AtributoOpciones, ValoresAtributos } from '@/lib/entities/atributos'
import type { Product } from '@/lib/products'
import { atributosDelPedido } from './helpers'

export interface AtributoChangeMeta {
  source: 'option' | 'custom' | 'text'
  clave: string
}

interface AtributosLineaFieldsProps {
  product: Pick<Product, 'id' | 'atributos'>
  value: ValoresAtributos
  onChange: (value: ValoresAtributos, meta?: AtributoChangeMeta) => void
  // Compacto: para listas de líneas (edición del pedido); normal: para el panel del producto
  compact?: boolean
  // Resalta campos personalizados vacíos tras un intento de guardar
  showValidationErrors?: boolean
}

const money = new Intl.NumberFormat('es-AR', { style: 'currency', currency: 'ARS', maximumFractionDigits: 0 })

const esCustomInicial = (atributo: AtributoOpciones, valor?: string): boolean => {
  if (!atributo.permite_personalizado) return false
  const limpio = (valor ?? '').trim()
  return limpio !== '' && !atributo.opciones.some((o) => o.valor === limpio)
}

/**
 * Campos para cargar los atributos de una línea del pedido según lo que define el producto:
 * texto → input libre; opciones → botones de elección única (y "Otra..." si permite_personalizado).
 */
export const AtributosLineaFields = ({
  product,
  value,
  onChange,
  compact = false,
  showValidationErrors = false,
}: AtributosLineaFieldsProps) => {
  const instanceId = useId()
  const atributos = atributosDelPedido(product)
  const [customModes, setCustomModes] = useState<Record<string, boolean>>(() => {
    const initial: Record<string, boolean> = {}
    for (const atributo of atributos) {
      if (atributo.tipo === 'opciones' && esCustomInicial(atributo, value[atributo.clave])) {
        initial[atributo.clave] = true
      }
    }
    return initial
  })
  const [justActivatedKey, setJustActivatedKey] = useState<string | null>(null)
  const customInputRefs = useRef<Record<string, HTMLInputElement | null>>({})

  useEffect(() => {
    if (!justActivatedKey) return
    customInputRefs.current[justActivatedKey]?.focus()
    setJustActivatedKey(null)
  }, [justActivatedKey])

  if (atributos.length === 0) return null

  const labelClass = compact
    ? 'block text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1'
    : 'block text-[11px] font-bold uppercase tracking-[.08em] text-[#a8b3c8] mb-2'
  const inputClass = compact
    ? 'w-full rounded-lg border border-slate-800 bg-slate-900 px-2.5 py-1.5 text-xs text-white placeholder-slate-600 outline-none focus:border-blue-500 transition'
    : 'h-11 w-full rounded-[10px] border border-[#2a3a59] bg-[#08101d] px-3.5 text-sm text-[#e7ecf5] placeholder-[#5b6883] outline-none focus:border-[#2563eb] transition'

  return (
    <div className={compact ? 'space-y-2' : 'space-y-4'}>
      {atributos.map((atributo) => {
        const id = `${instanceId}-${product.id}-${atributo.clave}`

        if (atributo.tipo === 'texto') {
          return (
            <div key={atributo.clave}>
              <label htmlFor={id} className={labelClass}>{atributo.etiqueta}</label>
              <input
                id={id}
                type="text"
                value={value[atributo.clave] ?? ''}
                onChange={(e) => onChange({ ...value, [atributo.clave]: e.target.value }, { source: 'text', clave: atributo.clave })}
                placeholder={atributo.placeholder || 'Opcional'}
                className={inputClass}
              />
            </div>
          )
        }

        const valorActual = value[atributo.clave] ?? ''
        const estaEnOpciones = atributo.opciones.some((o) => o.valor === valorActual)
        const enModoPersonalizado = Boolean(
          atributo.permite_personalizado &&
            (customModes[atributo.clave] || (valorActual.trim() !== '' && !estaEnOpciones)),
        )
        const customVacio = enModoPersonalizado && valorActual.trim() === ''

        const seleccionarOpcion = (valorOpcion: string) => {
          setCustomModes((prev) => (prev[atributo.clave] ? { ...prev, [atributo.clave]: false } : prev))
          onChange({ ...value, [atributo.clave]: valorOpcion }, { source: 'option', clave: atributo.clave })
        }

        const activarPersonalizado = () => {
          if (enModoPersonalizado) {
            customInputRefs.current[atributo.clave]?.focus()
            return
          }
          setCustomModes((prev) => ({ ...prev, [atributo.clave]: true }))
          setJustActivatedKey(atributo.clave)
          onChange({ ...value, [atributo.clave]: '' }, { source: 'custom', clave: atributo.clave })
        }

        return (
          <div key={atributo.clave} role="radiogroup" aria-label={atributo.etiqueta}>
            <span className={labelClass}>{atributo.etiqueta}</span>
            <div className="flex flex-wrap gap-1.5">
              {atributo.opciones.map((opcion) => {
                const elegida = !enModoPersonalizado && valorActual === opcion.valor
                return (
                  <button
                    key={opcion.valor}
                    type="button"
                    role="radio"
                    aria-checked={elegida}
                    onClick={() => seleccionarOpcion(opcion.valor)}
                    className={`rounded-lg border font-semibold transition cursor-pointer ${compact ? 'px-2.5 py-1 text-xs' : 'px-3.5 py-2 text-sm'} ${
                      elegida
                        ? 'border-blue-500 bg-blue-500/15 text-white'
                        : 'border-slate-700 bg-slate-900 text-slate-400 hover:border-slate-500 hover:text-slate-200'
                    }`}
                  >
                    {opcion.valor}
                    {opcion.recargo > 0 && <span className="ml-1 text-[11px] font-normal text-slate-500">+{money.format(opcion.recargo)}</span>}
                  </button>
                )
              })}

              {atributo.permite_personalizado && (
                <button
                  type="button"
                  role="radio"
                  aria-checked={enModoPersonalizado}
                  onClick={activarPersonalizado}
                  className={`rounded-lg border font-semibold transition cursor-pointer ${compact ? 'px-2.5 py-1 text-xs' : 'px-3.5 py-2 text-sm'} ${
                    enModoPersonalizado
                      ? 'border-blue-500 bg-blue-500/15 text-white'
                      : 'border-dashed border-slate-600 bg-slate-900/70 text-slate-300 hover:border-slate-400 hover:text-white'
                  }`}
                >
                  Otra...
                </button>
              )}
            </div>

            {enModoPersonalizado && (
              <div className={compact ? 'mt-1.5' : 'mt-2'}>
                <input
                  ref={(el) => {
                    customInputRefs.current[atributo.clave] = el
                  }}
                  id={`${id}-custom`}
                  type="text"
                  value={valorActual}
                  onChange={(e) => {
                    if (!customModes[atributo.clave]) {
                      setCustomModes((prev) => ({ ...prev, [atributo.clave]: true }))
                    }
                    onChange({ ...value, [atributo.clave]: e.target.value }, { source: 'custom', clave: atributo.clave })
                  }}
                  placeholder={atributo.placeholder || 'Escribir valor personalizado...'}
                  maxLength={100}
                  aria-label={`${atributo.etiqueta} personalizado`}
                  aria-invalid={customVacio && showValidationErrors}
                  className={`${inputClass} ${
                    customVacio && showValidationErrors ? '!border-rose-500 focus:!border-rose-400' : ''
                  }`}
                />
                {customVacio && (
                  <p className={`mt-1 text-[11px] ${showValidationErrors ? 'font-semibold text-rose-300' : 'text-amber-300/90'}`}>
                    Ingresá un valor personalizado o elegí una opción estándar.
                  </p>
                )}
              </div>
            )}
          </div>
        )
      })}
    </div>
  )
}
