'use client'

import RoleGuard from '@/components/RoleGuard'
import NotificacionesConfigPanel from '@/components/NotificacionesConfigPanel'

export default function NotificacionesConfiguracionPage() {
  return (
    <RoleGuard allowedRoles={['admin']}>
      <div className="dashboard-container">
        <NotificacionesConfigPanel />
      </div>
    </RoleGuard>
  )
}
