'use client'

import { useEffect, useState } from 'react'
import Sidebar from '@/components/Sidebar'
import Header from '@/components/Header'
import NotificationEntityModalHost from '@/components/NotificationEntityModalHost'
import { getStoredUser, fetchMe, type User } from '@/lib/auth'

export default function DashboardLayout({
  children,
}: {
  children: React.ReactNode
}) {
  const [user, setUser] = useState<User | null>(null)
  const [isMobileSidebarOpen, setIsMobileSidebarOpen] = useState(false)

  useEffect(() => {
    // Cargar usuario desde localStorage primero (instantáneo)
    const stored = getStoredUser()
    if (stored) setUser(stored)

    // Refrescar datos del usuario (incluye notificaciones_habilitadas) desde la API
    let active = true
    fetchMe()
      .then((freshUser) => {
        if (!active) return
        setUser(freshUser)
        try {
          localStorage.setItem('auth_user', JSON.stringify(freshUser))
        } catch {
          // Ignorar errores de almacenamiento
        }
      })
      .catch(() => {
        // Si falla momentáneamente, conservar el usuario almacenado
      })

    return () => {
      active = false
    }
  }, [])

  return (
    <div className="dashboard-layout min-h-screen bg-slate-950 text-slate-100 flex">
      <Sidebar
        user={user}
        isOpen={isMobileSidebarOpen}
        onClose={() => setIsMobileSidebarOpen(false)}
      />
      <div className="dashboard-main flex-1 flex flex-col min-h-screen w-full min-w-0 transition-all duration-200">
        <Header
          user={user}
          onToggleSidebar={() => setIsMobileSidebarOpen((prev) => !prev)}
        />
        <main className="page-content flex-1 p-4 xs:p-5 sm:p-6 lg:p-8">
          {children}
        </main>
      </div>
      <NotificationEntityModalHost user={user} />
    </div>
  )
}
