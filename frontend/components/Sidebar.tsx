'use client'

import { usePathname, useRouter } from 'next/navigation'
import { logout, type User, ROLE_COLORS } from '@/lib/auth'



// ── Íconos de navegación (SVG inline) ─────────────────────────────
const Icons = {
  dashboard: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <rect x="3" y="3" width="7" height="7" /><rect x="14" y="3" width="7" height="7" />
      <rect x="14" y="14" width="7" height="7" /><rect x="3" y="14" width="7" height="7" />
    </svg>
  ),
  products: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
      <polyline points="3.27 6.96 12 12.01 20.73 6.96" />
      <line x1="12" y1="22.08" x2="12" y2="12" />
    </svg>
  ),
  customers: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
      <circle cx="9" cy="7" r="4" />
      <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
      <path d="M16 3.13a4 4 0 0 1 0 7.75" />
    </svg>
  ),
  logout: () => (
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
      <polyline points="16 17 21 12 16 7" /><line x1="21" y1="12" x2="9" y2="12" />
    </svg>
  ),
  orders: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2" />
      <rect x="8" y="2" width="8" height="4" rx="1" ry="1" />
      <line x1="9" y1="12" x2="15" y2="12" />
      <line x1="9" y1="16" x2="15" y2="16" />
      <line x1="9" y1="8" x2="10" y2="8" />
    </svg>
  ),
  saldos: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <line x1="12" y1="1" x2="12" y2="23"></line>
      <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
    </svg>
  ),
  users: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
      <circle cx="9" cy="7" r="4" />
      <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
      <path d="M16 3.13a4 4 0 0 1 0 7.75" />
    </svg>
  ),
  categories: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z" />
      <line x1="7" y1="7" x2="7.01" y2="7" />
    </svg>
  ),
  despacho: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <rect x="1" y="3" width="15" height="13" />
      <polygon points="16 8 20 8 23 11 23 16 16 16 16 8" />
      <circle cx="5.5" cy="18.5" r="2.5" />
      <circle cx="18.5" cy="18.5" r="2.5" />
    </svg>
  ),
  comandos: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <polyline points="4 17 10 11 4 5" />
      <line x1="12" y1="19" x2="20" y2="19" />
    </svg>
  ),
  campanias: () => (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M3 11l18-5v12L3 14v-3z" />
      <path d="M11.6 16.8a3 3 0 1 1-5.8-1.6" />
    </svg>
  ),
}

// ── Estructura de navegación ───────────────────────────────────────
const NAV_SECTIONS = [
  {
    label: 'Principal',
    items: [
      { id: 'dashboard', label: 'Dashboard', href: '/dashboard', Icon: Icons.dashboard, available: true, roles: ['admin', 'supervisor', 'encargado', 'vendedor', 'disenador', 'disenadora'] },
      { id: 'productos', label: 'Productos', href: '/dashboard/productos', Icon: Icons.products, available: true, roles: ['admin'] },
      { id: 'categorias', label: 'Categorías', href: '/dashboard/categorias', Icon: Icons.categories, available: true, roles: ['admin'] },
      { id: 'clientes', label: 'Clientes', href: '/dashboard/clientes', Icon: Icons.customers, available: true, roles: ['admin', 'encargado', 'vendedor', 'disenador', 'disenadora'] },
      { id: 'pedidos', label: 'Pedidos', href: '/dashboard/pedidos', Icon: Icons.orders, available: true, roles: ['admin', 'supervisor', 'encargado', 'vendedor', 'disenador', 'disenadora', 'operario', 'operator'] },
      { id: 'despacho', label: 'Despacho', href: '/dashboard/despacho', Icon: Icons.despacho, available: true, roles: ['admin', 'encargado', 'vendedor'] },
      { id: 'usuarios', label: 'Usuarios', href: '/dashboard/usuarios', Icon: Icons.users, available: true, roles: ['admin'] },
      { id: 'cobros', label: 'Cobros', href: '/dashboard/cobros', Icon: Icons.saldos, available: true, roles: ['admin'] },
      { id: 'campanias', label: 'Campañas', href: '/dashboard/campanias', Icon: Icons.campanias, available: true, roles: ['admin'] },
      { id: 'comandos', label: 'Comandos', href: '/dashboard/comandos', Icon: Icons.comandos, available: true, roles: ['admin'] },
      { id: 'saldos', label: 'Saldos Pendientes', href: '/dashboard/saldos', Icon: Icons.saldos, available: true, roles: ['vendedor', 'admin', 'encargado', 'encargada', 'supervisor'] },
      { id: 'tareas', label: 'Mis Tareas', href: '/dashboard/tareas', Icon: Icons.orders, available: true, roles: ['operario', 'operator', 'admin', 'supervisor', 'encargado', 'disenador', 'disenadora'] },
      { id: 'produccion', label: 'Producción', href: '/dashboard/produccion', Icon: Icons.orders, available: true, roles: ['operario', 'operator', 'admin', 'supervisor', 'encargado', 'disenador', 'disenadora'] }
    ]
  }
]

// ── Initials del usuario ───────────────────────────────────────────
function getInitials(name: string) {
  return name
    .split(' ')
    .slice(0, 2)
    .map((n) => n[0])
    .join('')
    .toUpperCase()
}

// ─────────────────────────────────────────────────────────────────
interface SidebarProps {
  user: User | null
  isOpen?: boolean
  onClose?: () => void
}

export default function Sidebar({ user, isOpen = false, onClose }: SidebarProps) {
  const pathname = usePathname()
  const router = useRouter()

  const handleLogout = async () => {
    if (onClose) onClose()
    await logout()
    router.push('/login')
  }

  return (
    <>
      {/* Backdrop overlay para mobile */}
      {isOpen && (
        <div
          className="fixed inset-0 z-40 bg-slate-950/70 backdrop-blur-sm lg:hidden transition-opacity animate-in fade-in duration-200"
          onClick={onClose}
          aria-hidden="true"
        />
      )}

      <nav
        className={`sidebar fixed top-0 bottom-0 left-0 w-[240px] bg-slate-900 border-r border-slate-800 flex flex-col z-50 transition-transform duration-300 ease-in-out lg:translate-x-0 ${isOpen ? 'translate-x-0 shadow-2xl' : '-translate-x-full lg:translate-x-0'
          }`}
        aria-label="Navegación principal"
      >
        {/* Logo y Botón de Cierre en Mobile */}
        <div className="sidebar-logo flex items-center justify-between px-4 py-4 border-b border-slate-800">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/logo.png" alt="Logo" className="sidebar-logo-img h-6 w-auto" />
          {onClose && (
            <button
              type="button"
              onClick={onClose}
              className="lg:hidden text-slate-400 hover:text-white p-1.5 rounded-lg hover:bg-slate-800 transition"
              title="Cerrar menú"
              aria-label="Cerrar menú"
            >
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                <line x1="18" y1="6" x2="6" y2="18" />
                <line x1="6" y1="6" x2="18" y2="18" />
              </svg>
            </button>
          )}
        </div>

        {/* Navegación */}
        {NAV_SECTIONS.map((section) => (
          <div key={section.label} className="sidebar-section">
            <div className="sidebar-section-label">{section.label}</div>
            {section.items.map((item: any) => {
              // Filtrar ítems de navegación según el rol del usuario
              if (item.roles && (!user || !item.roles.includes(user.role))) {
                return null
              }
              const isActive = pathname === item.href
              return (
                <button
                  key={item.id}
                  id={`nav-${item.id}`}
                  className={`nav-item ${isActive ? 'active' : ''}`}
                  onClick={() => {
                    if (item.available) {
                      if (onClose) onClose()
                      router.push(item.href)
                    }
                  }}
                  style={{ width: '100%', textAlign: 'left', opacity: item.available ? 1 : 0.55 }}
                  title={item.available ? item.label : `${item.label} — próximamente`}
                >
                  <span className="nav-icon">
                    <item.Icon />
                  </span>
                  {item.label}
                  {!item.available && (
                    <span className="nav-badge">Pronto</span>
                  )}
                </button>
              )
            })}
          </div>
        ))}

        {/* Footer — usuario */}
        <div className="sidebar-footer">
          {user ? (
            <div className="user-card">
              <div
                className="user-avatar"
                style={{ background: `linear-gradient(135deg, ${ROLE_COLORS[user.role] ?? 'var(--blue)'}, rgba(0,0,0,0.4))` }}
              >
                {getInitials(user.name)}
              </div>
              <div className="user-info">
                <div className="user-name">{user.name}</div>
                <span className={`user-role-badge role-${user.role}`}>
                  {user.role_label}
                </span>
              </div>
              <button
                id="sidebar-logout-btn"
                className="logout-btn"
                onClick={handleLogout}
                title="Cerrar sesión"
                aria-label="Cerrar sesión"
              >
                <Icons.logout />
              </button>
            </div>
          ) : (
            <div className="user-card" style={{ opacity: 0.5 }}>
              <div className="user-avatar" style={{ background: 'var(--border)' }}>?</div>
              <div className="user-info">
                <div className="user-name">Cargando...</div>
              </div>
            </div>
          )}
        </div>
      </nav>
    </>
  )
}
