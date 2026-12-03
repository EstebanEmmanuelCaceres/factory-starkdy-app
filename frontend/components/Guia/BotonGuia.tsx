'use client'

import { useRef, useState, type ChangeEvent, type MouseEvent } from 'react'
import { getStoredUser } from '@/lib/auth'
import { GUIA_MAX_MB, descargarGuia, puedeGestionarGuia, puedeVerGuia, quitarGuia, subirGuia } from '@/lib/entities/guias'
import type { Pedido } from '@/lib/pedidos'

interface BotonGuiaProps {
  pedido: Pick<Pedido, 'id' | 'codigo' | 'guia_exists'>
  // Se llama cuando la guía se cargó, se reemplazó o se quitó, para que quien lo usa actualice el pedido
  onCambio?: (pedidoId: number, tieneGuia: boolean) => void
  onMensaje?: (mensaje: string) => void
  onError?: (mensaje: string) => void
  // 'detalle' (modal del pedido) suma "Reemplazar" y "Quitar" para admin y encargado
  variante?: 'icono' | 'boton' | 'detalle'
}

/**
 * Guía de envío en PDF del pedido.
 * Sin guía: admin y encargado ven "Cargar guía" (elige un PDF de hasta 10 MB).
 * Con guía: quien tiene acceso al pedido ve "Descargar guía".
 */
export default function BotonGuia({ pedido, onCambio, onMensaje, onError, variante = 'boton' }: BotonGuiaProps) {
  const inputRef = useRef<HTMLInputElement>(null)
  const [ocupado, setOcupado] = useState(false)

  const role = getStoredUser()?.role
  const gestiona = puedeGestionarGuia(role)
  const existe = !!pedido.guia_exists

  if (existe ? !puedeVerGuia(role) : !gestiona) return null

  const ejecutar = async (accion: () => Promise<void>) => {
    setOcupado(true)
    try {
      await accion()
    } catch (err: unknown) {
      onError?.(err instanceof Error ? err.message : 'No se pudo completar la acción con la guía')
    } finally {
      setOcupado(false)
    }
  }

  const elegirArchivo = (e: MouseEvent) => {
    e.stopPropagation()
    if (!ocupado) inputRef.current?.click()
  }

  const alElegirArchivo = (e: ChangeEvent<HTMLInputElement>) => {
    const archivo = e.target.files?.[0]
    e.target.value = '' // permite volver a elegir el mismo archivo
    if (!archivo) return

    // El servidor vuelve a validar: acá solo se evita subir un archivo que seguro va a rechazar
    if (archivo.type !== 'application/pdf' && !archivo.name.toLowerCase().endsWith('.pdf')) {
      onError?.('La guía tiene que ser un archivo PDF.')
      return
    }
    if (archivo.size > GUIA_MAX_MB * 1024 * 1024) {
      onError?.(`La guía no puede pesar más de ${GUIA_MAX_MB} MB.`)
      return
    }

    ejecutar(async () => {
      await subirGuia(pedido.id, archivo)
      onCambio?.(pedido.id, true)
      onMensaje?.(existe ? 'Guía reemplazada' : 'Guía cargada')
    })
  }

  const descargar = (e: MouseEvent) => {
    e.stopPropagation()
    if (!ocupado) ejecutar(() => descargarGuia(pedido.id, pedido.codigo))
  }

  const quitar = (e: MouseEvent) => {
    e.stopPropagation()
    if (ocupado || !confirm('¿Quitar la guía de este pedido? Se borra el archivo guardado.')) return
    ejecutar(async () => {
      await quitarGuia(pedido.id)
      onCambio?.(pedido.id, false)
      onMensaje?.('Guía quitada')
    })
  }

  const accion = existe ? descargar : elegirArchivo
  const icono = ocupado ? '⏳' : existe ? '🏷️' : '📎'
  const texto = ocupado ? 'Procesando…' : existe ? 'Descargar guía' : 'Cargar guía'
  const titulo = existe ? 'Descargar la guía de envío en PDF' : `Cargar la guía de envío (PDF de hasta ${GUIA_MAX_MB} MB)`

  const principal =
    variante === 'icono' ? (
      <button
        type="button"
        onClick={accion}
        disabled={ocupado}
        className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-teal-400 transition hover:bg-teal-500/10 hover:text-teal-300 disabled:opacity-50 cursor-pointer"
        title={titulo}
        aria-label={texto}
      >
        {icono}
      </button>
    ) : variante === 'detalle' ? (
      // Mismo estilo que "Editar Pedido" del modal de detalle
      <button
        type="button"
        onClick={accion}
        disabled={ocupado}
        className="bg-slate-900 hover:bg-slate-850 border border-slate-750 hover:border-teal-500/50 text-teal-300 text-xs font-bold px-3.5 py-2 rounded-xl flex items-center gap-1.5 transition shadow-md hover:scale-[1.02] active:scale-[0.98] disabled:opacity-50 cursor-pointer"
        title={titulo}
      >
        <span>{icono}</span>
        <span>{texto}</span>
      </button>
    ) : (
      <button
        type="button"
        onClick={accion}
        disabled={ocupado}
        className="text-teal-300 hover:text-white px-3 py-1.5 bg-slate-950 border border-slate-800 hover:bg-teal-500/10 rounded-xl transition text-xs flex items-center gap-1.5 font-semibold disabled:opacity-50 cursor-pointer"
        title={titulo}
      >
        {icono} <span className="text-xs">{texto}</span>
      </button>
    )

  return (
    <>
      <input ref={inputRef} type="file" accept="application/pdf,.pdf" className="hidden" onChange={alElegirArchivo} />
      {principal}
      {variante === 'detalle' && existe && gestiona && (
        <>
          <button
            type="button"
            onClick={elegirArchivo}
            disabled={ocupado}
            className="text-[11px] font-semibold text-slate-400 hover:text-white underline underline-offset-2 disabled:opacity-50 cursor-pointer"
            title="Cargar otro PDF: reemplaza la guía actual"
          >
            Reemplazar guía
          </button>
          <button
            type="button"
            onClick={quitar}
            disabled={ocupado}
            className="text-[11px] font-semibold text-rose-400 hover:text-rose-300 underline underline-offset-2 disabled:opacity-50 cursor-pointer"
            title="Borrar la guía del pedido"
          >
            Quitar
          </button>
        </>
      )}
    </>
  )
}
