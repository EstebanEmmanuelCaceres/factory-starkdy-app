'use client'

import { Suspense, useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'next/navigation'
import RoleGuard from '@/components/RoleGuard'
import OrderImageGallery from '@/components/OrderImageGallery'
import Modal from '@/components/Modal'
import PedidoDetailModal from '@/components/PedidoDetailModal'
import PedidoOrigenBadge from '@/components/PedidoOrigenBadge'
import OperarioStagePopoverBadge from '@/components/OperarioStagePopoverBadge'
import PedidosAccionMasiva from '@/components/PedidosAccionMasiva'
import ProgressBar from '@/components/ProgressBar'
import EditPedidoModal from '@/components/EditPedidoModal'
import PaymentModal from '@/components/PaymentModal'
import { fetchOrderImages } from '@/lib/entities/orderImages'
import {
  fetchPedidos,
  fetchCampanias,
  createPedido,
  updatePedido,
  deletePedido,
  generatePedidoTasks,
  fetchPedidoPagos,
  createPedidoPago,
  deletePedidoPago,
  createPedidoComentario,
  isPedidoPagoCompletado,
  CANAL_MARKETING_LABELS,
  CANAL_MARKETING_OPTIONS,
  type Pedido,
  type PedidoFilters,
  type MetaCampaniaResumen,
  type CreatePedidoInput,
  type UpdatePedidoInput,
  type Pago,
  type ComentarioPedido
} from '@/lib/pedidos'
import { CLIENTE_RUBROS, fetchClientes, createCliente as createNewClient, type Cliente } from '@/lib/clientes'
import { fetchProducts, type Product } from '@/lib/products'
import { getStoredUser, fetchUsers, type User } from '@/lib/auth'
import { fetchEtapas, topologicalSortEtapas, type Etapa } from '@/lib/entities/etapas'
import {
  fetchResponsablesEtapas,
  assignTask,
  removeTaskAssignment,
  type ResponsableEtapa
} from '@/lib/responsable_etapas'
import SelectFilter from '@/components/SelectFilter/SelectFilter'
import { PRIORITY_OPTIONS, PEDIDO_STATE_OPTIONS } from '@/lib/order-status'
import ImagePedido from '@/components/ImagePedido/ImagePedido'
import { CreatePedidoModal } from '@/components/CreatePedidoModal'
import { ReposicionModal, REPOSICION_MODAL_ID } from '@/components/Reposicion/ReposicionModal'
import BotonReponer from '@/components/Reposicion/BotonReponer'
import BotonRemito from '@/components/Remito/BotonRemito'
import BotonGuia from '@/components/Guia/BotonGuia'
import ReposicionBadge from '@/components/Reposicion/ReposicionBadge'
import { AtributosLineaResumen } from '@/components/PedidoAtributos/AtributosLineaResumen'
import { useModalContext } from '@/components/Modal/context/ModalContext'
import PedidoThumbnail from '@/components/PedidoThumbnail'
import ClientQuickPasteBox from '@/components/ClientQuickPasteBox'
import { type ParsedClienteData } from '@/lib/parseClienteText'

const INACTIVE_ESTADOS = ['completado', 'finalizado', 'cancelado', 'enviado', 'enviado_faltante']

// Portada del pedido: imagen principal, o la primera del pedido, o la de sus productos
const getPedidoCoverUrl = (pedido: Pedido) =>
  pedido.imagen_principal?.url ||
  pedido.imagenes?.find((img) => img.es_principal)?.url ||
  pedido.imagenes?.[0]?.url ||
  pedido.productos?.find((prod) => prod.imagen_principal?.url)?.imagen_principal?.url ||
  pedido.productos?.[0]?.imagen_principal?.url ||
  pedido.productos?.[0]?.imagenes?.[0]?.url ||
  null

// Fecha corta sin año, por ejemplo "10 sept"
const formatFechaCorta = (dateVal?: string | null) => {
  if (!dateVal) return null
  const d = new Date(dateVal)
  if (isNaN(d.getTime())) return null
  return d.toLocaleDateString('es-ES', { day: 'numeric', month: 'short' })
}

// Padding de las celdas de la tabla de escritorio (un poco más de aire en pantallas grandes)
const CELL_FIRST = 'pl-4 pr-3 2xl:pl-5 2xl:pr-4 py-3'
const CELL_MID = 'px-3 2xl:px-4 py-3'
const CELL_LAST = 'pl-3 pr-4 2xl:pl-4 2xl:pr-5 py-3'

function PedidosPageContent() {
  const searchParams = useSearchParams()
  const initialCampania = searchParams.get('meta_campania_id') || ''
  const initialCanal =
    searchParams.get('canal_marketing') ||
    (searchParams.get('atribucion_tipo') === 'sin_dato' ? 'sin_dato' : '')
  const hasInitialMarketingFilter = Boolean(initialCampania || initialCanal)

  const [pedidos, setPedidos] = useState<Pedido[]>([])
  const [clientes, setClientes] = useState<Cliente[]>([])
  const [productos, setProductos] = useState<Product[]>([])
  const [operarios, setOperarios] = useState<User[]>([])
  const [campanias, setCampanias] = useState<MetaCampaniaResumen[]>([])
  const [allStages, setAllStages] = useState<Etapa[]>([])
  const [taskAssignments, setTaskAssignments] = useState<ResponsableEtapa[]>([])

  const [currentUser, setCurrentUser] = useState<User | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [successMessage, setSuccessMessage] = useState('')

  // Filtros
  const [searchQuery, setSearchQuery] = useState('')
  const [filterPrioridad, setFilterPrioridad] = useState('')
  const [filterEstado, setFilterEstado] = useState(hasInitialMarketingFilter ? 'todos' : '')
  const [filterVendedor, setFilterVendedor] = useState('')
  const [filterCanal, setFilterCanal] = useState(initialCanal)
  const [filterCampania, setFilterCampania] = useState(initialCampania)

  // Modales
  const [isCreateModalOpen, setIsCreateModalOpen] = useState(false)
  const { open: openModal } = useModalContext()
  const [isEditModalOpen, setIsEditModalOpen] = useState(false)
  const [selectedPedido, setSelectedPedido] = useState<Pedido | null>(null)

  // Estados para Gestión de Imágenes del Pedido
  const [isImagesModalOpen, setIsImagesModalOpen] = useState(false)
  const [selectedPedidoForImages, setSelectedPedidoForImages] = useState<Pedido | null>(null)

  // Estados para el Modal de Visualización Trello
  const [isViewModalOpen, setIsViewModalOpen] = useState(false)
  const [selectedPedidoForView, setSelectedPedidoForView] = useState<Pedido | null>(null)
  const selectedPedidoForViewIdRef = useRef<number | null>(null)
  selectedPedidoForViewIdRef.current = selectedPedidoForView?.id ?? null
  const viewModalRequestIdRef = useRef(0)
  // Pedido elegido para reponer (lo usa ReposicionModal)
  const [pedidoAReponer, setPedidoAReponer] = useState<Pedido | null>(null)
  const [nuevoComentario, setNuevoComentario] = useState('')
  const [isSubmittingComment, setIsSubmittingComment] = useState(false)
  const [isEditCommentActive, setIsEditCommentActive] = useState(false)
  const [tempComentario, setTempComentario] = useState('')
  const [openAccordions, setOpenAccordions] = useState<Record<number, boolean>>({})
  const [verTodosProductos, setVerTodosProductos] = useState(false)

  // Estados para Gestión de Pagos Parciales/Únicos
  const [isPaymentsModalOpen, setIsPaymentsModalOpen] = useState(false)
  const [selectedPedidoForPayments, setSelectedPedidoForPayments] = useState<Pedido | null>(null)
  const [pedidoPayments, setPedidoPayments] = useState<Pago[]>([])
  const [paymentFormData, setPaymentFormData] = useState({
    monto: '',
    medio_pago: 'efectivo',
    tipo_cobro: 'parcial' as 'seña' | 'parcial' | 'saldo' | 'unico',
    observaciones: '',
    fecha_pago: ''
  })
  const [paymentError, setPaymentError] = useState('')
  const [paymentSuccess, setPaymentSuccess] = useState('')
  const [isSubmittingPayment, setIsSubmittingPayment] = useState(false)

  // Estados para el flujo Wizard de creación
  const [wizardStep, setWizardStep] = useState<'select_client' | 'client_confirmation' | 'order_details' | 'order_confirmation'>('select_client')
  const [selectedWizardClient, setSelectedWizardClient] = useState<Cliente | null>(null)
  const [createdPedidoResult, setCreatedPedidoResult] = useState<Pedido | null>(null)
  const [clientMode, setClientMode] = useState<'search' | 'create'>('search')
  const [wizardNewClient, setWizardNewClient] = useState<any | null>(null)

  const [formData, setFormData] = useState({
    cliente_id: '',
    codigo: '',
    prioridad: 'normal' as 'normal' | 'alta',
    fecha_entrega: '',
    estado: 'pendiente',
    selectedProductIds: [] as number[],
    productQuantities: {} as Record<number, number>,
    precio: '',
    comentario: '',
    tipo_pago: 'parcial' as 'unico' | 'parcial',
    monto_pago_inicial: '',
    medio_pago_inicial: 'transferencia',
    observaciones_pago_inicial: ''
  })

  // Ordenamiento
  // Por defecto: fecha de creación ascendente (el primero creado arriba, el último al final)
  const [sortField, setSortField] = useState<string | null>('created_at')
  const [sortDirection, setSortDirection] = useState<'asc' | 'desc'>('asc')

  // Paginación
  const [currentPage, setCurrentPage] = useState(1)
  // Pedidos marcados en la tabla para cambiarlos en lote (solo admin)
  const [seleccionados, setSeleccionados] = useState<number[]>([])

  useEffect(() => {
    setCurrentPage(1)
  }, [searchQuery, filterPrioridad, filterEstado, filterVendedor, filterCanal, filterCampania])

  const handleSort = (field: string) => {
    if (sortField === field) {
      setSortDirection(prev => (prev === 'asc' ? 'desc' : 'asc'))
    } else {
      setSortField(field)
      setSortDirection('asc')
    }
  }

  // Flecha de orden para los encabezados de la tabla
  const sortArrow = (...fields: string[]) =>
    sortField && fields.includes(sortField) ? (sortDirection === 'asc' ? ' ▲' : ' ▼') : ''

  const [clientSearchText, setClientSearchText] = useState('')
  const [isClientDropdownOpen, setIsClientDropdownOpen] = useState(false)
  const [productSearchQuery, setProductSearchQuery] = useState('')
  const [isCreateClienteModalOpen, setIsCreateClienteModalOpen] = useState(false)
  const [localEtapas, setLocalEtapas] = useState<any[]>([])
  const [localAssignments, setLocalAssignments] = useState<Record<string, number | null>>({})
  const [clienteFormData, setClienteFormData] = useState({
    nombre_cliente: '',
    nombre_empresa: '',
    rubro: '',
    email: '',
    telefono: '',
    dni: '',
    direccion: '',
    provincia: '',
    cp: '',
    localidad: '',
    saldo: 0,
    observaciones: ''
  })
  const [isClientExtraOpen, setIsClientExtraOpen] = useState(false)
  const [needsEmpresaWarning, setNeedsEmpresaWarning] = useState(false)
  const wizardEmpresaInputRef = useRef<HTMLInputElement | null>(null)

  const handleApplyParsedCliente = (parsed: ParsedClienteData) => {
    setClienteFormData((prev) => ({
      ...prev,
      nombre_cliente: parsed.nombre_cliente || prev.nombre_cliente,
      nombre_empresa: parsed.nombre_empresa || prev.nombre_empresa,
      telefono: parsed.telefono || prev.telefono,
      email: parsed.email || prev.email,
      dni: parsed.dni || prev.dni,
      direccion: parsed.direccion || prev.direccion,
      provincia: parsed.provincia || prev.provincia,
      cp: parsed.cp || prev.cp,
      localidad: parsed.localidad || prev.localidad,
      observaciones: parsed.observaciones || prev.observaciones
    }))
    setIsClientExtraOpen(true)
    if (parsed.missingEmpresa && !clienteFormData.nombre_empresa.trim()) {
      setNeedsEmpresaWarning(true)
      setTimeout(() => {
        wizardEmpresaInputRef.current?.focus()
      }, 50)
    } else {
      setNeedsEmpresaWarning(false)
    }
  }

  // Último texto buscado en el backend y id del último pedido de datos (para ignorar respuestas viejas)
  const lastSearchRef = useRef('')
  const requestIdRef = useRef(0)

  const buildPedidoFilters = (
    search: string,
    priority: string,
    status: string,
    vendedor?: string,
    canal?: string,
    campania?: string
  ): PedidoFilters => {
    const filters: PedidoFilters = {}

    if (search.trim()) {
      filters.search = search.trim()
    }

    if (status) {
      filters.estado = status
    } else {
      // Si el estado es '' (selector en "📊 Estados Activos") y hay búsqueda activa,
      // enviamos 'activos' para que el backend filtre únicamente los estados activos
      if (search.trim()) {
        filters.estado = 'activos'
      }
    }

    if (priority) filters.prioridad = priority
    if (vendedor) filters.user_id = vendedor

    if (canal === 'sin_dato') {
      filters.atribucion_tipo = 'sin_dato'
    } else if (canal) {
      filters.canal_marketing = canal
    }

    if (campania) {
      filters.meta_campania_id = campania
    }

    return filters
  }

  const loadData = async (
    search?: string,
    priority?: string,
    status?: string,
    vendedor?: string,
    canal?: string,
    campania?: string
  ) => {
    const targetSearch = search !== undefined ? search : searchQuery
    const targetPriority = priority !== undefined ? priority : filterPrioridad
    const targetStatus = status !== undefined ? status : filterEstado
    const targetVendedor = vendedor !== undefined ? vendedor : filterVendedor
    const targetCanal = canal !== undefined ? canal : filterCanal
    const targetCampania = campania !== undefined ? campania : filterCampania

    lastSearchRef.current = targetSearch.trim()
    const requestId = ++requestIdRef.current

    setLoading(true)
    setError('')
    try {
      const pedidosData = await fetchPedidos(
        buildPedidoFilters(targetSearch, targetPriority, targetStatus, targetVendedor, targetCanal, targetCampania)
      )

      if (requestId === requestIdRef.current) {
        setPedidos(pedidosData)
        setLoading(false)
      }

      // Cargar catálogos auxiliares en segundo plano sin bloquear la tabla principal
      Promise.all([
        clientes.length === 0 ? fetchClientes().catch(() => null) : Promise.resolve(null),
        productos.length === 0 ? fetchProducts().catch(() => null) : Promise.resolve(null),
        operarios.length === 0 ? fetchUsers().catch(() => null) : Promise.resolve(null),
        allStages.length === 0 ? fetchEtapas().catch(() => null) : Promise.resolve(null),
        campanias.length === 0 ? fetchCampanias().catch(() => null) : Promise.resolve(null)
      ]).then(([clientesData, productosData, usersData, stagesData, campaniasData]) => {
        if (clientesData) setClientes(clientesData)
        if (productosData) setProductos(productosData)
        if (usersData) setOperarios(usersData)
        if (stagesData) setAllStages(stagesData)
        if (campaniasData) setCampanias(campaniasData)
      })
    } catch (err: unknown) {
      if (requestId === requestIdRef.current) {
        setError(err instanceof Error ? err.message : 'Error al cargar los datos')
      }
    } finally {
      if (requestId === requestIdRef.current) setLoading(false)
    }
  }

  // Búsqueda liviana: solo trae pedidos (sin recargar clientes, productos, usuarios ni etapas)
  const searchPedidos = async (
    search: string,
    priority?: string,
    status?: string,
    vendedor?: string,
    canal?: string,
    campania?: string
  ) => {
    lastSearchRef.current = search.trim()
    const requestId = ++requestIdRef.current

    const targetPriority = priority !== undefined ? priority : filterPrioridad
    const targetStatus = status !== undefined ? status : filterEstado
    const targetVendedor = vendedor !== undefined ? vendedor : filterVendedor
    const targetCanal = canal !== undefined ? canal : filterCanal
    const targetCampania = campania !== undefined ? campania : filterCampania

    setLoading(true)
    setError('')
    try {
      const pedidosData = await fetchPedidos(
        buildPedidoFilters(search, targetPriority, targetStatus, targetVendedor, targetCanal, targetCampania)
      )
      if (requestId === requestIdRef.current) setPedidos(pedidosData)
    } catch (err: unknown) {
      if (requestId === requestIdRef.current) {
        setError(err instanceof Error ? err.message : 'Error al buscar pedidos')
      }
    } finally {
      if (requestId === requestIdRef.current) setLoading(false)
    }
  }

  // Refresco silencioso tras completar una etapa desde el listado (sin parpadeo de loading)
  const refreshPedidosSilently = async () => {
    try {
      const pedidosData = await fetchPedidos(
        buildPedidoFilters(searchQuery, filterPrioridad, filterEstado, filterVendedor, filterCanal, filterCampania)
      )
      setPedidos(pedidosData)
    } catch (err) {
      console.error('Error al refrescar pedidos:', err)
    }
  }

  // Buscar en el backend automáticamente 400 ms después de la última tecla
  useEffect(() => {
    if (searchQuery.trim() === lastSearchRef.current) return

    const timer = setTimeout(() => {
      // Si mientras tanto ya se buscó (Enter o botón Buscar), no repetir
      if (searchQuery.trim() === lastSearchRef.current) return
      searchPedidos(searchQuery, filterPrioridad, filterEstado, filterVendedor, filterCanal, filterCampania)
    }, 400)

    return () => clearTimeout(timer)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchQuery, filterPrioridad, filterEstado, filterVendedor, filterCanal, filterCampania])

  const reloadStages = async () => {
    try {
      const stagesData = await fetchEtapas()
      setAllStages(stagesData)
    } catch (err) {
      console.error('Error al recargar etapas:', err)
    }
  }

  useEffect(() => {
    setCurrentUser(getStoredUser())
    loadData()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const showNotification = (message: string) => {
    setSuccessMessage(message)
    setTimeout(() => setSuccessMessage(''), 3000)
  }

  const handleOpenImagesModal = (pedido: Pedido) => {
    setSelectedPedidoForImages(pedido)
    setIsImagesModalOpen(true)
  }

  const resetAllCreateOrderForms = () => {
    setSelectedPedido(null)
    setLocalEtapas([])
    setLocalAssignments({})

    const defaultDeliveryDate = (() => {
      const d = new Date()
      d.setDate(d.getDate() + 15)
      return d.toISOString().split('T')[0]
    })()

    setFormData({
      cliente_id: '',
      codigo: `PD-${Date.now().toString().slice(-6)}`,
      prioridad: 'normal',
      fecha_entrega: defaultDeliveryDate,
      estado: 'pendiente',
      selectedProductIds: [],
      productQuantities: {},
      precio: '',
      comentario: '',
      tipo_pago: 'parcial',
      monto_pago_inicial: '',
      medio_pago_inicial: 'transferencia',
      observaciones_pago_inicial: ''
    })

    setClienteFormData({
      nombre_cliente: '',
      nombre_empresa: '',
      rubro: '',
      email: '',
      telefono: '',
      dni: '',
      direccion: '',
      provincia: '',
      cp: '',
      localidad: '',
      saldo: 0,
      observaciones: ''
    })

    setClientSearchText('')
    setProductSearchQuery('')

    setWizardStep('select_client')
    setSelectedWizardClient(null)
    setCreatedPedidoResult(null)
    setClientMode('search')
    setWizardNewClient(null)
    setIsClientDropdownOpen(false)
    setIsClientExtraOpen(false)
    setNeedsEmpresaWarning(false)
  }

  const handleOpenCreateModal = () => {
    openModal('create-pedido')
  }

  // Tras generar un remito el pedido pasa a tener "Descargar" en vez de "Generar", sin recargar la lista
  const handleRemitoGenerado = (pedidoId: number) => {
    setPedidos((prev) => prev.map((p) => (p.id === pedidoId ? { ...p, remito_exists: true } : p)))
    showNotification('Remito generado correctamente')
  }

  // Tras cargar, reemplazar o quitar la guía, el botón del pedido cambia sin recargar la lista
  const handleGuiaCambio = (pedidoId: number, tieneGuia: boolean) => {
    setPedidos((prev) => prev.map((p) => (p.id === pedidoId ? { ...p, guia_exists: tieneGuia } : p)))
  }

  const handleReponer = (pedido: Pedido) => {
    setPedidoAReponer(pedido)
    openModal(REPOSICION_MODAL_ID)
  }

  const handleOpenEditModal = async (pedido: Pedido) => {
    setSelectedPedido(pedido)
    const productIds = pedido.productos?.map((p) => p.id) || []

    // Cargar etapas configuradas desde la API por producto
    try {
      const stagesResults = await Promise.all(productIds.map(id => fetchEtapas({ producto_id: id })))
      setLocalEtapas(stagesResults.flat())
    } catch (err) {
      console.error('Error al precargar etapas de productos:', err)
      setLocalEtapas([])
    }

    const quantities = pedido.productos?.reduce((acc, curr) => {
      const qty = (curr as any).pivot?.cantidad || 1
      acc[curr.id] = qty
      return acc
    }, {} as Record<number, number>) || {}

    // Si no tiene fecha de entrega, usar hoy + 15 días
    const defaultDeliveryDate = (() => {
      const d = new Date()
      d.setDate(d.getDate() + 15)
      return d.toISOString().split('T')[0]
    })()

    setFormData({
      cliente_id: pedido.cliente_id.toString(),
      codigo: pedido.codigo,
      prioridad: pedido.prioridad,
      fecha_entrega: pedido.fecha_entrega || defaultDeliveryDate,
      estado: pedido.estado,
      selectedProductIds: productIds,
      productQuantities: quantities,
      precio: pedido.precio !== null && pedido.precio !== undefined ? pedido.precio.toString() : '',
      comentario: pedido.comentario || (pedido as any).descripcion || '',
      tipo_pago: pedido.tipo_pago || 'parcial',
      monto_pago_inicial: '',
      medio_pago_inicial: 'transferencia',
      observaciones_pago_inicial: ''
    })
    const assignedClient = clientes.find((c) => c.id === pedido.cliente_id)
    setClientSearchText(assignedClient ? `${assignedClient.nombre_cliente} - ${assignedClient.nombre_empresa}` : '')
    setProductSearchQuery('')

    // Cargar asignaciones de tareas existentes y mapearlas al estado local
    try {
      const assignments = await fetchResponsablesEtapas({ pedido_id: pedido.id })
      setTaskAssignments(assignments)
      const mapped: Record<string, number | null> = {}
      assignments.forEach((a) => {
        const epId = (a as any).etapa_producto_id || a.etapa_id
        if (epId) {
          mapped[epId.toString()] = a.user_id
        }
      })
      setLocalAssignments(mapped)
    } catch (err) {
      console.error('Error al precargar asignaciones:', err)
    }

    setIsEditModalOpen(true)
  }

  const handleProductCheckboxChange = async (productId: number) => {
    const alreadySelected = formData.selectedProductIds.includes(productId)
    const updatedIds = alreadySelected
      ? formData.selectedProductIds.filter((id) => id !== productId)
      : [...formData.selectedProductIds, productId]

    const updatedQuantities = { ...formData.productQuantities }
    if (alreadySelected) {
      delete updatedQuantities[productId]
      setLocalEtapas((stages) => stages.filter((s) => s.producto_id !== productId))
    } else {
      // Sin cantidad: el input muestra el placeholder "1" y al guardar se envía 1
      updatedQuantities[productId] = 0
      try {
        const productStages = await fetchEtapas({ producto_id: productId })
        setLocalEtapas((prevEtapas) => {
          const filtered = prevEtapas.filter(s => s.producto_id !== productId)
          return [...filtered, ...productStages]
        })
      } catch (err) {
        console.error('Error al obtener etapas del producto:', err)
      }
    }

    setFormData((prev) => ({
      ...prev,
      selectedProductIds: updatedIds,
      productQuantities: updatedQuantities
    }))
  }


  const handleProductQuantityChange = (productId: number, val: number) => {
    setFormData((prev) => ({
      ...prev,
      productQuantities: {
        ...prev.productQuantities,
        [productId]: val
      }
    }))
  }

  const handleOpenCreateClienteModal = () => {
    setClienteFormData({
      nombre_cliente: '',
      nombre_empresa: '',
      rubro: '',
      email: '',
      telefono: '',
      dni: '',
      direccion: '',
      provincia: '',
      cp: '',
      localidad: '',
      saldo: 0,
      observaciones: ''
    })
    setIsCreateClienteModalOpen(true)
  }

  const handleCreateClienteSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setError('')
    if (!clienteFormData.rubro.trim()) {
      setError('Debe seleccionar un rubro.')
      return
    }
    try {
      const payload = {
        nombre_cliente: clienteFormData.nombre_cliente.trim(),
        nombre_empresa: clienteFormData.nombre_empresa.trim(),
        rubro: clienteFormData.rubro.trim(),
        email: clienteFormData.email?.trim() || null,
        telefono: clienteFormData.telefono.trim(),
        dni: clienteFormData.dni?.trim() || null,
        direccion: clienteFormData.direccion?.trim() || null,
        provincia: clienteFormData.provincia?.trim() || null,
        cp: clienteFormData.cp?.trim() || null,
        localidad: clienteFormData.localidad?.trim() || null,
        saldo: Number(clienteFormData.saldo) || 0,
        observaciones: clienteFormData.observaciones?.trim() || null
      }
      const newClient = await createNewClient(payload)
      setIsCreateClienteModalOpen(false)
      showNotification('Cliente registrado correctamente')

      // Resetear datos del formulario de cliente
      setClienteFormData({
        nombre_cliente: '',
        nombre_empresa: '',
        rubro: '',
        email: '',
        telefono: '',
        dni: '',
        direccion: '',
        provincia: '',
        cp: '',
        localidad: '',
        saldo: 0,
        observaciones: ''
      })

      // Recargar clientes
      const updatedClients = await fetchClientes()
      setClientes(updatedClients)

      // Auto seleccionar
      setFormData((prev) => ({
        ...prev,
        cliente_id: newClient.id.toString()
      }))
      setClientSearchText(`${newClient.nombre_cliente} - ${newClient.nombre_empresa}`)
      setIsClientDropdownOpen(false)
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al registrar el cliente')
    }
  }

  const handleWizardCreateClienteSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    setError('')
    if (!clienteFormData.rubro.trim()) {
      setError('Debe seleccionar un rubro para el cliente.')
      return
    }
    const payload = {
      nombre_cliente: clienteFormData.nombre_cliente.trim(),
      nombre_empresa: clienteFormData.nombre_empresa.trim(),
      rubro: clienteFormData.rubro.trim(),
      email: clienteFormData.email?.trim() || null,
      telefono: clienteFormData.telefono.trim(),
      dni: clienteFormData.dni?.trim() || null,
      direccion: clienteFormData.direccion?.trim() || null,
      provincia: clienteFormData.provincia?.trim() || null,
      cp: clienteFormData.cp?.trim() || null,
      localidad: clienteFormData.localidad?.trim() || null,
      saldo: Number(clienteFormData.saldo) || 0,
      observaciones: clienteFormData.observaciones?.trim() || null
    }

    setWizardNewClient(payload)

    const tempClient: Cliente = {
      id: 0,
      nombre_cliente: payload.nombre_cliente,
      nombre_empresa: payload.nombre_empresa,
      rubro: payload.rubro,
      telefono: payload.telefono,
      email: payload.email,
      dni: payload.dni,
      direccion: payload.direccion,
      provincia: payload.provincia,
      cp: payload.cp,
      localidad: payload.localidad,
      ingreso: 0,
      valor_total: 0,
      saldo: payload.saldo,
      observaciones: payload.observaciones,
      created_at: '',
      updated_at: ''
    }

    setSelectedWizardClient(tempClient)
    setFormData((prev) => ({
      ...prev,
      cliente_id: 'new'
    }))
    setClientSearchText(`${payload.nombre_cliente} - ${payload.nombre_empresa}`)

    setWizardStep('order_details')
  }

  const handleCreateSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setError('')

    if (!formData.cliente_id) {
      setError('Falta seleccionar el cliente')
      return
    }

    if (!formData.fecha_entrega) {
      setError('Falta seleccionar la fecha estimada de entrega')
      return
    }

    if (!formData.precio || isNaN(parseFloat(formData.precio))) {
      setError('Falta ingresar el precio del pedido')
      return
    }

    const montoInicialNum = formData.monto_pago_inicial ? parseFloat(formData.monto_pago_inicial) : 0
    const precioNum = parseFloat(formData.precio)

    if (montoInicialNum > 0 && montoInicialNum > precioNum) {
      setError(`El pago inicial ($${montoInicialNum.toLocaleString('es-AR')}) no puede superar el precio total ($${precioNum.toLocaleString('es-AR')})`)
      return
    }

    try {
      const isNewClient = formData.cliente_id === 'new'
      const payload: CreatePedidoInput = {
        cliente_id: isNewClient ? null : parseInt(formData.cliente_id),
        cliente: isNewClient ? wizardNewClient : null,
        codigo: formData.codigo.trim() || `PD-${Date.now().toString().slice(-6)}`,
        prioridad: formData.prioridad,
        fecha_entrega: formData.fecha_entrega,
        precio: precioNum,
        comentario: formData.comentario || null,
        descripcion: formData.comentario || null,
        tipo_pago: formData.tipo_pago,
        monto_pago_inicial: montoInicialNum > 0 ? montoInicialNum : null,
        medio_pago_inicial: montoInicialNum > 0 ? formData.medio_pago_inicial : null,
        observaciones_pago_inicial: montoInicialNum > 0 ? formData.observaciones_pago_inicial : null,
        productos: formData.selectedProductIds.map((id) => ({
          id,
          cantidad: formData.productQuantities[id] || 1
        })),
        asignaciones: Object.entries(localAssignments).map(([key, userId]) => ({
          etapa_id: parseInt(key),
          user_id: userId
        }))
      }
      const newPedido = await createPedido(payload)
      showNotification('Pedido creado correctamente')
      setCreatedPedidoResult(newPedido)

      // Limpiar formulario de cliente para evitar que persista en el estado
      setClienteFormData({
        nombre_cliente: '',
        nombre_empresa: '',
        rubro: '',
        email: '',
        telefono: '',
        dni: '',
        direccion: '',
        provincia: '',
        cp: '',
        localidad: '',
        saldo: 0,
        observaciones: ''
      })

      // Recargar la lista de pedidos en segundo plano para cuando se cierre el wizard
      loadData()

      // Pasar al paso final del wizard
      setWizardStep('order_confirmation')
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al crear el pedido')
    }
  }

  const handleEditSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!selectedPedido) return
    setError('')

    if (!formData.cliente_id) {
      setError('Falta seleccionar el cliente')
      return
    }

    if (formData.precio && isNaN(parseFloat(formData.precio))) {
      setError('El precio ingresado debe ser un número válido')
      return
    }

    try {
      const payload: UpdatePedidoInput = {
        cliente_id: parseInt(formData.cliente_id),
        codigo: formData.codigo.trim() || selectedPedido.codigo || `PD-${Date.now().toString().slice(-6)}`,
        prioridad: formData.prioridad,
        fecha_entrega: formData.fecha_entrega || null,
        estado: formData.estado,
        precio: formData.precio ? parseFloat(formData.precio) : null,
        comentario: formData.comentario || null,
        descripcion: formData.comentario || null,
        tipo_pago: formData.tipo_pago,
        productos: formData.selectedProductIds.map((id) => ({
          id,
          cantidad: formData.productQuantities[id] || 1
        })),
        asignaciones: Object.entries(localAssignments).map(([key, userId]) => ({
          etapa_id: parseInt(key),
          user_id: userId
        }))
      }

      await updatePedido(selectedPedido.id, payload)
      setIsEditModalOpen(false)
      showNotification('Pedido actualizado correctamente')
      loadData()
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al actualizar el pedido')
    }
  }

  const handleDelete = async (id: number) => {
    if (!confirm('¿Estás seguro de que deseas dar de baja este pedido? Las asociaciones de productos también serán borradas lógicamente.')) return
    setError('')
    try {
      await deletePedido(id)
      showNotification('Pedido dado de baja correctamente')
      loadData()
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al dar de baja al pedido')
    }
  }

  const handleAssignTask = (stageIdOrTempId: number | string, userIdString: string) => {
    const key = stageIdOrTempId.toString()
    const userId = userIdString ? parseInt(userIdString) : null
    setLocalAssignments(prev => ({
      ...prev,
      [key]: userId
    }))
  }

  const getProductCurrentStage = (pedidoId: number, productStages: Etapa[], tasks: ResponsableEtapa[]) => {
    const pedidoTasks = tasks.filter(t => t.pedido_id === pedidoId)
    const sortedStages = topologicalSortEtapas(productStages)

    // Buscar la primera tarea que no esté completada
    for (const stage of sortedStages) {
      const task = pedidoTasks.find(t => (t as any).etapa_producto_id === stage.id || t.etapa_id === stage.id || t.etapa?.id === stage.id)
      if (task && task.estado !== 'completado') {
        return { stage, task }
      }
    }
    // Si están todas completadas
    if (sortedStages.length > 0) {
      const lastStage = sortedStages[sortedStages.length - 1]
      const lastTask = pedidoTasks.find(t => (t as any).etapa_producto_id === lastStage.id || t.etapa_id === lastStage.id || t.etapa?.id === lastStage.id)
      return { stage: lastStage, task: lastTask }
    }
    return null
  }

  const handleOpenViewModal = async (pedido: Pedido) => {
    const requestId = ++viewModalRequestIdRef.current
    selectedPedidoForViewIdRef.current = pedido.id
    setSelectedPedidoForView(pedido)
    setTempComentario(pedido.comentario || (pedido as any).descripcion || '')
    setNuevoComentario('')
    setIsEditCommentActive(false)
    setOpenAccordions({})
    setVerTodosProductos(false)
    setIsViewModalOpen(true)

    // Cargar asignaciones de tareas para este pedido (ignorando respuestas viejas al navegar rápido)
    try {
      const assignments = await fetchResponsablesEtapas({ pedido_id: pedido.id })
      if (requestId === viewModalRequestIdRef.current && selectedPedidoForViewIdRef.current === pedido.id) {
        setTaskAssignments(assignments)
      }
    } catch (err) {
      console.error('Error al cargar asignaciones de tareas:', err)
    }

    if (requestId !== viewModalRequestIdRef.current) return

    // Precargar imágenes del pedido para la portada estilo Trello
    try {
      const orderImgs = await fetchOrderImages(pedido.id)
      if (requestId === viewModalRequestIdRef.current && selectedPedidoForViewIdRef.current === pedido.id) {
        const primaryImg = orderImgs.find(img => img.es_principal) || orderImgs[0]
        setSelectedPedidoForView(prev => prev && prev.id === pedido.id ? {
          ...prev,
          imagenes: orderImgs,
          imagen_principal: primaryImg
        } : prev)
      }
    } catch (err) {
      console.error('Error al precargar imágenes del pedido:', err)
    }

    if (requestId !== viewModalRequestIdRef.current) return

    // Cargar las etapas asociadas a los productos del pedido
    const productIds = pedido.productos?.map((p) => p.id) || []
    if (productIds.length > 0) {
      try {
        const stagesResults = await Promise.all(productIds.map(id => fetchEtapas({ producto_id: id })))
        const fetchedStages = stagesResults.flat()
        setAllStages(prev => {
          const otherStages = prev.filter(s => !productIds.includes(s.producto_id))
          return [...otherStages, ...fetchedStages]
        })
      } catch (err) {
      }
    }
  }

  const handleRowClick = (e: React.MouseEvent, pedido: Pedido) => {
    const target = e.target as HTMLElement
    if (target.closest('button, select, input, a, [data-prevent-row-click]')) {
      return
    }
    handleOpenViewModal(pedido)
  }

  // ── Gestores de Pagos Parciales/Únicos ─────────────────────────────
  const handleOpenPaymentsModal = (pedido: Pedido) => {
    setSelectedPedidoForPayments(pedido)
    setIsPaymentsModalOpen(true)
  }

  const handleSearchChange = (newVal: string) => {
    // Al usar el buscador, si el filtro de estado está en el valor por defecto (''),
    // se coloca automáticamente en 'todos' ("Todos los estados") para reflejar que la búsqueda abarca todo
    if (!searchQuery && newVal.trim() && !filterEstado) {
      setFilterEstado('todos')
    } else if (searchQuery && !newVal.trim() && filterEstado === 'todos') {
      // Al borrar todo el texto del buscador, si estaba en 'todos', vuelve al valor por defecto ('')
      setFilterEstado('')
    }
    setSearchQuery(newVal)
  }

  const handleSearchKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'Enter') {
      loadData()
    }
  }

  const handleClearSearchInput = () => {
    setSearchQuery('')
    const nextEstado = filterEstado === 'todos' && !filterCanal && !filterCampania ? '' : filterEstado
    if (nextEstado !== filterEstado) {
      setFilterEstado(nextEstado)
    }
    setCurrentPage(1)
    loadData('', filterPrioridad, nextEstado, filterVendedor, filterCanal, filterCampania)
  }

  const handleClearSearch = () => {
    setSearchQuery('')
    setFilterPrioridad('')
    setFilterEstado('')
    setFilterVendedor('')
    setFilterCanal('')
    setFilterCampania('')
    setCurrentPage(1)
    loadData('', '', '', '', '', '')
  }

  const getPriorityBadgeClass = (priority: string) => {
    switch (priority) {
      case 'alta':
        return 'bg-red-500/20 text-red-300 border border-red-500/40'
      case 'normal':
        return 'bg-blue-500/10 text-blue-400 border border-blue-500/20'
      default:
        return 'bg-slate-500/10 text-slate-400 border border-slate-500/20'
    }
  }

  const getStatusLabel = (status: string) => {
    switch (status) {
      case 'listo_para_produccion':
        return 'Listo para Producción'
      case 'completado':
        return 'Completado'
      case 'enviado':
        return 'Enviado'
      case 'enviado_faltante':
        return 'Enviado con Faltante'
      case 'en_progreso':
        return 'En Progreso'
      case 'cancelado':
        return 'Cancelado'
      case 'pendiente':
      default:
        return 'Pendiente'
    }
  }

  const getStatusBadgeClass = (status: string) => {
    switch (status) {
      case 'bloqueada':
        return 'bg-slate-800/80 text-slate-500 border border-slate-700/60'
      case 'listo_para_produccion':
        return 'bg-cyan-500/10 text-cyan-400 border border-cyan-500/20'
      case 'completado':
        return 'bg-emerald-500/10 text-emerald-400 border border-emerald-500/20'
      case 'enviado':
        return 'bg-teal-500/10 text-teal-400 border border-teal-500/20'
      case 'enviado_faltante':
        return 'bg-orange-500/10 text-orange-400 border border-orange-500/20'
      case 'en_progreso':
        return 'bg-amber-500/10 text-amber-400 border border-amber-500/20'
      case 'cancelado':
        return 'bg-rose-500/10 text-rose-400 border border-rose-500/20'
      case 'pendiente':
      default:
        return 'bg-slate-500/10 text-slate-400 border border-slate-500/20'
    }
  }

  const isEncargada = currentUser?.role === 'encargado' || (currentUser?.role as string) === 'encargada'
  const isDisenadora = (currentUser?.role as string) === 'disenadora'

  // Filtrado y ordenamiento de pedidos
  const filteredAndSortedPedidos = pedidos
    .filter((p) => {
      if (!currentUser) return false
      if (currentUser.role === 'vendedor' || currentUser.role === 'disenador') {
        if (p.user_id !== currentUser.id) return false
      }
      if (['operario', 'operator'].includes(currentUser.role)) {
        if (p.estado === 'pendiente') return false
      }

      // Filtro de búsqueda por texto
      if (searchQuery.trim()) {
        const q = searchQuery.toLowerCase().trim()
        const matchCode = (p.codigo || '').toLowerCase().includes(q)
        const matchClientName = (p.cliente?.nombre_cliente || '').toLowerCase().includes(q)
        const matchEmpresa = (p.cliente?.nombre_empresa || '').toLowerCase().includes(q)
        const matchEmail = (p.cliente?.email || '').toLowerCase().includes(q)
        const matchProduct = (p.productos || []).some((prod) => (prod.nombre || '').toLowerCase().includes(q))
        if (!matchCode && !matchClientName && !matchEmpresa && !matchEmail && !matchProduct) {
          return false
        }
      }

      // Filtro por vendedor
      if (filterVendedor) {
        if (p.user_id !== Number(filterVendedor)) return false
      }

      // Filtro por prioridad
      if (filterPrioridad) {
        if (p.prioridad !== filterPrioridad) return false
      }

      // Filtro por canal de marketing / atribución
      if (filterCanal === 'sin_dato') {
        if (p.atribucion_tipo !== 'sin_dato' && (p.atribucion_tipo || p.canal_marketing)) return false
      } else if (filterCanal) {
        if (p.canal_marketing !== filterCanal && p.origen !== filterCanal) return false
      }

      // Filtro por campaña de Meta
      if (filterCampania) {
        if (p.meta_campania_id !== filterCampania) return false
      }

      // Filtro por estado
      if (filterEstado === 'todos') {
        // Muestra todos los estados
      } else if (!filterEstado || filterEstado === 'activos') {
        // Estados activos: excluir completados, cancelados, finalizados y enviados
        if (INACTIVE_ESTADOS.includes(p.estado)) return false
      } else {
        // Estado específico (ej: 'pendiente', 'en_progreso', etc.)
        if (p.estado !== filterEstado) return false
      }

      return true
    })
    .sort((a, b) => {
      // Los pedidos con prioridad alta siempre van arriba del todo
      const isAltaA = a.prioridad === 'alta' ? 1 : 0
      const isAltaB = b.prioridad === 'alta' ? 1 : 0
      if (isAltaA !== isAltaB) return isAltaB - isAltaA

      if (!sortField) return 0

      let valA: any = ''
      let valB: any = ''

      if (sortField === 'cliente') {
        valA = `${a.cliente?.nombre_cliente || ''} ${a.cliente?.nombre_empresa || ''}`.trim().toLowerCase()
        valB = `${b.cliente?.nombre_cliente || ''} ${b.cliente?.nombre_empresa || ''}`.trim().toLowerCase()
      } else if (sortField === 'productos') {
        valA = a.productos?.length || 0
        valB = b.productos?.length || 0
      } else if (sortField === 'prioridad') {
        const priorityOrder = { normal: 1, alta: 2 }
        valA = priorityOrder[a.prioridad] || 0
        valB = priorityOrder[b.prioridad] || 0
      } else if (sortField === 'estado') {
        valA = a.estado.toLowerCase()
        valB = b.estado.toLowerCase()
      } else if (sortField === 'created_at' || sortField === 'fecha_entrega') {
        valA = a.created_at ? new Date(a.created_at).getTime() : 0
        valB = b.created_at ? new Date(b.created_at).getTime() : 0
      } else if (sortField === 'precio') {
        if (isEncargada) {
          valA = isPedidoPagoCompletado(a) ? 1 : 0
          valB = isPedidoPagoCompletado(b) ? 1 : 0
        } else {
          valA = a.precio ? parseFloat(a.precio.toString()) : 0
          valB = b.precio ? parseFloat(b.precio.toString()) : 0
        }
      } else if (sortField === 'user') {
        valA = (a.user?.name || '').toLowerCase()
        valB = (b.user?.name || '').toLowerCase()
      }

      if (valA < valB) return sortDirection === 'asc' ? -1 : 1
      if (valA > valB) return sortDirection === 'asc' ? 1 : -1
      return 0
    })

  const ITEMS_PER_PAGE = 30
  const totalPages = Math.ceil(filteredAndSortedPedidos.length / ITEMS_PER_PAGE)
  const displayedPedidos = filteredAndSortedPedidos.slice(
    (currentPage - 1) * ITEMS_PER_PAGE,
    currentPage * ITEMS_PER_PAGE
  )

  // Navegación anterior/siguiente dentro del modal siguiendo la lista filtrada y ordenada actual
  const currentViewPedidoIndex = selectedPedidoForView
    ? filteredAndSortedPedidos.findIndex((p) => p.id === selectedPedidoForView.id)
    : -1
  const hasPrevPedido = currentViewPedidoIndex > 0
  const hasNextPedido =
    currentViewPedidoIndex >= 0 && currentViewPedidoIndex < filteredAndSortedPedidos.length - 1

  const navigateViewPedido = (direction: -1 | 1) => {
    if (currentViewPedidoIndex < 0) return
    const nextIndex = currentViewPedidoIndex + direction
    if (nextIndex < 0 || nextIndex >= filteredAndSortedPedidos.length) return
    const nextPedido = filteredAndSortedPedidos[nextIndex]
    const targetPage = Math.floor(nextIndex / ITEMS_PER_PAGE) + 1
    if (targetPage !== currentPage) {
      setCurrentPage(targetPage)
    }
    handleOpenViewModal(nextPedido)
  }

  const renderPagination = (position: 'top' | 'bottom') =>
    totalPages > 1 ? (
      <div
        className={`flex flex-col sm:flex-row items-center justify-between gap-3 ${
          position === 'top' ? 'border-b border-slate-800' : 'border-t border-slate-800 mt-auto'
        } bg-slate-950/20 p-4 sm:px-6 sm:py-4`}
      >
        <div className="text-xs text-slate-400 text-center sm:text-left">
          Mostrando <span className="font-semibold text-white">{(currentPage - 1) * ITEMS_PER_PAGE + 1}</span> a{' '}
          <span className="font-semibold text-white">
            {Math.min(currentPage * ITEMS_PER_PAGE, filteredAndSortedPedidos.length)}
          </span>{' '}
          de <span className="font-semibold text-white">{filteredAndSortedPedidos.length}</span> pedidos
        </div>
        <div className="flex items-center gap-1.5 sm:gap-2">
          <button
            type="button"
            disabled={currentPage === 1}
            onClick={() => setCurrentPage(1)}
            className="px-2 py-1 sm:px-2.5 sm:py-1 bg-slate-800 hover:bg-slate-700 disabled:opacity-30 rounded text-xs text-slate-200 transition font-medium"
          >
            ⏮️
          </button>
          <button
            type="button"
            disabled={currentPage === 1}
            onClick={() => setCurrentPage(prev => Math.max(prev - 1, 1))}
            className="px-2.5 py-1 sm:px-3 sm:py-1 bg-slate-800 hover:bg-slate-700 disabled:opacity-30 rounded text-xs text-slate-200 transition font-medium"
          >
            Anterior
          </button>
          <span className="px-2.5 py-1 sm:px-3 sm:py-1 bg-slate-900 border border-slate-850 rounded text-xs text-slate-300 font-semibold self-center">
            Pág. {currentPage} de {totalPages}
          </span>
          <button
            type="button"
            disabled={currentPage === totalPages}
            onClick={() => setCurrentPage(prev => Math.min(prev + 1, totalPages))}
            className="px-2.5 py-1 sm:px-3 sm:py-1 bg-slate-800 hover:bg-slate-700 disabled:opacity-30 rounded text-xs text-slate-200 transition font-medium"
          >
            Siguiente
          </button>
          <button
            type="button"
            disabled={currentPage === totalPages}
            onClick={() => setCurrentPage(totalPages)}
            className="px-2 py-1 sm:px-2.5 sm:py-1 bg-slate-800 hover:bg-slate-700 disabled:opacity-30 rounded text-xs text-slate-200 transition font-medium"
          >
            ⏭️
          </button>
        </div>
      </div>
    ) : null

  const isOperario = currentUser?.role === 'operario' || currentUser?.role === 'operator'

  // Selección para acciones en lote: el encabezado marca o desmarca la página visible
  const isAdmin = currentUser?.role === 'admin'
  // Solo operarios y administradores pueden iniciar/completar etapas desde la vista de pedidos
  const canOperateStages = isOperario || isAdmin
  const idsPagina = displayedPedidos.map((p) => p.id)
  const paginaSeleccionada = idsPagina.length > 0 && idsPagina.every((id) => seleccionados.includes(id))
  const toggleSeleccion = (id: number) =>
    setSeleccionados((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
  const togglePagina = () =>
    setSeleccionados((prev) =>
      paginaSeleccionada ? prev.filter((id) => !idsPagina.includes(id)) : Array.from(new Set([...prev, ...idsPagina]))
    )

  return (
    <RoleGuard allowedRoles={['admin', 'supervisor', 'encargado', 'vendedor', 'disenador', 'disenadora', 'operario', 'operator']}>
      <main className="page-content p-3 sm:p-6 text-white">
        {/* Notificaciones */}
        {successMessage && (
          <div className="fixed top-4 right-4 z-50 bg-emerald-500 text-white px-4 py-3 rounded-lg shadow-xl border border-emerald-400 flex items-center gap-2 animate-bounce">
            <span>✅</span>
            <span className="font-medium">{successMessage}</span>
          </div>
        )}

        {error && (
          <div className="mb-4 bg-rose-500/10 border border-rose-500/20 text-rose-200 px-4 py-3 rounded-lg flex items-center gap-2">
            <span>❌</span>
            <span className="text-sm font-medium">{error}</span>
          </div>
        )}

        {/* Encabezado */}
        <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-6">
          <div>
            <h1 className="text-2xl font-bold text-white tracking-tight">Panel de Pedidos</h1>
            <p className="text-sm text-slate-400">
              {isOperario
                ? 'Visualiza los pedidos de fabricación y sus etapas asignadas.'
                : currentUser?.role === 'vendedor' || currentUser?.role === 'disenador'
                  ? 'Visualiza y gestiona las ventas y pedidos asignados a tu cuenta.'
                  : 'Gestiona los pedidos de fabricación, asocia productos y asigna operarios a etapas.'}
            </p>
          </div>
          {!isOperario && (
            <div className="flex items-center gap-3 self-start md:self-auto">
              <button
                onClick={handleOpenCreateClienteModal}
                className="flex items-center justify-center gap-2 bg-slate-800 hover:bg-slate-700 text-white font-medium px-4 py-2.5 rounded-lg shadow transition duration-200 text-sm hover:scale-[1.02] active:scale-[0.98]"
              >
                <span>➕</span> Nuevo Cliente
              </button>
              <button
                onClick={handleOpenCreateModal}
                className="flex items-center justify-center gap-2 bg-blue-600 hover:bg-blue-500 text-white font-medium px-4 py-2.5 rounded-lg shadow transition duration-200 text-sm hover:scale-[1.02] active:scale-[0.98]"
              >
                <span>➕</span> Nuevo Pedido
              </button>
            </div>
          )}
        </div>

        {/* Filtros */}
        <div className="bg-slate-900 border border-slate-800 rounded-2xl p-4 mb-6 shadow-md">
          <div className="flex flex-col lg:flex-row gap-3 items-stretch lg:items-center justify-between">
            <div className="flex flex-wrap items-center gap-3 flex-1">
              {/* Buscador */}
              <div className="relative flex-1 min-w-0 w-full sm:min-w-[240px]">
                <input
                  type="text"
                  placeholder="Buscar por cliente, empresa o producto..."
                  value={searchQuery}
                  onChange={(e) => handleSearchChange(e.target.value)}
                  onKeyDown={handleSearchKeyDown}
                  className="w-full bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-xl px-3.5 py-2.5 pl-9 text-sm text-white placeholder-slate-500 focus:outline-none transition duration-150"
                />
                <span className="absolute left-3.5 top-3 text-slate-500 text-sm">🔍</span>
                {searchQuery && (
                  <button
                    onClick={handleClearSearchInput}
                    className="absolute right-3 top-3 text-slate-500 hover:text-slate-300 text-sm cursor-pointer"
                  >
                    ✕
                  </button>
                )}
              </div>

              {/* Botón Buscar con Estética Premium */}
              <button
                onClick={() => loadData()}
                className="flex items-center justify-center gap-2 bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-500 hover:to-indigo-500 text-white text-sm font-bold px-5 py-2.5 rounded-xl shadow-md shadow-blue-600/20 hover:shadow-blue-600/30 border border-blue-500/30 transition duration-200 hover:scale-[1.02] active:scale-[0.98] cursor-pointer shrink-0"
              >
                <span>🔍</span> Buscar
              </button>

              {/* Filtro de Vendedor (Visible para roles con acceso general) */}
              {!isOperario && currentUser?.role !== 'vendedor' && currentUser?.role !== 'disenador' && (
                <SelectFilter
                  value={filterVendedor}
                  onChange={(value) => {
                    setFilterVendedor(value)
                    loadData(undefined, undefined, undefined, value)
                    setCurrentPage(1)
                  }}
                  options={operarios
                    .filter((u) => u.role === 'vendedor' || u.role === 'disenador' || u.role === 'admin')
                    .map((v) => ({
                      label: v.name,
                      value: v.id
                    }))}
                  placeholder="👤 Todos los Vendedores"
                />
              )}
              {/* Filtro de Prioridad */}
              <SelectFilter
                value={filterPrioridad}
                onChange={(value) => {
                  setFilterPrioridad(value)
                  loadData(undefined, value, undefined, undefined)
                }}
                options={PRIORITY_OPTIONS}
                placeholder="🎯 Todas las prioridades"
              />

              {/* Filtro de Estado */}
              <SelectFilter
                value={filterEstado}
                onChange={(value) => {
                  setFilterEstado(value)
                  loadData(undefined, undefined, value, undefined, undefined, undefined)
                }}
                options={PEDIDO_STATE_OPTIONS}
                placeholder="📊 Estados Activos"
              />

              {/* Filtro de Canal de Marketing */}
              <SelectFilter
                value={filterCanal}
                onChange={(value) => {
                  setFilterCanal(value)
                  loadData(undefined, undefined, undefined, undefined, value, undefined)
                }}
                options={[
                  ...CANAL_MARKETING_OPTIONS,
                  { value: 'sin_dato', label: CANAL_MARKETING_LABELS.sin_dato }
                ]}
                placeholder="📣 Todos los canales"
              />

              {/* Filtro de Campaña Meta */}
              <SelectFilter
                value={filterCampania}
                onChange={(value) => {
                  setFilterCampania(value)
                  loadData(undefined, undefined, undefined, undefined, undefined, value)
                }}
                options={
                  filterCampania && !campanias.some((c) => c.id === filterCampania)
                    ? [
                        { label: `Campaña ${filterCampania}`, value: filterCampania },
                        ...campanias.map((c) => ({ label: c.nombre, value: c.id }))
                      ]
                    : campanias.map((c) => ({ label: c.nombre, value: c.id }))
                }
                placeholder="📢 Todas las campañas"
              />
            </div>

            {(searchQuery || filterPrioridad || filterEstado || filterVendedor || filterCanal || filterCampania) && (
              <button
                onClick={handleClearSearch}
                className="text-xs text-rose-400 hover:text-rose-300 font-semibold underline transition self-center lg:self-auto cursor-pointer"
              >
                Limpiar Filtros
              </button>
            )}
          </div>
        </div>

        {isAdmin && (
          <PedidosAccionMasiva
            ids={seleccionados}
            onLimpiar={() => setSeleccionados([])}
            onAplicado={(_, ids) => {
              setSeleccionados([])
              showNotification(`${ids.length} pedido(s) actualizados`)
              loadData()
            }}
          />
        )}

        {/* Listado de Pedidos con Altura Fija para evitar saltos */}
        <div className="bg-slate-900 border border-slate-800 rounded-2xl overflow-hidden shadow-lg min-h-[660px] flex flex-col justify-between">
          {loading ? (
            <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
              <div className="animate-spin rounded-full h-8 w-8 border-2 border-blue-500 border-t-transparent"></div>
              <span className="text-sm">Cargando pedidos...</span>
            </div>
          ) : displayedPedidos.length === 0 ? (
            <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
              <span className="text-4xl">📋</span>
              <span className="text-sm font-medium">No se encontraron pedidos registrados</span>
              {searchQuery && (
                <button
                  onClick={handleClearSearch}
                  className="text-xs text-blue-500 hover:underline mt-1"
                >
                  Limpiar búsqueda
                </button>
              )}
            </div>
          ) : (
            <div>
              {/* Controles de Paginación (arriba) */}
              {renderPagination('top')}

              {/* VISTA EN TARJETAS PARA MOBILE (< md) */}
              <div className="md:hidden space-y-4 p-3">
                {displayedPedidos.map((pedido) => {
                  const coverUrl =
                    pedido.imagen_principal?.url ||
                    pedido.imagenes?.find((img) => img.es_principal)?.url ||
                    pedido.imagenes?.[0]?.url ||
                    pedido.productos?.find((prod) => prod.imagen_principal?.url)?.imagen_principal?.url ||
                    pedido.productos?.[0]?.imagen_principal?.url ||
                    pedido.productos?.[0]?.imagenes?.[0]?.url

                  const isAlta = pedido.prioridad === 'alta'
                  const isMercadoLibre = pedido.origen === 'mercadolibre' || pedido.canal_marketing === 'mercadolibre'

                  return (
                    <div
                      key={pedido.id}
                      onClick={(e) => handleRowClick(e, pedido)}
                      className={`overflow-hidden border rounded-2xl p-3.5 sm:p-4 space-y-3 shadow-xl text-left cursor-pointer transition ${
                        isMercadoLibre
                          ? 'bg-[#2b2305] hover:border-yellow-500/70'
                          : isAlta
                            ? 'bg-[#290505] hover:border-rose-700/70'
                            : 'bg-slate-900 hover:border-slate-700'
                      } ${
                        seleccionados.includes(pedido.id)
                          ? 'border-blue-500/60'
                          : isMercadoLibre
                            ? 'border-yellow-500/50'
                            : isAlta
                              ? 'border-rose-900/70'
                              : 'border-slate-800'
                      }`}
                    >
                      {isAdmin && (
                        <label className="flex w-fit items-center gap-2 text-xs font-semibold text-slate-300" data-prevent-row-click>
                          <input
                            type="checkbox"
                            checked={seleccionados.includes(pedido.id)}
                            onChange={() => toggleSeleccion(pedido.id)}
                            className="size-4 accent-blue-600"
                          />
                          Seleccionar
                        </label>
                      )}
                      {/* Imagen en el centro grande */}
                      <div className="w-full relative rounded-xl overflow-hidden bg-slate-950 border border-slate-800 flex items-center justify-center">
                        <ImagePedido
                          url={coverUrl}
                          size="full"
                          alt={`Portada ${pedido.codigo}`}
                          onClick={coverUrl ? undefined : () => handleOpenImagesModal(pedido)}
                          title={coverUrl ? undefined : "Agregar imágenes"}
                          className="w-full h-48 sm:h-60 rounded-xl"
                          imgClassName="object-contain w-full p-1"
                        />
                      </div>

                      {/* Info del pedido: Empresa + Cliente (izq) y Prioridad (der), con Estado en fila propia para evitar desbordes */}
                      <div className="space-y-2.5 pt-1">
                        <div className="flex items-start justify-between gap-2.5">
                          <div className="flex flex-col min-w-0 flex-1">
                            <span className="font-bold text-white text-base sm:text-lg leading-snug tracking-tight truncate">
                              {pedido.cliente?.nombre_empresa || pedido.cliente?.nombre_cliente || `Pedido #${pedido.id}`}
                            </span>
                            {pedido.cliente?.nombre_empresa && pedido.cliente?.nombre_cliente && (
                              <span className="text-xs text-slate-400 font-medium truncate mt-0.5">
                                {pedido.cliente.nombre_cliente}
                              </span>
                            )}
                            <span className="text-xs font-mono text-slate-500 mt-0.5">
                              #{pedido.id}
                            </span>
                            <PedidoOrigenBadge pedido={pedido} className="mt-1.5" />
                          </div>
                          <div className="flex flex-col items-end gap-1.5 shrink-0">
                            {isAlta ? (
                              <span className="inline-flex items-center whitespace-nowrap px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wide bg-red-500/20 text-red-300 border border-red-500/40">
                                Prioridad: Alta
                              </span>
                            ) : (
                              <span className={`inline-flex items-center px-2.5 py-0.5 rounded text-[10px] font-extrabold capitalize ${getPriorityBadgeClass(pedido.prioridad)}`}>
                                {pedido.prioridad}
                              </span>
                            )}
                            <ReposicionBadge pedido={pedido} />
                          </div>
                        </div>

                        {/* Estado / Etapa actual en fila completa para que no aplaste Empresa/Cliente */}
                        <div className="flex flex-wrap items-center gap-2 min-w-0 pt-2 border-t border-slate-800/70">
                          {pedido.estado === 'en_progreso' ? (
                            <OperarioStagePopoverBadge
                              etapaActual={pedido.etapa_actual}
                              etapasActivas={pedido.etapas_activas}
                              productosCount={pedido.productos_count ?? pedido.productos?.length ?? 1}
                              compact
                              canOperate={canOperateStages}
                              onActionCompleted={async (etapa, action) => {
                                showNotification(
                                  action === 'start'
                                    ? `Etapa "${etapa.nombre}" iniciada`
                                    : `Etapa "${etapa.nombre}" completada`
                                )
                                await refreshPedidosSilently()
                              }}
                            />
                          ) : (
                            <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-extrabold uppercase tracking-wide ${getStatusBadgeClass(pedido.estado)}`}>
                              {getStatusLabel(pedido.estado)}
                            </span>
                          )}
                        </div>
                      </div>

                      {/* Productos */}
                      <div className="space-y-1.5 pt-2 border-t border-slate-800">
                        <span className="text-[11px] font-bold text-slate-400 uppercase tracking-wider block">PRODUCTOS</span>
                        {pedido.productos && pedido.productos.length > 0 ? (
                          <div className="flex flex-col gap-1.5">
                            {pedido.productos.map((prod, i) => {
                              const qty = prod.pivot?.cantidad
                              return (
                                <div
                                  // Un producto puede repetirse (líneas con distintos atributos): la key es la línea
                                  key={prod.pivot?.id ?? `${prod.id}-${i}`}
                                  className="bg-slate-950 border border-slate-800 text-slate-200 text-xs px-3 py-2 rounded-xl font-medium shadow-sm flex items-center justify-between gap-2"
                                >
                                  <div className="min-w-0">
                                    <span className="block truncate">{prod.nombre}</span>
                                    <AtributosLineaResumen product={prod} valores={prod.pivot?.atributos} className="mt-1" />
                                  </div>
                                  {qty && (
                                    <span className="text-slate-400 text-[11px] font-mono shrink-0 ml-2">
                                      (x{qty})
                                    </span>
                                  )}
                                </div>
                              )
                            })}
                          </div>
                        ) : (
                          <span className="text-slate-500 italic text-xs block">Sin productos asociados</span>
                        )}
                      </div>

                      {pedido.progreso && (
                        <div>
                          <span className="text-slate-500 block text-[11px] font-medium mb-1">Progreso</span>
                          <ProgressBar value={pedido.progreso.porcentaje} />
                        </div>
                      )}

                      {/* Detalles breves: Fecha, Registrador, Precio */}
                      <div className="grid grid-cols-2 gap-2 pt-2 border-t border-slate-800 text-xs">
                        <div>
                          <span className="text-slate-500 block text-[11px] font-medium mb-0.5">Fecha Creación</span>
                          <span className="text-slate-300 font-medium">
                            {formatFechaCorta(pedido.created_at) || '-'}
                          </span>
                        </div>
                        <div>
                          <span className="text-slate-500 block text-[11px] font-medium mb-0.5">Registrado por</span>
                          <span className="text-slate-400 font-medium truncate block">
                            {pedido.user?.name || 'Desconocido'}
                          </span>
                        </div>
                        {!isOperario && !isDisenadora && (
                          <div className="col-span-2 pt-1 border-t border-slate-850 flex justify-between items-center">
                            {isEncargada ? (
                              <>
                                <span className="text-slate-500 text-[11px] font-medium">Estado de Pago</span>
                                {isPedidoPagoCompletado(pedido) ? (
                                  <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
                                    <span className="size-1.5 rounded-full bg-emerald-400"></span>
                                    Pago completado
                                  </span>
                                ) : (
                                  <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-500/15 text-amber-400 border border-amber-500/30">
                                    <span className="size-1.5 rounded-full bg-amber-400"></span>
                                    Pago pendiente
                                  </span>
                                )}
                              </>
                            ) : (
                              <>
                                <span className="text-slate-500 text-[11px] font-medium">Precio Total</span>
                                <span className="font-bold text-emerald-400 text-sm">
                                  {pedido.precio !== null && pedido.precio !== undefined ? (
                                    `$ ${parseFloat(pedido.precio.toString()).toLocaleString('es-AR', { minimumFractionDigits: 2 })}`
                                  ) : (
                                    'Sin precio'
                                  )}
                                </span>
                              </>
                            )}
                          </div>
                        )}
                      </div>

                      {/* Barra de Acciones (oculta para operarios, igual que en escritorio) */}
                      {!isOperario && (
                        <div className="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-slate-800">
                          {pedido.estado === 'pendiente' && (
                            <button
                              onClick={async () => {
                                try {
                                  const updated = await updatePedido(pedido.id, { estado: 'listo_para_produccion' })
                                  showNotification('Pedido enviado a producción correctamente')
                                  setPedidos((prev) => prev.map((p) => (p.id === updated.id ? updated : p)))
                                  if (selectedPedidoForView && selectedPedidoForView.id === updated.id) {
                                    setSelectedPedidoForView(updated)
                                  }
                                  loadData()
                                } catch (err: unknown) {
                                  setError(err instanceof Error ? err.message : 'Error al enviar a producción')
                                }
                              }}
                              className="bg-cyan-500/20 hover:bg-cyan-500/30 text-cyan-300 border border-cyan-500/40 text-xs px-2.5 py-1.5 rounded-lg font-semibold transition flex items-center gap-1"
                              title="Pasar pedido a 'Listo para producción'"
                            >
                              🚀 Habilitar Producción
                            </button>
                          )}
                          <button
                            onClick={() => handleOpenViewModal(pedido)}
                            className="text-slate-200 hover:text-white px-3 py-1.5 bg-slate-950 border border-slate-800 hover:bg-slate-800 rounded-xl transition text-xs flex items-center gap-1.5 font-semibold"
                            title="Ver detalles del pedido"
                          >
                            👁️ <span className="text-xs">Ver</span>
                          </button>
                          <BotonReponer pedido={pedido} onClick={handleReponer} />
                          <BotonRemito pedido={pedido} onGenerado={handleRemitoGenerado} onError={setError} />
                          <BotonGuia pedido={pedido} onCambio={handleGuiaCambio} onMensaje={showNotification} onError={setError} />
                          <button
                            onClick={() => handleDelete(pedido.id)}
                            className="text-rose-400 hover:text-rose-300 p-2 bg-slate-950 border border-slate-800 hover:bg-rose-500/10 rounded-xl transition text-xs flex items-center gap-1 font-semibold"
                            title="Dar de baja pedido"
                          >
                            🗑️
                          </button>
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>

              {/* VISTA EN TABLA PARA ESCRITORIO (hidden md:block) */}
              <div className="hidden md:block overflow-x-auto">
                <table className="w-full text-left border-collapse">
                  <thead>
                    <tr className="border-b border-slate-800 bg-slate-950/40 text-slate-400 font-semibold text-xs uppercase tracking-wider select-none whitespace-nowrap">
                      {isAdmin && (
                        <th className="w-10 pl-4">
                          <input
                            type="checkbox"
                            checked={paginaSeleccionada}
                            onChange={togglePagina}
                            className="size-4 accent-blue-600 cursor-pointer"
                            aria-label="Seleccionar todos los pedidos de la página"
                          />
                        </th>
                      )}
                      <th onClick={() => handleSort('cliente')} className={`${CELL_FIRST} cursor-pointer hover:text-white transition`}>
                        Empresa / Cliente{sortArrow('cliente')}
                      </th>
                      <th onClick={() => handleSort('productos')} className={`${CELL_MID} cursor-pointer hover:text-white transition`}>
                        Productos{sortArrow('productos')}
                      </th>
                      <th onClick={() => handleSort('estado')} className={`${CELL_MID} cursor-pointer hover:text-white transition`}>
                        Estado{sortArrow('estado')}
                      </th>
                      <th onClick={() => handleSort('created_at')} className={`${CELL_MID} cursor-pointer hover:text-white transition`}>
                        Fecha{sortArrow('created_at', 'fecha_entrega')}
                      </th>
                      {!isOperario && !isDisenadora && (
                        isEncargada ? (
                          <th onClick={() => handleSort('precio')} className={`${CELL_MID} text-center cursor-pointer hover:text-white transition`}>
                            Pago{sortArrow('precio')}
                          </th>
                        ) : (
                          <th onClick={() => handleSort('precio')} className={`${CELL_MID} text-right cursor-pointer hover:text-white transition`}>
                            Precio{sortArrow('precio')}
                          </th>
                        )
                      )}
                      <th onClick={() => handleSort('user')} className={`${CELL_MID} cursor-pointer hover:text-white transition`}>
                        Registrado por{sortArrow('user')}
                      </th>
                      {!isOperario && (
                        <th className={`${CELL_LAST} text-right`}>Acciones</th>
                      )}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-800">
                    {displayedPedidos.map((pedido) => {
                      const coverUrl = getPedidoCoverUrl(pedido)
                      const fecha = formatFechaCorta(pedido.created_at)
                      const isAlta = pedido.prioridad === 'alta'
                      const isMercadoLibre = pedido.origen === 'mercadolibre' || pedido.canal_marketing === 'mercadolibre'

                      return (
                        <tr
                          key={pedido.id}
                          onClick={(e) => handleRowClick(e, pedido)}
                          className={`text-slate-300 transition duration-100 cursor-pointer ${
                            isMercadoLibre
                              ? 'bg-[#2b2305] hover:bg-[#3a2f08]'
                              : isAlta
                                ? 'bg-[#290505] hover:bg-[#380909]'
                                : seleccionados.includes(pedido.id)
                                  ? 'bg-blue-500/5 hover:bg-slate-800/40'
                                  : 'hover:bg-slate-800/40'
                          }`}
                        >
                          {isAdmin && (
                            <td className="w-10 pl-4">
                              <input
                                type="checkbox"
                                checked={seleccionados.includes(pedido.id)}
                                onChange={() => toggleSeleccion(pedido.id)}
                                className="size-4 accent-blue-600 cursor-pointer"
                                aria-label={`Seleccionar pedido ${pedido.codigo}`}
                              />
                            </td>
                          )}
                          {/* Miniatura (abre las imágenes del pedido) + empresa / cliente */}
                          <td className={CELL_FIRST}>
                            <div className="flex items-center gap-3.5 2xl:gap-4">
                              <PedidoThumbnail
                                url={coverUrl}
                                alt={`Portada ${pedido.codigo}`}
                                className="w-36 h-20 2xl:w-44 2xl:h-24"
                                onClick={coverUrl ? undefined : () => handleOpenImagesModal(pedido)}
                                title={coverUrl ? undefined : 'Sin imagen - Hacer clic para agregar'}
                              />
                              <div className="min-w-[6rem] max-w-[12rem]">
                                <span className="block font-bold text-white text-base leading-snug">
                                  {pedido.cliente?.nombre_empresa || pedido.cliente?.nombre_cliente || `Pedido #${pedido.id}`}
                                </span>
                                {pedido.cliente?.nombre_empresa && pedido.cliente?.nombre_cliente && (
                                  <span className="block mt-0.5 text-xs font-medium text-slate-400">
                                    {pedido.cliente.nombre_cliente}
                                  </span>
                                )}
                                <span className="block mt-0.5 text-xs font-mono text-slate-500">
                                  #{pedido.id}
                                </span>
                                <PedidoOrigenBadge pedido={pedido} className="mt-1.5" />
                              </div>
                            </div>
                          </td>

                          {/* Productos: hasta 2 y "+ N más" */}
                          <td className={CELL_MID}>
                            {pedido.productos && pedido.productos.length > 0 ? (
                              <div className="flex flex-col items-start gap-1.5">
                                {pedido.productos.slice(0, 2).map((prod, i) => {
                                  const qty = prod.pivot?.cantidad
                                  return (
                                    <span
                                      key={prod.pivot?.id ?? `${prod.id}-${i}`}
                                      title={prod.descripcion || ''}
                                      className="inline-block max-w-[20rem] rounded-lg border border-slate-700/60 bg-slate-800/40 px-2.5 py-1 text-sm font-medium leading-snug text-slate-200"
                                    >
                                      {prod.nombre}
                                      {qty ? <> <span className="ml-0.5 whitespace-nowrap text-xs font-semibold text-slate-400">x{qty}</span></> : null}
                                      <AtributosLineaResumen product={prod} valores={prod.pivot?.atributos} className="mt-1" />
                                    </span>
                                  )
                                })}
                                {pedido.productos.length > 2 && (
                                  <span className="pl-1 text-xs font-semibold text-slate-500">
                                    + {pedido.productos.length - 2} más
                                  </span>
                                )}
                              </div>
                            ) : (
                              <span className="text-xs italic text-slate-500">Ninguno</span>
                            )}
                          </td>

                          {/* Estado (+ prioridad alta y botón para pasar a producción si está pendiente) */}
                          <td className={CELL_MID}>
                            <div className="flex flex-col items-start gap-1.5">
                              {isAlta && (
                                <span className="inline-flex items-center whitespace-nowrap px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wide bg-red-500/20 text-red-300 border border-red-500/40">
                                  Prioridad: Alta
                                </span>
                              )}
                              {pedido.estado === 'en_progreso' ? (
                                <OperarioStagePopoverBadge
                                  etapaActual={pedido.etapa_actual}
                                  etapasActivas={pedido.etapas_activas}
                                  productosCount={pedido.productos_count ?? pedido.productos?.length ?? 1}
                                  canOperate={canOperateStages}
                                  onActionCompleted={async (etapa, action) => {
                                    showNotification(
                                      action === 'start'
                                        ? `Etapa "${etapa.nombre}" iniciada`
                                        : `Etapa "${etapa.nombre}" completada`
                                    )
                                    await refreshPedidosSilently()
                                  }}
                                />
                              ) : (
                                <span className={`inline-flex items-center whitespace-nowrap px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wide ${getStatusBadgeClass(pedido.estado)}`}>
                                  {getStatusLabel(pedido.estado)}
                                </span>
                              )}
                              <ReposicionBadge pedido={pedido} />
                              {pedido.progreso && (
                                <ProgressBar value={pedido.progreso.porcentaje} className="w-40" title="Etapas completadas del pedido" />
                              )}
                              {pedido.estado === 'pendiente' && (
                                <button
                                  onClick={async () => {
                                    try {
                                      const updated = await updatePedido(pedido.id, { estado: 'listo_para_produccion' })
                                      showNotification('Pedido enviado a producción correctamente')
                                      setPedidos((prev) => prev.map((p) => (p.id === updated.id ? updated : p)))
                                      if (selectedPedidoForView && selectedPedidoForView.id === updated.id) {
                                        setSelectedPedidoForView(updated)
                                      }
                                      loadData()
                                    } catch (err: unknown) {
                                      setError(err instanceof Error ? err.message : 'Error al enviar a producción')
                                    }
                                  }}
                                  className="inline-flex items-center gap-1 whitespace-nowrap rounded-lg border border-cyan-500/40 bg-cyan-500/15 px-2.5 py-1 text-xs font-semibold text-cyan-300 transition hover:bg-cyan-500/25"
                                  title="Pasar pedido a 'Listo para producción'"
                                >
                                  🚀 Habilitar Producción
                                </button>
                              )}
                            </div>
                          </td>
                          <td className={`${CELL_MID} whitespace-nowrap text-sm text-slate-300`}>
                            {fecha || <span className="text-slate-600 italic">-</span>}
                          </td>
                          {!isOperario && !isDisenadora && (
                            <td className={`${CELL_MID} whitespace-nowrap text-right text-sm font-semibold tabular-nums text-white`}>
                              {isEncargada ? (
                                <div className="flex justify-center">
                                  {isPedidoPagoCompletado(pedido) ? (
                                    <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-500/15 text-emerald-400 border border-emerald-500/30">
                                      <span className="size-1.5 rounded-full bg-emerald-400"></span>
                                      Pago completado
                                    </span>
                                  ) : (
                                    <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold bg-amber-500/15 text-amber-400 border border-amber-500/30">
                                      <span className="size-1.5 rounded-full bg-amber-400"></span>
                                      Pago pendiente
                                    </span>
                                  )}
                                </div>
                              ) : pedido.precio !== null && pedido.precio !== undefined ? (
                                `$ ${parseFloat(pedido.precio.toString()).toLocaleString('es-AR', { minimumFractionDigits: 2 })}`
                              ) : (
                                <span className="text-slate-600 italic font-normal">-</span>
                              )}
                            </td>
                          )}
                          <td className={`${CELL_MID} text-sm text-slate-400`}>{pedido.user?.name || 'Desconocido'}</td>

                          {!isOperario && (
                            <td className={CELL_LAST}>
                              <div className="flex items-center justify-end gap-1.5">
                                <button
                                  onClick={() => handleOpenViewModal(pedido)}
                                  className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-blue-400 transition hover:bg-blue-500/10 hover:text-blue-300"
                                  title="Ver detalles del pedido (Trello)"
                                  aria-label="Ver detalles del pedido"
                                >
                                  👁️
                                </button>
                                <BotonReponer pedido={pedido} onClick={handleReponer} variante="icono" />
                                <BotonRemito pedido={pedido} onGenerado={handleRemitoGenerado} onError={setError} variante="icono" />
                                <BotonGuia pedido={pedido} onCambio={handleGuiaCambio} onMensaje={showNotification} onError={setError} variante="icono" />
                                <button
                                  onClick={() => handleDelete(pedido.id)}
                                  className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-rose-400 transition hover:bg-rose-500/10 hover:text-rose-300"
                                  title="Dar de baja pedido"
                                  aria-label="Dar de baja pedido"
                                >
                                  🗑️
                                </button>
                              </div>
                            </td>
                          )}
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>

              {/* Controles de Paginación (abajo) */}
              {renderPagination('bottom')}
            </div>
          )}
        </div>

        {/* Modal de Creación (Wizard) */}
        <CreatePedidoModal
          id="create-pedido"
          clientes={clientes}
          productos={productos}
          onPedidoCreated={() => loadData()}
        />
        {/* Modal de Reposición: volver a hacer un pedido que llegó mal */}
        <ReposicionModal
          pedido={pedidoAReponer}
          onCreada={(reposicion) => {
            showNotification(`Reposición ${reposicion.codigo} creada`)
            loadData()
          }}
          onClose={() => setPedidoAReponer(null)}
        />
        {/* Modal de Edición de Pedido */}
        <EditPedidoModal
          isOpen={isEditModalOpen}
          pedido={selectedPedido}
          onClose={() => {
            setIsEditModalOpen(false)
            setSelectedPedido(null)
          }}
          onPedidoUpdated={(updatedPedido) => {
            setIsEditModalOpen(false)
            setSelectedPedido(null)
            loadData()
            if (selectedPedidoForView?.id === updatedPedido.id) {
              setSelectedPedidoForView(updatedPedido)
            }
          }}
          clientes={clientes}
          productos={productos}
          users={operarios}
        />

        {/* Modal de Creación de Cliente Rápido */}
        {isCreateClienteModalOpen && (
          <Modal
            isOpen={isCreateClienteModalOpen}
            onClose={() => setIsCreateClienteModalOpen(false)}
            className="max-w-2xl p-6 text-slate-300"
          >
            <h2 className="text-xl font-bold text-white mb-4">Registrar Nuevo Cliente</h2>
            <form onSubmit={handleCreateClienteSubmit} className="space-y-4 max-h-[70vh] overflow-y-auto pr-2 text-left">
              <ClientQuickPasteBox
                onParsed={handleApplyParsedCliente}
                currentEmpresaValue={clienteFormData.nombre_empresa}
                existingClientes={clientes}
              />
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    Nombre del Cliente *
                  </label>
                  <input
                    type="text"
                    required
                    value={clienteFormData.nombre_cliente}
                    onChange={(e) => setClienteFormData({ ...clienteFormData, nombre_cliente: e.target.value })}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                    placeholder="Ej. Juan Pérez"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    Nombre de la Empresa *
                  </label>
                  <input
                    type="text"
                    required
                    value={clienteFormData.nombre_empresa}
                    onChange={(e) => {
                      setClienteFormData({ ...clienteFormData, nombre_empresa: e.target.value })
                      if (e.target.value.trim()) setNeedsEmpresaWarning(false)
                    }}
                    className={`w-full bg-slate-950 border rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none transition ${needsEmpresaWarning && !clienteFormData.nombre_empresa.trim()
                        ? 'border-amber-500 ring-2 ring-amber-500/30 focus:border-amber-400'
                        : 'border-slate-800 focus:border-blue-500'
                      }`}
                    placeholder="Ej. Empresa S.A. / Particular"
                  />
                  {needsEmpresaWarning && !clienteFormData.nombre_empresa.trim() && (
                    <span className="text-[11px] text-amber-400 font-medium mt-1 block">
                      ⚠️ Por favor, ingresá el nombre de la empresa o razón social.
                    </span>
                  )}
                </div>
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Rubro *
                </label>
                <select
                  required
                  value={clienteFormData.rubro}
                  onChange={(e) => setClienteFormData({ ...clienteFormData, rubro: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                >
                  <option value="">Seleccionar...</option>
                  {CLIENTE_RUBROS.map((rubro) => (
                    <option key={rubro} value={rubro}>
                      {rubro}
                    </option>
                  ))}
                </select>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    Teléfono *
                  </label>
                  <input
                    type="text"
                    required
                    value={clienteFormData.telefono || ''}
                    onChange={(e) => setClienteFormData({ ...clienteFormData, telefono: e.target.value })}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                    placeholder="Ej. +54 9 11 1234-5678"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    Correo Electrónico
                  </label>
                  <input
                    type="email"
                    value={clienteFormData.email || ''}
                    onChange={(e) => setClienteFormData({ ...clienteFormData, email: e.target.value })}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                    placeholder="ejemplo@correo.com"
                  />
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    DNI
                  </label>
                  <input
                    type="text"
                    value={clienteFormData.dni || ''}
                    onChange={(e) => setClienteFormData({ ...clienteFormData, dni: e.target.value })}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                    placeholder="Ej. 12345678"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    Localidad
                  </label>
                  <input
                    type="text"
                    value={clienteFormData.localidad || ''}
                    onChange={(e) => setClienteFormData({ ...clienteFormData, localidad: e.target.value })}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                    placeholder="Ej. Lanús"
                  />
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    Provincia
                  </label>
                  <input
                    type="text"
                    value={clienteFormData.provincia || ''}
                    onChange={(e) => setClienteFormData({ ...clienteFormData, provincia: e.target.value })}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                    placeholder="Ej. Buenos Aires"
                  />
                </div>
                <div>
                  <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                    Código Postal (CP)
                  </label>
                  <input
                    type="text"
                    value={clienteFormData.cp || ''}
                    onChange={(e) => setClienteFormData({ ...clienteFormData, cp: e.target.value })}
                    className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                    placeholder="Ej. 1824"
                  />
                </div>
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Dirección
                </label>
                <input
                  type="text"
                  value={clienteFormData.direccion || ''}
                  onChange={(e) => setClienteFormData({ ...clienteFormData, direccion: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                  placeholder="Ej. Av. 9 de Julio 1234"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Saldo ($)
                </label>
                <input
                  type="number"
                  step="0.01"
                  value={clienteFormData.saldo}
                  onChange={(e) => setClienteFormData({ ...clienteFormData, saldo: Number(e.target.value) })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                  placeholder="0.00"
                />
                <span className="text-[11px] text-slate-500 mt-1 block">
                  Si el saldo es negativo, la creación de pedidos estará deshabilitada para este cliente.
                </span>
              </div>

              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Observaciones
                </label>
                <textarea
                  rows={2}
                  value={clienteFormData.observaciones || ''}
                  onChange={(e) => setClienteFormData({ ...clienteFormData, observaciones: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                  placeholder="Notas sobre el cliente..."
                />
              </div>

              <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-800">
                <button
                  type="button"
                  onClick={() => setIsCreateClienteModalOpen(false)}
                  className="px-4 py-2 rounded-lg text-sm text-slate-400 hover:text-white hover:bg-slate-800 transition"
                >
                  Cancelar
                </button>
                <button
                  type="submit"
                  className="px-4 py-2 rounded-lg text-sm bg-blue-600 hover:bg-blue-500 text-white font-medium shadow transition hover:scale-[1.02] active:scale-[0.98]"
                >
                  Registrar
                </button>
              </div>
            </form>
          </Modal>
        )}

        {/* Modal de Gestión de Pagos */}
        <PaymentModal
          isOpen={isPaymentsModalOpen}
          pedido={selectedPedidoForPayments}
          currentUser={currentUser}
          onClose={() => {
            setIsPaymentsModalOpen(false)
            setSelectedPedidoForPayments(null)
          }}
          onPaymentUpdated={(updatedPedido) => {
            loadData()
            if (updatedPedido && selectedPedidoForView?.id === updatedPedido.id) {
              setSelectedPedidoForView(updatedPedido)
            }
          }}
        />

        <PedidoDetailModal
          pedido={selectedPedidoForView}
          isOpen={isViewModalOpen}
          onClose={() => {
            viewModalRequestIdRef.current += 1
            selectedPedidoForViewIdRef.current = null
            setIsViewModalOpen(false)
            setSelectedPedidoForView(null)
          }}
          onUpdatePedido={(updated) => {
            setSelectedPedidoForView((prev) => (prev?.id === updated.id ? updated : prev))
            setPedidos((prev) => prev.map((p) => (p.id === updated.id ? updated : p)))
            fetchResponsablesEtapas({ pedido_id: updated.id })
              .then((assignments) => {
                if (selectedPedidoForViewIdRef.current === updated.id) {
                  setTaskAssignments(assignments)
                }
              })
              .catch(console.error)
          }}
          taskAssignments={taskAssignments}
          onOpenGallery={(pedidoToGallery) => handleOpenImagesModal(pedidoToGallery)}
          onOpenPayments={(pedidoToPay) => handleOpenPaymentsModal(pedidoToPay)}
          onOpenEdit={(pedidoToEdit) => handleOpenEditModal(pedidoToEdit)}
          onOpenReposicion={handleReponer}
          navigation={{
            onPrev: () => navigateViewPedido(-1),
            onNext: () => navigateViewPedido(1),
            hasPrev: hasPrevPedido,
            hasNext: hasNextPedido,
            currentIndex: currentViewPedidoIndex,
            total: filteredAndSortedPedidos.length,
            disabled: isEditModalOpen || isPaymentsModalOpen || isImagesModalOpen,
          }}
        />

        {/* Modal de Gestión de Imágenes del Pedido */}
        {isImagesModalOpen && selectedPedidoForImages && (
          <Modal
            isOpen={isImagesModalOpen}
            onClose={() => {
              setIsImagesModalOpen(false)
              loadData()
            }}
            className="max-w-4xl p-6 flex flex-col text-slate-300"
          >
            <div className="flex justify-between items-center pb-4 border-b border-slate-800 mb-4">
              <div>
                <h2 className="text-xl font-bold text-white flex items-center gap-2">
                  <span>🖼️</span> Galería de Imágenes y Planos del Pedido
                </h2>
                <p className="text-xs text-slate-400">
                  Administra la portada e imágenes secundarias del pedido: <span className="text-blue-400 font-semibold">{selectedPedidoForImages.cliente?.nombre_empresa || selectedPedidoForImages.cliente?.nombre_cliente || `#${selectedPedidoForImages.id}`}</span>
                </p>
              </div>
            </div>

            <OrderImageGallery
              orderId={selectedPedidoForImages.id}
              orderCode={selectedPedidoForImages.codigo}
              onImagesUpdated={() => loadData()}
            />
          </Modal>
        )}
      </main>
    </RoleGuard>
  )
}

export default function PedidosPage() {
  return (
    <Suspense
      fallback={
        <main className="page-content p-6 text-white">
          <div className="py-20 flex flex-col items-center justify-center text-slate-400 gap-3">
            <div className="animate-spin rounded-full h-8 w-8 border-2 border-blue-500 border-t-transparent"></div>
            <span className="text-sm">Cargando pedidos...</span>
          </div>
        </main>
      }
    >
      <PedidosPageContent />
    </Suspense>
  )
}

function getStatusLabel(status: string) {
  switch (status) {
    case 'bloqueada':
      return '🔒 Bloqueada'
    case 'completado':
      return 'Completado'
    case 'en_progreso':
      return 'En Progreso'
    case 'pendiente':
    default:
      return 'Pendiente'
  }
}
