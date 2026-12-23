'use client'

import { type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { fetchUsers, getStoredUser, ROLE_COLORS, type User } from '@/lib/auth'
import type { OrderImage } from '@/lib/entities/orderImages'
import {
  createPedidoComentario,
  deletePedidoComentario,
  updatePedidoComentario,
  type ComentarioPedido,
} from '@/lib/pedidos'
import { ImageLightbox } from './ImageLightbox'

interface PedidoComentariosProps {
  pedidoId: number
  comentarios: ComentarioPedido[]
  onChange: (comentarios: ComentarioPedido[]) => void
  // Las imágenes de un comentario nuevo también son del pedido: el padre las suma a la galería
  onImagenesAgregadas?: (imagenes: OrderImage[]) => void
}

interface ActiveMention {
  start: number
  end: number
  query: string
}

const MAX_IMAGENES = 10
const MAX_SUGERENCIAS = 8

const formatFecha = (iso: string) => {
  const d = new Date(iso)
  return `${d.toLocaleDateString('es-AR')} ${d.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' })}`
}

function escapeRegExp(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/**
 * Detecta si el cursor está escribiendo una mención `@query`.
 * Exige que `@` esté al inicio o precedido por espacio/puntuación (para no disparar en emails).
 */
function detectarMencionActiva(texto: string, cursorPos: number): ActiveMention | null {
  if (cursorPos <= 0 || cursorPos > texto.length) return null
  const beforeCursor = texto.slice(0, cursorPos)
  const atIndex = beforeCursor.lastIndexOf('@')
  if (atIndex === -1) return null

  if (atIndex > 0) {
    const prevChar = beforeCursor[atIndex - 1]
    if (!/[\s([.,;:\-–—]/.test(prevChar)) {
      return null
    }
  }

  const query = beforeCursor.slice(atIndex + 1)
  if (query.includes('\n') || query.length > 40) return null

  return { start: atIndex, end: cursorPos, query }
}

/**
 * Sincroniza los IDs mencionados contra el texto final del comentario:
 * - Conserva los IDs elegidos cuyo `@Nombre` sigue presente en el texto.
 * - También detecta `@Nombre` escritos manualmente (ordenando por largo descendente para nombres con espacios).
 */
function extraerMencionadosDelTexto(
  texto: string,
  trackedIds: number[],
  users: User[],
  excludeUserId?: number
): number[] {
  if (!texto || users.length === 0) return []
  const lowerTexto = texto.toLowerCase()
  const resultado = new Set<number>()

  const userById = new Map(users.map((u) => [u.id, u]))
  trackedIds.forEach((id) => {
    if (id === excludeUserId) return
    const u = userById.get(id)
    if (u && lowerTexto.includes(`@${u.name.toLowerCase()}`)) {
      resultado.add(id)
    }
  })

  const ordenados = [...users]
    .filter((u) => u.name.trim().length > 0 && u.id !== excludeUserId)
    .sort((a, b) => b.name.length - a.name.length)

  for (const u of ordenados) {
    const pattern = new RegExp(
      `(^|[\\s([.,;:\\-–—])@${escapeRegExp(u.name)}(?=$|[\\s)\\].,;:!?\\-–—])`,
      'i'
    )
    if (pattern.test(texto)) {
      resultado.add(u.id)
    }
  }

  return Array.from(resultado)
}

/**
 * Resalta visualmente las menciones `@Nombre` conocidas dentro del cuerpo de un comentario.
 */
function renderTextoConMenciones(cuerpo: string, users: User[]): ReactNode {
  const nombres = Array.from(
    new Set(users.map((u) => u.name.trim()).filter((n) => n.length > 0))
  ).sort((a, b) => b.length - a.length)

  if (nombres.length === 0) return cuerpo

  const regex = new RegExp(
    `(^|[\\s([.,;:\\-–—])(@(?:${nombres.map(escapeRegExp).join('|')}))(?=$|[\\s)\\].,;:!?\\-–—])`,
    'gi'
  )

  const partes: ReactNode[] = []
  let lastIndex = 0
  let match: RegExpExecArray | null

  while ((match = regex.exec(cuerpo)) !== null) {
    const prefix = match[1] ?? ''
    const mentionText = match[2]
    const mentionStart = match.index + prefix.length

    if (mentionStart > lastIndex) {
      partes.push(cuerpo.slice(lastIndex, mentionStart))
    }

    partes.push(
      <span
        key={`${mentionStart}-${mentionText}`}
        className="inline-block px-1 py-0.2 rounded bg-cyan-500/15 text-cyan-300 font-semibold border border-cyan-500/25"
      >
        {mentionText}
      </span>
    )

    lastIndex = mentionStart + mentionText.length
  }

  if (lastIndex === 0) return cuerpo
  if (lastIndex < cuerpo.length) {
    partes.push(cuerpo.slice(lastIndex))
  }

  return partes
}

/**
 * Extrae archivos de imagen desde DataTransfer (portapapeles o drag & drop).
 * Soporta tanto `items` (capturas de pantalla Win+Shift+S, copiar imagen del navegador/WhatsApp)
 * como `files` directos del sistema de archivos.
 */
function extraerImagenesDeDataTransfer(dataTransfer: DataTransfer | null, pedidoId: number): File[] {
  if (!dataTransfer) return []

  const archivosExtraidos: File[] = []
  const items = dataTransfer.items

  if (items && items.length > 0) {
    for (let i = 0; i < items.length; i++) {
      const item = items[i]
      if (item.type && item.type.startsWith('image/')) {
        const blob = item.getAsFile()
        if (blob) {
          const ext = (blob.type || item.type).split('/')[1]?.split('+')[0] || 'png'
          const nombreOriginal = blob.name && blob.name !== 'image.png' ? blob.name : `comentario_pedido_${pedidoId}_${Date.now()}_${i + 1}.${ext}`
          archivosExtraidos.push(
            new File([blob], nombreOriginal, { type: blob.type || item.type || 'image/png' })
          )
        }
      }
    }
  }

  if (archivosExtraidos.length === 0 && dataTransfer.files && dataTransfer.files.length > 0) {
    for (let i = 0; i < dataTransfer.files.length; i++) {
      const file = dataTransfer.files[i]
      if (file.type.startsWith('image/')) {
        archivosExtraidos.push(file)
      }
    }
  }

  return archivosExtraidos
}

interface MentionDropdownProps {
  sugerencias: User[]
  activeIndex: number
  onSelect: (user: User) => void
  onHover: (index: number) => void
}

function MentionDropdown({ sugerencias, activeIndex, onSelect, onHover }: MentionDropdownProps) {
  if (sugerencias.length === 0) return null

  return (
    <div
      role="listbox"
      aria-label="Mencionar usuario"
      className="absolute left-0 right-0 bottom-full mb-1.5 z-30 bg-slate-900 border border-slate-700 rounded-xl shadow-2xl overflow-hidden max-h-52 overflow-y-auto"
    >
      <div className="px-2.5 py-1.5 border-b border-slate-800 text-[10px] font-semibold uppercase tracking-wider text-slate-400 bg-slate-950/70">
        Mencionar usuario (↑↓ navegar · Enter/Tab elegir · Esc cerrar)
      </div>
      {sugerencias.map((u, idx) => {
        const roleColor = ROLE_COLORS[u.role] ?? '#3B82F6'
        const isActive = idx === activeIndex
        return (
          <button
            key={u.id}
            type="button"
            role="option"
            aria-selected={isActive}
            onMouseEnter={() => onHover(idx)}
            onMouseDown={(e) => {
              e.preventDefault()
              onSelect(u)
            }}
            className={`w-full text-left px-3 py-2 flex items-center justify-between gap-2 text-xs transition ${
              isActive ? 'bg-blue-600/25 text-white' : 'text-slate-200 hover:bg-slate-800/80'
            }`}
          >
            <div className="min-w-0 flex items-center gap-2">
              <span
                className="w-6 h-6 rounded-full flex items-center justify-center text-[10px] font-bold text-white shrink-0"
                style={{
                  background: `linear-gradient(135deg, ${roleColor}, rgba(15,23,42,0.85))`,
                }}
              >
                {u.name
                  .split(' ')
                  .slice(0, 2)
                  .map((p) => p[0])
                  .join('')
                  .toUpperCase()}
              </span>
              <div className="min-w-0">
                <div className="font-semibold truncate">{u.name}</div>
                <div className="text-[10px] text-slate-400 truncate">{u.email}</div>
              </div>
            </div>
            <span
              className="px-1.5 py-0.5 rounded-full text-[10px] font-semibold border shrink-0"
              style={{
                color: roleColor,
                borderColor: `${roleColor}40`,
                backgroundColor: `${roleColor}15`,
              }}
            >
              {u.role_label || u.role}
            </span>
          </button>
        )
      })}
    </div>
  )
}

// Comentarios del pedido: publicar con texto y/o imágenes, mencionar con @usuario, editar y eliminar (autor o admin)
export default function PedidoComentarios({ pedidoId, comentarios, onChange, onImagenesAgregadas }: PedidoComentariosProps) {
  const [texto, setTexto] = useState('')
  const [mencionadosNuevo, setMencionadosNuevo] = useState<number[]>([])
  const [mencionActivaNuevo, setMencionActivaNuevo] = useState<ActiveMention | null>(null)
  const [indiceSugerenciaNuevo, setIndiceSugerenciaNuevo] = useState(0)

  const [archivos, setArchivos] = useState<File[]>([])
  const [publicando, setPublicando] = useState(false)
  const [editando, setEditando] = useState<{ id: number; texto: string; mencionados: number[] } | null>(null)
  const [mencionActivaEdicion, setMencionActivaEdicion] = useState<ActiveMention | null>(null)
  const [indiceSugerenciaEdicion, setIndiceSugerenciaEdicion] = useState(0)

  const [usuariosSistema, setUsuariosSistema] = useState<User[]>([])
  const [error, setError] = useState('')
  const [avisoPegado, setAvisoPegado] = useState('')
  const [arrastrando, setArrastrando] = useState(false)
  const [lightbox, setLightbox] = useState<{ urls: string[]; index: number } | null>(null)

  const inputArchivos = useRef<HTMLInputElement>(null)
  const textareaRef = useRef<HTMLTextAreaElement>(null)
  const editTextareaRef = useRef<HTMLTextAreaElement>(null)
  const contenedorRef = useRef<HTMLDivElement>(null)

  const usuario = getStoredUser()
  const puedeModificar = (c: ComentarioPedido) =>
    !!usuario && (c.user_id === usuario.id || c.user?.id === usuario.id || usuario.role === 'admin')

  // Cargar usuarios mencionables
  useEffect(() => {
    let active = true
    fetchUsers()
      .then((list) => {
        if (active) setUsuariosSistema(list ?? [])
      })
      .catch(() => {
        // Si falla la carga de usuarios, el resto de comentarios sigue funcionando normalmente
      })
    return () => {
      active = false
    }
  }, [])

  const filtrarSugerencias = useCallback(
    (mention: ActiveMention | null): User[] => {
      if (!mention) return []
      const q = mention.query.trim().toLowerCase()
      return usuariosSistema
        .filter((u) => {
          if (usuario && u.id === usuario.id) return false
          if (!q) return true
          return (
            u.name.toLowerCase().includes(q) ||
            u.email.toLowerCase().includes(q) ||
            (u.role_label ?? '').toLowerCase().includes(q)
          )
        })
        .slice(0, MAX_SUGERENCIAS)
    },
    [usuariosSistema, usuario]
  )

  const sugerenciasNuevo = useMemo(
    () => filtrarSugerencias(mencionActivaNuevo),
    [filtrarSugerencias, mencionActivaNuevo]
  )

  const sugerenciasEdicion = useMemo(
    () => filtrarSugerencias(mencionActivaEdicion),
    [filtrarSugerencias, mencionActivaEdicion]
  )

  // Vistas previas de las imágenes elegidas (se liberan al cambiar la selección)
  const [previews, setPreviews] = useState<string[]>([])
  useEffect(() => {
    const urls = archivos.map((f) => URL.createObjectURL(f))
    setPreviews(urls)
    return () => urls.forEach(URL.revokeObjectURL)
  }, [archivos])

  const enfocarMensajeAdjunto = useCallback(() => {
    setTimeout(() => {
      if (textareaRef.current) {
        textareaRef.current.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
        textareaRef.current.focus()
      }
    }, 30)
  }, [])

  const mostrarAvisoTemporal = useCallback((msg: string) => {
    setAvisoPegado(msg)
    setTimeout(() => {
      setAvisoPegado((actual) => (actual === msg ? '' : actual))
    }, 4000)
  }, [])

  const agregarImagenes = useCallback(
    (nuevasImagenes: File[], desdePortapapeles = false) => {
      const filtradas = nuevasImagenes.filter((f) => f.type.startsWith('image/'))
      if (filtradas.length === 0) return false

      setError('')
      setArchivos((prev) => [...prev, ...filtradas].slice(0, MAX_IMAGENES))
      if (desdePortapapeles) {
        mostrarAvisoTemporal(
          filtradas.length === 1
            ? '📋 Imagen pegada — podés escribir un mensaje adjunto antes de publicar'
            : `📋 ${filtradas.length} imágenes pegadas — podés escribir un mensaje adjunto antes de publicar`
        )
      }
      enfocarMensajeAdjunto()
      return true
    },
    [enfocarMensajeAdjunto, mostrarAvisoTemporal]
  )

  const agregarArchivos = (files: FileList | null) => {
    if (!files) return
    agregarImagenes(Array.from(files), false)
  }

  // Permitir pegar imágenes con Ctrl + V desde cualquier parte del modal del pedido
  // (salvo que esté abierto el modal de Galería por encima o se esté escribiendo en otro input ajeno)
  useEffect(() => {
    const handleGlobalPaste = (e: ClipboardEvent) => {
      // Si el modal de Galería de Imágenes está abierto, dejar que ese modal maneje el pegado
      if (document.querySelector('[data-order-image-gallery="true"]')) return

      const target = e.target as HTMLElement | null
      // Si el evento ocurrió dentro de nuestro propio contenedor, lo maneja el onPaste local
      if (target && contenedorRef.current?.contains(target)) return

      // Si el usuario está enfocado en otro input/textarea fuera de Comentarios (ej. editando descripción), no interceptar
      if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable)) {
        return
      }

      const extraidas = extraerImagenesDeDataTransfer(e.clipboardData, pedidoId)
      if (extraidas.length > 0) {
        e.preventDefault()
        agregarImagenes(extraidas, true)
      }
    }

    window.addEventListener('paste', handleGlobalPaste)
    return () => window.removeEventListener('paste', handleGlobalPaste)
  }, [pedidoId, agregarImagenes])

  const seleccionarMencionNuevo = (targetUser: User) => {
    if (!mencionActivaNuevo) return
    const insercion = `@${targetUser.name} `
    const nuevoTexto =
      texto.slice(0, mencionActivaNuevo.start) + insercion + texto.slice(mencionActivaNuevo.end)
    const nuevaPos = mencionActivaNuevo.start + insercion.length

    setTexto(nuevoTexto)
    setMencionadosNuevo((prev) => (prev.includes(targetUser.id) ? prev : [...prev, targetUser.id]))
    setMencionActivaNuevo(null)
    setIndiceSugerenciaNuevo(0)

    setTimeout(() => {
      if (textareaRef.current) {
        textareaRef.current.focus()
        textareaRef.current.setSelectionRange(nuevaPos, nuevaPos)
      }
    }, 0)
  }

  const seleccionarMencionEdicion = (targetUser: User) => {
    if (!editando || !mencionActivaEdicion) return
    const insercion = `@${targetUser.name} `
    const nuevoTexto =
      editando.texto.slice(0, mencionActivaEdicion.start) +
      insercion +
      editando.texto.slice(mencionActivaEdicion.end)
    const nuevaPos = mencionActivaEdicion.start + insercion.length

    setEditando({
      ...editando,
      texto: nuevoTexto,
      mencionados: editando.mencionados.includes(targetUser.id)
        ? editando.mencionados
        : [...editando.mencionados, targetUser.id],
    })
    setMencionActivaEdicion(null)
    setIndiceSugerenciaEdicion(0)

    setTimeout(() => {
      if (editTextareaRef.current) {
        editTextareaRef.current.focus()
        editTextareaRef.current.setSelectionRange(nuevaPos, nuevaPos)
      }
    }, 0)
  }

  const ejecutar = async (accion: () => Promise<void>, mensajeError: string) => {
    setError('')
    try {
      await accion()
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : mensajeError)
    }
  }

  const publicar = () =>
    ejecutar(async () => {
      setPublicando(true)
      try {
        const mencionadosFinal = extraerMencionadosDelTexto(
          texto,
          mencionadosNuevo,
          usuariosSistema,
          usuario?.id
        )
        const nuevo = await createPedidoComentario(pedidoId, texto, archivos, mencionadosFinal)
        onChange([nuevo, ...comentarios])
        if (nuevo.imagenes.length > 0) onImagenesAgregadas?.(nuevo.imagenes)
        setTexto('')
        setMencionadosNuevo([])
        setMencionActivaNuevo(null)
        setArchivos([])
        setAvisoPegado('')
      } finally {
        setPublicando(false)
      }
    }, 'Error al publicar el comentario')

  const guardarEdicion = () =>
    ejecutar(async () => {
      if (!editando?.texto.trim()) return
      const mencionadosFinal = extraerMencionadosDelTexto(
        editando.texto,
        editando.mencionados,
        usuariosSistema,
        usuario?.id
      )
      const cambios = await updatePedidoComentario(
        pedidoId,
        editando.id,
        editando.texto.trim(),
        mencionadosFinal
      )
      onChange(comentarios.map((c) => (c.id === cambios.id ? { ...c, ...cambios } : c)))
      setEditando(null)
      setMencionActivaEdicion(null)
    }, 'Error al editar el comentario')

  const eliminar = (comentario: ComentarioPedido) =>
    ejecutar(async () => {
      if (!confirm('¿Eliminar este comentario? Sus imágenes quedan en la galería del pedido.')) return
      await deletePedidoComentario(pedidoId, comentario.id)
      onChange(comentarios.filter((c) => c.id !== comentario.id))
    }, 'Error al eliminar el comentario')

  const tieneImagenesCargadas = archivos.length > 0
  const puedePublicar = (texto.trim() !== '' || tieneImagenesCargadas) && !publicando

  return (
    <div ref={contenedorRef} className="flex flex-col text-left">
      {/* Nuevo comentario */}
      <div
        className={`space-y-2.5 mb-4 rounded-xl border p-3 transition ${
          arrastrando
            ? 'border-blue-500 bg-blue-500/10'
            : tieneImagenesCargadas
              ? 'border-blue-500/40 bg-slate-950/80 shadow-lg shadow-blue-950/20'
              : 'border-slate-800/80 bg-slate-950/40'
        }`}
        onPaste={(e) => {
          const extraidas = extraerImagenesDeDataTransfer(e.clipboardData, pedidoId)
          if (extraidas.length > 0) {
            e.preventDefault()
            agregarImagenes(extraidas, true)
          }
        }}
        onDragOver={(e) => {
          e.preventDefault()
          setArrastrando(true)
        }}
        onDragLeave={() => setArrastrando(false)}
        onDrop={(e) => {
          e.preventDefault()
          setArrastrando(false)
          const extraidas = extraerImagenesDeDataTransfer(e.dataTransfer, pedidoId)
          if (extraidas.length > 0) {
            agregarImagenes(extraidas, false)
          }
        }}
      >
        {avisoPegado && (
          <div className="rounded-lg border border-blue-500/30 bg-blue-500/10 px-2.5 py-1.5 text-[11px] font-medium text-blue-300 animate-in fade-in">
            {avisoPegado}
          </div>
        )}

        {/* Vista previa de imágenes adjuntas al comentario por publicar */}
        {previews.length > 0 && (
          <div className="space-y-2 rounded-lg border border-slate-800 bg-slate-900/60 p-2.5">
            <div className="flex items-center justify-between gap-2">
              <span className="text-[11px] font-bold text-blue-300 flex items-center gap-1.5">
                <span>🖼️</span>
                <span>
                  {previews.length === 1
                    ? '1 imagen lista para adjuntar'
                    : `${previews.length} imágenes listas para adjuntar`}
                </span>
              </span>
              <button
                type="button"
                onClick={() => {
                  setArchivos([])
                  setAvisoPegado('')
                }}
                className="text-[10px] font-semibold text-slate-400 hover:text-rose-400 transition"
              >
                Quitar todas
              </button>
            </div>

            <div className="flex flex-wrap gap-2">
              {previews.map((url, i) => (
                <div key={url} className="relative group/preview">
                  <button
                    type="button"
                    onClick={() => setLightbox({ urls: previews, index: i })}
                    title="Ver imagen completa"
                    className="block cursor-zoom-in"
                  >
                    {/* eslint-disable-next-line @next/next/no-img-element */}
                    <img
                      src={url}
                      alt={archivos[i]?.name || `Imagen adjunta ${i + 1}`}
                      className="size-20 rounded-lg object-cover border border-slate-700 hover:border-blue-400 transition shadow"
                    />
                  </button>
                  <button
                    type="button"
                    onClick={() => setArchivos((prev) => prev.filter((_, j) => j !== i))}
                    className="absolute -top-1.5 -right-1.5 grid size-5 place-items-center rounded-full bg-slate-900 border border-slate-700 text-[10px] text-slate-200 hover:bg-rose-600 hover:border-rose-500 shadow"
                    aria-label="Quitar imagen"
                    title="Quitar esta imagen"
                  >
                    ✕
                  </button>
                </div>
              ))}
            </div>
          </div>
        )}

        {/* Campo de texto / mensaje adjunto a la imagen */}
        <div className="space-y-1 relative">
          {tieneImagenesCargadas && (
            <label
              htmlFor={`comentario-texto-${pedidoId}`}
              className="block text-[11px] font-semibold text-slate-300"
            >
              💬 Mensaje adjunto a la imagen <span className="font-normal text-slate-500">(opcional)</span>
            </label>
          )}
          <MentionDropdown
            sugerencias={sugerenciasNuevo}
            activeIndex={indiceSugerenciaNuevo}
            onSelect={seleccionarMencionNuevo}
            onHover={setIndiceSugerenciaNuevo}
          />
          <textarea
            id={`comentario-texto-${pedidoId}`}
            ref={textareaRef}
            value={texto}
            onChange={(e) => {
              const val = e.target.value
              const pos = e.target.selectionStart ?? val.length
              setTexto(val)
              const active = detectarMencionActiva(val, pos)
              setMencionActivaNuevo(active)
              setIndiceSugerenciaNuevo(0)
            }}
            onClick={(e) => {
              const target = e.currentTarget
              const active = detectarMencionActiva(target.value, target.selectionStart ?? target.value.length)
              setMencionActivaNuevo(active)
              setIndiceSugerenciaNuevo(0)
            }}
            onBlur={() => {
              setTimeout(() => setMencionActivaNuevo(null), 120)
            }}
            onKeyDown={(e) => {
              if (sugerenciasNuevo.length > 0 && mencionActivaNuevo) {
                if (e.key === 'ArrowDown') {
                  e.preventDefault()
                  setIndiceSugerenciaNuevo((prev) => (prev + 1) % sugerenciasNuevo.length)
                  return
                }
                if (e.key === 'ArrowUp') {
                  e.preventDefault()
                  setIndiceSugerenciaNuevo(
                    (prev) => (prev - 1 + sugerenciasNuevo.length) % sugerenciasNuevo.length
                  )
                  return
                }
                if (e.key === 'Enter' || e.key === 'Tab') {
                  e.preventDefault()
                  const elegido = sugerenciasNuevo[indiceSugerenciaNuevo] ?? sugerenciasNuevo[0]
                  if (elegido) seleccionarMencionNuevo(elegido)
                  return
                }
                if (e.key === 'Escape') {
                  e.preventDefault()
                  setMencionActivaNuevo(null)
                  return
                }
              }

              if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && puedePublicar) {
                e.preventDefault()
                publicar()
              }
            }}
            placeholder={
              tieneImagenesCargadas
                ? 'Escribe un mensaje adjunto para acompañar la imagen (usá @ para mencionar)...'
                : 'Escribe un comentario (usá @ para mencionar) o pegá una imagen (Ctrl + V)...'
            }
            maxLength={1000}
            className={`w-full bg-slate-950 border rounded-lg p-2.5 text-xs text-white placeholder-slate-500 focus:outline-none transition resize-none h-16 ${
              tieneImagenesCargadas
                ? 'border-blue-500/40 focus:border-blue-400'
                : 'border-slate-800 focus:border-blue-500'
            }`}
          />
        </div>

        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="flex items-center gap-2">
            <button
              type="button"
              disabled={!puedePublicar}
              onClick={publicar}
              className="px-3 py-1.5 bg-blue-600 hover:bg-blue-500 disabled:bg-slate-800 disabled:text-slate-500 text-white rounded-lg text-xs font-semibold transition cursor-pointer disabled:cursor-not-allowed"
            >
              {publicando
                ? 'Publicando...'
                : tieneImagenesCargadas
                  ? 'Publicar con imagen'
                  : 'Comentar'}
            </button>
            <button
              type="button"
              onClick={() => inputArchivos.current?.click()}
              disabled={archivos.length >= MAX_IMAGENES}
              className="px-2.5 py-1.5 rounded-lg text-xs font-semibold text-slate-300 bg-slate-800 hover:bg-slate-700 disabled:opacity-50 transition cursor-pointer"
              title="Adjuntar imagen desde tu dispositivo o pegar con Ctrl + V"
            >
              📎 {tieneImagenesCargadas ? 'Agregar otra' : 'Imagen'}
            </button>
            <input
              ref={inputArchivos}
              type="file"
              accept="image/*"
              multiple
              hidden
              onChange={(e) => {
                agregarArchivos(e.target.files)
                e.target.value = ''
              }}
            />
          </div>
          <span className="text-[10px] text-slate-500">
            {tieneImagenesCargadas ? 'Ctrl + Enter para publicar' : '@ para mencionar · Ctrl + V imagen'}
          </span>
        </div>
        {error && <p className="text-xs text-rose-400">{error}</p>}
      </div>

      {/* Listado */}
      <div className="space-y-3 flex-grow">
        {comentarios.length === 0 ? (
          <p className="text-xs text-slate-500 italic text-center py-4">No hay comentarios en este pedido todavía.</p>
        ) : (
          comentarios.map((c) => {
            const enEdicion = editando?.id === c.id
            const urls = (c.imagenes ?? []).map((img) => img.url)
            return (
              <div key={c.id} className="group bg-slate-950/30 border border-slate-800/50 p-2.5 rounded-lg space-y-2">
                <div className="flex items-center justify-between gap-2 text-[10px]">
                  <span className="font-bold text-slate-300">{c.user?.name || 'Usuario'}</span>
                  <span className="text-slate-500 font-mono">
                    {formatFecha(c.created_at)}
                    {c.updated_at !== c.created_at && <span className="ml-1 italic">(editado)</span>}
                  </span>
                </div>

                {urls.length > 0 && (
                  <div className="flex flex-wrap gap-1.5">
                    {urls.map((url, i) => (
                      <button key={url} type="button" onClick={() => setLightbox({ urls, index: i })} className="cursor-zoom-in">
                        {/* eslint-disable-next-line @next/next/no-img-element */}
                        <img src={url} alt="" className="size-16 rounded-md object-cover border border-slate-700 hover:border-blue-500 transition" />
                      </button>
                    ))}
                  </div>
                )}

                {enEdicion ? (
                  <div className="space-y-1.5 relative">
                    <MentionDropdown
                      sugerencias={sugerenciasEdicion}
                      activeIndex={indiceSugerenciaEdicion}
                      onSelect={seleccionarMencionEdicion}
                      onHover={setIndiceSugerenciaEdicion}
                    />
                    <textarea
                      ref={editTextareaRef}
                      value={editando.texto}
                      onChange={(e) => {
                        const val = e.target.value
                        const pos = e.target.selectionStart ?? val.length
                        setEditando({ ...editando, texto: val })
                        const active = detectarMencionActiva(val, pos)
                        setMencionActivaEdicion(active)
                        setIndiceSugerenciaEdicion(0)
                      }}
                      onClick={(e) => {
                        const target = e.currentTarget
                        const active = detectarMencionActiva(
                          target.value,
                          target.selectionStart ?? target.value.length
                        )
                        setMencionActivaEdicion(active)
                        setIndiceSugerenciaEdicion(0)
                      }}
                      onBlur={() => {
                        setTimeout(() => setMencionActivaEdicion(null), 120)
                      }}
                      onKeyDown={(e) => {
                        if (sugerenciasEdicion.length > 0 && mencionActivaEdicion) {
                          if (e.key === 'ArrowDown') {
                            e.preventDefault()
                            setIndiceSugerenciaEdicion((prev) => (prev + 1) % sugerenciasEdicion.length)
                            return
                          }
                          if (e.key === 'ArrowUp') {
                            e.preventDefault()
                            setIndiceSugerenciaEdicion(
                              (prev) => (prev - 1 + sugerenciasEdicion.length) % sugerenciasEdicion.length
                            )
                            return
                          }
                          if (e.key === 'Enter' || e.key === 'Tab') {
                            e.preventDefault()
                            const elegido =
                              sugerenciasEdicion[indiceSugerenciaEdicion] ?? sugerenciasEdicion[0]
                            if (elegido) seleccionarMencionEdicion(elegido)
                            return
                          }
                          if (e.key === 'Escape') {
                            e.preventDefault()
                            setMencionActivaEdicion(null)
                            return
                          }
                        }
                        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && editando.texto.trim()) {
                          e.preventDefault()
                          guardarEdicion()
                        }
                      }}
                      placeholder="Escribe un mensaje para este comentario (usá @ para mencionar)..."
                      maxLength={1000}
                      autoFocus
                      className="w-full bg-slate-950 border border-slate-700 rounded p-2 text-xs text-white focus:outline-none focus:border-blue-500 resize-none h-16"
                    />
                    <div className="flex gap-1.5">
                      <button type="button" onClick={guardarEdicion} disabled={!editando.texto.trim()} className="px-2.5 py-1 bg-blue-600 hover:bg-blue-500 disabled:opacity-50 text-white rounded text-[11px] font-semibold">
                        Guardar
                      </button>
                      <button
                        type="button"
                        onClick={() => {
                          setEditando(null)
                          setMencionActivaEdicion(null)
                        }}
                        className="px-2.5 py-1 bg-slate-800 hover:bg-slate-700 text-slate-300 rounded text-[11px] font-semibold"
                      >
                        Cancelar
                      </button>
                    </div>
                  </div>
                ) : (
                  c.cuerpo && (
                    <p className="text-xs text-slate-200 leading-relaxed break-words whitespace-pre-wrap">
                      {renderTextoConMenciones(c.cuerpo, usuariosSistema)}
                    </p>
                  )
                )}

                {puedeModificar(c) && !enEdicion && (
                  <div className="flex gap-3 text-[11px] font-semibold">
                    <button
                      type="button"
                      onClick={() => {
                        setEditando({ id: c.id, texto: c.cuerpo || '', mencionados: [] })
                        setMencionActivaEdicion(null)
                      }}
                      className="text-slate-400 hover:text-white"
                    >
                      {c.cuerpo ? 'Editar' : '+ Agregar mensaje'}
                    </button>
                    <button type="button" onClick={() => eliminar(c)} className="text-slate-400 hover:text-rose-400">
                      Eliminar
                    </button>
                  </div>
                )}
              </div>
            )
          })
        )}
      </div>

      {lightbox && (
        <ImageLightbox
          images={lightbox.urls.map((url) => ({ url }))}
          initialIndex={lightbox.index}
          onClose={() => setLightbox(null)}
        />
      )}
    </div>
  )
}
