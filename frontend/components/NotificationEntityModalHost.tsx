'use client'

import { useCallback, useEffect, useState } from 'react'
import { type User } from '@/lib/auth'
import { getPedido, type Pedido } from '@/lib/pedidos'
import { getCobroDetalle } from '@/lib/cobros'
import {
  NOTIFICACION_OPEN_ENTITY_EVENT,
  type NotificacionOpenEntityDetail,
} from '@/lib/notificaciones'
import PedidoDetailModal from '@/components/PedidoDetailModal'
import { CobroDetailModal } from '@/components/cobros/CobroDetailModal'
import { useModal } from '@/components/Modal/context/ModalContext'

const NOTIFICACION_PEDIDO_MODAL_ID = 'notificacion-pedido-detail'
const NOTIFICACION_COBRO_MODAL_ID = 'notificacion-cobro-detail'

interface NotificationEntityModalHostProps {
  user: User | null
}

/**
 * Host global montado en el layout del dashboard.
 * Permite abrir el modal de Pedido o de Cobro al hacer clic en cualquier notificación,
 * sin importar en qué página se encuentre el usuario y sin colisionar con los modales
 * propios de /dashboard/pedidos o /dashboard/cobros.
 */
export default function NotificationEntityModalHost({ user }: NotificationEntityModalHostProps) {
  const [selectedPedido, setSelectedPedido] = useState<Pedido | null>(null)
  const [pedidoModalOpen, setPedidoModalOpen] = useState(false)
  const [loadingPedido, setLoadingPedido] = useState(false)
  const [toastError, setToastError] = useState('')

  const cobroModal = useModal(NOTIFICACION_COBRO_MODAL_ID)
  const [selectedCobroId, setSelectedCobroId] = useState<number | null>(null)
  const [cobroRefreshKey, setCobroRefreshKey] = useState(0)

  const showError = useCallback((msg: string) => {
    setToastError(msg)
  }, [])

  useEffect(() => {
    if (!toastError) return
    const timer = setTimeout(() => setToastError(''), 4500)
    return () => clearTimeout(timer)
  }, [toastError])

  const openPedidoById = useCallback(
    async (id: number) => {
      setLoadingPedido(true)
      setToastError('')
      try {
        const pedido = await getPedido(id)
        setSelectedPedido(pedido)
        setPedidoModalOpen(true)
      } catch (err: unknown) {
        showError(err instanceof Error ? err.message : 'No se pudo cargar el detalle del pedido.')
      } finally {
        setLoadingPedido(false)
      }
    },
    [showError]
  )

  const openCobroById = useCallback(
    (id: number) => {
      setToastError('')
      setSelectedCobroId(id)
      setCobroRefreshKey((k) => k + 1)
      cobroModal.open()
    },
    [cobroModal]
  )

  useEffect(() => {
    const onOpenEntity = (ev: Event) => {
      const detail = (ev as CustomEvent<NotificacionOpenEntityDetail>).detail
      if (!detail || !detail.id) return

      if (detail.tipo === 'cobro') {
        openCobroById(detail.id)
      } else if (detail.tipo === 'pedido') {
        openPedidoById(detail.id)
      }
    }

    window.addEventListener(NOTIFICACION_OPEN_ENTITY_EVENT, onOpenEntity)
    return () => {
      window.removeEventListener(NOTIFICACION_OPEN_ENTITY_EVENT, onOpenEntity)
    }
  }, [openCobroById, openPedidoById])

  const closeCobroModal = cobroModal.close
  useEffect(
    () => () => {
      closeCobroModal()
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    []
  )

  const isAdmin = user?.role === 'admin'

  return (
    <>
      {loadingPedido && (
        <div
          className="fixed bottom-5 right-5 z-[60] flex items-center gap-2.5 rounded-xl border border-slate-700 bg-slate-900/95 px-4 py-2.5 text-xs font-medium text-slate-200 shadow-2xl backdrop-blur-md"
          role="status"
          aria-live="polite"
        >
          <div className="h-3.5 w-3.5 animate-spin rounded-full border-2 border-blue-500 border-t-transparent" />
          <span>Abriendo pedido...</span>
        </div>
      )}

      {toastError && (
        <div
          className="fixed bottom-5 right-5 z-[60] flex items-center gap-3 rounded-xl border border-rose-500/30 bg-slate-900/95 px-4 py-3 text-xs font-medium text-rose-300 shadow-2xl backdrop-blur-md"
          role="alert"
        >
          <span>{toastError}</span>
          <button
            type="button"
            onClick={() => setToastError('')}
            className="text-slate-400 hover:text-white transition"
            aria-label="Cerrar aviso"
          >
            ✕
          </button>
        </div>
      )}

      <PedidoDetailModal
        modalId={NOTIFICACION_PEDIDO_MODAL_ID}
        pedido={selectedPedido}
        isOpen={pedidoModalOpen}
        onClose={() => {
          setPedidoModalOpen(false)
          setSelectedPedido(null)
        }}
        onUpdatePedido={(updated) => setSelectedPedido(updated)}
      />

      <CobroDetailModal
        modalId={NOTIFICACION_COBRO_MODAL_ID}
        cobroId={selectedCobroId}
        refreshKey={cobroRefreshKey}
        fetcher={getCobroDetalle}
        canUploadComprobante={isAdmin}
      />
    </>
  )
}
