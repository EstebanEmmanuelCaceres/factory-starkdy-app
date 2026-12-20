import Cookies from 'js-cookie'

const AUTH_COOKIE_NAME = 'auth_token'
const AUTH_COOKIE_MAX_AGE_SECONDS = 7 * 24 * 60 * 60

export function setAuthCookie(token: string): void {
  if (typeof window === 'undefined') return

  if (window.location.protocol === 'https:') {
    document.cookie = `${AUTH_COOKIE_NAME}=${encodeURIComponent(token)}; path=/; max-age=${AUTH_COOKIE_MAX_AGE_SECONDS}; SameSite=None; Secure; Partitioned`
    return
  }

  Cookies.set(AUTH_COOKIE_NAME, token, {
    expires: 7,
    sameSite: 'lax',
    path: '/',
  })
}

export function getAuthCookie(): string | null {
  if (typeof window === 'undefined') return null
  return Cookies.get(AUTH_COOKIE_NAME) || null
}

export function clearAuthCookie(): void {
  if (typeof window === 'undefined') return

  Cookies.remove(AUTH_COOKIE_NAME, { path: '/' })

  if (window.location.protocol === 'https:') {
    document.cookie = `${AUTH_COOKIE_NAME}=; path=/; max-age=0; SameSite=None; Secure; Partitioned`
  }
}

export function safeStorageGet(key: string): string | null {
  if (typeof window === 'undefined') return null
  try {
    return localStorage.getItem(key)
  } catch {
    return null
  }
}

export function safeStorageSet(key: string, value: string): void {
  if (typeof window === 'undefined') return
  try {
    localStorage.setItem(key, value)
  } catch {
    // Contextos de iframe de terceros restringidos (p. ej. Safari) pueden bloquear localStorage
  }
}

export function safeStorageRemove(key: string): void {
  if (typeof window === 'undefined') return
  try {
    localStorage.removeItem(key)
  } catch {
    // Contextos de iframe de terceros restringidos (p. ej. Safari) pueden bloquear localStorage
  }
}
