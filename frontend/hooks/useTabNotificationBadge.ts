'use client'

import { useEffect, useRef } from 'react'

const BASE_ICON_HREF = '/icon.png?v=2'
const TITLE_PREFIX_REGEX = /^\(\d+\+?\)\s+/

function setFaviconHref(href: string) {
  let links = Array.from(
    document.querySelectorAll<HTMLLinkElement>("link[rel~='icon']")
  )
  if (links.length === 0) {
    const link = document.createElement('link')
    link.rel = 'icon'
    document.head.appendChild(link)
    links = [link]
  }
  links.forEach((link) => {
    link.type = 'image/png'
    link.href = href
  })
}

function drawFaviconWithBadge(img: HTMLImageElement, count: number): string | null {
  const size = 64
  const canvas = document.createElement('canvas')
  canvas.width = size
  canvas.height = size
  const ctx = canvas.getContext('2d')
  if (!ctx) return null

  // Dibuja el logo circular SD base a tamaño completo
  if (img.naturalWidth > 0 && img.naturalHeight > 0) {
    ctx.drawImage(img, 0, 0, size, size)
  }

  // Círculo rojo estilo WhatsApp/Facebook en la esquina superior derecha
  const badgeRadius = 19
  const cx = size - badgeRadius - 1
  const cy = badgeRadius + 1

  ctx.beginPath()
  ctx.arc(cx, cy, badgeRadius, 0, Math.PI * 2)
  ctx.fillStyle = '#ef4444'
  ctx.fill()
  ctx.lineWidth = 4
  ctx.strokeStyle = '#ffffff'
  ctx.stroke()

  // Número adentro del círculo (1..9 o 9+)
  const label = count > 9 ? '9+' : String(count)
  ctx.fillStyle = '#ffffff'
  ctx.font = `bold ${count > 9 ? 18 : 23}px sans-serif`
  ctx.textAlign = 'center'
  ctx.textBaseline = 'middle'
  ctx.fillText(label, cx, cy + 1)

  return canvas.toDataURL('image/png')
}

/**
 * Actualiza el título de la pestaña (`(N) ...`) y dibuja un círculo rojo
 * con contador sobre el favicon cuando hay notificaciones sin leer.
 */
export function useTabNotificationBadge(unreadCount: number, baseTitle?: string) {
  const baseImageRef = useRef<HTMLImageElement | null>(null)

  // 1. Título de la pestaña
  useEffect(() => {
    if (typeof document === 'undefined') return
    const cleanTitle = (baseTitle || document.title).replace(TITLE_PREFIX_REGEX, '')
    document.title = unreadCount > 0 ? `(${unreadCount > 99 ? '99+' : unreadCount}) ${cleanTitle}` : cleanTitle
  }, [unreadCount, baseTitle])

  // 2. Favicon con círculo rojo
  useEffect(() => {
    if (typeof document === 'undefined') return

    if (unreadCount <= 0) {
      setFaviconHref(BASE_ICON_HREF)
      return
    }

    let cancelled = false

    const applyBadge = (img: HTMLImageElement) => {
      if (cancelled) return
      const dataUrl = drawFaviconWithBadge(img, unreadCount)
      if (dataUrl) setFaviconHref(dataUrl)
    }

    if (baseImageRef.current?.complete) {
      applyBadge(baseImageRef.current)
    } else {
      const img = new Image()
      img.crossOrigin = 'anonymous'
      img.onload = () => {
        baseImageRef.current = img
        applyBadge(img)
      }
      img.onerror = () => {
        // Si fallara la carga de la imagen, igual dibujamos el círculo sobre fondo oscuro
        applyBadge(img)
      }
      img.src = BASE_ICON_HREF
    }

    return () => {
      cancelled = true
    }
  }, [unreadCount])
}
