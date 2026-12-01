'use client'

import { useState } from 'react'
import { getStoredUser } from '@/lib/auth'
import { descargarRemito, generarRemito, puedeVerRemito } from '@/lib/entities/remitos'
import type { Pedido } from '@/lib/pedidos'

interface BotonRemitoProps {
  pedido: Pick<Pedido, 'id' | 'codigo' | 'estado' | 'remito_exists'>
  // Se llama cuando el remito se acaba de generar, para que quien lo usa marque el pedido con remito
  onGenerado?: (pedidoId: number) => void
  onError?: (mensaje: string) => void
  variante?: 'icono' | 'boton' | 'detalle'
}

/**
 * Remito en PDF del pedido. Solo admin y encargado/a, y solo con el pedido completado.
 * Sin remito dice "Generar" (lo crea en el servidor y lo descarga); con remito dice "Descargar" (baja el guardado).
 */
export default function BotonRemito({ pedido, onGenerado, onError, variante = 'boton' }: BotonRemitoProps) {
  const [ocupado, setOcupado] = useState(false)

  if (!puedeVerRemito(getStoredUser()?.role, pedido)) return null

  const existe = !!pedido.remito_exists
  const titulo = existe ? 'Descargar el remito en PDF' : 'Generar el remito en PDF (queda guardado para volver a descargarlo)'

  const handleClick = async (e: React.MouseEvent) => {
    e.stopPropagation()
    if (ocupado) return
    setOcupado(true)
    try {
      if (!existe) {
        await generarRemito(pedido.id)
        onGenerado?.(pedido.id) // ya quedó guardado, aunque falle la descarga que sigue
      }
      await descargarRemito(pedido.id, pedido.codigo)
    } catch (err: unknown) {
      onError?.(err instanceof Error ? err.message : 'No se pudo obtener el remito')
    } finally {
      setOcupado(false)
    }
  }

  const icono = ocupado ? '⏳' : existe ? '📥' : '📄'
  const texto = ocupado ? (existe ? 'Descargando…' : 'Generando…') : existe ? 'Descargar remito' : 'Generar remito'

  if (variante === 'icono') {
    return (
      <button
        type="button"
        onClick={handleClick}
        disabled={ocupado}
        className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-sky-400 transition hover:bg-sky-500/10 hover:text-sky-300 disabled:opacity-50 cursor-pointer"
        title={titulo}
        aria-label={texto}
      >
        {icono}
      </button>
    )
  }

  if (variante === 'detalle') {
    // Mismo estilo que "Editar Pedido" del modal de detalle
    return (
      <button
        type="button"
        onClick={handleClick}
        disabled={ocupado}
        className="bg-slate-900 hover:bg-slate-850 border border-slate-750 hover:border-sky-500/50 text-sky-300 text-xs font-bold px-3.5 py-2 rounded-xl flex items-center gap-1.5 transition shadow-md hover:scale-[1.02] active:scale-[0.98] disabled:opacity-50 cursor-pointer"
        title={titulo}
      >
        <span>{icono}</span>
        <span>{texto}</span>
      </button>
    )
  }

  return (
    <button
      type="button"
      onClick={handleClick}
      disabled={ocupado}
      className="text-sky-300 hover:text-white px-3 py-1.5 bg-slate-950 border border-slate-800 hover:bg-sky-500/10 rounded-xl transition text-xs flex items-center gap-1.5 font-semibold disabled:opacity-50 cursor-pointer"
      title={titulo}
    >
      {icono} <span className="text-xs">{texto}</span>
    </button>
  )
}
