'use client'

import { TIPOS_ATRIBUTO, tieneOpciones, type AtributoProducto } from '@/lib/entities/atributos'
import type { EditorAtributos } from './useAtributosProducto'
import { OpcionesEditor } from './OpcionesEditor'
import { RecargoInput } from './RecargoInput'
import { iconButtonClass, inputClass, labelClass } from './styles'

interface AtributoCardProps {
  atributo: AtributoProducto
  index: number
  // Posición entre los atributos visibles (los de tipos ocultos no se muestran)
  esPrimero: boolean
  esUltimo: boolean
  editor: EditorAtributos
}

export const AtributoCard = ({ atributo, index, esPrimero, esUltimo, editor }: AtributoCardProps) => {
  const tipo = TIPOS_ATRIBUTO.find((t) => t.value === atributo.tipo)

  return (
    <div className="rounded-xl border border-slate-800 bg-slate-950/40 p-4 space-y-3">
      <div className="flex items-center gap-2">
        <span className="shrink-0 rounded-lg bg-slate-800 px-2 py-1 text-xs font-semibold text-slate-300" title={tipo?.descripcion}>
          {tipo?.icon} {tipo?.label}
        </span>
        <input
          type="text"
          value={atributo.etiqueta}
          onChange={(e) => editor.actualizar(index, { etiqueta: e.target.value })}
          maxLength={100}
          className={`${inputClass} min-w-0 flex-1 font-semibold`}
          placeholder="Etiqueta visible (ej: Tamaño)"
          aria-label="Etiqueta del atributo"
        />
        <div className="flex shrink-0 items-center">
          <button type="button" onClick={() => editor.mover(index, -1)} disabled={esPrimero} className={iconButtonClass} title="Subir">
            ↑
          </button>
          <button type="button" onClick={() => editor.mover(index, 1)} disabled={esUltimo} className={iconButtonClass} title="Bajar">
            ↓
          </button>
          <button type="button" onClick={() => editor.quitar(index)} className={`${iconButtonClass} hover:!text-rose-400`} title="Quitar atributo">
            🗑️
          </button>
        </div>
      </div>

      {(atributo.tipo === 'opciones' || atributo.tipo === 'color') && (
        <div>
          <label className={labelClass}>Prefijo en el carrito (opcional)</label>
          <input
            type="text"
            value={atributo.prefijo_etiqueta ?? ''}
            onChange={(e) => editor.actualizar(index, { prefijo_etiqueta: e.target.value })}
            maxLength={50}
            className={inputClass}
            placeholder={`Ej: "Argolla" → "Argolla Dorada"`}
          />
        </div>
      )}

      {tieneOpciones(atributo) && (
        <>
          <OpcionesEditor atributo={atributo} index={index} editor={editor} />

          <div className="space-y-2.5 border-t border-slate-800/80 pt-3">
            <label className="flex items-start gap-2.5 cursor-pointer select-none">
              <input
                type="checkbox"
                checked={Boolean(atributo.permite_personalizado)}
                onChange={(e) => editor.actualizar(index, { permite_personalizado: e.target.checked })}
                className="mt-0.5 h-4 w-4 rounded border-slate-700 bg-slate-950 text-blue-600 focus:ring-blue-500 focus:ring-offset-slate-900 cursor-pointer"
              />
              <span>
                <span className="block text-xs font-semibold text-slate-200">
                  Permitir valor personalizado (Otra...)
                </span>
                <span className="block text-[11px] text-slate-500">
                  Al cargar un pedido se podrá escribir un valor fuera de las opciones de arriba.
                </span>
              </span>
            </label>

            {atributo.permite_personalizado && (
              <div>
                <label className={labelClass}>Texto de ejemplo para el valor personalizado (opcional)</label>
                <input
                  type="text"
                  value={atributo.placeholder ?? ''}
                  onChange={(e) => editor.actualizar(index, { placeholder: e.target.value })}
                  maxLength={100}
                  className={inputClass}
                  placeholder="Ej: 6cm x 4cm"
                />
              </div>
            )}
          </div>
        </>
      )}

      {atributo.tipo === 'color' && (
        <p className="text-xs text-slate-500">🎨 El color se elige al cargar cada pedido. No suma recargo.</p>
      )}

      {atributo.tipo === 'texto' && (
        <div>
          <label className={labelClass}>Texto de ejemplo en el campo (opcional)</label>
          <input
            type="text"
            value={atributo.placeholder ?? ''}
            onChange={(e) => editor.actualizar(index, { placeholder: e.target.value })}
            maxLength={100}
            className={inputClass}
            placeholder="Ej: Escribí el nombre a grabar"
          />
        </div>
      )}

      {atributo.tipo === 'extra' && (
        <div>
          <label className={labelClass}>Recargo si se activa</label>
          <RecargoInput value={atributo.recargo} onChange={(recargo) => editor.actualizar(index, { recargo })} className="max-w-[12rem]" />
        </div>
      )}
    </div>
  )
}
