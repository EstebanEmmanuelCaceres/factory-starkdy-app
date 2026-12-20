'use client'

import { useEffect } from 'react'

/**
 * Handshake con el admin de Tiendanube (Nexo).
 *
 * Cuando la app se abre dentro del admin de Tiendanube (iframe), el admin espera que la
 * página llame a connect() y después a iAmReady(); si no, muestra "Se produjo un error en
 * la aplicación". Fuera del iframe (uso normal del ERP) no hace nada.
 *
 * El clientId es el ID de la app en el Portal de Partners de Tiendanube
 * (NEXT_PUBLIC_TIENDANUBE_APP_ID, se incrusta en el build).
 */
export default function TiendanubeNexo() {
  useEffect(() => {
    let enIframe = false
    try {
      enIframe = window.self !== window.top
    } catch {
      enIframe = true
    }
    if (!enIframe) return

    const clientId = process.env.NEXT_PUBLIC_TIENDANUBE_APP_ID
    if (!clientId) {
      console.warn('[Nexo] Falta NEXT_PUBLIC_TIENDANUBE_APP_ID: no se conecta con el admin de Tiendanube.')
      return
    }

    let cancelado = false

    // Import dinámico: Nexo usa window/postMessage, así no entra en el render del servidor.
    import('@tiendanube/nexo')
      .then(({ create, connect, iAmReady }) => {
        if (cancelado) return
        const nexo = create({ clientId, log: process.env.NODE_ENV !== 'production' })
        return connect(nexo).then(() => {
          if (!cancelado) iAmReady(nexo)
        })
      })
      .catch((error) => {
        if (!cancelado) {
          console.error('[Nexo] No se pudo conectar con el admin de Tiendanube:', error)
        }
      })

    return () => {
      cancelado = true
    }
  }, [])

  return null
}
