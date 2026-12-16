'use client'

import { useEffect, useState, useRef } from 'react'
import {
  AlertTriangle,
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  CalendarClock,
  Check,
  ClipboardList,
  Flame,
  Lock,
  Play,
  RotateCcw,
  Search,
  Square,
  User as UserIcon,
  X
} from 'lucide-react'
import { useModalContext } from '@/components/Modal/context/ModalContext'
import { Modal } from '@/components/Modal/Modal'
import RoleGuard from '@/components/RoleGuard'
import TasksByCategoryBox from '@/components/TasksByCategoryBox'
import Pagination from '@/components/Pagination'
import {
  fetchOperarioTasks,
  startOperarioTask,
  cancelOperarioTask,
  completeOperarioTask,
  type OperarioTaskSortBy,
  type OperarioTaskSortDir
} from '@/lib/operario_tasks'
import { type ResponsableEtapa } from '@/lib/responsable_etapas'
import { fetchCategorias, type Categoria } from '@/lib/entities/categorias'
import { getStoredUser, fetchUsers, type User } from '@/lib/auth'
import { type Pedido } from '@/lib/pedidos'
import PedidoDetailModal from '@/components/PedidoDetailModal'
import PedidoThumbnail from '@/components/PedidoThumbnail'

const COMPLETE_TASK_MODAL_ID = 'tarea-completar'

// Filtros rápidos que se activan desde las tarjetas de resumen
type QuickFilter = 'vencidas' | 'hoy' | 'alta' | null

// Fecha de creación que se muestra en la tabla: la del pedido, o la de la tarea si no la tiene
const getTaskCreatedAt = (t: ResponsableEtapa) => new Date(t.pedido?.created_at || t.created_at).getTime() || 0

// Fecha con formato "D/M" (por ejemplo: 1/9, sin el año)
const formatTaskDate = (dateVal?: string | null) => {
  if (!dateVal) return '-'
  const d = new Date(dateVal)
  if (isNaN(d.getTime())) return '-'
  return `${d.getDate()}/${d.getMonth() + 1}`
}

// Parseo seguro de fecha_entrega (YYYY-MM-DD en hora local para evitar corrimiento de día por UTC)
const parseDueDate = (dateVal?: string | null): Date | null => {
  if (!dateVal) return null
  const normalized = /^\d{4}-\d{2}-\d{2}$/.test(dateVal) ? `${dateVal}T00:00:00` : dateVal
  const d = new Date(normalized)
  return isNaN(d.getTime()) ? null : d
}

const formatDueDate = (dateVal?: string | null): string | null => {
  const d = parseDueDate(dateVal)
  if (!d) return null
  return d.toLocaleDateString('es-AR', {
    day: '2-digit',
    month: 'short',
    year: 'numeric'
  })
}

const startOfToday = () => {
  const d = new Date()
  d.setHours(0, 0, 0, 0)
  return d
}

const DAY_MS = 24 * 60 * 60 * 1000

type DueState = 'none' | 'overdue' | 'today' | 'soon' | 'ok'

// Estado de vencimiento de la tarea respecto de hoy (días enteros, hora local)
const getDueInfo = (t: ResponsableEtapa): { state: DueState; days: number } => {
  const due = parseDueDate(t.pedido?.fecha_entrega)
  if (!due) return { state: 'none', days: 0 }
  const dueDay = new Date(due)
  dueDay.setHours(0, 0, 0, 0)
  const days = Math.round((dueDay.getTime() - startOfToday().getTime()) / DAY_MS)
  if (days < 0) return { state: 'overdue', days }
  if (days === 0) return { state: 'today', days }
  if (days <= 2) return { state: 'soon', days }
  return { state: 'ok', days }
}

const getDueRelativeLabel = (state: DueState, days: number) => {
  if (state === 'overdue') return days === -1 ? 'Venció ayer' : `Venció hace ${Math.abs(days)} días`
  if (state === 'today') return 'Vence hoy'
  if (days === 1) return 'Vence mañana'
  return `En ${days} días`
}

const isHighPriority = (t: ResponsableEtapa) => t.pedido?.prioridad === 'alta'

const sortTasksList = (
  list: ResponsableEtapa[],
  sortBy: OperarioTaskSortBy,
  sortDir: OperarioTaskSortDir
): ResponsableEtapa[] => {
  const copy = [...list]
  return copy.sort((a, b) => {
    if (sortBy === 'fecha_entrega') {
      const aDate = parseDueDate(a.pedido?.fecha_entrega)
      const bDate = parseDueDate(b.pedido?.fecha_entrega)
      if (!aDate && !bDate) return getTaskCreatedAt(a) - getTaskCreatedAt(b) || a.id - b.id
      if (!aDate) return 1
      if (!bDate) return -1
      const diff = sortDir === 'asc' ? aDate.getTime() - bDate.getTime() : bDate.getTime() - aDate.getTime()
      return diff || getTaskCreatedAt(a) - getTaskCreatedAt(b) || a.id - b.id
    }
    const diff = sortDir === 'asc' ? getTaskCreatedAt(a) - getTaskCreatedAt(b) : getTaskCreatedAt(b) - getTaskCreatedAt(a)
    return diff || (sortDir === 'asc' ? a.id - b.id : b.id - a.id)
  })
}

// Los pedidos de prioridad alta van siempre arriba (respetando el orden elegido dentro de cada grupo)
const highPriorityFirst = (list: ResponsableEtapa[]) => [
  ...list.filter(isHighPriority),
  ...list.filter((t) => !isHighPriority(t))
]

// Obtener la URL de miniatura del pedido o producto
const getTaskCoverUrl = (task: ResponsableEtapa) => {
  const pedido = task.pedido
  return (
    pedido?.imagen_principal?.url ||
    pedido?.imagenes?.find((img) => img.es_principal)?.url ||
    pedido?.imagenes?.[0]?.url ||
    pedido?.productos?.find((prod) => prod.imagen_principal?.url)?.imagen_principal?.url ||
    pedido?.productos?.[0]?.imagen_principal?.url ||
    pedido?.productos?.[0]?.imagenes?.[0]?.url ||
    (task.etapa as any)?.producto?.imagen_principal?.url ||
    (task.etapa as any)?.producto?.imagenes?.[0]?.url ||
    null
  )
}

const getClientName = (t: ResponsableEtapa) =>
  t.pedido?.cliente?.nombre_empresa || t.pedido?.cliente?.nombre_cliente || 'N/A'

// Padding de las celdas de las tablas de escritorio (un poco más de aire en pantallas grandes)
const CELL_FIRST = 'pl-4 pr-3 2xl:pl-6 2xl:pr-4 py-3 2xl:py-4'
const CELL_MID = 'px-3 2xl:px-4 py-3 2xl:py-4'
const CELL_LAST = 'pl-3 pr-4 2xl:pl-4 2xl:pr-6 py-3 2xl:py-4'

// Minúsculas y sin tildes, para que "diseno" encuentre "Diseño"
const normalizeText = (text: string) =>
  text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')

// Busca en empresa, cliente, N° / código de pedido, producto y etapa
const taskMatchesSearch = (t: ResponsableEtapa, query: string) => {
  const q = normalizeText(query.trim().replace(/^#/, ''))
  if (!q) return true

  const campos = [
    t.pedido?.cliente?.nombre_empresa,
    t.pedido?.cliente?.nombre_cliente,
    t.pedido?.id?.toString(),
    t.pedido?.codigo,
    t.etapa?.producto?.nombre,
    t.etapa?.nombre,
  ]
  return campos.some((campo) => campo && normalizeText(campo).includes(q))
}

// Categorías asociadas a la etapa de la tarea
const getTaskCategories = (t: ResponsableEtapa): Categoria[] =>
  t.etapa?.categorias ??
  (t as any).etapa_producto?.etapa?.categorias ??
  t.etapaProducto?.etapa?.categorias ??
  []

const taskMatchesCategory = (t: ResponsableEtapa, categoriaId: number | null) => {
  if (categoriaId === null) return true
  return getTaskCategories(t).some((cat) => Number(cat.id) === categoriaId)
}

const taskMatchesQuickFilter = (t: ResponsableEtapa, filter: QuickFilter) => {
  if (!filter) return true
  if (filter === 'alta') return isHighPriority(t)
  const { state } = getDueInfo(t)
  if (filter === 'vencidas') return state === 'overdue'
  return state === 'today'
}

// ── Piezas visuales reutilizables ──────────────────────────────────────────

type StatTone = 'neutral' | 'danger' | 'warning' | 'brand'

const STAT_TONES: Record<StatTone, { icon: string; value: string; active: string }> = {
  neutral: {
    icon: 'bg-slate-800 text-slate-200',
    value: 'text-white',
    active: 'border-slate-400 bg-slate-800/70'
  },
  danger: {
    icon: 'bg-rose-500/15 text-rose-400',
    value: 'text-rose-400',
    active: 'border-rose-500 bg-rose-500/10'
  },
  warning: {
    icon: 'bg-amber-500/15 text-amber-400',
    value: 'text-amber-400',
    active: 'border-amber-500 bg-amber-500/10'
  },
  brand: {
    icon: 'bg-[#D41515]/20 text-red-400',
    value: 'text-red-400',
    active: 'border-[#D41515] bg-[#D41515]/10'
  }
}

function StatTile({
  label,
  value,
  hint,
  icon,
  tone,
  active,
  onClick
}: {
  label: string
  value: number
  hint?: string
  icon: React.ReactNode
  tone: StatTone
  active: boolean
  onClick: () => void
}) {
  const t = STAT_TONES[tone]
  const isZero = value === 0 && tone !== 'neutral'
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={active}
      className={`group text-left flex items-center gap-3 rounded-xl border px-3 py-2.5 sm:px-4 sm:py-3 2xl:py-4 transition cursor-pointer ${
        active ? t.active : 'border-slate-800 bg-slate-950/60 hover:border-slate-700 hover:bg-slate-900'
      }`}
    >
      <span
        className={`shrink-0 w-9 h-9 sm:w-10 sm:h-10 2xl:w-12 2xl:h-12 rounded-lg flex items-center justify-center ${
          isZero ? 'bg-slate-800/60 text-slate-500' : t.icon
        }`}
      >
        {icon}
      </span>
      <span className="min-w-0">
        <span
          className={`block text-2xl sm:text-[1.7rem] 2xl:text-3xl font-extrabold leading-none tabular-nums ${
            isZero ? 'text-slate-500' : t.value
          }`}
        >
          {value}
        </span>
        <span className="block mt-1 text-[11px] sm:text-xs font-bold uppercase tracking-wider text-slate-400 leading-tight">
          {label}
        </span>
        {hint && <span className="hidden 2xl:block text-[11px] text-slate-500 truncate">{hint}</span>}
      </span>
    </button>
  )
}

function PriorityBadge({ className = '' }: { className?: string }) {
  return (
    <span
      className={`inline-flex items-center gap-1 whitespace-nowrap rounded-md bg-[#D41515] px-1.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-white shadow-sm shadow-red-900/50 ${className}`}
    >
      <Flame className="w-3 h-3" />
      Prioridad alta
    </span>
  )
}

function InProgressBadge() {
  return (
    <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-md border border-blue-500/50 bg-blue-950 px-1.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-blue-300">
      <span className="relative flex w-1.5 h-1.5">
        <span className="absolute inline-flex h-full w-full rounded-full bg-blue-400 opacity-75 animate-ping" />
        <span className="relative inline-flex w-1.5 h-1.5 rounded-full bg-blue-400" />
      </span>
      En curso
    </span>
  )
}

export default function TareasPage() {
  const [tasks, setTasks] = useState<ResponsableEtapa[]>([])
  const [operarios, setOperarios] = useState<User[]>([])
  const [categorias, setCategorias] = useState<Categoria[]>([])
  const [selectedUserId, setSelectedUserId] = useState<number | null>(null)
  const [selectedCategoriaId, setSelectedCategoriaId] = useState<number | null>(null)
  const [quickFilter, setQuickFilter] = useState<QuickFilter>(null)
  const [currentUser, setCurrentUser] = useState<User | null>(null)
  const { open: openModal, close: closeModal } = useModalContext()

  const [loading, setLoading] = useState(true)
  const [pendingTaskIds, setPendingTaskIds] = useState<Record<number, boolean>>({})
  const [error, setError] = useState('')
  const [errorToast, setErrorToast] = useState('')
  const [successMessage, setSuccessMessage] = useState('')
  const successTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null)
  const errorTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null)

  // Paginadores para Pendientes Activas y Pendientes Bloqueadas (30 tareas por página)
  const [activePage, setActivePage] = useState<number>(1)
  const [blockedPage, setBlockedPage] = useState<number>(1)
  const PAGE_SIZE = 30

  // Ordenamiento de la tabla (por defecto fecha de creación asc; soporta fecha_entrega asc/desc)
  const [sortBy, setSortBy] = useState<OperarioTaskSortBy>('created_at')
  const [sortDir, setSortDir] = useState<OperarioTaskSortDir>('asc')

  // Modales
  const [completingTask, setCompletingTask] = useState<ResponsableEtapa | null>(null)
  const [selectedPedido, setSelectedPedido] = useState<Pedido | null>(null)
  const orderChangedRef = useRef(false)

  // Buscador de tareas (filtra en el navegador, sin pedir nada al backend)
  const [searchQuery, setSearchQuery] = useState('')

  const setTaskPending = (id: number, isPending: boolean) => {
    setPendingTaskIds((prev) => {
      if (isPending) return { ...prev, [id]: true }
      const next = { ...prev }
      delete next[id]
      return next
    })
  }

  const resetPages = () => {
    setActivePage(1)
    setBlockedPage(1)
  }

  const handleSearchChange = (value: string) => {
    setSearchQuery(value)
    setActivePage(1)
  }

  const handleCategoriaSelect = (categoriaId: number | null) => {
    setSelectedCategoriaId(categoriaId)
    resetPages()
  }

  const handleQuickFilterToggle = (filter: QuickFilter) => {
    setQuickFilter((prev) => (prev === filter ? null : filter))
    resetPages()
  }

  const loadData = async (
    overrideUserId?: number | null,
    options?: {
      silent?: boolean
      resetPagination?: boolean
      sortBy?: OperarioTaskSortBy
      sortDir?: OperarioTaskSortDir
    }
  ) => {
    const {
      silent = false,
      resetPagination = true,
      sortBy: overrideSortBy,
      sortDir: overrideSortDir
    } = options || {}
    const effectiveSortBy = overrideSortBy ?? sortBy
    const effectiveSortDir = overrideSortDir ?? sortDir

    if (!silent) setLoading(true)
    setError('')
    if (resetPagination) resetPages()
    try {
      const user = getStoredUser()
      setCurrentUser(user)

      const [usersData, categoriasData] = await Promise.all([
        fetchUsers(),
        fetchCategorias().catch(() => [] as Categoria[])
      ])
      setOperarios(usersData)
      setCategorias(categoriasData)

      let targetUserId = overrideUserId !== undefined ? overrideUserId : selectedUserId
      if (user?.role === 'encargado') {
        targetUserId = user.id
        setSelectedUserId(user.id)
      } else if (targetUserId === null && user) {
        targetUserId = user.id
        setSelectedUserId(user.id)
      }

      const isPendingOrderTask = (t: ResponsableEtapa) => {
        const pState = t.pedido?.estado || (t.pedido as any)?.ultimo_estado?.estado
        return pState === 'pendiente'
      }

      const tasksData = await fetchOperarioTasks({
        ...(targetUserId ? { user_id: targetUserId } : {}),
        sort_by: effectiveSortBy,
        sort_dir: effectiveSortDir
      })
      const userTasks = user?.role === 'encargado' && user
        ? tasksData.filter(t => t.user_id === user.id)
        : tasksData

      setTasks(
        userTasks.filter(t => t.estado !== 'completado' && !isPendingOrderTask(t))
      )
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al cargar las tareas')
    } finally {
      if (!silent) setLoading(false)
    }
  }

  useEffect(() => {
    loadData()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const handleUserSelectChange = (userIdStr: string) => {
    const newId = userIdStr ? parseInt(userIdStr) : null
    setSelectedUserId(newId)
    resetPages()
    loadData(newId)
  }

  const handleToggleDueDateSort = () => {
    const nextSortBy: OperarioTaskSortBy = 'fecha_entrega'
    const nextSortDir: OperarioTaskSortDir =
      sortBy === 'fecha_entrega' && sortDir === 'asc' ? 'desc' : 'asc'
    setSortBy(nextSortBy)
    setSortDir(nextSortDir)
    resetPages()
    setTasks((prev) => sortTasksList(prev, nextSortBy, nextSortDir))
    loadData(undefined, {
      silent: true,
      resetPagination: true,
      sortBy: nextSortBy,
      sortDir: nextSortDir
    })
  }

  const showNotification = (message: string) => {
    if (successTimeoutRef.current) clearTimeout(successTimeoutRef.current)
    setSuccessMessage(message)
    successTimeoutRef.current = setTimeout(() => setSuccessMessage(''), 3000)
  }

  const showError = (message: string) => {
    if (errorTimeoutRef.current) clearTimeout(errorTimeoutRef.current)
    setError(message)
    setErrorToast(message)
    errorTimeoutRef.current = setTimeout(() => setErrorToast(''), 5000)
  }

  const isEncargado = currentUser?.role === 'encargado'
  const isManager = Boolean(currentUser && ['admin', 'supervisor'].includes(currentUser.role))

  const handleStartTask = async (id: number) => {
    const targetTask = tasks.find((t) => t.id === id)
    if (!targetTask || pendingTaskIds[id]) return

    const prevTask: ResponsableEtapa = { ...targetTask }
    const shouldAssignCurrentUser = Boolean(currentUser && (!targetTask.user_id || !isManager))
    const optimisticUserId = shouldAssignCurrentUser && currentUser ? currentUser.id : targetTask.user_id
    const optimisticUser = shouldAssignCurrentUser && currentUser ? currentUser : targetTask.user

    setError('')
    setErrorToast('')
    setTaskPending(id, true)

    // Actualización optimista inmediata en la vista sin recargar la tabla
    setTasks((prev) =>
      prev.map((t) =>
        t.id === id
          ? {
              ...t,
              estado: 'en_progreso',
              fecha_inicio: t.fecha_inicio || new Date().toISOString(),
              user_id: optimisticUserId,
              user: optimisticUser
            }
          : t
      )
    )

    try {
      const updated = await startOperarioTask(id)
      setTasks((prev) =>
        prev.map((t) => {
          if (t.id !== id) return t
          const resolvedUser =
            updated.user_id != null
              ? operarios.find((op) => op.id === updated.user_id) ||
                (currentUser?.id === updated.user_id ? currentUser : t.user)
              : undefined
          return {
            ...t,
            estado: updated.estado || 'en_progreso',
            fecha_inicio: updated.fecha_inicio ?? t.fecha_inicio,
            user_id: updated.user_id ?? t.user_id,
            user: resolvedUser ?? t.user
          }
        })
      )
      showNotification('Tarea iniciada correctamente.')
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : 'Error al iniciar la tarea'
      const isBlockedError = normalizeText(msg).includes('bloqueada')

      // Revertir o actualizar únicamente el campo/tarea en cuestión si falla la consulta
      setTasks((prev) =>
        prev.map((t) =>
          t.id === id
            ? {
                ...prevTask,
                estado: isBlockedError ? 'bloqueada' : prevTask.estado
              }
            : t
        )
      )
      showError(msg)
    } finally {
      setTaskPending(id, false)
    }
  }

  const handleCancelTask = async (id: number) => {
    if (!confirm('¿Estás seguro de que deseas cancelar esta tarea iniciada y restablecerla a pendiente?')) return
    const targetTask = tasks.find((t) => t.id === id)
    if (!targetTask || pendingTaskIds[id]) return

    const prevTask: ResponsableEtapa = { ...targetTask }
    setError('')
    setErrorToast('')
    setTaskPending(id, true)

    // Actualización optimista inmediata a pendiente
    setTasks((prev) =>
      prev.map((t) =>
        t.id === id
          ? {
              ...t,
              estado: 'pendiente',
              fecha_inicio: null
            }
          : t
      )
    )

    try {
      const updated = await cancelOperarioTask(id)
      setTasks((prev) =>
        prev.map((t) =>
          t.id === id
            ? {
                ...t,
                estado: updated.estado || 'pendiente',
                fecha_inicio: updated.fecha_inicio ?? null
              }
            : t
        )
      )
      showNotification('Tarea en progreso cancelada y restablecida a pendiente.')
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : 'Error al cancelar la tarea'
      setTasks((prev) => prev.map((t) => (t.id === id ? prevTask : t)))
      showError(msg)
    } finally {
      setTaskPending(id, false)
    }
  }

  // Al hacer clic en la fila/tarjeta se abre el panel del pedido de esa tarea
  const handleOpenPedido = (task: ResponsableEtapa) => {
    orderChangedRef.current = false
    if (task.pedido) setSelectedPedido(task.pedido)
  }

  const handleClosePedido = () => {
    setSelectedPedido(null)
    // Solo si se modificó algo dentro del modal (ej. completó etapa) se refrescan las tareas,
    // de forma silenciosa en segundo plano y manteniendo la página actual.
    if (orderChangedRef.current) {
      loadData(undefined, { silent: true, resetPagination: false })
      orderChangedRef.current = false
    }
  }

  const handleOpenCompleteModal = (task: ResponsableEtapa) => {
    setCompletingTask(task)
    openModal(COMPLETE_TASK_MODAL_ID)
  }

  const handleCloseCompleteModal = () => {
    setCompletingTask(null)
    closeModal(COMPLETE_TASK_MODAL_ID)
  }

  // Filtros compartidos entre el render y la actualización optimista
  const matchesActiveFilters = (t: ResponsableEtapa) =>
    (t.estado === 'pendiente' || t.estado === 'en_progreso') &&
    taskMatchesCategory(t, selectedCategoriaId) &&
    taskMatchesQuickFilter(t, quickFilter) &&
    taskMatchesSearch(t, searchQuery)

  const matchesBlockedFilters = (t: ResponsableEtapa) =>
    t.estado === 'bloqueada' &&
    taskMatchesCategory(t, selectedCategoriaId) &&
    taskMatchesQuickFilter(t, quickFilter)

  const confirmCompleteTask = async () => {
    if (!completingTask || pendingTaskIds[completingTask.id]) return

    const taskToComplete: ResponsableEtapa = { ...completingTask }
    const completedStageId =
      (taskToComplete as any).etapa_producto_id ||
      taskToComplete.etapa?.id ||
      taskToComplete.etapa_id

    // Guardar estado previo de las tareas del mismo pedido por si hay que revertir desbloqueos
    const prevSiblingSnapshots = new Map<
      number,
      { estado: string; dependencias_info?: { id: number; nombre: string; estado: string }[] }
    >()
    tasks.forEach((t) => {
      if (t.pedido_id === taskToComplete.pedido_id && t.id !== taskToComplete.id) {
        prevSiblingSnapshots.set(t.id, {
          estado: t.estado,
          dependencias_info: t.dependencias_info ? t.dependencias_info.map((d) => ({ ...d })) : undefined
        })
      }
    })

    setError('')
    setErrorToast('')
    setTaskPending(taskToComplete.id, true)
    handleCloseCompleteModal()

    // Actualización optimista inmediata: quitar la tarea completada y desbloquear etapas dependientes satisfechas
    setTasks((prev) => {
      const next = prev
        .filter((t) => t.id !== taskToComplete.id)
        .map((t) => {
          if (t.pedido_id === taskToComplete.pedido_id && t.estado === 'bloqueada' && t.dependencias_info?.length) {
            const updatedDeps = t.dependencias_info.map((dep) =>
              dep.id === completedStageId ? { ...dep, estado: 'completado' } : dep
            )
            const allSatisfied = updatedDeps.every((dep) => dep.estado === 'completado')
            return {
              ...t,
              dependencias_info: updatedDeps,
              estado: allSatisfied ? 'pendiente' : t.estado
            }
          }
          return t
        })

      const nextActiveCount = next.filter(matchesActiveFilters).length
      const maxActivePage = Math.max(1, Math.ceil(nextActiveCount / PAGE_SIZE))
      setActivePage((currPage) => Math.min(currPage, maxActivePage))

      const nextBlockedCount = next.filter(matchesBlockedFilters).length
      const maxBlockedPage = Math.max(1, Math.ceil(nextBlockedCount / PAGE_SIZE))
      setBlockedPage((currPage) => Math.min(currPage, maxBlockedPage))

      return next
    })

    try {
      await completeOperarioTask(taskToComplete.id)
      showNotification('Tarea completada con éxito.')
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : 'Error al completar la tarea'
      const isBlockedError = normalizeText(msg).includes('etapas previas') || normalizeText(msg).includes('bloqueada')

      // Revertir el cambio en la tarea y las etapas dependientes si falla la petición
      setTasks((prev) => {
        const restoredTask: ResponsableEtapa = {
          ...taskToComplete,
          estado: isBlockedError ? 'bloqueada' : taskToComplete.estado
        }
        const exists = prev.some((t) => t.id === taskToComplete.id)
        const baseList = exists
          ? prev.map((t) => (t.id === taskToComplete.id ? restoredTask : t))
          : [...prev, restoredTask]

        return sortTasksList(
          baseList.map((t) => {
            const snap = prevSiblingSnapshots.get(t.id)
            if (!snap) return t
            return {
              ...t,
              estado: snap.estado,
              dependencias_info: snap.dependencias_info
            }
          }),
          sortBy,
          sortDir
        )
      })
      showError(msg)
    } finally {
      setTaskPending(taskToComplete.id, false)
    }
  }

  const handleCompleteSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    await confirmCompleteTask()
  }

  const confirmCompleteRef = useRef(confirmCompleteTask)
  confirmCompleteRef.current = confirmCompleteTask

  useEffect(() => {
    if (!completingTask) return

    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key !== 'Enter' || e.repeat) return
      const target = e.target as HTMLElement | null
      // Si el foco está explícitamente sobre un botón que no es submit (ej. Cancelar o Cerrar), respetar ese botón
      if (target && target.tagName === 'BUTTON' && (target as HTMLButtonElement).type !== 'submit') {
        return
      }
      e.preventDefault()
      confirmCompleteRef.current()
    }

    document.addEventListener('keydown', handleKeyDown)
    return () => document.removeEventListener('keydown', handleKeyDown)
  }, [completingTask])

  // ── Datos derivados ──────────────────────────────────────────────────────
  // La categoría y los filtros rápidos aplican a Activas y Bloqueadas; el buscador solo a Activas.
  const activeTasks = highPriorityFirst(tasks.filter(matchesActiveFilters))
  const blockedTasks = highPriorityFirst(tasks.filter(matchesBlockedFilters))

  // Resumen (respeta la categoría elegida, no los filtros rápidos ni el buscador)
  const openTasks = tasks.filter(
    (t) =>
      ['pendiente', 'en_progreso', 'bloqueada'].includes(t.estado) &&
      taskMatchesCategory(t, selectedCategoriaId)
  )
  const stats = {
    total: openTasks.length,
    enCurso: openTasks.filter((t) => t.estado === 'en_progreso').length,
    bloqueadas: openTasks.filter((t) => t.estado === 'bloqueada').length,
    vencidas: openTasks.filter((t) => getDueInfo(t).state === 'overdue').length,
    hoy: openTasks.filter((t) => getDueInfo(t).state === 'today').length,
    alta: openTasks.filter(isHighPriority).length
  }

  // Categorías con tareas (más la elegida aunque quede vacía), con su contador
  const openTasksAllCategories = tasks.filter((t) => ['pendiente', 'en_progreso', 'bloqueada'].includes(t.estado))
  const categoryChips = categorias
    .map((cat) => ({
      ...cat,
      count: openTasksAllCategories.filter((t) => taskMatchesCategory(t, Number(cat.id))).length
    }))
    .filter((cat) => cat.count > 0 || Number(cat.id) === selectedCategoriaId)

  const selectedCategoriaNombre =
    selectedCategoriaId !== null
      ? categorias.find((c) => Number(c.id) === selectedCategoriaId)?.nombre ?? null
      : null

  const visibleActiveTasks = activeTasks.slice((activePage - 1) * PAGE_SIZE, activePage * PAGE_SIZE)
  const visibleBlockedTasks = blockedTasks.slice((blockedPage - 1) * PAGE_SIZE, blockedPage * PAGE_SIZE)

  const searchText = searchQuery.trim()
  const hasAnyFilter =
    selectedCategoriaId !== null ||
    quickFilter !== null ||
    searchText !== '' ||
    (!isEncargado && isManager && selectedUserId !== null)

  const handleClearFilters = () => {
    const shouldReloadUser = !isEncargado && isManager && selectedUserId !== null
    setSelectedCategoriaId(null)
    setQuickFilter(null)
    setSearchQuery('')
    resetPages()
    if (shouldReloadUser) {
      setSelectedUserId(null)
      loadData(null)
    }
  }

  // Título según a quién se están viendo las tareas
  const viewedUser = operarios.find((op) => op.id === selectedUserId)
  const pageTitle = isEncargado
    ? 'Mis tareas asignadas'
    : selectedUserId !== null && selectedUserId === currentUser?.id
      ? 'Mis tareas'
      : viewedUser
        ? `Tareas de ${viewedUser.name}`
        : 'Todas las tareas'

  const todayLabel = new Date().toLocaleDateString('es-AR', {
    weekday: 'long',
    day: 'numeric',
    month: 'long'
  })

  const QUICK_FILTER_LABEL: Record<Exclude<QuickFilter, null>, string> = {
    vencidas: 'Vencidas',
    hoy: 'Vencen hoy',
    alta: 'Prioridad alta'
  }

  const emptyActiveMessage = () => {
    const partes: string[] = []
    if (quickFilter) partes.push(`"${QUICK_FILTER_LABEL[quickFilter]}"`)
    if (selectedCategoriaNombre) partes.push(`la categoría "${selectedCategoriaNombre}"`)
    const filtros = partes.length ? ` en ${partes.join(' y ')}` : ''
    return searchText
      ? `No hay tareas activas${filtros} que coincidan con "${searchText}".`
      : `No hay tareas activas pendientes${filtros}.`
  }

  // ── Render: piezas ───────────────────────────────────────────────────────

  const sortIcon = (size = 'w-3.5 h-3.5') =>
    sortBy === 'fecha_entrega' ? (
      sortDir === 'asc' ? (
        <ArrowUp className={`${size} shrink-0`} />
      ) : (
        <ArrowDown className={`${size} shrink-0`} />
      )
    ) : (
      <ArrowUpDown className={`${size} shrink-0 opacity-60`} />
    )

  const renderDesktopHead = (lastLabel: string) => (
    <thead>
      <tr className="border-b border-slate-800 bg-slate-950/60 text-slate-400 font-bold text-xs uppercase tracking-wider whitespace-nowrap">
        <th className={CELL_FIRST}>Pedido</th>
        <th className={CELL_MID}>Tarea / Etapa</th>
        <th
          className={`${CELL_MID} w-px`}
          aria-sort={
            sortBy === 'fecha_entrega'
              ? sortDir === 'asc'
                ? 'ascending'
                : 'descending'
              : 'none'
          }
        >
          <button
            type="button"
            onClick={handleToggleDueDateSort}
            className={`inline-flex items-center gap-1.5 uppercase tracking-wider font-bold text-xs transition cursor-pointer ${
              sortBy === 'fecha_entrega' ? 'text-blue-400 hover:text-blue-300' : 'text-slate-400 hover:text-white'
            }`}
            title={
              sortBy === 'fecha_entrega' && sortDir === 'asc'
                ? 'Ordenar por fecha de vencimiento (más lejana primero)'
                : 'Ordenar por fecha de vencimiento (más próxima primero)'
            }
          >
            <span>Vencimiento</span>
            {sortIcon()}
          </button>
        </th>
        <th className={`${CELL_LAST} w-px text-right`}>{lastLabel}</th>
      </tr>
    </thead>
  )

  // Miniatura + empresa + N° de pedido + prioridad
  const renderPedidoCell = (task: ResponsableEtapa) => {
    const fecha = formatTaskDate(task.pedido?.created_at || task.created_at)
    const codigo = task.pedido?.codigo || (task.pedido_id ? `${task.pedido_id}` : '')
    return (
      <div className="flex items-center gap-3 2xl:gap-4">
        <PedidoThumbnail
          url={getTaskCoverUrl(task)}
          alt={`Pedido ${task.pedido?.codigo || task.pedido_id}`}
          className="w-24 h-14 2xl:w-32 2xl:h-[4.5rem]"
        />
        <div className="min-w-[7.5rem] 2xl:min-w-[9rem]">
          {isHighPriority(task) && <PriorityBadge className="mb-1" />}
          <span className="block font-bold text-white text-base 2xl:text-lg leading-snug">
            {getClientName(task)}
          </span>
          <span className="block mt-0.5 text-xs font-semibold text-slate-400 whitespace-nowrap">
            {codigo && <span className="text-slate-300">#{codigo}</span>}
            {codigo && fecha !== '-' && <span className="mx-1.5 text-slate-600">·</span>}
            {fecha !== '-' && <span>Creado {fecha}</span>}
          </span>
        </div>
      </div>
    )
  }

  const renderEtapaCell = (task: ResponsableEtapa) => (
    <div className="min-w-[9rem]">
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-bold text-white text-base 2xl:text-lg leading-snug">{task.etapa?.nombre}</span>
        {task.estado === 'en_progreso' && <InProgressBadge />}
      </div>
      <span className="block mt-0.5 text-sm text-slate-400 leading-snug">
        {task.etapa?.producto?.nombre || 'Producto'}
      </span>
    </div>
  )

  // Fecha + leyenda relativa ("Venció hace 2 días", "Vence hoy", "En 4 días")
  const renderDueDate = (task: ResponsableEtapa, align: 'left' | 'right' | 'inline' = 'left') => {
    const formatted = formatDueDate(task.pedido?.fecha_entrega)
    const { state, days } = getDueInfo(task)
    if (!formatted || state === 'none') {
      return <span className="text-sm text-slate-500 italic whitespace-nowrap">Sin fecha</span>
    }

    const dateClass =
      state === 'overdue'
        ? 'text-rose-400'
        : state === 'today'
          ? 'text-amber-400'
          : 'text-slate-100'
    const chipClass =
      state === 'overdue'
        ? 'bg-rose-500/15 text-rose-300 border-rose-500/30'
        : state === 'today'
          ? 'bg-amber-500/15 text-amber-300 border-amber-500/30'
          : state === 'soon'
            ? 'bg-slate-800 text-slate-200 border-slate-700'
            : 'bg-transparent text-slate-500 border-transparent px-0'

    return (
      <div
        className={`flex gap-1 ${
          align === 'inline'
            ? 'flex-row flex-wrap items-center gap-x-2'
            : align === 'right'
              ? 'flex-col items-end'
              : 'flex-col items-start'
        }`}
      >
        <span className={`inline-flex items-center gap-1.5 text-sm font-bold whitespace-nowrap ${dateClass}`}>
          {state === 'overdue' && <AlertTriangle className="w-3.5 h-3.5" />}
          {formatted}
        </span>
        <span className={`whitespace-nowrap rounded-md border px-1.5 py-0.5 text-[11px] font-bold ${chipClass}`}>
          {getDueRelativeLabel(state, days)}
        </span>
      </div>
    )
  }

  // Etapas previas que faltan para desbloquear la tarea
  const getPendingDeps = (task: ResponsableEtapa) =>
    (task.dependencias_info ?? []).filter((d) => d.estado !== 'completado').map((d) => d.nombre)

  // Fondo/borde de fila según prioridad y vencimiento
  const rowAccentClass = (task: ResponsableEtapa) => {
    if (isHighPriority(task)) return 'bg-[#D41515]/[0.07] hover:bg-[#D41515]/[0.12] shadow-[inset_4px_0_0_#D41515]'
    if (getDueInfo(task).state === 'overdue') return 'hover:bg-slate-800/50 shadow-[inset_4px_0_0_rgba(244,63,94,0.55)]'
    return 'hover:bg-slate-800/50'
  }

  const cardAccentClass = (task: ResponsableEtapa) => {
    if (isHighPriority(task)) return 'border-2 border-[#D41515] bg-gradient-to-b from-slate-900 to-[#D41515]/[0.12] shadow-red-950/40'
    if (getDueInfo(task).state === 'overdue') return 'border-rose-500/40 bg-slate-900'
    return 'border-slate-800 bg-slate-900'
  }

  // Botones de acción. En pantallas grandes van uno al lado del otro; en notebooks se apilan.
  const actionButtonClass =
    'inline-flex items-center justify-center gap-1.5 min-w-[7.5rem] whitespace-nowrap rounded-xl border px-4 py-2 2xl:py-2.5 text-sm font-bold transition disabled:opacity-50 disabled:cursor-not-allowed'
  const actionsLayoutClass =
    'flex flex-col items-stretch gap-2 min-w-[7.5rem] 2xl:min-w-[15.5rem] 2xl:flex-row 2xl:items-center 2xl:justify-end'

  const renderActionButtons = (task: ResponsableEtapa, mobile = false) => {
    const isTaskPending = Boolean(pendingTaskIds[task.id])
    const base = mobile
      ? 'inline-flex items-center justify-center gap-2 rounded-xl border px-3 py-3 text-sm font-extrabold transition disabled:opacity-50 active:scale-[0.98]'
      : actionButtonClass
    return task.estado === 'en_progreso' ? (
      <>
        <button
          onClick={() => handleCancelTask(task.id)}
          disabled={isTaskPending}
          className={`${base} bg-rose-600/15 hover:bg-rose-600/25 text-rose-300 border-rose-500/30`}
        >
          <Square className="w-4 h-4" /> Cancelar
        </button>
        <button
          onClick={() => handleOpenCompleteModal(task)}
          disabled={isTaskPending}
          className={`${base} bg-amber-500 hover:bg-amber-400 text-slate-950 border-amber-500 hover:border-amber-400 shadow-lg shadow-amber-500/10`}
        >
          <Check className="w-4 h-4" strokeWidth={3} /> Completar
        </button>
      </>
    ) : (
      <>
        <button
          onClick={() => handleOpenCompleteModal(task)}
          disabled={isTaskPending}
          className={`${base} bg-slate-800 hover:bg-slate-700 text-emerald-400 border-emerald-500/30`}
        >
          <Check className="w-4 h-4" strokeWidth={3} /> Completar
        </button>
        <button
          onClick={() => handleStartTask(task.id)}
          disabled={isTaskPending}
          className={`${base} bg-blue-600 hover:bg-blue-500 text-white border-blue-600 hover:border-blue-500 shadow-lg shadow-blue-600/20`}
        >
          <Play className="w-4 h-4 fill-current" /> Iniciar
        </button>
      </>
    )
  }

  // Tarjeta mobile (activas y bloqueadas)
  const renderMobileCard = (task: ResponsableEtapa, blocked: boolean) => {
    const codigo = task.pedido?.codigo || (task.pedido_id ? `${task.pedido_id}` : '')
    const pendingDeps = blocked ? getPendingDeps(task) : []
    const coverUrl = getTaskCoverUrl(task)
    return (
      <div
        key={task.id}
        onClick={() => handleOpenPedido(task)}
        title="Ver el pedido de esta tarea"
        className={`overflow-hidden rounded-2xl border shadow-xl text-left cursor-pointer transition ${cardAccentClass(task)} ${
          blocked ? 'opacity-90' : ''
        }`}
      >
        {/* Header: imagen del pedido a todo el ancho, sin márgenes, con las etiquetas encima */}
        <div className="relative">
          <PedidoThumbnail
            url={coverUrl}
            alt={`Pedido ${task.pedido?.codigo || task.pedido_id}`}
            className={`w-full !rounded-none !border-0 ${coverUrl ? 'aspect-[16/9]' : 'h-24'}`}
          />
          {(isHighPriority(task) || task.estado === 'en_progreso' || blocked) && (
            <div className="pointer-events-none absolute inset-x-0 top-0 flex items-start justify-between gap-2 bg-gradient-to-b from-black/70 to-transparent px-2.5 pt-2.5 pb-6">
              <div className="flex flex-wrap items-center gap-1.5">
                {isHighPriority(task) && <PriorityBadge />}
                {task.estado === 'en_progreso' && <InProgressBadge />}
              </div>
              {blocked && (
                <span className="inline-flex items-center gap-1 rounded-md bg-slate-950/80 px-1.5 py-0.5 text-[10px] font-extrabold uppercase tracking-wider text-rose-300">
                  <Lock className="w-3 h-3" /> Bloqueada
                </span>
              )}
            </div>
          )}
        </div>

        <div className="p-3.5 space-y-3">
        <div className="min-w-0">
          <span className="font-bold text-white text-base block truncate leading-tight">{getClientName(task)}</span>
          <span className="text-xs text-slate-400 font-semibold">
            {codigo && <>#{codigo} · </>}Creado {formatTaskDate(task.pedido?.created_at || task.created_at)}
          </span>
        </div>

        {/* Vencimiento arriba, después la etapa y el producto */}
        <div className="rounded-xl bg-slate-950/50 border border-slate-800/80 px-3 py-2.5 space-y-2">
          <div className="pb-2 border-b border-slate-800/80">{renderDueDate(task, 'inline')}</div>
          <div className="min-w-0">
            <span className="font-extrabold text-white text-base block leading-tight">{task.etapa?.nombre}</span>
            <span className="text-xs text-slate-400 block truncate">{task.etapa?.producto?.nombre || 'Producto'}</span>
          </div>
        </div>

        {blocked ? (
          <div className="flex items-start gap-2 text-xs text-rose-300/90">
            <Lock className="w-3.5 h-3.5 mt-0.5 shrink-0" />
            <span>
              {pendingDeps.length ? (
                <>Espera: <span className="font-bold">{pendingDeps.join(', ')}</span></>
              ) : (
                'Requiere etapas previas'
              )}
            </span>
          </div>
        ) : (
          <div onClick={(e) => e.stopPropagation()} className="grid grid-cols-2 gap-2 cursor-default">
            {renderActionButtons(task, true)}
          </div>
        )}
        </div>
      </div>
    )
  }

  const renderDesktopRow = (task: ResponsableEtapa, blocked: boolean) => {
    const pendingDeps = blocked ? getPendingDeps(task) : []
    return (
      <tr
        key={task.id}
        onClick={() => handleOpenPedido(task)}
        title="Ver el pedido de esta tarea"
        className={`group transition cursor-pointer ${rowAccentClass(task)}`}
      >
        <td className={CELL_FIRST}>{renderPedidoCell(task)}</td>
        <td className={CELL_MID}>{renderEtapaCell(task)}</td>
        <td className={CELL_MID}>{renderDueDate(task)}</td>
        {blocked ? (
          <td className={CELL_LAST}>
            <div className="min-w-[7.5rem] 2xl:min-w-[15.5rem] flex items-start justify-end gap-1.5 text-right text-xs text-rose-300/90">
              <Lock className="w-3.5 h-3.5 mt-0.5 shrink-0" />
              <span className="max-w-[16rem]">
                {pendingDeps.length ? (
                  <>Espera: <span className="font-bold">{pendingDeps.join(', ')}</span></>
                ) : (
                  'Requiere etapas previas'
                )}
              </span>
            </div>
          </td>
        ) : (
          <td className={`${CELL_LAST} cursor-default`} onClick={(e) => e.stopPropagation()}>
            <div className={actionsLayoutClass}>{renderActionButtons(task)}</div>
          </td>
        )}
      </tr>
    )
  }

  const renderTaskList = (list: ResponsableEtapa[], blocked: boolean) => (
    <>
      {/* MOBILE: tarjetas */}
      <div className="md:hidden space-y-3">{list.map((task) => renderMobileCard(task, blocked))}</div>

      {/* NOTEBOOK / ESCRITORIO / 2K: tabla */}
      <div className="hidden md:block bg-slate-900 border border-slate-800 rounded-2xl overflow-hidden shadow-xl">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse">
            {renderDesktopHead(blocked ? 'Estado' : 'Acciones')}
            <tbody className="divide-y divide-slate-800 text-slate-200">
              {list.map((task) => renderDesktopRow(task, blocked))}
            </tbody>
          </table>
        </div>
      </div>
    </>
  )

  // Barra de herramientas: buscador + orden por vencimiento + filtro rápido activo
  const renderToolbar = () => (
    <div className="flex flex-col sm:flex-row sm:items-center gap-2">
      <div className="relative flex-1 min-w-0">
        <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-500 pointer-events-none" />
        <input
          type="search"
          value={searchQuery}
          onChange={(e) => handleSearchChange(e.target.value)}
          placeholder="Buscar empresa, cliente, N° de pedido, producto o etapa..."
          className="w-full bg-slate-900 border border-slate-800 focus:border-blue-500 rounded-xl pl-10 pr-10 py-3 sm:py-2.5 text-sm text-white placeholder-slate-500 focus:outline-none transition [&::-webkit-search-cancel-button]:hidden"
        />
        {searchQuery && (
          <button
            type="button"
            onClick={() => handleSearchChange('')}
            className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-white hover:bg-slate-800 w-8 h-8 rounded-lg flex items-center justify-center transition"
            title="Limpiar búsqueda"
            aria-label="Limpiar búsqueda"
          >
            <X className="w-4 h-4" />
          </button>
        )}
      </div>
      <div className="flex items-center gap-2">
        {quickFilter && (
          <button
            type="button"
            onClick={() => handleQuickFilterToggle(quickFilter)}
            className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-xl border border-slate-600 bg-slate-800 px-3 py-2.5 text-xs font-bold text-white hover:bg-slate-700 transition"
            title="Quitar filtro"
          >
            {QUICK_FILTER_LABEL[quickFilter]}
            <X className="w-3.5 h-3.5" />
          </button>
        )}
        <button
          type="button"
          onClick={handleToggleDueDateSort}
          className={`md:hidden flex-1 sm:flex-none inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-xl border px-3 py-2.5 text-xs font-bold transition cursor-pointer ${
            sortBy === 'fecha_entrega'
              ? 'bg-blue-500/15 border-blue-500/40 text-blue-300'
              : 'bg-slate-900 border-slate-800 text-slate-300 hover:border-slate-700'
          }`}
        >
          <CalendarClock className="w-4 h-4" />
          <span>Vencimiento</span>
          {sortIcon()}
        </button>
      </div>
    </div>
  )

  const renderSectionTitle = (
    icon: React.ReactNode,
    label: string,
    count: number,
    tone: 'blue' | 'rose'
  ) => (
    <h2 className="flex items-center gap-2.5 text-lg 2xl:text-xl font-extrabold text-white">
      <span
        className={`w-8 h-8 rounded-lg flex items-center justify-center ${
          tone === 'blue' ? 'bg-blue-500/15 text-blue-400' : 'bg-rose-500/15 text-rose-400'
        }`}
      >
        {icon}
      </span>
      {label}
      <span
        className={`rounded-full px-2.5 py-0.5 text-sm font-extrabold tabular-nums ${
          tone === 'blue' ? 'bg-blue-500/15 text-blue-300' : 'bg-rose-500/15 text-rose-300'
        }`}
      >
        {count}
      </span>
    </h2>
  )

  const renderActiveSection = () => (
    <section className="space-y-3">
      {renderToolbar()}

      {activeTasks.length === 0 ? (
        <div className="bg-slate-900/50 border border-dashed border-slate-800 rounded-2xl p-8 text-sm text-slate-400 text-center">
          {emptyActiveMessage()}
        </div>
      ) : (
        <>
          {renderTaskList(visibleActiveTasks, false)}
          {activeTasks.length > PAGE_SIZE && (
            <div className="bg-slate-900 border border-slate-800 rounded-2xl overflow-hidden shadow-xl">
              <Pagination
                currentPage={activePage}
                totalItems={activeTasks.length}
                pageSize={PAGE_SIZE}
                onPageChange={(page) => setActivePage(page)}
              />
            </div>
          )}
        </>
      )}
    </section>
  )

  const renderBlockedSection = () => (
    <section className="space-y-3">
      {renderSectionTitle(<Lock className="w-4 h-4" />, 'Bloqueadas', blockedTasks.length, 'rose')}
      <p className="text-xs text-slate-500 -mt-1">Se habilitan cuando se completan las etapas previas del pedido.</p>

      {blockedTasks.length === 0 ? (
        <div className="bg-slate-900/50 border border-dashed border-slate-800 rounded-2xl p-6 text-sm text-slate-500 text-center">
          {selectedCategoriaNombre
            ? `No hay tareas bloqueadas en la categoría "${selectedCategoriaNombre}".`
            : 'No hay tareas bloqueadas.'}
        </div>
      ) : (
        <>
          {renderTaskList(visibleBlockedTasks, true)}
          {blockedTasks.length > PAGE_SIZE && (
            <div className="bg-slate-900 border border-slate-800 rounded-2xl overflow-hidden shadow-xl">
              <Pagination
                currentPage={blockedPage}
                totalItems={blockedTasks.length}
                pageSize={PAGE_SIZE}
                onPageChange={(page) => setBlockedPage(page)}
              />
            </div>
          )}
        </>
      )}
    </section>
  )

  // Encabezado: título + selector de operario, resumen y categorías
  const renderHeader = () => (
    <header className="mb-6 2xl:mb-8 rounded-2xl border border-slate-800 bg-slate-900 shadow-xl overflow-hidden">
      {/* Título */}
      <div className="relative flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 p-4 sm:p-5 2xl:px-7 2xl:py-6">
        <div
          aria-hidden
          className="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top_left,rgba(212,21,21,0.18),transparent_55%)]"
        />
        <div className="relative flex items-center gap-3 sm:gap-4 min-w-0">
          <div className="shrink-0 w-11 h-11 sm:w-12 sm:h-12 2xl:w-14 2xl:h-14 rounded-xl bg-gradient-to-br from-[#D41515] to-[#7F1D1D] flex items-center justify-center shadow-lg shadow-red-950/50">
            <ClipboardList className="w-5 h-5 sm:w-6 sm:h-6 2xl:w-7 2xl:h-7 text-white" />
          </div>
          <div className="min-w-0">
            <p className="text-[11px] 2xl:text-xs font-bold uppercase tracking-[0.16em] text-slate-400 truncate">
              Producción <span className="text-slate-600 mx-1">/</span>
              <span className="capitalize">{todayLabel}</span>
            </p>
            <h1 className="mt-0.5 text-xl sm:text-2xl 2xl:text-3xl font-extrabold tracking-tight text-white truncate">
              {pageTitle}
            </h1>
          </div>
        </div>

        <div className="relative flex flex-col sm:flex-row sm:items-center gap-2">
          {!isEncargado && (
            <label className="flex items-center gap-2 bg-slate-950 border border-slate-800 hover:border-slate-700 rounded-xl pl-3 pr-2 py-2.5 transition w-full sm:w-auto sm:min-w-[16rem]">
              <UserIcon className="w-4 h-4 text-slate-400 shrink-0" />
              <span className="sr-only">{isManager ? 'Filtrar por operario' : 'Ver tareas de'}</span>
              <select
                value={selectedUserId || ''}
                onChange={(e) => handleUserSelectChange(e.target.value)}
                className="bg-transparent text-sm font-bold text-white focus:outline-none cursor-pointer w-full"
              >
                {isManager && <option value="" className="bg-slate-900 text-slate-300">Todos los operarios</option>}
                {operarios.map((op) => (
                  <option key={op.id} value={op.id} className="bg-slate-900 text-white">
                    {op.name} {currentUser?.id === op.id ? '(Tú)' : ''}
                  </option>
                ))}
              </select>
            </label>
          )}
          {hasAnyFilter && (
            <button
              type="button"
              onClick={handleClearFilters}
              className="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-200 px-3.5 py-2.5 text-xs font-bold transition cursor-pointer"
            >
              <RotateCcw className="w-3.5 h-3.5" /> Limpiar filtros
            </button>
          )}
        </div>
      </div>

      {/* Resumen: las tarjetas funcionan como filtros rápidos */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-2 sm:gap-3 border-t border-slate-800 p-3 sm:p-4 2xl:px-7">
        <StatTile
          label="Tareas"
          value={stats.total}
          hint={`${stats.enCurso} en curso · ${stats.bloqueadas} bloqueadas`}
          icon={<ClipboardList className="w-5 h-5" />}
          tone="neutral"
          active={quickFilter === null}
          onClick={() => handleQuickFilterToggle(null)}
        />
        <StatTile
          label="Vencidas"
          value={stats.vencidas}
          hint="Fecha de entrega ya pasada"
          icon={<AlertTriangle className="w-5 h-5" />}
          tone="danger"
          active={quickFilter === 'vencidas'}
          onClick={() => handleQuickFilterToggle('vencidas')}
        />
        <StatTile
          label="Vencen hoy"
          value={stats.hoy}
          hint="Entregar antes del cierre"
          icon={<CalendarClock className="w-5 h-5" />}
          tone="warning"
          active={quickFilter === 'hoy'}
          onClick={() => handleQuickFilterToggle('hoy')}
        />
        <StatTile
          label="Prioridad alta"
          value={stats.alta}
          hint="Siempre arriba de la lista"
          icon={<Flame className="w-5 h-5" />}
          tone="brand"
          active={quickFilter === 'alta'}
          onClick={() => handleQuickFilterToggle('alta')}
        />
      </div>

      {/* Categorías seleccionables */}
      {categoryChips.length > 0 && (
        <div className="border-t border-slate-800 py-3 sm:py-3.5">
          <div className="flex gap-2 overflow-x-auto px-3 sm:px-4 2xl:px-7 lg:flex-wrap [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
            {[{ id: null as number | null, nombre: 'Todas', count: openTasksAllCategories.length }, ...categoryChips.map((c) => ({ id: Number(c.id) as number | null, nombre: c.nombre, count: c.count }))].map((chip) => {
              const selected = chip.id === selectedCategoriaId
              return (
                <button
                  key={chip.id ?? 'todas'}
                  type="button"
                  onClick={() => handleCategoriaSelect(chip.id)}
                  aria-pressed={selected}
                  className={`shrink-0 inline-flex items-center gap-2 whitespace-nowrap rounded-full border px-3.5 py-2 text-sm font-bold transition cursor-pointer ${
                    selected
                      ? 'bg-white text-slate-950 border-white shadow-md'
                      : 'bg-slate-950 text-slate-300 border-slate-800 hover:border-slate-600 hover:text-white'
                  }`}
                >
                  {chip.nombre}
                  <span
                    className={`min-w-[1.5rem] rounded-full px-1.5 py-0.5 text-center text-[11px] font-extrabold tabular-nums ${
                      selected ? 'bg-slate-950 text-white' : 'bg-slate-800 text-slate-400'
                    }`}
                  >
                    {chip.count}
                  </span>
                </button>
              )
            })}
          </div>
        </div>
      )}
    </header>
  )

  return (
    <RoleGuard allowedRoles={['admin', 'supervisor', 'encargado', 'operario', 'operator', 'disenador', 'disenadora']}>
      <div className="w-full max-w-[1920px] mx-auto text-white">
        {/* Notificaciones flotantes */}
        {successMessage && (
          <div className="fixed top-4 left-4 right-4 sm:left-auto z-50 bg-emerald-500 text-white px-5 py-3.5 rounded-xl shadow-2xl border border-emerald-400 flex items-center gap-3 text-base font-bold">
            <Check className="w-5 h-5 shrink-0" strokeWidth={3} />
            <span>{successMessage}</span>
          </div>
        )}

        {errorToast && (
          <div className="fixed top-4 left-4 right-4 sm:left-auto z-50 bg-rose-600 text-white px-5 py-3.5 rounded-xl shadow-2xl border border-rose-400 flex items-center gap-3 text-sm font-bold sm:max-w-md">
            <AlertTriangle className="w-5 h-5 shrink-0" />
            <span className="flex-1">{errorToast}</span>
            <button
              type="button"
              onClick={() => setErrorToast('')}
              className="text-white/80 hover:text-white p-1 rounded-lg hover:bg-rose-700 transition"
              aria-label="Cerrar alerta"
            >
              <X className="w-4 h-4" />
            </button>
          </div>
        )}

        {error && (
          <div className="mb-6 bg-rose-500/10 border border-rose-500/20 text-rose-200 px-5 py-4 rounded-xl flex items-center justify-between gap-3 text-base font-semibold">
            <div className="flex items-center gap-3">
              <AlertTriangle className="w-5 h-5 shrink-0" />
              <span>{error}</span>
            </div>
            <button
              type="button"
              onClick={() => setError('')}
              className="text-rose-300 hover:text-white p-1.5 rounded-lg hover:bg-rose-500/20 transition"
              aria-label="Cerrar error"
            >
              <X className="w-4 h-4" />
            </button>
          </div>
        )}

        {renderHeader()}

        {/* TAREAS DE PRODUCCIÓN */}
        {loading ? (
          <div className="bg-slate-900 border border-slate-800 rounded-2xl py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
            <div className="animate-spin rounded-full h-10 w-10 border-4 border-blue-500 border-t-transparent"></div>
            <span className="text-base font-semibold">Cargando tareas de producción...</span>
          </div>
        ) : tasks.length === 0 ? (
          <div className="bg-slate-900 border border-slate-800 rounded-2xl py-20 flex flex-col items-center justify-center text-slate-400 gap-4 text-center px-6">
            <span className="w-14 h-14 rounded-2xl bg-emerald-500/15 text-emerald-400 flex items-center justify-center">
              <Check className="w-7 h-7" strokeWidth={3} />
            </span>
            <span className="text-lg font-bold text-white">¡No hay tareas pendientes!</span>
            <p className="text-sm text-slate-500">
              {isEncargado
                ? 'No tienes tareas pendientes asignadas en este momento.'
                : 'No se registran tareas pendientes para el operario seleccionado.'}
            </p>
          </div>
        ) : (
          <div className="space-y-8 2xl:space-y-10">
            {renderActiveSection()}
            {renderBlockedSection()}
          </div>
        )}

        {/* MÓDULO: ÚLTIMAS 10 TAREAS POR CATEGORÍA (DISPONIBLE PARA OTROS ROLES) */}
        {!isEncargado && (
          <div className="mt-10">
            <TasksByCategoryBox />
          </div>
        )}

        {/* Panel del pedido de la tarea (se abre al hacer clic en la fila o tarjeta) */}
        <PedidoDetailModal
          pedido={selectedPedido}
          isOpen={!!selectedPedido}
          onClose={handleClosePedido}
          onUpdatePedido={(updated) => {
            orderChangedRef.current = true
            setSelectedPedido(updated)
          }}
        />

        {/* Modal de Confirmación para Completar */}
        {completingTask && (
          <Modal id={COMPLETE_TASK_MODAL_ID} onClose={handleCloseCompleteModal} className="max-w-md">
            <h2 className="text-xl font-bold text-white mb-2">Completar Tarea</h2>
            <p className="text-sm text-slate-300 mb-6">
              Estás a punto de completar la etapa <span className="text-white font-bold">{completingTask.etapa?.nombre}</span> para el pedido <span className="text-white font-bold">{completingTask.pedido?.cliente?.nombre_empresa || completingTask.pedido?.cliente?.nombre_cliente || `#${completingTask.pedido?.id}`}</span>. ¿Deseas confirmar la finalización?
            </p>
            <form onSubmit={handleCompleteSubmit}>
              <div className="flex items-center justify-end gap-3">
                <button
                  type="button"
                  onClick={handleCloseCompleteModal}
                  className="px-5 py-2.5 rounded-xl text-sm font-bold text-slate-400 hover:text-white hover:bg-slate-800 transition"
                >
                  Cancelar
                </button>
                <button
                  type="submit"
                  autoFocus
                  className="px-6 py-2.5 rounded-xl text-sm bg-amber-500 hover:bg-amber-400 text-slate-950 font-extrabold shadow-lg shadow-amber-500/20 transition hover:scale-[1.02] active:scale-[0.98]"
                >
                  Confirmar y Finalizar
                </button>
              </div>
            </form>
          </Modal>
        )}
      </div>
    </RoleGuard>
  )
}
