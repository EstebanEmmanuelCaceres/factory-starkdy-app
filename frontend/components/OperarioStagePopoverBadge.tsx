'use client'

import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { ArrowRight, CheckCircle2, ChevronDown, Package, Play } from 'lucide-react'
import { completeOperarioTask, startOperarioTask } from '@/lib/operario_tasks'
import type { EtapaActualPedido } from '@/lib/pedidos'

interface OperarioStagePopoverBadgeProps {
  etapaActual?: EtapaActualPedido | null
  etapasActivas?: EtapaActualPedido[]
  productosCount?: number
  compact?: boolean
  canOperate?: boolean
  onActionCompleted?: (etapa: EtapaActualPedido, action: 'start' | 'complete') => void | Promise<void>
}

export default function OperarioStagePopoverBadge({
  etapaActual,
  etapasActivas,
  productosCount = 1,
  compact = false,
  canOperate = true,
  onActionCompleted,
}: OperarioStagePopoverBadgeProps) {
  const isMultiProduct = productosCount > 1

  // Para pedidos de 1 producto mantenemos solo etapa_actual; para >1 producto mostramos las etapas activas filtradas por categoría
  const visibleStages: EtapaActualPedido[] = isMultiProduct
    ? etapasActivas && etapasActivas.length > 0
      ? etapasActivas
      : etapaActual
        ? [etapaActual]
        : []
    : etapaActual
      ? [etapaActual]
      : []

  const [openStageId, setOpenStageId] = useState<number | null>(null)
  const [submittingAction, setSubmittingAction] = useState<'start' | 'complete' | null>(null)
  const [errorMsg, setErrorMsg] = useState('')
  const [coords, setCoords] = useState<{ top: number; left: number; placement: 'bottom' | 'top' } | null>(null)
  const triggerRefs = useRef<Record<number, HTMLButtonElement | null>>({})
  const popoverRef = useRef<HTMLDivElement | null>(null)

  const openStage = visibleStages.find((s) => s.id === openStageId) ?? null

  const updatePosition = (stageId: number | null) => {
    if (stageId === null) return
    const el = triggerRefs.current[stageId]
    if (!el) return
    const rect = el.getBoundingClientRect()
    const popoverWidth = Math.min(256, window.innerWidth - 16)
    const popoverHeight = 196
    const spaceBelow = window.innerHeight - rect.bottom
    const placement = spaceBelow < popoverHeight && rect.top > popoverHeight ? 'top' : 'bottom'
    const rawLeft = rect.left
    const maxLeft = Math.max(8, window.innerWidth - popoverWidth - 8)
    const left = Math.min(Math.max(8, rawLeft), maxLeft)
    const top = placement === 'bottom' ? rect.bottom + 8 : rect.top - 8
    setCoords({ top, left, placement })
  }

  useEffect(() => {
    if (openStageId === null) return
    updatePosition(openStageId)

    const handleOutsideClick = (e: MouseEvent) => {
      const target = e.target as Node
      const activeTrigger = triggerRefs.current[openStageId]
      if (activeTrigger?.contains(target) || popoverRef.current?.contains(target)) {
        return
      }
      setOpenStageId(null)
    }
    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setOpenStageId(null)
    }
    const handleScrollOrResize = () => updatePosition(openStageId)

    document.addEventListener('mousedown', handleOutsideClick)
    document.addEventListener('keydown', handleKeyDown)
    window.addEventListener('scroll', handleScrollOrResize, true)
    window.addEventListener('resize', handleScrollOrResize)
    return () => {
      document.removeEventListener('mousedown', handleOutsideClick)
      document.removeEventListener('keydown', handleKeyDown)
      window.removeEventListener('scroll', handleScrollOrResize, true)
      window.removeEventListener('resize', handleScrollOrResize)
    }
  }, [openStageId])

  const handleToggle = (e: React.MouseEvent, stageId: number) => {
    if (!canOperate) return
    e.stopPropagation()
    setErrorMsg('')
    setOpenStageId((prev) => (prev === stageId ? null : stageId))
  }

  const handleStart = async (e: React.MouseEvent, stage: EtapaActualPedido) => {
    e.stopPropagation()
    if (!canOperate || submittingAction) return
    setSubmittingAction('start')
    setErrorMsg('')
    try {
      await startOperarioTask(stage.id)
      setOpenStageId(null)
      await onActionCompleted?.(stage, 'start')
    } catch (err: unknown) {
      const apiMsg =
        (err as { response?: { data?: { message?: string } } })?.response?.data?.message ||
        (err instanceof Error ? err.message : 'No se pudo iniciar la etapa')
      setErrorMsg(apiMsg)
    } finally {
      setSubmittingAction(null)
    }
  }

  const handleComplete = async (e: React.MouseEvent, stage: EtapaActualPedido) => {
    e.stopPropagation()
    if (!canOperate || submittingAction) return
    setSubmittingAction('complete')
    setErrorMsg('')
    try {
      await completeOperarioTask(stage.id)
      setOpenStageId(null)
      await onActionCompleted?.(stage, 'complete')
    } catch (err: unknown) {
      const apiMsg =
        (err as { response?: { data?: { message?: string } } })?.response?.data?.message ||
        (err instanceof Error ? err.message : 'No se pudo completar la etapa')
      setErrorMsg(apiMsg)
    } finally {
      setSubmittingAction(null)
    }
  }

  const isOpenStageInProgress = openStage?.estado === 'en_progreso'
  const canStartOpenStage = openStage ? openStage.puede_operar !== false : false

  return (
    <div
      className="inline-flex max-w-full min-w-0 items-start gap-1.5"
      data-prevent-row-click={canOperate ? 'true' : undefined}
    >
      {/* Ícono estático de "En Progreso" en lugar del badge de texto */}
      <span
        className={`inline-flex items-center justify-center rounded-full border border-amber-500/40 bg-amber-500/15 text-amber-400 shrink-0 ${
          compact ? 'size-6 mt-0.5' : 'size-7 mt-0.5'
        }`}
        title="En Progreso"
        aria-label="En Progreso"
      >
        <ArrowRight className={compact ? 'size-3' : 'size-3.5'} aria-hidden="true" />
      </span>

      {/* Badge(s) con la etapa actual (interactivos solo para operarios y admin) */}
      {visibleStages.length > 0 && (
        <div className="flex min-w-0 max-w-full flex-col items-start gap-1.5">
          {visibleStages.map((stage) => {
            const isStageInProgress = stage.estado === 'en_progreso'
            const isThisOpen = openStageId === stage.id
            const showProductLabel = isMultiProduct && Boolean(stage.producto_nombre)

            const pillSizeClass = showProductLabel
              ? compact
                ? 'gap-2 rounded-xl px-2.5 py-1.5 text-[11px] max-w-[230px]'
                : 'gap-2 rounded-xl px-3 py-1.5 text-xs max-w-[205px]'
              : compact
                ? 'gap-1.5 rounded-full px-2.5 py-0.5 text-[10px]'
                : 'gap-1.5 rounded-full px-3 py-1 text-xs'

            const pillColorClass = isStageInProgress
              ? canOperate
                ? 'border-blue-500/40 bg-blue-500/15 text-blue-300 hover:bg-blue-500/25'
                : 'border-blue-500/40 bg-blue-500/15 text-blue-300'
              : canOperate
                ? 'border-amber-500/35 bg-amber-500/10 text-amber-300 hover:bg-amber-500/20'
                : 'border-amber-500/35 bg-amber-500/10 text-amber-300'

            const pillContent = showProductLabel ? (
              <>
                <div className="min-w-0 flex-1 flex flex-col leading-tight">
                  <span className="inline-flex min-w-0 items-center gap-1.5 font-bold tracking-wide">
                    <span
                      className={`size-1.5 rounded-full shrink-0 ${
                        isStageInProgress ? 'bg-blue-400' : 'bg-amber-400'
                      }`}
                      aria-hidden="true"
                    />
                    <span className="truncate">{stage.nombre}</span>
                  </span>
                  <span className="truncate pl-3 text-[10px] font-medium opacity-80 mt-0.5">
                    {stage.producto_nombre}
                  </span>
                </div>
                {canOperate && (
                  <ChevronDown
                    className={`size-3.5 shrink-0 opacity-80 transition-transform ${isThisOpen ? 'rotate-180' : ''}`}
                    aria-hidden="true"
                  />
                )}
              </>
            ) : (
              <>
                <span
                  className={`size-1.5 rounded-full shrink-0 ${
                    isStageInProgress ? 'bg-blue-400' : 'bg-amber-400'
                  }`}
                  aria-hidden="true"
                />
                <span className="max-w-[140px] truncate font-bold tracking-wide">{stage.nombre}</span>
                {canOperate && (
                  <ChevronDown
                    className={`size-3 shrink-0 transition-transform ${isThisOpen ? 'rotate-180' : ''}`}
                    aria-hidden="true"
                  />
                )}
              </>
            )

            if (!canOperate) {
              return (
                <span
                  key={stage.id}
                  title={
                    showProductLabel
                      ? `Etapa actual: ${stage.nombre} (${stage.producto_nombre})`
                      : `Etapa actual: ${stage.nombre}`
                  }
                  className={`inline-flex max-w-full items-center border text-left ${pillSizeClass} ${pillColorClass}`}
                >
                  {pillContent}
                </span>
              )
            }

            return (
              <button
                key={stage.id}
                ref={(el) => {
                  triggerRefs.current[stage.id] = el
                }}
                type="button"
                onClick={(e) => handleToggle(e, stage.id)}
                data-prevent-row-click="true"
                aria-expanded={isThisOpen}
                aria-haspopup="dialog"
                title={
                  showProductLabel
                    ? `Etapa: ${stage.nombre} (${stage.producto_nombre}). Clic para gestionar etapa`
                    : `Etapa actual: ${stage.nombre}. Clic para gestionar etapa`
                }
                className={`inline-flex max-w-full items-center border text-left transition cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-400 ${pillSizeClass} ${pillColorClass}`}
              >
                {pillContent}
              </button>
            )
          })}
        </div>
      )}

      {/* Popover / tooltip flotante con botones "Iniciar etapa" y "Completar etapa" */}
      {canOperate &&
        openStage &&
        coords &&
        typeof document !== 'undefined' &&
        createPortal(
          <div
            ref={popoverRef}
            role="dialog"
            aria-label={`Acciones para etapa ${openStage.nombre}`}
            data-prevent-row-click="true"
            onClick={(e) => e.stopPropagation()}
            style={{
              position: 'fixed',
              top: coords.top,
              left: coords.left,
              transform: coords.placement === 'top' ? 'translateY(-100%)' : undefined,
            }}
            className="z-[9999] w-64 max-w-[calc(100vw-16px)] rounded-xl border border-slate-700 bg-slate-900 p-3 shadow-2xl shadow-black/60 text-left"
          >
            <div className="mb-2.5 space-y-1">
              <div className="flex items-center justify-between gap-2">
                <span className="text-[10px] font-bold uppercase tracking-wider text-slate-400">
                  Etapa actual
                </span>
                <span
                  className={`rounded px-1.5 py-0.5 text-[10px] font-semibold ${
                    isOpenStageInProgress
                      ? 'bg-blue-500/15 text-blue-300'
                      : 'bg-amber-500/15 text-amber-300'
                  }`}
                >
                  {isOpenStageInProgress ? 'En progreso' : 'Pendiente'}
                </span>
              </div>
              <p className="text-sm font-bold text-white leading-snug">{openStage.nombre}</p>
              {isMultiProduct && openStage.producto_nombre ? (
                <div className="flex items-center gap-1.5 rounded-lg border border-slate-700/80 bg-slate-950/80 px-2 py-1 text-[11px] font-semibold text-slate-200">
                  <Package className="size-3.5 shrink-0 text-slate-400" aria-hidden="true" />
                  <span className="truncate">{openStage.producto_nombre}</span>
                </div>
              ) : openStage.producto_nombre ? (
                <p className="text-[11px] text-slate-400 truncate">{openStage.producto_nombre}</p>
              ) : null}
            </div>

            {errorMsg && (
              <div className="mb-2.5 rounded-lg border border-rose-500/30 bg-rose-500/10 px-2.5 py-1.5 text-[11px] font-medium text-rose-300">
                {errorMsg}
              </div>
            )}

            <div className="flex flex-col gap-1.5">
              {!isOpenStageInProgress && (
                <button
                  type="button"
                  disabled={submittingAction !== null || !canStartOpenStage}
                  onClick={(e) => handleStart(e, openStage)}
                  data-prevent-row-click="true"
                  title={
                    canStartOpenStage
                      ? 'Iniciar esta etapa'
                      : 'Esta etapa no pertenece a tu categoría asignada'
                  }
                  className="w-full inline-flex items-center justify-center gap-1.5 rounded-lg bg-blue-600 hover:bg-blue-500 active:scale-[0.98] disabled:opacity-50 disabled:cursor-not-allowed px-3 py-2 text-xs font-bold text-white shadow transition cursor-pointer"
                >
                  <Play className="size-3.5" aria-hidden="true" />
                  <span>{submittingAction === 'start' ? 'Iniciando...' : 'Iniciar etapa'}</span>
                </button>
              )}

              <button
                type="button"
                disabled={submittingAction !== null}
                onClick={(e) => handleComplete(e, openStage)}
                data-prevent-row-click="true"
                className="w-full inline-flex items-center justify-center gap-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 active:scale-[0.98] disabled:opacity-50 px-3 py-2 text-xs font-bold text-white shadow transition cursor-pointer"
              >
                <CheckCircle2 className="size-3.5" aria-hidden="true" />
                <span>{submittingAction === 'complete' ? 'Completando...' : 'Completar etapa'}</span>
              </button>
            </div>
          </div>,
          document.body,
        )}
    </div>
  )
}
