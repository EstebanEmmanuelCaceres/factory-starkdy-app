'use client'

import { useEffect, useMemo, useRef, useState } from 'react'
import { Copy, Search, X } from 'lucide-react'
import { fetchProducts, productMatchesQuery, type Product } from '@/lib/products'
import { cloneEtapasForProduct, fetchEtapas, type Etapa } from '@/lib/entities/etapas'

interface CopyProductStagesControlProps {
  currentProductId: number
  disabled?: boolean
  onCopyStages: (sourceProduct: Product, clonedStages: Etapa[]) => void
  onError: (message: string) => void
}

export default function CopyProductStagesControl({
  currentProductId,
  disabled = false,
  onCopyStages,
  onError
}: CopyProductStagesControlProps) {
  const [sourceProducts, setSourceProducts] = useState<Product[]>([])
  const [loadingSources, setLoadingSources] = useState(false)
  const [searchQuery, setSearchQuery] = useState('')
  const [selectedSource, setSelectedSource] = useState<Product | null>(null)
  const [isDropdownOpen, setIsDropdownOpen] = useState(false)
  const [copying, setCopying] = useState(false)
  const containerRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    let active = true
    const loadSources = async () => {
      setLoadingSources(true)
      try {
        const allProducts = await fetchProducts({ incluir_archivados: true })
        if (!active) return
        const candidates = allProducts
          .filter((p) => p.id !== currentProductId)
          .sort((a, b) => {
            const aCustom = a.tiene_etapas_personalizadas ? 1 : 0
            const bCustom = b.tiene_etapas_personalizadas ? 1 : 0
            if (aCustom !== bCustom) return bCustom - aCustom

            const aCount = a.etapas_count ?? 0
            const bCount = b.etapas_count ?? 0
            if ((aCount > 0) !== (bCount > 0)) return bCount - aCount

            const aArchived = a.deleted_at ? 1 : 0
            const bArchived = b.deleted_at ? 1 : 0
            if (aArchived !== bArchived) return aArchived - bArchived

            return (a.nombre || '').localeCompare(b.nombre || '', 'es', { sensitivity: 'base' })
          })
        setSourceProducts(candidates)
      } catch (err) {
        console.error('Error al cargar productos origen para copiar etapas:', err)
      } finally {
        if (active) setLoadingSources(false)
      }
    }

    setSelectedSource(null)
    setSearchQuery('')
    setIsDropdownOpen(false)
    loadSources()

    return () => {
      active = false
    }
  }, [currentProductId])

  useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) {
        setIsDropdownOpen(false)
      }
    }
    document.addEventListener('mousedown', handleClickOutside)
    return () => {
      document.removeEventListener('mousedown', handleClickOutside)
    }
  }, [])

  const filteredSources = useMemo(() => {
    const q = searchQuery.trim()
    if (!q) return sourceProducts
    return sourceProducts.filter((p) => productMatchesQuery(p, q))
  }, [sourceProducts, searchQuery])

  const handleSelectProduct = (product: Product) => {
    setSelectedSource(product)
    setSearchQuery(product.nombre)
    setIsDropdownOpen(false)
  }

  const handleClearSelection = () => {
    setSelectedSource(null)
    setSearchQuery('')
    setIsDropdownOpen(true)
  }

  const handleCopyClick = async () => {
    if (!selectedSource || copying || disabled) return
    setCopying(true)
    onError('')
    try {
      const sourceStages = await fetchEtapas({ producto_id: selectedSource.id })
      if (!sourceStages || sourceStages.length === 0) {
        onError(`El producto "${selectedSource.nombre}" no tiene etapas configuradas para copiar.`)
        return
      }
      const cloned = cloneEtapasForProduct(sourceStages, currentProductId)
      onCopyStages(selectedSource, cloned)
    } catch (err: unknown) {
      onError(err instanceof Error ? err.message : 'Error al copiar las etapas del producto seleccionado')
    } finally {
      setCopying(false)
    }
  }

  return (
    <div
      ref={containerRef}
      className="bg-slate-950/60 border border-slate-800 rounded-xl p-3 mb-4 flex flex-col sm:flex-row sm:items-center gap-2.5"
    >
      <div className="flex items-center gap-2 text-xs font-semibold text-slate-300 shrink-0">
        <Copy className="w-3.5 h-3.5 text-blue-400" />
        <span>Copiar etapas de otro producto</span>
      </div>

      <div className="relative flex-1 min-w-0">
        <Search className="w-3.5 h-3.5 text-slate-500 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
        <input
          type="text"
          value={searchQuery}
          disabled={disabled || copying}
          placeholder={
            loadingSources
              ? 'Cargando catálogo de productos...'
              : 'Buscar producto origen (activos y archivados)...'
          }
          onFocus={() => setIsDropdownOpen(true)}
          onChange={(e) => {
            setSearchQuery(e.target.value)
            if (selectedSource && e.target.value !== selectedSource.nombre) {
              setSelectedSource(null)
            }
            setIsDropdownOpen(true)
          }}
          className="w-full bg-slate-900 border border-slate-700/80 focus:border-blue-500 rounded-lg pl-8 pr-8 py-1.5 text-xs text-white placeholder-slate-500 focus:outline-none transition disabled:opacity-50"
        />
        {(searchQuery || selectedSource) && !copying && (
          <button
            type="button"
            onClick={handleClearSelection}
            className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-500 hover:text-slate-200 transition"
            title="Limpiar selección"
          >
            <X className="w-3.5 h-3.5" />
          </button>
        )}

        {isDropdownOpen && (
          <div className="absolute z-30 left-0 right-0 mt-1 bg-slate-950 border border-slate-700 rounded-lg shadow-2xl max-h-60 overflow-y-auto divide-y divide-slate-900">
            {loadingSources ? (
              <div className="px-3.5 py-3 text-xs text-slate-400">Cargando productos...</div>
            ) : filteredSources.length === 0 ? (
              <div className="px-3.5 py-3 text-xs text-slate-500 italic">
                No se encontraron productos que coincidan con la búsqueda.
              </div>
            ) : (
              filteredSources.map((prod) => {
                const isSelected = selectedSource?.id === prod.id
                const isArchived = Boolean(prod.deleted_at)
                const hasCustom = prod.tiene_etapas_personalizadas === true
                const stageCount = prod.etapas_count

                return (
                  <button
                    key={prod.id}
                    type="button"
                    onClick={() => handleSelectProduct(prod)}
                    className={`w-full text-left px-3 py-2 text-xs transition flex items-center justify-between gap-2 ${
                      isSelected
                        ? 'bg-blue-600/20 text-white'
                        : 'text-slate-300 hover:bg-slate-800/80 hover:text-white'
                    }`}
                  >
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-1.5 flex-wrap">
                        <span className="font-semibold truncate">{prod.nombre}</span>
                        {prod.sku && (
                          <span className="text-[10px] font-mono text-slate-500">
                            {prod.sku}
                          </span>
                        )}
                      </div>
                    </div>

                    <div className="flex items-center gap-1.5 shrink-0 flex-wrap justify-end">
                      {stageCount !== undefined && (
                        <span className="px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-[10px] font-mono text-slate-300">
                          {stageCount} {stageCount === 1 ? 'etapa' : 'etapas'}
                        </span>
                      )}
                      {hasCustom ? (
                        <span className="px-1.5 py-0.5 rounded-full bg-emerald-500/15 border border-emerald-500/30 text-emerald-300 text-[10px] font-semibold">
                          Personalizadas
                        </span>
                      ) : prod.tiene_etapas_personalizadas === false ? (
                        <span className="px-1.5 py-0.5 rounded-full bg-rose-500/15 border border-rose-500/30 text-rose-300 text-[10px] font-medium">
                          {stageCount === 0 ? 'Sin etapas' : 'Solo etapas default'}
                        </span>
                      ) : null}
                      {isArchived && (
                        <span className="px-1.5 py-0.5 rounded-full bg-amber-500/15 border border-amber-500/35 text-amber-300 text-[10px] font-semibold">
                          Archivado
                        </span>
                      )}
                    </div>
                  </button>
                )
              })
            )}
          </div>
        )}
      </div>

      <button
        type="button"
        onClick={handleCopyClick}
        disabled={!selectedSource || copying || disabled}
        className="shrink-0 bg-blue-600 hover:bg-blue-500 disabled:bg-slate-800 disabled:text-slate-500 text-white text-xs font-semibold px-3.5 py-1.5 rounded-lg transition flex items-center justify-center gap-1.5"
      >
        <Copy className="w-3.5 h-3.5" />
        <span>{copying ? 'Copiando...' : 'Copiar'}</span>
      </button>
    </div>
  )
}
