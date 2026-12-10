import { redirect } from 'next/navigation'

/**
 * El historial de producción ahora es una pestaña de la vista Producción.
 * Esta ruta queda para no romper enlaces guardados.
 */
export default function HistorialRedirect() {
  redirect('/dashboard/produccion?tab=historial')
}
