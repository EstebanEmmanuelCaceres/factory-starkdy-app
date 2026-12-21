'use client'

import { useState, useEffect, useMemo, useRef } from 'react'
import { AtributosLineaResumen } from '@/components/PedidoAtributos/AtributosLineaResumen'
import { Modal } from '@/components/Modal/Modal'
import {
  type Pedido,
  type CanalMarketing,
  type MetaCampaniaResumen,
  CANAL_MARKETING_LABELS,
  CANAL_MARKETING_OPTIONS,
  ATRIBUCION_TIPO_LABELS,
  getPedido,
  updatePedido,
  fetchCampanias,
  actualizarAtribucion,
  completarEtapasProducto,
  regenerarEtapasProducto,
  isPedidoPagoCompletado
} from '@/lib/pedidos'
import PedidoOrigenBadge from '@/components/PedidoOrigenBadge'
import PedidoComentarios from '@/components/PedidoComentarios'
import { topologicalSortEtapas, type Etapa } from '@/lib/entities/etapas'
import ProgressBar from '@/components/ProgressBar'
import { fetchResponsablesEtapas, assignTask, etapasDesdeTareas, type ResponsableEtapa } from '@/lib/responsable_etapas'
import { completeOperarioTask, uncompleteOperarioTask, startOperarioTask, cancelOperarioTask } from '@/lib/operario_tasks'
import { getStoredUser, fetchUsers, type User } from '@/lib/auth'
import SubtitleH2 from './Titles/SubtitleH2'
import SelectStatus from './SelectFilter/SelectStatus'
import { PEDIDO_STATE_OPTIONS } from '@/lib/order-status'
import { useModalContext } from '@/components/Modal/context/ModalContext'
import ClientDetailModal, { CLIENT_DETAIL_MODAL_ID } from '@/components/ClientDetailModal'
import ImageLightbox, { type LightboxImage } from '@/components/ImageLightbox'
import BotonReponer from '@/components/Reposicion/BotonReponer'
import BotonRemito from '@/components/Remito/BotonRemito'
import BotonGuia from '@/components/Guia/BotonGuia'

const PEDIDO_DETAIL_MODAL_ID = 'pedido-detail'

export interface PedidoDetailModalNavigation {
  onPrev: () => void
  onNext: () => void
  hasPrev: boolean
  hasNext: boolean
  currentIndex?: number
  total?: number
  disabled?: boolean
}

export interface PedidoDetailModalProps {
  pedido: Pedido | null
  isOpen: boolean
  onClose: () => void
  onUpdatePedido?: (updatedPedido: Pedido) => void
  taskAssignments?: ResponsableEtapa[]
  onOpenGallery?: (pedido: Pedido) => void
  onOpenPayments?: (pedido: Pedido) => void
  onOpenEdit?: (pedido: Pedido) => void
  canChangeStatus?: boolean
  canEditDescription?: boolean
  clientShippingOnly?: boolean
  // Si se pasa, aparece "Crear reposición" (solo pedidos enviados, admin y encargado/a)
  onOpenReposicion?: (pedido: Pedido) => void
  // Navegación entre pedidos (anterior / siguiente) cuando se abre desde una lista
  navigation?: PedidoDetailModalNavigation
  // ID opcional en la pila de modales para evitar colisiones si hay más de una instancia montada
  modalId?: string
}

export default function PedidoDetailModal({
  pedido,
  isOpen,
  onClose,
  onUpdatePedido,
  taskAssignments: propTaskAssignments,
  onOpenGallery,
  onOpenPayments,
  onOpenEdit,
  canChangeStatus = true,
  canEditDescription = true,
  clientShippingOnly = false,
  onOpenReposicion,
  navigation,
  modalId = PEDIDO_DETAIL_MODAL_ID
}: PedidoDetailModalProps) {
  const [currentPedido, setCurrentPedido] = useState<Pedido | null>(pedido)
  const currentPedidoRef = useRef<Pedido | null>(pedido)
  currentPedidoRef.current = currentPedido
  const [assignments, setAssignments] = useState<ResponsableEtapa[]>(propTaskAssignments || [])

  // Las etapas de cada producto salen de las tareas del pedido (no de la configuración actual del producto):
  // si al producto se le agregan o quitan etapas, este pedido sigue con las que tenía.
  const stages = useMemo(
    () => etapasDesdeTareas(assignments.filter((t) => t.pedido_id === currentPedido?.id)),
    [assignments, currentPedido?.id]
  )

  // Estados locales de la UI
  const [isEditCommentActive, setIsEditCommentActive] = useState(false)
  const [tempComentario, setTempComentario] = useState('')
  const [openAccordions, setOpenAccordions] = useState<Record<number, boolean>>({})
  const [isLoadingStages, setIsLoadingStages] = useState(true)
  const [notification, setNotification] = useState('')
  const [error, setError] = useState('')
  const [completingTaskId, setCompletingTaskId] = useState<number | null>(null)
  const [completingProductId, setCompletingProductId] = useState<number | null>(null)
  const [regeneratingProductId, setRegeneratingProductId] = useState<number | null>(null)
  const [vendedores, setVendedores] = useState<User[]>([])
  const [cambiandoVendedor, setCambiandoVendedor] = useState(false)
  const [coverIndex, setCoverIndex] = useState(0)
  const [isLightboxOpen, setIsLightboxOpen] = useState(false)

  // Estados para edición de Origen y Atribución
  const [isEditingAtribucion, setIsEditingAtribucion] = useState(false)
  const [atribucionCanal, setAtribucionCanal] = useState<CanalMarketing>('organico')
  const [atribucionCampaniaId, setAtribucionCampaniaId] = useState('')
  const [asociarCampania, setAsociarCampania] = useState(false)
  const [campanias, setCampanias] = useState<MetaCampaniaResumen[]>([])
  const [loadingCampanias, setLoadingCampanias] = useState(false)
  const [savingAtribucion, setSavingAtribucion] = useState(false)

  // Pila de modales: el detalle del pedido y, encima, el del cliente
  const { open: openModal, close: closeModal, isTop } = useModalContext()
  const [clientIdForModal, setClientIdForModal] = useState<number | null>(null)
  const topAnchorRef = useRef<HTMLDivElement | null>(null)
  const notificationTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null)

  const isModalTop = isTop(modalId)
  const isModalTopRef = useRef(isModalTop)
  isModalTopRef.current = isModalTop

  const isLightboxOpenRef = useRef(isLightboxOpen)
  isLightboxOpenRef.current = isLightboxOpen

  const navigationRef = useRef(navigation)
  navigationRef.current = navigation

  const hasNavigation = Boolean(navigation)

  // El padre controla isOpen; lo reflejamos en la pila del context.
  // Al cerrar el pedido también se cierra el modal de cliente que tenga encima.
  useEffect(() => {
    if (!isOpen) return
    openModal(modalId)
    return () => closeModal(modalId)
  }, [isOpen, modalId, openModal, closeModal])

  // Navegación por teclado (ArrowLeft / ArrowRight) mientras el modal está activo arriba de la pila
  useEffect(() => {
    if (!isOpen || !hasNavigation) return

    const isEditableElement = (el: Element | null): boolean => {
      if (!el || !(el instanceof HTMLElement)) return false
      const tag = el.tagName
      if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return true
      if (el.isContentEditable) return true
      if (el.closest('[contenteditable="true"], [contenteditable=""]')) return true
      return false
    }

    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return
      if (e.defaultPrevented) return
      if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return

      const nav = navigationRef.current
      if (!nav || nav.disabled) return
      if (!isModalTopRef.current) return
      if (isLightboxOpenRef.current) return
      if (document.querySelector('[role="dialog"][aria-label="Visor de imágenes"]')) return

      const target = e.target as Element | null
      if (isEditableElement(target) || isEditableElement(document.activeElement)) return

      if (e.key === 'ArrowLeft') {
        if (!nav.hasPrev) return
        e.preventDefault()
        nav.onPrev()
      } else if (e.key === 'ArrowRight') {
        if (!nav.hasNext) return
        e.preventDefault()
        nav.onNext()
      }
    }

    document.addEventListener('keydown', handleKeyDown)
    return () => document.removeEventListener('keydown', handleKeyDown)
  }, [isOpen, hasNavigation])

  useEffect(() => {
    return () => {
      if (notificationTimerRef.current) {
        clearTimeout(notificationTimerRef.current)
      }
    }
  }, [])

  const handleOpenClientModal = () => {
    const clienteId = currentPedido?.cliente_id ?? currentPedido?.cliente?.id
    if (clienteId) {
      setClientIdForModal(clienteId)
      openModal(CLIENT_DETAIL_MODAL_ID)
    }
  }

  // Sincronizar estado cuando cambia la prop 'pedido' u 'open'
  useEffect(() => {
    currentPedidoRef.current = pedido
    setCurrentPedido(pedido)
    if (pedido) {
      setTempComentario(pedido.comentario || pedido.descripcion || '')
    }
  }, [pedido, isOpen])

  useEffect(() => {
    setCoverIndex(0)
    setIsLightboxOpen(false)
    setIsEditingAtribucion(false)
    setSavingAtribucion(false)
    setIsEditCommentActive(false)
    setOpenAccordions({})
    setNotification('')
    setError('')
    setCompletingTaskId(null)
    setCompletingProductId(null)
    setRegeneratingProductId(null)
    setCambiandoVendedor(false)
    setClientIdForModal(null)
    if (notificationTimerRef.current) {
      clearTimeout(notificationTimerRef.current)
      notificationTimerRef.current = null
    }
    const modalBody = topAnchorRef.current?.closest('.modal-body')
    if (modalBody) modalBody.scrollTop = 0
  }, [pedido?.id, isOpen])

  // Cargar pedido completo y sus tareas (de las tareas salen las etapas)
  useEffect(() => {
    if (!isOpen || !pedido) return

    let isMounted = true
    const targetPedidoId = pedido.id

    // Limpiar tareas del pedido anterior inmediatamente para evitar datos obsoletos
    setAssignments([])
    setIsLoadingStages(true)

    const loadMissingData = async () => {
      try {
        // 1. Obtener detalle actualizado del pedido (incluye el progreso)
        const fullPedido = await getPedido(targetPedidoId).catch(() => pedido)
        if (isMounted && fullPedido && currentPedidoRef.current?.id === targetPedidoId) {
          currentPedidoRef.current = fullPedido
          setCurrentPedido(fullPedido)
          setTempComentario(fullPedido.comentario || fullPedido.descripcion || '')
        }

        // 2. Obtener las tareas del pedido (de ahí salen sus etapas, responsables y estados)
        const loadedAssignments = await fetchResponsablesEtapas({ pedido_id: targetPedidoId }).catch(() => [])

        if (isMounted && currentPedidoRef.current?.id === targetPedidoId) {
          setAssignments(loadedAssignments)
        }
      } catch (err) {
        console.error('Error al cargar información del pedido o etapas:', err)
      } finally {
        if (isMounted) {
          setIsLoadingStages(false)
        }
      }
    }

    loadMissingData()

    return () => {
      isMounted = false
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isOpen, pedido?.id])

  const storedUser = getStoredUser()
  const userRole = (() => {
    if (!storedUser || !storedUser.role) return ''
    if (typeof storedUser.role === 'string') return storedUser.role
    return (storedUser.role as any).slug || ''
  })()
  const isOperario = userRole === 'operario' || userRole === 'operator'
  const isVendedor = userRole === 'vendedor'
  const isEncargado = userRole === 'encargado' || userRole === 'encargada'
  const isAdminOrEncargado = ['admin', 'encargado', 'supervisor'].includes(userRole)
  const isAdmin = userRole === 'admin'
  const isAuthorizedRole = !userRole || ['admin', 'encargado', 'vendedor'].includes(userRole)
  const canManagePayments = !userRole || ['admin', 'vendedor'].includes(userRole)
  const canViewFinancials = !isOperario && !isEncargado && userRole !== 'disenadora' && userRole !== 'disenador'
  // Operarios y administradores/encargados pueden accionar etapas; los vendedores solo ven el estado
  const canManageStages = !isVendedor
  // Admin o el vendedor dueño del pedido pueden corregir canal y campaña de atribución
  const canEditAtribucion = Boolean(
    isAdmin || (isVendedor && storedUser?.id !== undefined && currentPedido?.user_id === storedUser.id)
  )

  if (!isOpen || !currentPedido) return null

  const showNotification = (msg: string) => {
    if (notificationTimerRef.current) {
      clearTimeout(notificationTimerRef.current)
    }
    setNotification(msg)
    notificationTimerRef.current = setTimeout(() => {
      setNotification('')
      notificationTimerRef.current = null
    }, 3000)
  }

  const handleStatusChange = async (newEstado: string) => {
    if (!canChangeStatus) return
    const targetPedidoId = currentPedido.id
    try {
      setError('')
      const updated = await updatePedido(targetPedidoId, { estado: newEstado })
      if (currentPedidoRef.current?.id === targetPedidoId) {
        currentPedidoRef.current = updated
        setCurrentPedido(updated)
        showNotification('Estado del pedido actualizado correctamente')
      }
      if (onUpdatePedido) onUpdatePedido(updated)
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al actualizar el estado')
      }
    }
  }

  // Lista de vendedores, se pide recién cuando el admin abre el selector
  const cargarVendedores = () => {
    if (vendedores.length > 0) return
    fetchUsers()
      .then((users) => setVendedores(users.filter((u) => u.role === 'vendedor')))
      .catch(() => setError('No se pudo cargar la lista de vendedores'))
  }

  const handleCambiarVendedor = async (userId: number) => {
    if (!userId || userId === currentPedido.user_id) return
    const targetPedidoId = currentPedido.id
    try {
      setError('')
      setCambiandoVendedor(true)
      const updated = await updatePedido(targetPedidoId, { user_id: userId })
      if (currentPedidoRef.current?.id === targetPedidoId) {
        actualizarPedidoLocal({ user_id: updated.user_id, user: updated.user })
        showNotification('Vendedor del pedido actualizado')
      } else if (onUpdatePedido) {
        onUpdatePedido(updated)
      }
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al cambiar el vendedor')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setCambiandoVendedor(false)
      }
    }
  }

  const handleSaveDescription = async () => {
    if (!canEditDescription) return
    const targetPedidoId = currentPedido.id
    try {
      setError('')
      const updated = await updatePedido(targetPedidoId, { comentario: tempComentario, descripcion: tempComentario })
      if (currentPedidoRef.current?.id === targetPedidoId) {
        currentPedidoRef.current = updated
        setCurrentPedido(updated)
        setIsEditCommentActive(false)
        showNotification('Descripción actualizada')
      }
      if (onUpdatePedido) onUpdatePedido(updated)
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al guardar la descripción')
      }
    }
  }

  const handleStartEditAtribucion = async () => {
    if (!canEditAtribucion || !currentPedido) return
    setAtribucionCanal(currentPedido.canal_marketing || 'organico')
    setAtribucionCampaniaId(currentPedido.meta_campania_id || '')
    setAsociarCampania(Boolean(currentPedido.meta_campania_id))
    setIsEditingAtribucion(true)

    if (campanias.length === 0) {
      setLoadingCampanias(true)
      try {
        const list = await fetchCampanias()
        setCampanias(list)
      } catch (err) {
        console.error('Error al cargar campañas de Meta:', err)
      } finally {
        setLoadingCampanias(false)
      }
    }
  }

  const handleSaveAtribucion = async () => {
    if (!canEditAtribucion || !currentPedido || savingAtribucion) return
    const targetPedidoId = currentPedido.id
    try {
      setError('')
      setSavingAtribucion(true)
      const campaniaToSend =
        atribucionCanal === 'ctwa' || asociarCampania ? atribucionCampaniaId || null : null
      const updated = await actualizarAtribucion(targetPedidoId, {
        canal_marketing: atribucionCanal,
        meta_campania_id: campaniaToSend,
      })
      if (currentPedidoRef.current?.id === targetPedidoId) {
        currentPedidoRef.current = updated
        setCurrentPedido(updated)
        setIsEditingAtribucion(false)
        showNotification('Atribución actualizada correctamente')
      }
      if (onUpdatePedido) onUpdatePedido(updated)
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al actualizar la atribución')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setSavingAtribucion(false)
      }
    }
  }

  // Cambios que no necesitan volver a pedir el pedido (comentarios, imágenes nuevas).
  // Actualiza currentPedidoRef sincrónicamente para que llamadas consecutivas en el mismo tick
  // (ej. onChange de comentarios + onImagenesAgregadas) conserven ambos cambios sin pisarse.
  const actualizarPedidoLocal = (cambios: Partial<Pedido>) => {
    const base = currentPedidoRef.current ?? currentPedido
    if (!base) return
    const actualizado: Pedido = { ...base, ...cambios }
    currentPedidoRef.current = actualizado
    setCurrentPedido(actualizado)
    onUpdatePedido?.(actualizado)
  }

  const handleCompleteTask = async (task: ResponsableEtapa | null, stage: Etapa) => {
    if (!currentPedido) return
    const targetPedidoId = currentPedido.id
    const targetKey = task?.id || stage.id
    try {
      setError('')
      setCompletingTaskId(targetKey)

      if (task) {
        await completeOperarioTask(task.id)
      } else {
        const storedUser = getStoredUser()
        const newTask = await assignTask({
          pedido_id: targetPedidoId,
          etapa_id: stage.id,
          user_id: storedUser?.id || null,
          estado: 'completado'
        })
        if (newTask && newTask.estado !== 'completado') {
          await completeOperarioTask(newTask.id)
        }
      }

      if (currentPedidoRef.current?.id === targetPedidoId) {
        showNotification(`✓ Etapa "${stage.nombre}" completada`)
      }

      // Actualizar asignaciones
      const updatedAssignments = await fetchResponsablesEtapas({ pedido_id: targetPedidoId }).catch(() => [])
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setAssignments(updatedAssignments)
      }

      // Actualizar pedido por si cambió su estado global
      const updatedPedido = await getPedido(targetPedidoId).catch(() => null)
      if (updatedPedido) {
        if (currentPedidoRef.current?.id === targetPedidoId) {
          currentPedidoRef.current = updatedPedido
          setCurrentPedido(updatedPedido)
        }
        if (onUpdatePedido) onUpdatePedido(updatedPedido)
      }
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al completar la etapa')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setCompletingTaskId(null)
      }
    }
  }

  // Completa todas las etapas de un producto con una sola petición al servidor
  const handleCompleteAllStages = async (productoId: number, productoNombre: string) => {
    if (!currentPedido || completingProductId !== null) return
    if (!confirm(`¿Completar todas las etapas pendientes de "${productoNombre}"?`)) return
    const targetPedidoId = currentPedido.id

    try {
      setError('')
      setCompletingProductId(productoId)

      const { completadas } = await completarEtapasProducto(targetPedidoId, productoId)
      if (currentPedidoRef.current?.id === targetPedidoId) {
        showNotification(
          completadas > 0
            ? `✓ ${completadas} etapa(s) de "${productoNombre}" completadas`
            : `"${productoNombre}" ya tenía todas sus etapas completadas`
        )
      }

      // Refrescar tareas (etapas y estados) y pedido (estado y progreso)
      const [updatedAssignments, updatedPedido] = await Promise.all([
        fetchResponsablesEtapas({ pedido_id: targetPedidoId }).catch(() => null),
        getPedido(targetPedidoId).catch(() => null)
      ])
      if (currentPedidoRef.current?.id === targetPedidoId) {
        if (updatedAssignments) setAssignments(updatedAssignments)
        if (updatedPedido) {
          currentPedidoRef.current = updatedPedido
          setCurrentPedido(updatedPedido)
        }
      }
      if (updatedPedido && onUpdatePedido) onUpdatePedido(updatedPedido)
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al completar las etapas del producto')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setCompletingProductId(null)
      }
    }
  }

  // Admin: vuelve a armar las etapas del producto en este pedido con la última configuración del producto
  const handleRegenerateStages = async (productoId: number, productoNombre: string) => {
    if (!currentPedido || regeneratingProductId !== null) return
    if (!confirm(`¿Regenerar las etapas de "${productoNombre}" con la última configuración del producto?\n\nSe agregan las etapas nuevas y se quitan las que no empezaron. Las ya iniciadas o completadas se conservan.`)) return
    const targetPedidoId = currentPedido.id

    try {
      setError('')
      setRegeneratingProductId(productoId)

      const { message } = await regenerarEtapasProducto(targetPedidoId, productoId)
      if (currentPedidoRef.current?.id === targetPedidoId) {
        showNotification(`✓ ${message}`)
      }

      // Refrescar tareas (etapas y estados) y pedido (estado y progreso)
      const [updatedAssignments, updatedPedido] = await Promise.all([
        fetchResponsablesEtapas({ pedido_id: targetPedidoId }).catch(() => null),
        getPedido(targetPedidoId).catch(() => null)
      ])
      if (currentPedidoRef.current?.id === targetPedidoId) {
        if (updatedAssignments) setAssignments(updatedAssignments)
        if (updatedPedido) {
          currentPedidoRef.current = updatedPedido
          setCurrentPedido(updatedPedido)
        }
      }
      if (updatedPedido && onUpdatePedido) onUpdatePedido(updatedPedido)
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al regenerar las etapas del producto')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setRegeneratingProductId(null)
      }
    }
  }

  const handleUncompleteTask = async (task: ResponsableEtapa | null, stage: Etapa) => {
    if (!currentPedido) return
    const targetPedidoId = currentPedido.id
    const targetKey = task?.id || stage.id
    try {
      setError('')
      setCompletingTaskId(targetKey)

      if (task) {
        await uncompleteOperarioTask(task.id)
      } else {
        const storedUser = getStoredUser()
        await assignTask({
          pedido_id: targetPedidoId,
          etapa_id: stage.id,
          user_id: storedUser?.id || null,
          estado: 'pendiente'
        })
      }

      if (currentPedidoRef.current?.id === targetPedidoId) {
        showNotification(`↩ Etapa "${stage.nombre}" marcada como sin completar`)
      }

      // Actualizar asignaciones
      const updatedAssignments = await fetchResponsablesEtapas({ pedido_id: targetPedidoId }).catch(() => [])
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setAssignments(updatedAssignments)
      }

      // Actualizar pedido por si cambió su estado global
      const updatedPedido = await getPedido(targetPedidoId).catch(() => null)
      if (updatedPedido) {
        if (currentPedidoRef.current?.id === targetPedidoId) {
          currentPedidoRef.current = updatedPedido
          setCurrentPedido(updatedPedido)
        }
        if (onUpdatePedido) onUpdatePedido(updatedPedido)
      }
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al desmarcar la etapa')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setCompletingTaskId(null)
      }
    }
  }

  const handleStartTask = async (task: ResponsableEtapa | null, stage: Etapa) => {
    if (!currentPedido) return
    const targetPedidoId = currentPedido.id
    const targetKey = task?.id || stage.id
    try {
      setError('')
      setCompletingTaskId(targetKey)

      if (task) {
        await startOperarioTask(task.id)
      } else {
        const storedUser = getStoredUser()
        const newTask = await assignTask({
          pedido_id: targetPedidoId,
          etapa_id: stage.id,
          user_id: storedUser?.id || null,
          estado: 'en_progreso'
        })
        if (newTask && newTask.estado !== 'en_progreso') {
          await startOperarioTask(newTask.id)
        }
      }

      if (currentPedidoRef.current?.id === targetPedidoId) {
        showNotification(`▶ Etapa "${stage.nombre}" puesta en progreso`)
      }

      // Actualizar asignaciones
      const updatedAssignments = await fetchResponsablesEtapas({ pedido_id: targetPedidoId }).catch(() => [])
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setAssignments(updatedAssignments)
      }

      // Actualizar pedido por si cambió su estado global
      const updatedPedido = await getPedido(targetPedidoId).catch(() => null)
      if (updatedPedido) {
        if (currentPedidoRef.current?.id === targetPedidoId) {
          currentPedidoRef.current = updatedPedido
          setCurrentPedido(updatedPedido)
        }
        if (onUpdatePedido) onUpdatePedido(updatedPedido)
      }
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al iniciar la etapa')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setCompletingTaskId(null)
      }
    }
  }

  const handleCancelTask = async (task: ResponsableEtapa | null, stage: Etapa) => {
    if (!currentPedido) return
    const targetPedidoId = currentPedido.id
    const targetKey = task?.id || stage.id
    try {
      setError('')
      setCompletingTaskId(targetKey)

      if (task) {
        await cancelOperarioTask(task.id)
      } else {
        const storedUser = getStoredUser()
        await assignTask({
          pedido_id: targetPedidoId,
          etapa_id: stage.id,
          user_id: storedUser?.id || null,
          estado: 'pendiente'
        })
      }

      if (currentPedidoRef.current?.id === targetPedidoId) {
        showNotification(`⏸ Etapa "${stage.nombre}" pausada (a pendiente)`)
      }

      // Actualizar asignaciones
      const updatedAssignments = await fetchResponsablesEtapas({ pedido_id: targetPedidoId }).catch(() => [])
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setAssignments(updatedAssignments)
      }

      // Actualizar pedido por si cambió su estado global
      const updatedPedido = await getPedido(targetPedidoId).catch(() => null)
      if (updatedPedido) {
        if (currentPedidoRef.current?.id === targetPedidoId) {
          currentPedidoRef.current = updatedPedido
          setCurrentPedido(updatedPedido)
        }
        if (onUpdatePedido) onUpdatePedido(updatedPedido)
      }
    } catch (err: unknown) {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setError(err instanceof Error ? err.message : 'Error al pausar la etapa')
      }
    } finally {
      if (currentPedidoRef.current?.id === targetPedidoId) {
        setCompletingTaskId(null)
      }
    }
  }

  // Imágenes de la portada: las del pedido (la principal primero, luego por orden).
  // Si el pedido no tiene, se usa la imagen del producto como antes.
  const productCoverUrl =
    currentPedido.productos?.find((prod) => (prod as any).imagen_principal?.url)?.imagen_principal?.url ||
    currentPedido.productos?.[0]?.imagen_principal?.url ||
    currentPedido.productos?.[0]?.imagenes?.[0]?.url
  const coverImages: LightboxImage[] = currentPedido.imagenes?.length
    ? [...currentPedido.imagenes]
      .sort((a, b) => Number(b.es_principal) - Number(a.es_principal) || a.orden - b.orden)
      .map((img, i) => ({ url: img.url, alt: `Pedido #${currentPedido.id} - imagen ${i + 1}` }))
    : productCoverUrl
      ? [{ url: productCoverUrl, alt: `Portada Pedido #${currentPedido.id}` }]
      : []
  const safeCoverIndex = Math.min(coverIndex, Math.max(coverImages.length - 1, 0))
  const coverUrl = coverImages[safeCoverIndex]?.url
  const hasManyCovers = coverImages.length > 1
  const moveCover = (step: number) =>
    setCoverIndex((safeCoverIndex + step + coverImages.length) % coverImages.length)

  // Cada entrada de productos es una línea; un producto puede repetirse con distintos atributos.
  // Se muestra una tarjeta por producto (las etapas son por producto) con sus líneas adentro.
  const pds = currentPedido.productos || []
  const displayedProducts = pds.reduce((acc, linea) => {
    const existente = acc.find((p) => p.id === linea.id)
    const datosLinea = { cantidad: linea.pivot?.cantidad || 1, atributos: linea.pivot?.atributos ?? {} }
    if (existente) existente.lineas.push(datosLinea)
    else acc.push({ ...linea, lineas: [datosLinea] })
    return acc
  }, [] as (NonNullable<typeof currentPedido.productos>[number] & { lineas: { cantidad: number; atributos: Record<string, string> }[] })[])

  // Tarea de este pedido para una etapa del producto
  const findStageTask = (stageId: number) =>
    assignments.find(
      (t) =>
        t.pedido_id === currentPedido.id &&
        ((t as any).etapa_producto_id === stageId || t.etapa_id === stageId || t.etapa?.id === stageId)
    )

  // Una etapa se habilita solo cuando están completadas todas las etapas de las que depende
  // (etapa_producto_dependencias). El orden no bloquea: las etapas paralelas se habilitan juntas.
  const hasIncompleteDependencies = (stage: Etapa) =>
    (stage.dependencias || []).some((dep) => (findStageTask(dep.id)?.estado || 'pendiente') !== 'completado')

  // Etapas actuales de un producto: todas las no completadas cuyas dependencias ya están completas.
  // Si todo está completo, devuelve la última (para poder revertirla).
  const getProductCurrentStages = (sortedStages: Etapa[]) => {
    const withTask = sortedStages.map((stage) => ({ stage, task: findStageTask(stage.id) }))
    if (withTask.length === 0) return []

    const pending = withTask.filter(({ task }) => task?.estado !== 'completado')
    if (pending.length === 0) return [withTask[withTask.length - 1]]

    const available = pending.filter(({ stage }) => !hasIncompleteDependencies(stage))
    return available.length > 0 ? available : [pending[0]]
  }

  return (
    <Modal
      id={modalId}
      onClose={onClose}
      className=""
      bodyClassName="!p-0"
    >
      <div ref={topAnchorRef} />

      {/* Barra de navegación entre pedidos (Anterior / Siguiente) */}
      {navigation && (
        <div className="flex items-center justify-between gap-3 bg-slate-950/90 border-b border-slate-800 px-4 py-3 pr-14 sm:px-6 sm:pr-16 rounded-t-2xl flex-shrink-0">
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => {
                if (navigation.hasPrev && !navigation.disabled) navigation.onPrev()
              }}
              disabled={!navigation.hasPrev || Boolean(navigation.disabled)}
              aria-label="Pedido anterior"
              title={navigation.hasPrev ? 'Pedido anterior (←)' : 'Primer pedido de la lista'}
              className="inline-flex items-center gap-1.5 rounded-xl border border-slate-700/80 bg-slate-900 px-3 py-1.5 text-xs font-semibold text-slate-200 transition hover:border-slate-600 hover:bg-slate-800 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-35 disabled:hover:bg-slate-900 disabled:hover:border-slate-700/80 disabled:hover:text-slate-200 cursor-pointer"
            >
              <svg viewBox="0 0 24 24" aria-hidden="true" className="size-4 fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]">
                <path d="M15 6l-6 6 6 6" />
              </svg>
              <span className="hidden xs:inline sm:inline">Anterior</span>
            </button>

            {typeof navigation.currentIndex === 'number' &&
              navigation.currentIndex >= 0 &&
              typeof navigation.total === 'number' &&
              navigation.total > 0 && (
                <span
                  className="rounded-lg border border-slate-800 bg-slate-900/80 px-2.5 py-1 text-xs font-semibold tabular-nums text-slate-400"
                  aria-live="polite"
                  aria-atomic="true"
                >
                  <span className="text-white">{navigation.currentIndex + 1}</span>
                  {' / '}
                  {navigation.total}
                </span>
              )}

            <button
              type="button"
              onClick={() => {
                if (navigation.hasNext && !navigation.disabled) navigation.onNext()
              }}
              disabled={!navigation.hasNext || Boolean(navigation.disabled)}
              aria-label="Pedido siguiente"
              title={navigation.hasNext ? 'Pedido siguiente (→)' : 'Último pedido de la lista'}
              className="inline-flex items-center gap-1.5 rounded-xl border border-slate-700/80 bg-slate-900 px-3 py-1.5 text-xs font-semibold text-slate-200 transition hover:border-slate-600 hover:bg-slate-800 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-35 disabled:hover:bg-slate-900 disabled:hover:border-slate-700/80 disabled:hover:text-slate-200 cursor-pointer"
            >
              <span className="hidden xs:inline sm:inline">Siguiente</span>
              <svg viewBox="0 0 24 24" aria-hidden="true" className="size-4 fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]">
                <path d="M9 6l6 6-6 6" />
              </svg>
            </button>
          </div>

          <span className="hidden sm:inline-flex items-center gap-1.5 text-[11px] text-slate-500 select-none">
            <span>Navegar con</span>
            <kbd className="rounded border border-slate-700 bg-slate-900 px-1.5 py-0.5 font-mono text-[10px] text-slate-300">←</kbd>
            <kbd className="rounded border border-slate-700 bg-slate-900 px-1.5 py-0.5 font-mono text-[10px] text-slate-300">→</kbd>
          </span>
        </div>
      )}

      {/* Header de Imagen / Portada */}
      {coverUrl && (
        <div className={`relative h-64 sm:h-56 min-h-[280px] bg-slate-950/90 border-b border-slate-800/80 flex items-center justify-center overflow-hidden group flex-shrink-0 ${navigation ? '' : 'rounded-t-2xl'}`}>
          <div
            className="absolute inset-0 bg-cover bg-center opacity-25 blur-2xl scale-110 pointer-events-none"
            style={{ backgroundImage: `url(${coverUrl})` }}
          />
          <button
            type="button"
            onClick={() => setIsLightboxOpen(true)}
            title="Ver en tamaño completo"
            className="relative z-10 flex h-full max-w-full items-center justify-center p-4 cursor-pointer"
          >
            {/* eslint-disable-next-line @next/next/no-img-element */}
            <img
              key={coverUrl}
              src={coverUrl}
              alt={coverImages[safeCoverIndex]?.alt ?? `Portada Pedido #${currentPedido.id}`}
              className="max-h-full max-w-full object-contain transition duration-200 animate-in fade-in"
            />
          </button>

          {/* Aviso de varias imágenes + ampliar */}
          <div className="absolute top-3 left-3 z-20 flex items-center gap-2">
            {hasManyCovers && (
              <span className="flex items-center gap-1.5 rounded-lg border border-slate-700 bg-slate-900/90 px-2.5 py-1 text-xs font-bold text-white shadow-xl backdrop-blur-md">
                🖼️ {safeCoverIndex + 1} / {coverImages.length} imágenes
              </span>
            )}
            <button
              type="button"
              onClick={() => setIsLightboxOpen(true)}
              className="rounded-lg border border-slate-700 bg-slate-900/90 px-2.5 py-1 text-xs font-bold text-white shadow-xl backdrop-blur-md transition hover:bg-slate-950 cursor-pointer"
            >
              🔍 Ampliar
            </button>
          </div>

          {hasManyCovers && (
            <>
              <button
                type="button"
                aria-label="Imagen anterior"
                onClick={() => moveCover(-1)}
                className="absolute left-3 top-1/2 z-20 grid size-10 -translate-y-1/2 place-items-center rounded-full border border-slate-700 bg-slate-900/80 text-white shadow-xl backdrop-blur-md transition hover:bg-slate-950 cursor-pointer"
              >
                <svg viewBox="0 0 24 24" className="size-5 fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]"><path d="M15 6l-6 6 6 6" /></svg>
              </button>
              <button
                type="button"
                aria-label="Imagen siguiente"
                onClick={() => moveCover(1)}
                className="absolute right-3 top-1/2 z-20 grid size-10 -translate-y-1/2 place-items-center rounded-full border border-slate-700 bg-slate-900/80 text-white shadow-xl backdrop-blur-md transition hover:bg-slate-950 cursor-pointer"
              >
                <svg viewBox="0 0 24 24" className="size-5 fill-none stroke-current stroke-2 [stroke-linecap:round] [stroke-linejoin:round]"><path d="M9 6l6 6-6 6" /></svg>
              </button>
              <div className="absolute bottom-4 left-1/2 z-20 flex -translate-x-1/2 gap-1.5">
                {coverImages.map((img, i) => (
                  <button
                    key={`${img.url}-${i}`}
                    type="button"
                    aria-label={`Ver imagen ${i + 1}`}
                    onClick={() => setCoverIndex(i)}
                    className={`h-2 rounded-full transition-all cursor-pointer ${i === safeCoverIndex ? 'w-5 bg-white' : 'w-2 bg-white/40 hover:bg-white/70'}`}
                  />
                ))}
              </div>
            </>
          )}

          {onOpenGallery && (
            <div className="absolute bottom-3 right-3 z-20">
              <button
                type="button"
                onClick={() => onOpenGallery(currentPedido)}
                className="bg-slate-900/90 hover:bg-slate-950 text-white text-xs font-bold px-3 py-1.5 rounded-lg border border-slate-700 backdrop-blur-md flex items-center gap-1.5 shadow-xl transition"
              >
                🖼️ Cambiar Portada / Ver Galería ({currentPedido.imagenes?.length || 1})
              </button>
            </div>
          )}
        </div>
      )}

      {/* Segunda parte (el scroll lo maneja el cuerpo del Modal) */}
      <div className="px-4 py-6 md:p-6 space-y-6 text-slate-300">
        {/* Notificación rápida */}
        {notification && (
          <div className="bg-emerald-500/10 border border-emerald-500/20 text-emerald-300 px-4 py-2 rounded-xl text-xs font-semibold text-center animate-in fade-in">
            ✓ {notification}
          </div>
        )}

        {error && (
          <div className="bg-rose-500/10 border border-rose-500/20 text-rose-300 px-4 py-2 rounded-xl text-xs font-semibold text-center animate-in fade-in">
            ⚠️ {error}
          </div>
        )}

        {/* Header del Modal */}
        <div className="border-b border-slate-800 pb-4 space-y-4">
          {/* Fila Superior: Título + Estado a la izquierda, Acciones a la derecha */}
          <div className="flex flex-col sm:flex-row sm:items-start justify-between gap-4 pr-8">
            <div className="text-left space-y-1.5 min-w-0">
              <div className="flex flex-wrap items-center gap-2 md:gap-3">
                <div className='flex flex-row items-center gap-2'>
                  <button
                    type="button"
                    onClick={handleOpenClientModal}
                    className="group text-left flex items-center gap-2 hover:opacity-80 transition cursor-pointer"
                    title="Ver ficha completa del cliente"
                  >
                    <SubtitleH2 title={`📋 ${currentPedido.cliente?.nombre_empresa || currentPedido.cliente?.nombre_cliente}`} />
                  </button>
                  <span className="text-xs font-mono font-normal text-slate-400 bg-slate-900 border border-slate-800 px-2 py-0.5 rounded-md">
                    #{currentPedido.id}
                  </span>
                </div>
                {/* Estado del Pedido Selector */}
                <div className="flex items-center gap-1.5 bg-slate-950 border border-slate-800 rounded-xl px-3 py-1 shadow-inner">
                  <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider">
                    Estado:
                  </span>
                  {canChangeStatus ? (
                    <SelectStatus
                      value={currentPedido.estado}
                      onChange={handleStatusChange}
                      options={PEDIDO_STATE_OPTIONS}
                    />
                  ) : (
                    <span className="text-xs font-bold text-blue-400 pr-1">
                      {PEDIDO_STATE_OPTIONS.find((opt) => opt.value === currentPedido.estado)?.label || currentPedido.estado}
                    </span>
                  )}
                </div>

                {/* Aviso de Pago en Encabezado para Encargada */}
                {isEncargado && (
                  <div
                    className={`flex items-center gap-1.5 border rounded-xl px-3 py-1 shadow-inner text-xs font-bold ${
                      isPedidoPagoCompletado(currentPedido)
                        ? 'bg-emerald-500/15 border-emerald-500/30 text-emerald-400'
                        : 'bg-amber-500/15 border-amber-500/30 text-amber-400'
                    }`}
                    title={
                      isPedidoPagoCompletado(currentPedido)
                        ? 'El cliente ha completado el pago de este pedido'
                        : 'El cliente registra pago pendiente de cobro'
                    }
                  >
                    <span
                      className={`size-2 rounded-full ${
                        isPedidoPagoCompletado(currentPedido) ? 'bg-emerald-400' : 'bg-amber-400'
                      }`}
                    ></span>
                    <span>{isPedidoPagoCompletado(currentPedido) ? 'Pago completado' : 'Pago pendiente'}</span>
                  </div>
                )}
              </div>

              <div className="flex flex-wrap items-center gap-x-5 gap-y-1.5 pt-0.5">
                <p className="text-xs text-slate-400">
                  Cliente:{' '}
                  <button
                    type="button"
                    onClick={handleOpenClientModal}
                    className="text-blue-400 font-bold hover:underline cursor-pointer transition inline-flex items-center gap-1"
                  >
                    {currentPedido.cliente?.nombre_cliente || currentPedido.cliente?.nombre_empresa || 'N/A'}
                    {currentPedido.cliente?.nombre_empresa && currentPedido.cliente?.nombre_cliente
                      ? ` (${currentPedido.cliente.nombre_empresa})`
                      : ''}
                  </button>
                </p>

                <p className="text-xs text-slate-400">
                  Vendedor:{' '}
                  {isAdmin ? (
                    <select
                      value={currentPedido.user_id ?? ''}
                      onFocus={cargarVendedores}
                      onChange={(e) => handleCambiarVendedor(Number(e.target.value))}
                      disabled={cambiandoVendedor}
                      title="Cambiar el vendedor del pedido"
                      className="bg-slate-900 border border-slate-750 hover:border-teal-500/50 text-slate-200 font-bold text-xs rounded-lg px-2 py-1 max-w-[180px] disabled:opacity-50 cursor-pointer"
                    >
                      {/* Antes de cargar la lista solo está el vendedor actual */}
                      {!vendedores.some((v) => v.id === currentPedido.user_id) && (
                        <option value={currentPedido.user_id ?? ''}>{currentPedido.user?.name || 'Sin asignar'}</option>
                      )}
                      {vendedores.map((v) => (
                        <option key={v.id} value={v.id}>{v.name}</option>
                      ))}
                    </select>
                  ) : (
                    <span className="text-slate-200 font-bold">
                      {currentPedido.user?.name || 'Sin asignar'}
                    </span>
                  )}
                </p>

                <p className="text-xs text-slate-400">
                  Fecha de creación:{' '}
                  <span className="text-slate-200 font-bold">
                    {currentPedido.created_at
                      ? new Date(currentPedido.created_at).toLocaleDateString('es-AR', {
                        day: '2-digit',
                        month: 'short'
                      })
                      : 'N/A'}
                  </span>
                </p>

                {currentPedido.fecha_entrega && (
                  <p className="text-xs text-slate-400">
                    Fecha de vencimiento:{' '}
                    <span className="text-slate-200 font-bold">
                      {new Date(currentPedido.fecha_entrega + 'T00:00:00').toLocaleDateString('es-AR', {
                        day: '2-digit',
                        month: 'short'
                      })}
                    </span>
                  </p>
                )}

                {['enviado', 'enviado_faltante'].includes(currentPedido.estado) && currentPedido.fecha_envio && (
                  <p className="text-xs text-slate-400">
                    Fecha de envío:{' '}
                    <span className="text-emerald-300 font-bold">
                      {new Date(currentPedido.fecha_envio).toLocaleDateString('es-AR', {
                        day: '2-digit',
                        month: 'short'
                      })}
                    </span>
                  </p>
                )}
              </div>
            </div>

            {/* Botones de acción: Reposición, Remito, Editar Pedido, Galería */}
            <div className="flex flex-wrap items-center gap-2.5 justify-self-end sm:col-start-2 sm:row-start-1 lg:col-start-3">
              {onOpenReposicion && (
                <BotonReponer pedido={currentPedido} onClick={onOpenReposicion} variante="detalle" />
              )}
              {/* Remito en PDF: solo pedidos completados, admin y encargado/a (el propio botón lo controla) */}
              <BotonRemito
                pedido={currentPedido}
                variante="detalle"
                onGenerado={() => {
                  const actualizado = { ...currentPedido, remito_exists: true }
                  setCurrentPedido(actualizado)
                  if (onUpdatePedido) onUpdatePedido(actualizado)
                  showNotification('✓ Remito generado')
                }}
                onError={setError}
              />
              {/* Guía de envío en PDF: cargar/reemplazar/quitar admin y encargado; descargar quien tiene acceso al pedido */}
              <BotonGuia
                pedido={currentPedido}
                variante="detalle"
                onCambio={(_, tieneGuia) => {
                  const actualizado = { ...currentPedido, guia_exists: tieneGuia }
                  setCurrentPedido(actualizado)
                  if (onUpdatePedido) onUpdatePedido(actualizado)
                }}
                onMensaje={(mensaje) => showNotification(`✓ ${mensaje}`)}
                onError={setError}
              />
              {onOpenEdit && isAuthorizedRole && !isOperario && (
                <button
                  type="button"
                  onClick={() => onOpenEdit(currentPedido)}
                  className="bg-slate-900 hover:bg-slate-850 border border-slate-750 hover:border-blue-500/50 text-blue-300 text-xs font-bold px-3.5 py-2 rounded-xl flex items-center gap-1.5 transition shadow-md hover:scale-[1.02] active:scale-[0.98]"
                  title="Editar datos y asignaciones del pedido"
                >
                  <span>✏️</span>
                  <span>Editar Pedido</span>
                </button>
              )}
              {onOpenGallery && (
                <button
                  type="button"
                  onClick={() => onOpenGallery(currentPedido)}
                  className="bg-slate-900 hover:bg-slate-850 border border-slate-750 hover:border-amber-500/50 text-amber-300 text-xs font-bold px-3.5 py-2 rounded-xl flex items-center gap-2 transition shadow-md hover:scale-[1.02] active:scale-[0.98]"
                  title="Gestionar Galería de Imágenes / Planos"
                >
                  <span>🖼️</span>
                  <span>Galería / Planos</span>
                  {currentPedido.imagenes && currentPedido.imagenes.length > 0 && (
                    <span className="bg-amber-500/20 text-amber-300 text-[10px] font-extrabold px-1.5 py-0.5 rounded-full border border-amber-500/30">
                      {currentPedido.imagenes.length}
                    </span>
                  )}
                </button>
              )}
            </div>
          </div>

          {/* Resumen Financiero y Botón de Cobro */}
          {canViewFinancials && currentPedido.precio !== null && currentPedido.precio !== undefined && (
            <div className="bg-slate-950/60 border border-slate-800/80 p-3.5 rounded-xl flex flex-wrap items-center justify-between gap-3 text-xs shadow-inner">
              <div className="flex flex-wrap items-center gap-4 sm:gap-6">
                <div>
                  <span className="text-slate-500 block text-[10px] uppercase font-bold tracking-wider mb-0.5">Precio Total</span>
                  <span className="font-extrabold text-white text-sm">
                    $ {parseFloat(currentPedido.precio.toString()).toLocaleString('es-AR', { minimumFractionDigits: 2 })}
                  </span>
                </div>
                <div>
                  <span className="text-slate-500 block text-[10px] uppercase font-bold tracking-wider mb-0.5">Monto Pagado</span>
                  <span className="font-extrabold text-emerald-400 text-sm">
                    $ {(currentPedido.monto_pagado || 0).toLocaleString('es-AR', { minimumFractionDigits: 2 })}
                  </span>
                </div>
                <div>
                  <span className="text-slate-500 block text-[10px] uppercase font-bold tracking-wider mb-0.5">Saldo Pendiente</span>
                  <span className="font-extrabold text-amber-400 text-sm">
                    $ {(currentPedido.saldo_pendiente ?? Math.max(0, (currentPedido.precio || 0) - (currentPedido.monto_pagado || 0))).toLocaleString('es-AR', { minimumFractionDigits: 2 })}
                  </span>
                </div>
              </div>

              {onOpenPayments && canManagePayments && (
                <button
                  type="button"
                  onClick={() => onOpenPayments(currentPedido)}
                  className="bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition shadow hover:scale-[1.02] active:scale-[0.98]"
                >
                  <span>💵</span>
                  <span>Cargar Cobro</span>
                </button>
              )}
            </div>
          )}

          {/* Aviso de Pago para Encargada (sin montos visibles) */}
          {isEncargado && (
            <div
              className={`p-4 rounded-xl border flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs shadow-inner transition ${
                isPedidoPagoCompletado(currentPedido)
                  ? 'bg-emerald-950/20 border-emerald-500/30 text-emerald-300'
                  : 'bg-amber-950/20 border-amber-500/30 text-amber-300'
              }`}
            >
              <div className="flex items-center gap-3">
                <span className="text-2xl">
                  {isPedidoPagoCompletado(currentPedido) ? '✅' : '⏳'}
                </span>
                <div>
                  <span className="text-slate-400 block text-[10px] uppercase font-bold tracking-wider mb-0.5">
                    Estado de Pago del Cliente
                  </span>
                  <span
                    className={`font-black text-sm sm:text-base flex items-center gap-2 ${
                      isPedidoPagoCompletado(currentPedido) ? 'text-emerald-400' : 'text-amber-400'
                    }`}
                  >
                    {isPedidoPagoCompletado(currentPedido) ? 'Pago completado' : 'Pago pendiente'}
                  </span>
                </div>
              </div>

              <div className="flex items-center gap-2">
                <span
                  className={`px-3 py-1.5 rounded-full text-xs font-bold border ${
                    isPedidoPagoCompletado(currentPedido)
                      ? 'bg-emerald-500/15 border-emerald-500/40 text-emerald-300'
                      : 'bg-amber-500/15 border-amber-500/40 text-amber-300'
                  }`}
                >
                  {isPedidoPagoCompletado(currentPedido)
                    ? 'El pedido se encuentra totalmente pagado'
                    : 'El cliente registra pago pendiente de cobro'}
                </span>
              </div>
            </div>
          )}

          {/* Fila Banner: Alerta de Pedido Pendiente (en su propia fila dedicada) */}
          {currentPedido.estado === 'pendiente' && (
            <div className="bg-gradient-to-r from-amber-500/15 via-amber-500/10 to-amber-500/5 border border-amber-500/30 text-amber-300 px-4 py-3 rounded-xl flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-lg">
              <div className="text-xs space-y-0.5 text-left">
                <span className="font-bold flex items-center gap-1.5 text-sm text-amber-400">
                  <span>⚠️</span> Pedido en Estado Pendiente
                </span>
                <p className="text-slate-300 text-xs">
                  Este pedido no es visible para los operarios hasta que lo pases a{' '}
                  <strong>&quot;Listo para producción&quot;</strong>.
                </p>
              </div>
              {canChangeStatus && (
                <button
                  onClick={() => handleStatusChange('listo_para_produccion')}
                  className="bg-gradient-to-r from-cyan-600 to-blue-600 hover:from-cyan-500 hover:to-blue-500 text-white font-extrabold text-xs px-4 py-2.5 rounded-xl transition shadow-lg shadow-cyan-600/20 hover:scale-[1.02] active:scale-[0.98] whitespace-nowrap shrink-0 flex items-center justify-center gap-1.5"
                >
                  <span>🚀</span>
                  <span>Pasar a Listo para Producción</span>
                </button>
              )}
            </div>
          )}
        </div>

        {/* Cuerpo Principal: Dos Columnas */}
        <div className="grid grid-cols-1 md:grid-cols-12 gap-6">
          {/* Columna Izquierda (8 cols) */}
          <div className="md:col-span-8 space-y-6 text-left">
            {/* Sección: Origen y Atribución */}
            <div className="space-y-2">
              <div className="flex items-center justify-between gap-2">
                <h3 className="text-sm font-bold text-white flex items-center gap-2">
                  <span>📣</span> Origen y Atribución
                </h3>
                {canEditAtribucion && !isEditingAtribucion && (
                  <button
                    type="button"
                    onClick={handleStartEditAtribucion}
                    className="text-xs bg-slate-800 hover:bg-slate-700 hover:text-white text-slate-300 px-2.5 py-1 rounded transition font-semibold cursor-pointer"
                  >
                    Editar
                  </button>
                )}
              </div>

              {canEditAtribucion && isEditingAtribucion ? (
                <div className="bg-slate-950/60 border border-slate-800 rounded-xl p-4 space-y-3">
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                      <label className="block text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1">
                        Canal de origen
                      </label>
                      <select
                        value={atribucionCanal}
                        onChange={(e) => {
                          const nextCanal = e.target.value as CanalMarketing
                          setAtribucionCanal(nextCanal)
                          if (nextCanal === 'ctwa') {
                            setAsociarCampania(true)
                          }
                        }}
                        className="w-full bg-slate-900 border border-slate-700 focus:border-blue-500 rounded-lg px-3 py-2 text-xs text-white focus:outline-none transition"
                      >
                        {CANAL_MARKETING_OPTIONS.map((opt) => (
                          <option key={opt.value} value={opt.value}>
                            {opt.label}
                          </option>
                        ))}
                      </select>
                      {atribucionCanal === 'mercadolibre' && (
                        <p className="mt-1 text-[11px] font-semibold text-yellow-300">
                          MercadoLibre asigna Prioridad Alta automáticamente.
                        </p>
                      )}
                    </div>

                    {(atribucionCanal === 'ctwa' || asociarCampania) && (
                      <div>
                        <label className="block text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1">
                          Campaña de Meta (opcional)
                        </label>
                        <select
                          value={atribucionCampaniaId}
                          onChange={(e) => setAtribucionCampaniaId(e.target.value)}
                          disabled={loadingCampanias}
                          className="w-full bg-slate-900 border border-slate-700 focus:border-blue-500 rounded-lg px-3 py-2 text-xs text-white focus:outline-none transition disabled:opacity-50"
                        >
                          <option value="">
                            {loadingCampanias ? 'Cargando campañas...' : 'Sin campaña asociada'}
                          </option>
                          {atribucionCampaniaId && !campanias.some((c) => c.id === atribucionCampaniaId) && (
                            <option value={atribucionCampaniaId}>
                              {currentPedido.meta_campania?.nombre || `Campaña ${atribucionCampaniaId}`}
                            </option>
                          )}
                          {campanias.map((camp) => (
                            <option key={camp.id} value={camp.id}>
                              {camp.nombre}
                            </option>
                          ))}
                        </select>
                      </div>
                    )}
                  </div>

                  {atribucionCanal !== 'ctwa' && (
                    <label className="inline-flex items-center gap-2 text-xs text-slate-400 cursor-pointer select-none">
                      <input
                        type="checkbox"
                        checked={asociarCampania}
                        onChange={(e) => {
                          setAsociarCampania(e.target.checked)
                          if (!e.target.checked) setAtribucionCampaniaId('')
                        }}
                        className="size-3.5 accent-blue-600"
                      />
                      <span>Asociar a una campaña de Meta</span>
                    </label>
                  )}

                  <div className="flex items-center gap-2 pt-1">
                    <button
                      type="button"
                      disabled={savingAtribucion}
                      onClick={handleSaveAtribucion}
                      className="px-3 py-1.5 bg-blue-600 hover:bg-blue-500 disabled:opacity-50 text-white rounded-lg text-xs font-semibold transition cursor-pointer"
                    >
                      {savingAtribucion ? 'Guardando...' : 'Guardar'}
                    </button>
                    <button
                      type="button"
                      disabled={savingAtribucion}
                      onClick={() => setIsEditingAtribucion(false)}
                      className="px-3 py-1.5 bg-slate-800 hover:bg-slate-700 hover:text-white text-slate-300 rounded-lg text-xs font-semibold transition cursor-pointer"
                    >
                      Cancelar
                    </button>
                  </div>
                </div>
              ) : (
                <div className="bg-slate-950/40 border border-slate-800 rounded-xl p-3.5 space-y-2.5 text-xs">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="text-slate-400">Canal:</span>
                      <span className="font-semibold text-white">
                        {currentPedido.canal_marketing
                          ? CANAL_MARKETING_LABELS[currentPedido.canal_marketing]
                          : CANAL_MARKETING_LABELS.sin_dato}
                      </span>
                      {(currentPedido.origen === 'tiendanube' || currentPedido.origen === 'mercadolibre') && (
                        <PedidoOrigenBadge pedido={{ origen: currentPedido.origen, canal_marketing: currentPedido.canal_marketing }} />
                      )}
                    </div>
                    <span
                      className={`inline-flex items-center rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide ${
                        currentPedido.atribucion_tipo === 'auto'
                          ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                          : currentPedido.atribucion_tipo === 'manual'
                            ? 'border-blue-500/30 bg-blue-500/10 text-blue-300'
                            : 'border-slate-700 bg-slate-800/70 text-slate-400'
                      }`}
                    >
                      Atribución: {ATRIBUCION_TIPO_LABELS[currentPedido.atribucion_tipo ?? 'sin_dato']}
                    </span>
                  </div>

                  {(currentPedido.meta_campania?.nombre ||
                    currentPedido.meta_campania_id ||
                    currentPedido.lead_atribucion?.headline ||
                    currentPedido.lead_atribucion?.recibido_at) && (
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-1.5 pt-2 border-t border-slate-800/80">
                      {(currentPedido.meta_campania?.nombre || currentPedido.meta_campania_id) && (
                        <div>
                          <span className="text-[10px] uppercase font-bold tracking-wider text-slate-500 block">
                            Campaña
                          </span>
                          <span className="text-slate-200 font-medium">
                            {currentPedido.meta_campania?.nombre || currentPedido.meta_campania_id}
                          </span>
                        </div>
                      )}
                      {currentPedido.lead_atribucion?.headline && (
                        <div>
                          <span className="text-[10px] uppercase font-bold tracking-wider text-slate-500 block">
                            Anuncio
                          </span>
                          <span className="text-slate-200 font-medium">
                            {currentPedido.lead_atribucion.headline}
                          </span>
                        </div>
                      )}
                      {currentPedido.lead_atribucion?.recibido_at && (
                        <div>
                          <span className="text-[10px] uppercase font-bold tracking-wider text-slate-500 block">
                            Fecha del contacto
                          </span>
                          <span className="text-slate-200 font-medium">
                            {new Date(currentPedido.lead_atribucion.recibido_at).toLocaleString('es-AR', {
                              day: '2-digit',
                              month: 'short',
                              year: 'numeric',
                              hour: '2-digit',
                              minute: '2-digit',
                            })}
                          </span>
                        </div>
                      )}
                    </div>
                  )}
                </div>
              )}
            </div>

            {/* Sección: Descripción */}
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <h3 className="text-sm font-bold text-white flex items-center gap-2">
                  <span>📝</span> Descripción
                </h3>
                {canEditDescription && !isEditCommentActive && (
                  <button
                    type="button"
                    onClick={() => setIsEditCommentActive(true)}
                    className="text-xs bg-slate-800 hover:bg-slate-700 hover:text-white text-slate-300 px-2 py-1 rounded transition font-semibold"
                  >
                    Editar
                  </button>
                )}
              </div>

              {canEditDescription && isEditCommentActive ? (
                <div className="space-y-2">
                  <textarea
                    value={tempComentario}
                    onChange={(e) => setTempComentario(e.target.value)}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg p-3 text-sm text-white focus:outline-none focus:border-blue-500 transition h-24"
                    placeholder="Agregar una descripción más detallada..."
                  />
                  <div className="flex gap-2">
                    <button
                      type="button"
                      onClick={handleSaveDescription}
                      className="px-3 py-1.5 bg-blue-600 hover:bg-blue-500 text-white rounded text-xs font-semibold"
                    >
                      Guardar
                    </button>
                    <button
                      type="button"
                      onClick={() => {
                        // Descartar lo escrito y volver a la descripción guardada
                        setTempComentario(currentPedido.comentario || currentPedido.descripcion || '')
                        setIsEditCommentActive(false)
                      }}
                      className="px-3 py-1.5 bg-slate-800 hover:bg-slate-700 hover:text-white text-slate-300 rounded text-xs font-semibold transition"
                    >
                      Cancelar
                    </button>
                  </div>
                </div>
              ) : (
                <div
                  onClick={canEditDescription ? () => setIsEditCommentActive(true) : undefined}
                  className={`bg-slate-950/40 border border-slate-850 p-4 rounded-xl transition group ${
                    canEditDescription ? 'cursor-pointer hover:border-blue-500/50 hover:bg-slate-900/60' : ''
                  }`}
                  title={canEditDescription ? 'Haz clic para editar la descripción' : undefined}
                >
                  {(currentPedido.comentario || currentPedido.descripcion) ? (
                    <p className="text-sm text-slate-300 whitespace-pre-wrap group-hover:text-white transition">
                      {currentPedido.comentario || currentPedido.descripcion}
                    </p>
                  ) : (
                    <p className="text-sm text-slate-500 italic group-hover:text-slate-400 transition flex items-center justify-between">
                      <span>No hay descripción añadida. Haz clic para agregar una.</span>
                      <span className="text-xs text-blue-400 font-normal not-italic opacity-0 group-hover:opacity-100 transition">✏️ Clic para editar</span>
                    </p>
                  )}
                </div>
              )}
            </div>

            {/* Sección: Productos y sus Etapas */}
            <div className="space-y-3">
              <h3 className="text-sm font-bold text-white flex items-center gap-2">
                <span>📦</span> Productos y Etapas de Fabricación
              </h3>

              {currentPedido.progreso && (
                <div className="bg-slate-950/40 border border-slate-800 rounded-xl px-4 py-3">
                  <span className="text-[10px] uppercase font-extrabold tracking-wider text-slate-400 block mb-1.5">
                    Progreso del pedido
                  </span>
                  <ProgressBar value={currentPedido.progreso.porcentaje} />
                </div>
              )}

              {pds.length === 0 ? (
                <p className="text-xs text-slate-500 italic">
                  No hay productos asociados a este pedido.
                </p>
              ) : (
                <div className="space-y-3">
                  {displayedProducts.map((prod) => {
                    const prodStages = topologicalSortEtapas(
                      stages.filter((s) => s.producto_id === prod.id)
                    )
                    const qty = prod.lineas.reduce((acc, l) => acc + l.cantidad, 0)
                    const mostrarLineas = prod.lineas.length > 1 || prod.lineas.some((l) => Object.keys(l.atributos).length > 0)
                    const currentStages = getProductCurrentStages(prodStages)
                    const isAccordionOpen = openAccordions[prod.id] || false
                    const prodProgreso = currentPedido.progreso?.productos.find((p) => p.producto_id === prod.id)

                    return (
                      <div
                        key={prod.id}
                        className="bg-slate-950/40 border border-slate-800 rounded-xl p-4 space-y-3 transition hover:border-slate-750"
                      >
                        {/* Cabecera del producto */}
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          {/* Nombre y cantidad; las líneas con atributos van debajo en mobile
                              y en una columna al lado del nombre desde sm, para aprovechar el ancho */}
                          <div className="flex min-w-0 flex-1 flex-col gap-1.5 text-left sm:flex-row sm:items-start sm:gap-4">
                            <div className="min-w-0 sm:max-w-[40%] sm:shrink-0">
                              <span className="text-sm font-bold text-white block">
                                {prod.nombre}
                                {prod.deleted_at && (
                                  <span
                                    className="ml-1.5 inline-block rounded border border-amber-500/30 bg-amber-500/10 px-1.5 py-0.5 text-[10px] font-semibold text-amber-300 align-middle"
                                    title="Este producto fue archivado del catálogo activo"
                                  >
                                    Archivado
                                  </span>
                                )}
                              </span>
                              {/* Cantidad bien visible: es lo primero que se mira al producir */}
                              <span className="mt-1 inline-flex items-baseline gap-1 rounded-md border border-blue-500/30 bg-blue-500/10 px-2 py-0.5 text-blue-200">
                                <span className="text-base font-extrabold tabular-nums leading-none">{qty}</span>
                                <span className="text-[10px] font-bold uppercase tracking-wide">unidades</span>
                              </span>
                            </div>
                            {/* Líneas del producto: cantidad y atributos de cada una */}
                            {mostrarLineas && (
                              <ul className="min-w-0 flex-1 space-y-1 sm:border-l sm:border-slate-800 sm:pl-4">
                                {prod.lineas.map((linea, i) => (
                                  <li key={i} className="flex flex-wrap items-center gap-1.5">
                                    <span className="rounded bg-slate-800 px-1.5 py-0.5 text-xs font-bold tabular-nums text-white">x{linea.cantidad}</span>
                                    <AtributosLineaResumen product={prod} valores={linea.atributos} />
                                  </li>
                                ))}
                              </ul>
                            )}
                          </div>

                          <div className="flex shrink-0 flex-col items-end gap-1.5">
                            {/* Completar todas las etapas del producto de una vez */}
                            {isAdminOrEncargado && prodProgreso && prodProgreso.porcentaje !== null && prodProgreso.porcentaje < 100 && currentPedido.estado !== 'pendiente' && (
                              <button
                                type="button"
                                disabled={completingProductId !== null || completingTaskId !== null}
                                onClick={() => handleCompleteAllStages(prod.id, prod.nombre)}
                                className="shrink-0 bg-emerald-600/20 hover:bg-emerald-600/30 border border-emerald-500/40 disabled:opacity-50 disabled:cursor-not-allowed text-emerald-300 text-[11px] font-bold px-2.5 py-1 rounded-lg flex items-center gap-1 transition cursor-pointer"
                                title="Marcar todas las etapas pendientes de este producto como completadas"
                              >
                                <span>✓✓</span>
                                <span>{completingProductId === prod.id ? 'Completando...' : 'Completar todas'}</span>
                              </button>
                            )}

                            {/* Solo admin: rehace las etapas del producto con la última configuración, en cualquier estado del pedido */}
                            {isAdmin && (
                              <button
                                type="button"
                                disabled={regeneratingProductId !== null || completingProductId !== null || completingTaskId !== null}
                                onClick={() => handleRegenerateStages(prod.id, prod.nombre)}
                                className="shrink-0 bg-slate-800/60 hover:bg-slate-700/70 border border-slate-700 disabled:opacity-50 disabled:cursor-not-allowed text-slate-300 text-[10px] font-semibold px-2 py-0.5 rounded-md flex items-center gap-1 transition cursor-pointer"
                                title="Regenerar las etapas de este producto con la última configuración (solo admin)"
                              >
                                <span aria-hidden="true">↻</span>
                                <span>{regeneratingProductId === prod.id ? 'Regenerando...' : 'Regenerar etapas'}</span>
                              </button>
                            )}
                          </div>
                        </div>

                        {/* Etapas actuales a la vista (varias si hay etapas paralelas habilitadas).
                            Cada fila: nombre + estado a la izquierda y acciones a la derecha;
                            si no entra en el ancho de la tarjeta, las acciones bajan a la línea siguiente */}
                        {currentStages.length > 0 ? (
                          <div className="space-y-2">
                            <span className="text-[10px] uppercase font-extrabold tracking-wider text-slate-400 block">
                              {currentStages.length > 1 ? 'Etapas Actuales' : 'Etapa Actual'}
                            </span>
                            {currentStages.map((currentInfo) => (
                              <div
                                key={currentInfo.stage.id}
                                className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-lg border border-slate-800 bg-slate-900/50 px-3 py-2"
                              >
                                <div className="flex min-w-0 items-center gap-2">
                                  <span className="truncate text-sm font-bold text-blue-400 capitalize" title={currentInfo.stage.nombre}>
                                    {currentInfo.stage.nombre}
                                  </span>
                                  <span className="shrink-0 text-[10px] font-extrabold uppercase px-2 py-0.5 rounded-md bg-blue-500/10 text-blue-300 border border-blue-500/20">
                                    {currentInfo.task?.estado || 'pendiente'}
                                  </span>
                                </div>
                                {currentInfo.task?.estado !== 'completado' && currentPedido.estado !== 'pendiente' && (
                                  (() => {
                                    const isCurrentBlocked = hasIncompleteDependencies(currentInfo.stage)

                                    if (isCurrentBlocked) {
                                      return (
                                        <span className="text-[10px] font-bold text-rose-400 bg-rose-500/10 border border-rose-500/20 px-2.5 py-1 rounded-lg flex items-center gap-1 shadow-sm">
                                          🔒 Requiere etapa previa
                                        </span>
                                      )
                                    }

                                    if (!canManageStages) {
                                      return null
                                    }

                                    const isCurrentInProgress = currentInfo.task?.estado === 'en_progreso'

                                    return (
                                      <div className="flex flex-wrap items-center gap-1.5">
                                        {isCurrentInProgress ? (
                                          <>
                                            <button
                                              type="button"
                                              disabled={completingTaskId === (currentInfo.task?.id || currentInfo.stage.id)}
                                              onClick={() => handleCompleteTask(currentInfo.task || null, currentInfo.stage)}
                                              className="bg-emerald-600 hover:bg-emerald-500 active:scale-95 disabled:opacity-50 text-white text-xs font-extrabold px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition shadow cursor-pointer"
                                              title="Marcar etapa como completada"
                                            >
                                              <span>✓</span>
                                              <span>{completingTaskId === (currentInfo.task?.id || currentInfo.stage.id) ? 'Guardando...' : 'Completar Etapa'}</span>
                                            </button>
                                            <button
                                              type="button"
                                              disabled={completingTaskId === (currentInfo.task?.id || currentInfo.stage.id)}
                                              onClick={() => handleCancelTask(currentInfo.task || null, currentInfo.stage)}
                                              className="bg-slate-800 hover:bg-slate-700 text-slate-300 border border-slate-700 active:scale-95 disabled:opacity-50 text-xs font-bold px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition shadow cursor-pointer"
                                              title="Pausar o devolver esta etapa a pendiente"
                                            >
                                              <span>⏸</span>
                                              <span>{completingTaskId === (currentInfo.task?.id || currentInfo.stage.id) ? 'Pausando...' : 'Pausar'}</span>
                                            </button>
                                          </>
                                        ) : (
                                          <>
                                            <button
                                              type="button"
                                              disabled={completingTaskId === (currentInfo.task?.id || currentInfo.stage.id)}
                                              onClick={() => handleStartTask(currentInfo.task || null, currentInfo.stage)}
                                              className="bg-blue-600 hover:bg-blue-500 active:scale-95 disabled:opacity-50 text-white text-xs font-bold px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition shadow cursor-pointer"
                                              title="Iniciar esta etapa (en progreso)"
                                            >
                                              <span>▶</span>
                                              <span>{completingTaskId === (currentInfo.task?.id || currentInfo.stage.id) ? 'Iniciando...' : 'Iniciar Etapa'}</span>
                                            </button>
                                            <button
                                              type="button"
                                              disabled={completingTaskId === (currentInfo.task?.id || currentInfo.stage.id)}
                                              onClick={() => handleCompleteTask(currentInfo.task || null, currentInfo.stage)}
                                              className="bg-emerald-600/90 hover:bg-emerald-600 active:scale-95 disabled:opacity-50 text-white text-xs font-extrabold px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition shadow cursor-pointer"
                                              title="Marcar etapa como completada directamente"
                                            >
                                              <span>✓</span>
                                              <span>{completingTaskId === (currentInfo.task?.id || currentInfo.stage.id) ? 'Guardando...' : 'Completar'}</span>
                                            </button>
                                          </>
                                        )}
                                      </div>
                                    )
                                  })()
                                )}
                                {canManageStages && currentInfo.task?.estado === 'completado' && (
                                  <button
                                    type="button"
                                    disabled={completingTaskId === (currentInfo.task?.id || currentInfo.stage.id)}
                                    onClick={() => handleUncompleteTask(currentInfo.task || null, currentInfo.stage)}
                                    className="bg-slate-800 hover:bg-amber-600/30 text-amber-300 border border-amber-500/30 active:scale-95 disabled:opacity-50 text-xs font-bold px-3 py-1.5 rounded-lg flex items-center gap-1.5 transition shadow cursor-pointer"
                                    title="Revertir esta etapa a sin completar"
                                  >
                                    <span>↩️</span>
                                    <span>{completingTaskId === (currentInfo.task?.id || currentInfo.stage.id) ? 'Guardando...' : 'Pasar a Sin Completar'}</span>
                                  </button>
                                )}
                              </div>
                            ))}
                          </div>
                        ) : (
                          isLoadingStages ? (
                          <div className="flex items-center gap-2 py-2 text-xs text-slate-400">
                            <span className="inline-block w-3.5 h-3.5 border-2 border-blue-400 border-t-transparent rounded-full animate-spin" />
                            <span>Cargando etapas...</span>
                          </div>
                        ) : (
                          <span className="text-xs text-slate-500 italic block">Sin etapas</span>
                        )
                        )}

                        {/* Botón del acordeón */}
                        {prodStages.length > 0 && (
                          <div className="border-t border-slate-850 pt-2.5">
                            <button
                              type="button"
                              onClick={() => {
                                setOpenAccordions((prev) => ({
                                  ...prev,
                                  [prod.id]: !isAccordionOpen
                                }))
                              }}
                              className="w-full flex items-center justify-between text-xs text-blue-400 hover:text-blue-300 font-semibold"
                            >
                              <span>
                                {isAccordionOpen
                                  ? '🔼 Ocultar flujo de etapas'
                                  : '🔽 Ver flujo de etapas completo (Grafo)'}
                              </span>
                              <span className="text-[10px] bg-slate-800 text-slate-350 px-2 py-0.5 rounded-full">
                                {prodStages.length} etapas
                              </span>
                            </button>

                            {/* Contenedor del Grafo dentro del Acordeón */}
                            {isAccordionOpen && (
                              <div className="mt-3 p-4 bg-slate-950/80 rounded-xl border border-slate-850 space-y-4 animate-in fade-in slide-in-from-top-1 duration-200">
                                <span className="text-[10px] uppercase font-bold text-slate-500 tracking-wider block">
                                  Grafo de Progreso de Fabricación
                                </span>

                                <div className="flex flex-col md:flex-row md:items-center gap-4 md:gap-2 overflow-x-auto py-2">
                                  {prodStages.map((stage, idx) => {
                                    const task = assignments.find(
                                      (t) =>
                                        t.pedido_id === currentPedido.id &&
                                        ((t as any).etapa_producto_id === stage.id ||
                                          t.etapa_id === stage.id ||
                                          t.etapa?.id === stage.id)
                                    )
                                    const state = task?.estado || 'pendiente'

                                    // Si la etapa ya está completada, no debe bloquearse
                                    const isBlockedNode = state !== 'completado' && hasIncompleteDependencies(stage)

                                    let nodeBg = 'bg-slate-900 border-slate-800 text-slate-400'
                                    let stateLabel = 'Pendiente'
                                    if (state === 'completado') {
                                      nodeBg =
                                        'bg-emerald-500/10 border-emerald-500/30 text-emerald-400'
                                      stateLabel = 'Completado'
                                    } else if (isBlockedNode) {
                                      nodeBg = 'bg-rose-500/10 border-rose-500/30 text-rose-400'
                                      stateLabel = 'Bloqueada'
                                    } else if (state === 'en_progreso') {
                                      nodeBg =
                                        'bg-blue-500/10 border-blue-500/30 text-blue-400 shadow-[0_0_8px_rgba(59,130,246,0.15)] animate-pulse'
                                      stateLabel = 'En Progreso'
                                    }

                                    const completionDate =
                                      state === 'completado' && (task?.fecha_fin || task?.updated_at)
                                        ? new Date(
                                          task.fecha_fin || task.updated_at
                                        ).toLocaleDateString('es-ES', {
                                          day: 'numeric',
                                          month: 'short',
                                          year: 'numeric'
                                        })
                                        : null

                                    const startDate =
                                      state === 'en_progreso' && (task?.fecha_inicio || task?.updated_at)
                                        ? new Date(
                                          task.fecha_inicio || task.updated_at
                                        ).toLocaleDateString('es-ES', {
                                          day: 'numeric',
                                          month: 'short',
                                          year: 'numeric'
                                        })
                                        : null

                                    return (
                                      <div
                                        key={stage.id}
                                        className="flex flex-col md:flex-row md:items-center flex-shrink-0"
                                      >
                                        <div
                                          className={`border p-2.5 rounded-xl text-center min-w-[130px] ${nodeBg}`}
                                        >
                                          <span className="text-[9px] font-bold uppercase tracking-wider text-slate-500 block mb-0.5">
                                            Etapa {stage.orden}
                                          </span>
                                          <span
                                            className="text-xs font-bold block truncate max-w-[120px]"
                                            title={stage.nombre}
                                          >
                                            {stage.nombre}
                                          </span>
                                          <span className="text-[9px] font-medium block mt-1 uppercase">
                                            {stateLabel}
                                          </span>
                                          {completionDate && (
                                            <span
                                              className="text-[9px] font-medium block mt-1 text-emerald-300/90 font-mono"
                                              title={`Fecha de terminación: ${completionDate}`}
                                            >
                                              {completionDate}
                                            </span>
                                          )}
                                          {startDate && (
                                            <span
                                              className="text-[9px] font-medium block mt-1 text-blue-300/90 font-mono"
                                              title={`Iniciada: ${startDate}`}
                                            >
                                              Desde: {startDate}
                                            </span>
                                          )}
                                           {canManageStages && state === 'completado' && (
                                            <button
                                              type="button"
                                              disabled={completingTaskId === (task?.id || stage.id)}
                                              onClick={() => handleUncompleteTask(task || null, stage)}
                                              className="mt-2 w-full text-[10px] font-bold px-2 py-1 rounded-lg bg-slate-800 hover:bg-amber-600/30 text-amber-300 border border-amber-500/30 active:scale-95 disabled:opacity-50 transition shadow flex items-center justify-center gap-1 cursor-pointer"
                                              title="Pasar esta etapa a sin completar"
                                            >
                                              <span>↩️</span>
                                              <span>{completingTaskId === (task?.id || stage.id) ? 'Guardando...' : 'Anular etapa'}</span>
                                            </button>
                                          )}
                                          {state !== 'completado' && currentPedido.estado !== 'pendiente' && (
                                            !isBlockedNode ? (
                                              canManageStages ? (
                                              <div className="mt-2 flex flex-col gap-1.5">
                                                {state === 'en_progreso' ? (
                                                  <>
                                                    <button
                                                      type="button"
                                                      disabled={completingTaskId === (task?.id || stage.id)}
                                                      onClick={() => handleCompleteTask(task || null, stage)}
                                                      className="w-full text-[10px] font-extrabold px-2 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-500 active:scale-95 disabled:opacity-50 text-white transition shadow flex items-center justify-center gap-1 cursor-pointer"
                                                      title="Completar esta etapa"
                                                    >
                                                      <span>✓</span>
                                                      <span>{completingTaskId === (task?.id || stage.id) ? 'Completo...' : 'Completar'}</span>
                                                    </button>
                                                    <button
                                                      type="button"
                                                      disabled={completingTaskId === (task?.id || stage.id)}
                                                      onClick={() => handleCancelTask(task || null, stage)}
                                                      className="w-full text-[10px] font-semibold px-2 py-1 rounded-lg bg-slate-800 hover:bg-slate-700 text-slate-300 border border-slate-700 active:scale-95 disabled:opacity-50 transition flex items-center justify-center gap-1 cursor-pointer"
                                                      title="Pausar o devolver esta etapa a pendiente"
                                                    >
                                                      <span>⏸</span>
                                                      <span>{completingTaskId === (task?.id || stage.id) ? 'Pausando...' : 'A pendiente'}</span>
                                                    </button>
                                                  </>
                                                ) : (
                                                  <>
                                                    <button
                                                      type="button"
                                                      disabled={completingTaskId === (task?.id || stage.id)}
                                                      onClick={() => handleStartTask(task || null, stage)}
                                                      className="w-full text-[10px] font-bold px-2 py-1 rounded-lg bg-blue-600 hover:bg-blue-500 active:scale-95 disabled:opacity-50 text-white transition shadow flex items-center justify-center gap-1 cursor-pointer"
                                                      title="Poner esta etapa en progreso"
                                                    >
                                                      <span>▶</span>
                                                      <span>{completingTaskId === (task?.id || stage.id) ? 'Iniciando...' : 'En progreso'}</span>
                                                    </button>
                                                    <button
                                                      type="button"
                                                      disabled={completingTaskId === (task?.id || stage.id)}
                                                      onClick={() => handleCompleteTask(task || null, stage)}
                                                      className="w-full text-[10px] font-bold px-2 py-1 rounded-lg bg-emerald-600/90 hover:bg-emerald-600 active:scale-95 disabled:opacity-50 text-white transition shadow flex items-center justify-center gap-1 cursor-pointer"
                                                      title="Completar esta etapa directamente"
                                                    >
                                                      <span>✓</span>
                                                      <span>{completingTaskId === (task?.id || stage.id) ? 'Completo...' : 'Completar'}</span>
                                                    </button>
                                                  </>
                                                )}
                                              </div>
                                              ) : null
                                            ) : (
                                              <div
                                                className="mt-2 w-full text-[10px] font-semibold px-2 py-1 rounded-lg bg-slate-900/90 text-rose-400/80 border border-rose-500/20 flex items-center justify-center gap-1 opacity-80"
                                                title="Esta etapa requiere que se completen las etapas de las que depende"
                                              >
                                                <span>🔒</span>
                                                <span>Bloqueada</span>
                                              </div>
                                            )
                                          )}
                                        </div>

                                        {/* Flecha solo hacia el siguiente nivel: entre etapas paralelas (mismo número) no hay */}
                                        {idx < prodStages.length - 1 && prodStages[idx + 1].orden > stage.orden && (
                                          <div className="flex items-center justify-center py-1 md:py-0 md:px-2">
                                            <span className="text-slate-600 font-bold hidden md:inline">
                                              ➔
                                            </span>
                                            <span className="text-slate-600 font-bold md:hidden">
                                              ↓
                                            </span>
                                          </div>
                                        )}
                                      </div>
                                    )
                                  })}
                                </div>
                              </div>
                            )}
                          </div>
                        )}
                      </div>
                    )
                  })}
                </div>
              )}
            </div>
          </div>

          {/* Columna Derecha - Comentarios y Actividad */}
          <div className="md:col-span-4 border-t md:border-t-0 md:border-l border-slate-800 pt-6 md:pt-0 md:pl-6 flex flex-col">
            <h3 className="text-sm font-bold text-white flex items-center gap-2 mb-3 text-left">
              <span>💬</span> Comentarios y Actividad
            </h3>

            <PedidoComentarios
              key={currentPedido.id}
              pedidoId={currentPedido.id}
              comentarios={currentPedido.comentarios ?? []}
              onChange={(comentarios) => actualizarPedidoLocal({ comentarios })}
              onImagenesAgregadas={(imagenes) =>
                actualizarPedidoLocal({
                  imagenes: [...(currentPedidoRef.current?.imagenes ?? currentPedido.imagenes ?? []), ...imagenes],
                })
              }
            />
          </div>
        </div>
      </div>

      {/* Modal de Cliente, se apila encima del pedido */}
      <ClientDetailModal
        clienteId={clientIdForModal}
        canEdit={!isOperario}
        shippingOnly={clientShippingOnly}
        onClientUpdated={(updatedCliente) =>
          actualizarPedidoLocal({ cliente: updatedCliente })
        }
      />
      {isLightboxOpen && coverImages.length > 0 && (
        <ImageLightbox
          images={coverImages}
          initialIndex={safeCoverIndex}
          onIndexChange={setCoverIndex}
          onClose={() => setIsLightboxOpen(false)}
        />
      )}
    </Modal>
  )
}
