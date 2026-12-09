import type { ResponsableEtapa } from '@/lib/responsable_etapas'

export const TASK_TYPE_COLORS = [
  '#3b82f6', // blue-500
  '#10b981', // emerald-500
  '#f59e0b', // amber-500
  '#a855f7', // purple-500
  '#ec4899', // pink-500
  '#06b6d4', // cyan-500
  '#f97316', // orange-500
  '#6366f1', // indigo-500
  '#14b8a6', // teal-500
  '#eab308', // yellow-500
  '#ef4444', // red-500
  '#84cc16', // lime-500
]

export const OTHERS_COLOR = '#64748b' // slate-500

export function getTaskCompletionIso(task: ResponsableEtapa): string | null {
  return task.fecha_fin || task.updated_at || null
}

export function getTaskCompletionDateKey(task: ResponsableEtapa): string | null {
  const iso = getTaskCompletionIso(task)
  if (!iso) return null
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) {
    return iso.slice(0, 10)
  }
  const year = d.getFullYear()
  const month = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

export function getTaskCompletionTimestamp(task: ResponsableEtapa): number {
  const iso = getTaskCompletionIso(task)
  if (!iso) return 0
  const ts = new Date(iso).getTime()
  return Number.isNaN(ts) ? 0 : ts
}

export function getTaskDurationMinutes(task: ResponsableEtapa): number | null {
  if (!task.fecha_inicio || !task.fecha_fin) return null
  const start = new Date(task.fecha_inicio).getTime()
  const end = new Date(task.fecha_fin).getTime()
  if (Number.isNaN(start) || Number.isNaN(end) || end < start) return null
  return Math.round((end - start) / 60000)
}

export function formatDuration(minutes: number | null): string {
  if (minutes === null) return '—'
  if (minutes < 1) return '< 1 min'
  if (minutes < 60) return `${minutes} min`
  const hours = Math.floor(minutes / 60)
  const remMinutes = minutes % 60
  if (hours < 24) {
    return remMinutes > 0 ? `${hours}h ${remMinutes}m` : `${hours}h`
  }
  const days = Math.floor(hours / 24)
  const remHours = hours % 24
  return remHours > 0 ? `${days}d ${remHours}h` : `${days}d`
}

export function getTaskTypeName(task: ResponsableEtapa): string {
  const name = task.etapa?.nombre?.trim()
  return name && name.length > 0 ? name : 'Sin etapa'
}

export function getTaskCategories(task: ResponsableEtapa): { id: number; nombre: string }[] {
  return task.etapa?.categorias || []
}

export function getClientName(task: ResponsableEtapa): string {
  return (
    task.pedido?.cliente?.nombre_empresa ||
    task.pedido?.cliente?.nombre_cliente ||
    'Sin cliente'
  )
}

export function getProductName(task: ResponsableEtapa): string {
  return task.etapa?.producto?.nombre || 'Producto'
}

export function getOperatorName(task: ResponsableEtapa): string {
  return task.user?.name || 'Sin asignar'
}

export function getOrderCode(task: ResponsableEtapa): string {
  if (task.pedido?.codigo) return task.pedido.codigo
  const id = task.pedido?.id ?? task.pedido_id
  return id ? `#${id}` : '—'
}

export function getInitials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean)
  if (parts.length === 0) return '?'
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase()
  return `${parts[0][0]}${parts[1][0]}`.toUpperCase()
}

export function formatShortDate(dateKey: string): string {
  const parts = dateKey.split('-')
  if (parts.length !== 3) return dateKey
  return `${parts[2]}/${parts[1]}`
}

export function formatFullDate(dateKey: string): string {
  const parts = dateKey.split('-')
  if (parts.length !== 3) return dateKey
  return `${parts[2]}/${parts[1]}/${parts[0]}`
}

export function formatDateTimeParts(iso: string | null): { date: string; time: string } {
  if (!iso) return { date: 'N/A', time: '' }
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return { date: iso, time: '' }
  return {
    date: d.toLocaleDateString('es-AR', {
      day: '2-digit',
      month: '2-digit',
      year: 'numeric',
    }),
    time: d.toLocaleTimeString('es-AR', {
      hour: '2-digit',
      minute: '2-digit',
    }),
  }
}

export function buildTaskTypeColorMap(tasks: ResponsableEtapa[]): Map<string, string> {
  const counts = new Map<string, number>()
  for (const t of tasks) {
    const typeName = getTaskTypeName(t)
    counts.set(typeName, (counts.get(typeName) || 0) + 1)
  }

  const sortedTypes = Array.from(counts.entries())
    .sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0], 'es'))
    .map(([name]) => name)

  const colorMap = new Map<string, string>()
  sortedTypes.forEach((name, idx) => {
    colorMap.set(name, TASK_TYPE_COLORS[idx % TASK_TYPE_COLORS.length])
  })
  return colorMap
}

export function getIsoWeekStartKey(dateKey: string): string {
  const [y, m, d] = dateKey.split('-').map(Number)
  if (!y || !m || !d) return dateKey
  const date = new Date(y, m - 1, d)
  const day = date.getDay()
  const diff = day === 0 ? -6 : 1 - day // Lunes como inicio de semana
  date.setDate(date.getDate() + diff)
  const wy = date.getFullYear()
  const wm = String(date.getMonth() + 1).padStart(2, '0')
  const wd = String(date.getDate()).padStart(2, '0')
  return `${wy}-${wm}-${wd}`
}

function escapeCsvCell(value: string | number | null | undefined): string {
  const str = value === null || value === undefined ? '' : String(value)
  if (str.includes(',') || str.includes('"') || str.includes('\n')) {
    return `"${str.replace(/"/g, '""')}"`
  }
  return str
}

export function exportHistorialToCsv(tasks: ResponsableEtapa[], filenamePrefix = 'historial-produccion'): void {
  const headers = [
    'Pedido',
    'Cliente / Empresa',
    'Producto',
    'Cantidad',
    'Tipo de Tarea / Etapa',
    'Categorías',
    'Operario',
    'Inicio',
    'Finalización',
    'Duración (min)',
  ]

  const rows = tasks.map((task) => {
    const durationMin = getTaskDurationMinutes(task)
    const startParts = formatDateTimeParts(task.fecha_inicio)
    const endParts = formatDateTimeParts(getTaskCompletionIso(task))
    const cats = getTaskCategories(task).map((c) => c.nombre).join(' / ')

    return [
      getOrderCode(task),
      getClientName(task),
      getProductName(task),
      task.cantidad_producto ?? '',
      getTaskTypeName(task),
      cats,
      getOperatorName(task),
      task.fecha_inicio ? `${startParts.date} ${startParts.time}`.trim() : '',
      `${endParts.date} ${endParts.time}`.trim(),
      durationMin ?? '',
    ]
      .map(escapeCsvCell)
      .join(',')
  })

  const csvContent = '\uFEFF' + [headers.map(escapeCsvCell).join(','), ...rows].join('\n')
  const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  const today = new Date().toISOString().slice(0, 10)
  link.href = url
  link.setAttribute('download', `${filenamePrefix}-${today}.csv`)
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}
