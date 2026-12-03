'use client'

import { useRef, useState } from 'react'
import { updateCobro, uploadComprobante, type CobroDetail } from '@/lib/cobros'

const ACCEPT = 'application/pdf,image/jpeg,image/png,image/webp'
const MAX_MB = 10

interface QuickComprobanteButtonProps {
  cobroId: number
  label?: string
  uploadingLabel?: string
  className?: string
  onUploaded: (updated: CobroDetail) => void
  onError?: (message: string) => void
}

/** Botón rápido que sube un comprobante (PDF o imagen) y lo guarda directo en el cobro. */
export const QuickComprobanteButton = ({
  cobroId,
  label = 'Cargar',
  uploadingLabel = 'Subiendo...',
  className = '',
  onUploaded,
  onError,
}: QuickComprobanteButtonProps) => {
  const inputRef = useRef<HTMLInputElement>(null)
  const [uploading, setUploading] = useState(false)

  const handleFile = async (file: File | undefined) => {
    if (!file) return
    if (!ACCEPT.split(',').includes(file.type)) {
      onError?.('Subí un PDF o una imagen (JPG, PNG, WEBP).')
      if (inputRef.current) inputRef.current.value = ''
      return
    }
    if (file.size > MAX_MB * 1024 * 1024) {
      onError?.(`El archivo no puede pesar más de ${MAX_MB} MB.`)
      if (inputRef.current) inputRef.current.value = ''
      return
    }

    setUploading(true)
    try {
      const url = await uploadComprobante(file)
      const updated = await updateCobro(cobroId, { comprobante_url: url })
      onUploaded(updated)
    } catch (err: unknown) {
      onError?.(err instanceof Error ? err.message : 'No se pudo cargar el comprobante')
    } finally {
      setUploading(false)
      if (inputRef.current) inputRef.current.value = ''
    }
  }

  return (
    <>
      <input
        ref={inputRef}
        type="file"
        accept={ACCEPT}
        className="hidden"
        onChange={(e) => handleFile(e.target.files?.[0])}
      />
      <button
        type="button"
        disabled={uploading}
        onClick={() => inputRef.current?.click()}
        className={`cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed ${className}`}
      >
        {uploading ? uploadingLabel : label}
      </button>
    </>
  )
}
