import api from './api'
import {
  setAuthCookie,
  getAuthCookie,
  clearAuthCookie,
  safeStorageGet,
  safeStorageSet,
  safeStorageRemove,
} from './authCookie'

export interface User {
  id: number
  name: string
  email: string
  role: 'admin' | 'supervisor' | 'operator' | 'user' | 'vendedor' | 'disenador' | 'disenadora' | 'encargado' | 'encargada' | 'operario'
  role_label: string
  role_id?: number
  notificaciones_habilitadas?: string[]
  created_at: string
}

export interface LoginResponse {
  message: string
  user: User
  token: string
}

// ── Iniciar sesión ─────────────────────────────────────────────
export async function login(
  email: string,
  password: string
): Promise<LoginResponse> {
  const { data } = await api.post<LoginResponse>('/auth/login', {
    email,
    password,
  })

  // Persistir token en cookie (para middleware SSR) y localStorage (para client)
  setAuthCookie(data.token)
  safeStorageSet('auth_token', data.token)
  safeStorageSet('auth_user', JSON.stringify(data.user))

  return data
}

// ── Registrar usuario ───────────────────────────────────────────
export async function register(
  name: string,
  email: string,
  password: string
): Promise<LoginResponse> {
  const { data } = await api.post<LoginResponse>('/auth/register', {
    name,
    email,
    password,
  })

  // Persistir token en cookie y localStorage
  setAuthCookie(data.token)
  safeStorageSet('auth_token', data.token)
  safeStorageSet('auth_user', JSON.stringify(data.user))

  return data
}

// ── Cerrar sesión ──────────────────────────────────────────────
export async function logout(): Promise<void> {
  try {
    await api.post('/auth/logout')
  } catch {
    // Si falla el servidor, igual limpiamos localmente
  } finally {
    clearAuthCookie()
    safeStorageRemove('auth_token')
    safeStorageRemove('auth_user')
  }
}

// ── Obtener usuario actual desde la API ───────────────────────
export async function fetchMe(): Promise<User> {
  const { data } = await api.get<{ user: User }>('/auth/me')
  return data.user
}

// ── Obtener todos los usuarios desde la API ───────────────────
export async function fetchUsers(): Promise<User[]> {
  const { data } = await api.get<{ users: User[] }>('/users')
  return data.users
}

// ── Helpers locales ────────────────────────────────────────────
export function getStoredUser(): User | null {
  if (typeof window === 'undefined') return null
  try {
    const raw = safeStorageGet('auth_user')
    return raw ? (JSON.parse(raw) as User) : null
  } catch {
    return null
  }
}

export function getToken(): string | null {
  if (typeof window === 'undefined') return null
  return safeStorageGet('auth_token') || getAuthCookie()
}

export function isAuthenticated(): boolean {
  return !!getToken()
}

export const ROLE_COLORS: Record<string, string> = {
  admin: '#EF4444',
  supervisor: '#B91C1C',
  operator: '#16A34A',
  user: '#475569',
  vendedor: '#3B82F6',   // Azul
  disenador: '#EC4899',  // Rosa
  disenadora: '#EC4899', // Rosa
  encargado: '#8B5CF6',  // Violeta
  encargada: '#8B5CF6',  // Violeta
  operario: '#10B981',   // Esmeralda
}
