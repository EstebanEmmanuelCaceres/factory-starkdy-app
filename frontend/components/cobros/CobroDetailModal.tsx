'use client'

import { useEffect, useState } from 'react'
import { Modal } from '@/components/Modal/Modal'
import { useModal } from '@/components/Modal/context/ModalContext'
import { getCobro, type CobroDetail } from '@/lib/cobros'
import { CobroEstadoBadge } from './CobroEstadoBadge'
import { ComprobanteLink } from './ComprobanteLink'
import { QuickComprobanteButton } from './QuickComprobanteButton'
import { COBRO_DETAIL_MODAL_ID } from './modalIds'
import { formatFechaCobro, formatMoney, medioPagoLabel, tipoCobroLabel } from './format'

interface CobroDetailModalProps {
  cobroId: number | null
  // Cambia cuando el cobro se editó o canceló, para volver a pedirlo
  refreshKey: number
  onEdit?: (cobro: CobroDetail) => void
  onCancel?: (cobro: CobroDetail) => void
  onComprobanteUpdated?: (cobro: CobroDetail) => void
  modalId?: string
  fetcher?: (id: number) => Promise<CobroDetail>
  canUploadComprobante?: boolean
}

const Row = ({ label, children }: { label: string; children: React.ReactNode }) => (
  <div className="flex items-start justify-between gap-4 py-2.5">
    <dt className="text-sm text-slate-400">{label}</dt>
    <dd className="text-right text-sm font-medium text-slate-200">{children}</dd>
  </div>
)

export const CobroDetailModal = ({
  cobroId,
  refreshKey,
  onEdit,
  onCancel,
  onComprobanteUpdated,
  modalId = COBRO_DETAIL_MODAL_ID,
  fetcher = getCobro,
  canUploadComprobante = true,
}: CobroDetailModalProps) => {
  const { isOpen } = useModal(modalId)
  const [cobro, setCobro] = useState<CobroDetail | null>(null)
  const [error, setError] = useState('')

  // Se pide el cobro al back para mostrar los datos actualizados
  useEffect(() => {
    if (!isOpen || cobroId === null) return
    let active = true
    setError('')
    setCobro(null)
    fetcher(cobroId)
      .then((data) => {
        if (active) setCobro(data)
      })
      .catch((err: unknown) => {
        if (active) setError(err instanceof Error ? err.message : 'Error al cargar el cobro')
      })
    return () => {
      active = false
    }
  }, [isOpen, cobroId, refreshKey, fetcher])

  // Al cerrar se limpia, para no mostrar el cobro anterior mientras carga el siguiente
  useEffect(() => {
    if (!isOpen) {
      setCobro(null)
      setError('')
    }
  }, [isOpen])

  const anulado = cobro?.estado === 'anulado'
  const showActionBar = !anulado && Boolean(onCancel || onEdit)

  return (
    <Modal
      id={modalId}
      className="!max-w-lg !overflow-y-auto"
      loading={!cobro && !error}
      loadingText="Cargando cobro..."
    >
      <div className="space-y-4">
        <div className="flex items-center gap-3 pr-10">
          <h2 className="text-xl font-bold text-white">Cobro #{cobroId}</h2>
          {cobro && <CobroEstadoBadge estado={cobro.estado} />}
        </div>

        {error && <div className="rounded-xl border border-rose-500/20 bg-rose-500/10 px-3.5 py-2.5 text-sm text-rose-300">{error}</div>}

        {cobro && (
          <>
            <p className={`text-3xl font-bold tabular-nums ${anulado ? 'text-slate-500 line-through' : 'text-emerald-400'}`}>
              {formatMoney(cobro.monto)}
            </p>

            <dl className="divide-y divide-slate-800 rounded-xl border border-slate-800 bg-slate-950/40 px-4">
              <Row label="Pedido">
                {cobro.pedido?.codigo ?? '—'}
                {cobro.pedido && <span className="block text-xs text-slate-500">Total {formatMoney(cobro.pedido.precio)}</span>}
              </Row>
              {cobro.cliente?.nombre_empresa && <Row label="Empresa">{cobro.cliente.nombre_empresa}</Row>}
              <Row label="Cliente">{cobro.cliente?.nombre_cliente || cobro.cliente?.nombre_empresa || '—'}</Row>
              <Row label="Fecha de cobro">{formatFechaCobro(cobro.fecha_pago)}</Row>
              <Row label="Medio de pago">{medioPagoLabel(cobro.medio_pago)}</Row>
              <Row label="Tipo">{tipoCobroLabel(cobro.tipo_cobro)}</Row>
              <Row label="Vendedor">{cobro.vendedor?.name ?? '—'}</Row>
              <Row label="Registrado por">{cobro.registrado_por ?? '—'}</Row>
              {cobro.referencia_externa && <Row label="Referencia">{cobro.referencia_externa}</Row>}
              <Row label="Comprobante">
                {cobro.comprobante_url ? (
                  <div className="inline-flex items-center gap-3">
                    <ComprobanteLink url={cobro.comprobante_url} className="text-blue-400 hover:underline">
                      Ver comprobante
                    </ComprobanteLink>
                    {!anulado && canUploadComprobante && (
                      <QuickComprobanteButton
                        cobroId={cobro.id}
                        label="Cambiar"
                        className="text-xs font-semibold text-slate-400 hover:text-white"
                        onUploaded={(updated) => {
                          setError('')
                          setCobro(updated)
                          onComprobanteUpdated?.(updated)
                        }}
                        onError={setError}
                      />
                    )}
                  </div>
                ) : !anulado && canUploadComprobante ? (
                  <QuickComprobanteButton
                    cobroId={cobro.id}
                    label="Cargar comprobante"
                    className="rounded-lg border border-dashed border-slate-700 px-2.5 py-1 text-xs font-semibold text-slate-300 transition hover:border-blue-500 hover:text-white"
                    onUploaded={(updated) => {
                      setError('')
                      setCobro(updated)
                      onComprobanteUpdated?.(updated)
                    }}
                    onError={setError}
                  />
                ) : (
                  <span className="text-slate-500">Sin comprobante</span>
                )}
              </Row>
            </dl>

            {cobro.observaciones && (
              <div>
                <p className="mb-1 text-xs font-semibold uppercase tracking-wider text-slate-400">Observaciones</p>
                <p className="whitespace-pre-line text-sm text-slate-300">{cobro.observaciones}</p>
              </div>
            )}

            {showActionBar && (
              <div className="flex justify-end gap-3 border-t border-slate-800 pt-4">
                {onCancel && (
                  <button type="button" onClick={() => onCancel(cobro)} className="rounded-xl px-4 py-2 text-sm font-semibold text-rose-400 transition hover:bg-rose-500/10 cursor-pointer">
                    Cancelar cobro
                  </button>
                )}
                {onEdit && (
                  <button type="button" onClick={() => onEdit(cobro)} className="rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-blue-500 cursor-pointer">
                    Editar
                  </button>
                )}
              </div>
            )}
          </>
        )}
      </div>
    </Modal>
  )
}
