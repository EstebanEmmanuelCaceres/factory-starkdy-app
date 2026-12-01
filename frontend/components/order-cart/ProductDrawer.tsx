'use client'

import { useState, useEffect, useRef, useCallback } from 'react'
import { useForm } from 'react-hook-form'
import type { Product } from '@/lib/products'
import { AtributosLineaFields, type AtributoChangeMeta } from '@/components/PedidoAtributos/AtributosLineaFields'
import {
    atributosDelPedido,
    atributosPersonalizadosVacios,
    buscarVariante,
    normalizarValores,
    precioDeVariante,
    tieneValorPersonalizado,
    valoresPorDefecto,
} from '@/components/PedidoAtributos/helpers'
import { OrderLine, getDefaultLine } from './Types'

interface ProductDrawerProps {
    product: Product
    initialLine?: OrderLine | null
    onAdd: (line: OrderLine) => void
    onClose: () => void
}

const label = 'text-[11px] font-bold uppercase tracking-[.08em] text-[#a8b3c8]'

export const ProductDrawer = ({ product, initialLine, onAdd, onClose }: ProductDrawerProps) => {
    const [isVisible, setIsVisible] = useState(false)
    const [showCustomValidation, setShowCustomValidation] = useState(false)
    const isClosingRef = useRef(false)
    const isEditing = Boolean(initialLine)

    const defaultAttrs = valoresPorDefecto(product)
    const tieneAtributoCantidad = (product.atributos ?? []).some((a) => a.tipo === 'opciones' && a.clave === 'cantidad')
    const tieneVariantes = (product.variantes?.length ?? 0) > 0
    const defaultVariante = buscarVariante(product, defaultAttrs)
    const defaultPrecioVariante = precioDeVariante(defaultVariante)
    const defaultQty = tieneAtributoCantidad ? 1 : 10
    const defaultUnitPrice = tieneVariantes
        ? (defaultPrecioVariante != null && defaultPrecioVariante > 0 ? defaultPrecioVariante : null)
        : (product.precio != null && product.precio > 0 ? product.precio : null)

    const initialTotalPrice = initialLine
        ? (initialLine.totalPrice ?? (initialLine.unitPriceOverride != null ? initialLine.unitPriceOverride * initialLine.quantity : null))
        : (defaultUnitPrice != null ? defaultUnitPrice * defaultQty : null)
    const initialCatalogPrice = (() => {
        if (!initialLine) return defaultUnitPrice
        if (!tieneVariantes) return product.precio != null && product.precio > 0 ? product.precio : null
        const p = precioDeVariante(buscarVariante(product, initialLine.attributes))
        return p != null && p > 0 ? p : null
    })()
    const manualPriceRef = useRef(
        Boolean(
            initialLine &&
            initialTotalPrice != null &&
            (initialCatalogPrice == null || Math.abs(initialTotalPrice - initialCatalogPrice * initialLine.quantity) > 0.01)
        )
    )

    // Borrador local de la línea: recién se suma o actualiza al confirmar
    const { register, handleSubmit, setValue, watch } = useForm<OrderLine>({
        defaultValues: initialLine
            ? {
                ...initialLine,
                totalPrice: initialTotalPrice
            }
            : {
                ...getDefaultLine(product.id, defaultUnitPrice, defaultQty),
                totalPrice: initialTotalPrice,
                attributes: defaultAttrs
            },
    })
    const quantity = watch('quantity')
    const attributes = watch('attributes')
    const totalPrice = watch('totalPrice')
    const tieneAtributos = atributosDelPedido(product).length > 0
    const varianteActual = buscarVariante(product, attributes)
    const precioVarianteActual = precioDeVariante(varianteActual)
    const catalogUnitPrice = tieneVariantes
        ? (precioVarianteActual != null && precioVarianteActual > 0 ? precioVarianteActual : null)
        : (product.precio != null && product.precio > 0 ? product.precio : null)
    const combinacionSinPrecio = tieneVariantes && (varianteActual == null || precioVarianteActual == null || precioVarianteActual <= 0)
    const personalizadosVacios = atributosPersonalizadosVacios(product, attributes)
    const usaValorPersonalizado = tieneValorPersonalizado(product, attributes)
    const mostrarHintPersonalizado = tieneVariantes && varianteActual == null && usaValorPersonalizado
    const headerImgUrl = product.imagen_principal?.url || product.imagenes?.[0]?.url

    const setQuantity = (n: number) => {
        const nextQty = Number.isFinite(n) ? Math.max(1, Math.floor(n)) : 1
        setValue('quantity', nextQty, { shouldDirty: true })
        if (!manualPriceRef.current && catalogUnitPrice != null) {
            setValue('totalPrice', catalogUnitPrice * nextQty, { shouldDirty: true })
        }
    }

    const handleAttributesChange = (valores: Record<string, string>, meta?: AtributoChangeMeta) => {
        setValue('attributes', valores, { shouldDirty: true })
        if (showCustomValidation && atributosPersonalizadosVacios(product, valores).length === 0) {
            setShowCustomValidation(false)
        }
        if (meta?.source === 'text') return
        if (tieneVariantes) {
            const prevVariante = buscarVariante(product, attributes)
            const siguienteVariante = buscarVariante(product, valores)
            const p = precioDeVariante(siguienteVariante)
            const qty = Number.isFinite(quantity) && quantity >= 1 ? quantity : 1

            if (meta?.source === 'custom') {
                if (prevVariante != null && siguienteVariante == null && !manualPriceRef.current) {
                    setValue('totalPrice', null, { shouldDirty: true })
                }
                return
            }

            if (siguienteVariante == null && tieneValorPersonalizado(product, valores) && manualPriceRef.current) {
                return
            }
            manualPriceRef.current = false
            setValue('totalPrice', p != null && p > 0 ? p * qty : null, { shouldDirty: true })
        }
    }

    // Animación de entrada fluida al montar
    useEffect(() => {
        const timer = setTimeout(() => {
            setIsVisible(true)
        }, 15)
        return () => clearTimeout(timer)
    }, [])

    // Cierre suave con transición de salida
    const handleClose = useCallback(() => {
        if (isClosingRef.current) return
        isClosingRef.current = true
        setIsVisible(false)
        setTimeout(() => {
            onClose()
        }, 300)
    }, [onClose])

    // Cerrar con Escape (en fase capture para evitar cerrar el modal padre)
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.preventDefault()
                e.stopPropagation()
                handleClose()
            }
        }
        document.addEventListener('keydown', onKey, true)
        return () => document.removeEventListener('keydown', onKey, true)
    }, [handleClose])

    // Asegurar que el modal no quede con scroll previo al abrir el drawer para mostrar el encabezado completo
    useEffect(() => {
        const modalEl = document.querySelector('.modal')
        if (modalEl && modalEl.scrollTop > 0) {
            modalEl.scrollTop = 0
        }
        const containerEl = modalEl?.parentElement
        if (containerEl && containerEl.scrollTop > 0) {
            containerEl.scrollTop = 0
        }
    }, [])

    const submitLine = handleSubmit((line) => {
        if (atributosPersonalizadosVacios(product, line.attributes).length > 0) {
            setShowCustomValidation(true)
            return
        }
        const qty = Number.isFinite(line.quantity) && line.quantity >= 1 ? line.quantity : 1
        const lineTotal = line.totalPrice != null && !Number.isNaN(line.totalPrice) ? line.totalPrice : null
        const unitPrice = lineTotal != null && qty > 0 ? lineTotal / qty : null
        onAdd({
            ...line,
            quantity: qty,
            totalPrice: lineTotal,
            unitPriceOverride: unitPrice,
            attributes: normalizarValores(product, line.attributes)
        })
        handleClose()
    })

    return (
        <>
            {/* Fondo oscuro con fade in / fade out */}
            <div
                aria-hidden="true"
                onClick={handleClose}
                onWheel={(e) => e.preventDefault()}
                className={`absolute inset-0 z-40 bg-[rgba(2,5,12,0.65)] backdrop-blur-[2px] transition-opacity duration-300 ease-out cursor-pointer overscroll-contain ${isVisible ? 'opacity-100' : 'opacity-0 pointer-events-none'
                    }`}
            />

            {/* Panel lateral desplegable desde la derecha hacia la izquierda */}
            <aside
                data-product-drawer="true"
                role="dialog"
                aria-modal="true"
                aria-labelledby="dr-title"
                className={`absolute inset-y-0 right-0 z-50 flex w-full flex-col overflow-hidden border-l border-[#2a3a59] bg-[#0d1627] shadow-[-24px_0_80px_rgba(0,0,0,0.65)] sm:w-[min(500px,100%)] transition-transform duration-300 ease-out will-change-transform overscroll-contain ${isVisible ? 'translate-x-0' : 'translate-x-full'
                    }`}
            >
                {/* Encabezado */}
                <header className="grid grid-cols-[72px_minmax(0,1fr)_auto] items-center gap-3.5 border-b border-[#1b263d] py-4 pl-4 pr-3 sm:grid-cols-[96px_minmax(0,1fr)_auto]">
                    <span className="block aspect-[4/3] overflow-hidden rounded-[10px] bg-[#152139]">
                        {/* eslint-disable-next-line @next/next/no-img-element */}
                        {headerImgUrl && <img src={headerImgUrl} alt="" className="size-full object-cover" />}
                    </span>
                    <div className="min-w-0">
                        <div className="flex items-center gap-2">
                            <h3 id="dr-title" className="mt-0.5 text-lg font-bold leading-tight text-[#e7ecf5] truncate">{product.nombre}</h3>
                            {isEditing && (
                                <span className="shrink-0 text-[10px] font-bold uppercase tracking-wider bg-blue-500/20 text-blue-300 border border-blue-500/30 px-2 py-0.5 rounded-md">
                                    Editando
                                </span>
                            )}
                        </div>
                        {product.descripcion && <span className="text-[13px] text-[#a8b3c8] line-clamp-2">{product.descripcion}</span>}
                    </div>
                    <button
                        type="button"
                        aria-label="Cerrar panel de producto"
                        onClick={handleClose}
                        className="grid size-10 place-items-center rounded-[10px] text-[#a8b3c8] transition-colors hover:bg-[#152139] hover:text-white cursor-pointer"
                    >
                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                </header>

                {/* Cuerpo con scroll */}
                <div className="min-h-0 flex-1 overflow-y-auto px-4 sm:px-[18px]">
                    {/* Cantidad */}
                    <section className="border-b border-[#1b263d] py-4">
                        <div className="mb-2.5 flex items-baseline justify-between">
                            <span className={label}>Cantidad</span>
                            <span className="text-[13px] text-[#a8b3c8]">{quantity ?? '0'} unidades</span>
                        </div>
                        <div className="flex flex-wrap items-center gap-2.5">
                            <div className="inline-flex items-center overflow-hidden rounded-[10px] border border-[#2a3a59] bg-[#08101d]">
                                <button type="button" onClick={() => setQuantity((Number(quantity) || 1) - 1)} className="grid size-[42px] place-items-center text-[#a8b3c8] hover:bg-[#152139]">−</button>
                                <input
                                    type="number"
                                    min={1}
                                    className="h-[42px] w-16 bg-transparent text-center text-base font-bold text-[#e7ecf5] outline-none [appearance:textfield]"
                                    {...register('quantity', {
                                        valueAsNumber: true,
                                        min: 1,
                                        required: true,
                                        onChange: (e) => {
                                            const parsed = Number(e.target.value)
                                            if (!manualPriceRef.current && catalogUnitPrice != null && Number.isFinite(parsed) && parsed >= 1) {
                                                setValue('totalPrice', catalogUnitPrice * Math.floor(parsed), { shouldDirty: true })
                                            }
                                        },
                                    })}
                                />
                                <button type="button" onClick={() => setQuantity((Number(quantity) || 0) + 1)} className="grid size-[42px] place-items-center text-[#a8b3c8] hover:bg-[#152139]">+</button>
                            </div>
                            {[10, 25, 50, 100].map((n) => (
                                <button key={n} type="button" onClick={() => setQuantity(n)} className="h-11 min-w-12 rounded-[10px] border border-[#2a3a59] text-[13px] font-semibold text-[#a8b3c8] hover:text-[#e7ecf5]">
                                    {n}
                                </button>
                            ))}
                        </div>
                    </section>

                    {/* Atributos del producto (texto, opciones) */}
                    {tieneAtributos && (
                        <section className="border-b border-[#1b263d] py-4">
                            <span className={`${label} mb-3 block`}>Personalización</span>
                            <AtributosLineaFields
                                product={product}
                                value={attributes}
                                onChange={handleAttributesChange}
                                showValidationErrors={showCustomValidation}
                            />
                            {showCustomValidation && personalizadosVacios.length > 0 ? (
                                <p className="mt-2.5 rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 py-2 text-xs text-rose-200" role="alert">
                                    Completá el valor personalizado de {personalizadosVacios.map((a) => a.etiqueta).join(', ')} o elegí una opción estándar para continuar.
                                </p>
                            ) : mostrarHintPersonalizado ? (
                                <p className="mt-2.5 rounded-lg border border-blue-500/30 bg-blue-500/10 px-3 py-2 text-xs text-slate-200">
                                    Valor personalizado — ingresá el precio acordado manualmente abajo.
                                </p>
                            ) : combinacionSinPrecio ? (
                                <p className="mt-2.5 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-200">
                                    Esta combinación figura sin precio en catálogo ($0). Podés cargar el valor acordado manualmente abajo.
                                </p>
                            ) : null}
                        </section>
                    )}
                    {/* Notas / Observaciones opcionales del producto */}
                    <section className="py-4">
                        <div className="mb-2 flex items-baseline justify-between">
                            <span className={label}>Notas del producto</span>
                            <span className="text-xs text-[#8390ab]">Opcional</span>
                        </div>
                        <textarea
                            rows={2}
                            placeholder="Aclaraciones específicas para este producto..."
                            className="w-full rounded-[10px] border border-[#2a3a59] bg-[#08101d] px-3.5 py-2 text-xs text-[#e7ecf5] outline-none focus:border-[#2563eb] resize-y placeholder:text-slate-600"
                            {...register('notes')}
                        />
                    </section>
                </div>

                {/* Pie */}
                <footer className="flex flex-col gap-2.5 border-t border-[#1b263d] bg-[#0b1322] px-4 pb-4 pt-3.5 sm:px-[18px]">
                    <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-col">
                            <span className={label}>Valor total del producto</span>
                            <span className="text-[12px] text-[#8390ab]">Para las {quantity || 1} unidades</span>
                        </div>
                        <div className="flex flex-col items-end gap-1">
                            <div className="relative flex w-44 items-center">
                                <span className="pointer-events-none absolute left-3.5 font-semibold text-[#8390ab]">$</span>
                                <input
                                    type="number"
                                    min={0}
                                    step="0.01"
                                    placeholder="0.00"
                                    {...register('totalPrice', {
                                        setValueAs: (v) => (v === '' || v == null ? null : Number(v)),
                                        onChange: () => {
                                            manualPriceRef.current = true
                                        },
                                    })}
                                    className="h-11 w-full rounded-[10px] border border-[#2a3a59] bg-[#08101d] pl-[30px] pr-3.5 text-base font-bold text-[#e7ecf5] outline-none focus:border-[#2563eb] [appearance:textfield]"
                                />
                            </div>
                            {totalPrice != null && quantity > 0 ? (
                                <span className="text-[11px] text-[#8390ab] tabular-nums">
                                    ≈ ${(totalPrice / quantity).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} c/u
                                </span>
                            ) : null}
                        </div>
                    </div>
                    <div className="flex gap-2.5">
                        <button type="button" onClick={handleClose} className="h-11 rounded-[10px] border border-[#2a3a59] px-[18px] text-sm font-semibold text-[#a8b3c8] hover:bg-[#152139] hover:text-white cursor-pointer transition-colors">
                            Cancelar
                        </button>
                        <button type="button" onClick={submitLine} className="h-11 flex-1 rounded-[10px] bg-[#2563eb] px-[18px] text-sm font-semibold text-white hover:brightness-110 cursor-pointer transition-all">
                            {isEditing ? 'Guardar cambios' : 'Agregar al pedido'}
                        </button>
                    </div>
                </footer>
            </aside>
        </>
    )
}