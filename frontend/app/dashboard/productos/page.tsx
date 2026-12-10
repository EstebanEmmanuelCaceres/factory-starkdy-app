'use client'

import { useEffect, useState, useRef } from 'react'

import RoleGuard from '@/components/RoleGuard'
import { fetchFamiliasProducto, type FamiliaProducto } from '@/lib/produccion'
import Pagination from '@/components/Pagination'
import ProductImageGallery from '@/components/ProductImageGallery'
import Modal from '@/components/Modal'
import {
  fetchProducts,
  createProduct,
  updateProduct,
  deleteProduct,
  productMatchesQuery,
  type Product,
  type CreateProductInput,
  type UpdateProductInput
} from '@/lib/products'
import {
  fetchEtapas,
  fetchEtapasCatalog,
  syncEtapas,
  topologicalSortEtapas,
  type Etapa,
  type EtapaCatalog,
  type SyncEtapaItemInput
} from '@/lib/entities/etapas'
import {
  fetchCategorias,
  toggleSelected,
  type Categoria
} from '@/lib/entities/categorias'
import ButtonCategoryAdd from '@/components/ButtonCategoryAdd/ButtonCategoryAdd'
import CopyProductStagesControl from '@/components/CopyProductStagesControl'
import { useModal } from '@/components/Modal/context/ModalContext'
import { ProductoAtributosModal } from '@/components/ProductoAtributos/ProductoAtributosModal'
import { PRODUCTO_ATRIBUTOS_MODAL_ID } from '@/components/ProductoAtributos/modalIds'

export default function ProductosPage() {
  const [products, setProducts] = useState<Product[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [successMessage, setSuccessMessage] = useState('')

  // Paginación
  const [currentPage, setCurrentPage] = useState(1)
  const pageSize = 60

  // Filtros
  const [searchName, setSearchName] = useState('')

  // Modales
  const [isCreateModalOpen, setIsCreateModalOpen] = useState(false)
  const [isEditModalOpen, setIsEditModalOpen] = useState(false)
  const [selectedProduct, setSelectedProduct] = useState<Product | null>(null)

  // Gestión de Imágenes
  const [isImagesModalOpen, setIsImagesModalOpen] = useState(false)
  const [selectedProductForImages, setSelectedProductForImages] = useState<Product | null>(null)

  // Gestión de Atributos
  const atributosModal = useModal(PRODUCTO_ATRIBUTOS_MODAL_ID)
  const [selectedProductForAtributos, setSelectedProductForAtributos] = useState<Product | null>(null)

  // Gestión de Etapas
  const [isStagesModalOpen, setIsStagesModalOpen] = useState(false)
  const [selectedProductForStages, setSelectedProductForStages] = useState<Product | null>(null)
  const [stages, setStages] = useState<Etapa[]>([])
  const [catalogStages, setCatalogStages] = useState<EtapaCatalog[]>([])
  const [availableCategorias, setAvailableCategorias] = useState<Categoria[]>([])
  const [isCatalogDropdownOpen, setIsCatalogDropdownOpen] = useState(false)
  const catalogDropdownRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    const handleClickOutside = (event: MouseEvent) => {
      if (catalogDropdownRef.current && !catalogDropdownRef.current.contains(event.target as Node)) {
        setIsCatalogDropdownOpen(false)
      }
    }
    document.addEventListener('mousedown', handleClickOutside)
    return () => {
      document.removeEventListener('mousedown', handleClickOutside)
    }
  }, [])

  const [loadingStages, setLoadingStages] = useState(false)

  const [stagesError, setStagesError] = useState('')
  const [editingStage, setEditingStage] = useState<Etapa | null>(null)
  const [hasUnsavedChanges, setHasUnsavedChanges] = useState(false)
  const [copiedFromProductName, setCopiedFromProductName] = useState<string | null>(null)

  // Formulario de Etapa
  const [stageFormData, setStageFormData] = useState({
    nombre: '',
    orden: '',
    depende_de_ids: [] as (number | string)[],
    categoria_ids: [] as number[]
  })

  // Datos de Formulario
  const [formData, setFormData] = useState<CreateProductInput>({
    nombre: '',
    sku: '',
    descripcion: ''
  })

  // Familias de producto (agrupan productos para estimar tiempos de producción)
  const [familias, setFamilias] = useState<FamiliaProducto[]>([])
  const [familiaId, setFamiliaId] = useState<string>('')

  useEffect(() => {
    fetchFamiliasProducto().then(setFamilias).catch(() => setFamilias([]))
  }, [])

  const loadCatalog = async () => {
    try {
      const data = await fetchEtapasCatalog()
      setCatalogStages(data)
    } catch (err) {
      console.error('Error al cargar catálogo de etapas:', err)
    }
  }

  const loadCategories = async () => {
    try {
      const data = await fetchCategorias()
      setAvailableCategorias(data)
    } catch (err) {
      console.error('Error al cargar categorías:', err)
    }
  }

  const loadStages = async (productId: number) => {
    setLoadingStages(true)
    setStagesError('')
    try {
      const data = await fetchEtapas({ producto_id: productId })
      setStages(topologicalSortEtapas(data))
      setHasUnsavedChanges(false)
      await Promise.all([loadCatalog(), loadCategories()])
    } catch (err: unknown) {
      setStagesError(err instanceof Error ? err.message : 'Error al cargar las etapas')
    } finally {
      setLoadingStages(false)
    }
  }

  const handleOpenImagesModal = (product: Product) => {
    setSelectedProductForImages(product)
    setIsImagesModalOpen(true)
  }

  const handleOpenAtributosModal = (product: Product) => {
    setSelectedProductForAtributos(product)
    atributosModal.open()
  }

  const handleAtributosSaved = (updated: Product) => {
    setProducts((prev) => prev.map((p) => (p.id === updated.id ? { ...p, atributos: updated.atributos } : p)))
    setSelectedProductForAtributos((prev) =>
      prev && prev.id === updated.id ? { ...prev, atributos: updated.atributos } : prev
    )
    showNotification('Atributos guardados correctamente')
  }

  const handleOpenStagesModal = (product: Product) => {
    setSelectedProductForStages(product)
    setEditingStage(null)
    setStageFormData({
      nombre: '',
      orden: '1',
      depende_de_ids: [],
      categoria_ids: []
    })
    setIsCatalogDropdownOpen(false)
    setHasUnsavedChanges(false)
    setCopiedFromProductName(null)
    setIsStagesModalOpen(true)
    loadStages(product.id)
  }

  const handleCopyStagesFromProduct = (sourceProduct: Product, clonedStages: Etapa[]) => {
    setStages(clonedStages)
    setEditingStage(null)
    setStageFormData({
      nombre: '',
      orden: (clonedStages.length > 0 ? Math.max(...clonedStages.map((s) => s.orden)) + 1 : 1).toString(),
      depende_de_ids: [],
      categoria_ids: []
    })
    setIsCatalogDropdownOpen(false)
    setStagesError('')
    setHasUnsavedChanges(true)
    setCopiedFromProductName(sourceProduct.nombre)
  }


  // Auto-calcular orden por defecto al abrir modal en modo creación o cuando cambien las etapas
  useEffect(() => {
    if (isStagesModalOpen && !editingStage) {
      const nextOrder = stages.length > 0 ? Math.max(...stages.map(s => s.orden)) + 1 : 1
      setStageFormData(prev => ({
        ...prev,
        orden: nextOrder.toString()
      }))
    }
  }, [stages, editingStage, isStagesModalOpen])

  const handleStartEditStage = (stage: Etapa) => {
    setEditingStage(stage)
    setStageFormData({
      nombre: stage.nombre,
      orden: stage.orden.toString(),
      depende_de_ids: stage.dependencias?.map(d => d.id) || [],
      categoria_ids: stage.categorias?.map(c => c.id) || []
    })
  }

  const handleCancelEditStage = () => {
    setEditingStage(null)
    setStageFormData({
      nombre: '',
      orden: (stages.length > 0 ? Math.max(...stages.map(s => s.orden)) + 1 : 1).toString(),
      depende_de_ids: [],
      categoria_ids: []
    })
  }

  const handleStageSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!selectedProductForStages) return

    const selectedDeps = stages.filter(s => stageFormData.depende_de_ids.includes(s.id))
    const selectedCats = availableCategorias.filter(c => stageFormData.categoria_ids.includes(c.id))

    if (editingStage) {
      // Editar localmente (incluye refrescar el nombre en dependencias de otras etapas)
      const updated = stages.map(s => {
        if (s.id === editingStage.id) {
          return {
            ...s,
            nombre: stageFormData.nombre,
            dependencias: selectedDeps,
            categorias: selectedCats
          }
        }
        if (s.dependencias?.some(d => d.id === editingStage.id)) {
          return {
            ...s,
            dependencias: s.dependencias.map(d =>
              d.id === editingStage.id ? { ...d, nombre: stageFormData.nombre } : d
            )
          }
        }
        return s
      })
      setStages(topologicalSortEtapas(updated))
      setEditingStage(null)
      showNotification('Etapa modificada localmente')
    } else {
      // Crear localmente con ID temporal
      const tempId = 'temp_' + Date.now()
      const nextOrder = stages.length > 0 ? Math.max(...stages.map(s => s.orden)) + 1 : 1
      const newStage: Etapa = {
        id: tempId as any,
        producto_id: selectedProductForStages.id,
        nombre: stageFormData.nombre,
        orden: nextOrder,
        created_at: new Date().toISOString(),
        updated_at: new Date().toISOString(),
        dependencias: selectedDeps,
        categorias: selectedCats
      }
      setStages(topologicalSortEtapas([...stages, newStage]))
      showNotification('Etapa agregada localmente')
    }

    setStageFormData({
      nombre: '',
      orden: '',
      depende_de_ids: [],
      categoria_ids: []
    })
    setIsCatalogDropdownOpen(false)
    setHasUnsavedChanges(true)
  }


  const handleDeleteStage = (stageId: number | string) => {
    if (!selectedProductForStages) return
    if (!confirm('¿Estás seguro de que deseas eliminar esta etapa localmente? Las dependencias se actualizarán automáticamente.')) return

    const stageToDelete = stages.find(s => s.id === stageId)
    if (!stageToDelete) return

    const prereqs = stageToDelete.dependencias || []
    const deletedOrden = stageToDelete.orden

    const updated = stages
      .filter(s => s.id !== stageId)
      .map(s => {
        const dependsOnTarget = s.dependencias?.some(dep => dep.id === stageId)
        if (dependsOnTarget) {
          const otherDeps = s.dependencias?.filter(dep => dep.id !== stageId) || []
          const newDeps = [...otherDeps]
          prereqs.forEach(pr => {
            if (!newDeps.some(d => d.id === pr.id)) {
              newDeps.push(pr)
            }
          })
          return { ...s, dependencias: newDeps }
        }
        return s
      })
      .map(s => {
        if (s.orden > deletedOrden) {
          return { ...s, orden: s.orden - 1 }
        }
        return s
      })

    setStages(topologicalSortEtapas(updated))
    setEditingStage(null)
    setHasUnsavedChanges(true)
    showNotification('Etapa eliminada localmente')
  }

  const handleToggleDependency = (id: number | string) => {
    setStageFormData(prev => {
      const alreadySelected = prev.depende_de_ids.includes(id)
      const newDeps = alreadySelected
        ? prev.depende_de_ids.filter(depId => depId !== id)
        : [...prev.depende_de_ids, id]
      return { ...prev, depende_de_ids: newDeps }
    })
  }

  const refreshProductsSilently = async () => {
    try {
      const data = await fetchProducts()
      setProducts(data)
      setSelectedProductForStages((prev) => {
        if (!prev) return prev
        return data.find((p) => p.id === prev.id) ?? prev
      })
    } catch (err) {
      console.error('Error al refrescar productos:', err)
    }
  }

  const handleSaveChangesToServer = async () => {
    if (!selectedProductForStages) return
    setStagesError('')
    setLoadingStages(true)

    const formattedEtapas: SyncEtapaItemInput[] = stages.map(s => {
      const isTemp = typeof s.id === 'string' && (s.id as string).startsWith('temp_');
      return {
        id: isTemp ? null : s.id,
        temp_id: isTemp ? s.id.toString() : null,
        nombre: s.nombre,
        orden: s.orden,
        depende_de_ids: s.dependencias?.map(d => d.id) || [],
        categoria_ids: s.categorias?.map(c => c.id) || []
      }
    })

    try {
      const updatedData = await syncEtapas(selectedProductForStages.id, formattedEtapas)
      setStages(topologicalSortEtapas(updatedData))
      await Promise.all([loadCatalog(), refreshProductsSilently()])
      setHasUnsavedChanges(false)
      setCopiedFromProductName(null)
      showNotification('Etapas guardadas en el servidor correctamente')
    } catch (err: unknown) {
      setStagesError(err instanceof Error ? err.message : 'Error al guardar los cambios en el servidor')
    } finally {
      setLoadingStages(false)
    }
  }

  const loadProducts = async (resetPage = false) => {
    setLoading(true)
    setError('')
    try {
      const data = await fetchProducts()
      setProducts(data)
      if (resetPage) {
        setCurrentPage(1)
      }
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al cargar los productos')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    loadProducts(true)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const filteredProducts = searchName.trim()
    ? products.filter((prod) => productMatchesQuery(prod, searchName))
    : products

  const unconfiguredStagesCount = products.filter(
    (prod) => prod.tiene_etapas_personalizadas === false
  ).length

  useEffect(() => {
    setCurrentPage(1)
  }, [searchName])

  useEffect(() => {
    const maxPage = Math.max(1, Math.ceil(filteredProducts.length / pageSize))
    if (currentPage > maxPage) {
      setCurrentPage(maxPage)
    }
  }, [filteredProducts.length, pageSize, currentPage])

  const showNotification = (message: string) => {
    setSuccessMessage(message)
    setTimeout(() => setSuccessMessage(''), 3000)
  }

  const handleOpenCreateModal = () => {
    setFormData({
      nombre: '',
      sku: '',
      descripcion: ''
    })
    setIsCreateModalOpen(true)
  }

  const handleOpenEditModal = (product: Product) => {
    setSelectedProduct(product)
    setFormData({
      nombre: product.nombre,
      sku: product.sku || '',
      descripcion: product.descripcion || ''
    })
    setFamiliaId(product.familia_id ? String(product.familia_id) : '')
    setIsEditModalOpen(true)
  }

  const handleCreateSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setError('')
    try {
      await createProduct(formData)
      setIsCreateModalOpen(false)
      showNotification('Producto creado correctamente')
      loadProducts()
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al crear el producto')
    }
  }

  const handleEditSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!selectedProduct) return
    setError('')

    const payload: UpdateProductInput = {}
    if (formData.nombre !== selectedProduct.nombre) payload.nombre = formData.nombre
    if ((formData.sku || '') !== (selectedProduct.sku || '')) payload.sku = formData.sku ? formData.sku.trim() : null
    if (formData.descripcion !== selectedProduct.descripcion) payload.descripcion = formData.descripcion || null
    const nuevaFamilia = familiaId ? Number(familiaId) : null
    if (nuevaFamilia !== (selectedProduct.familia_id ?? null)) payload.familia_id = nuevaFamilia

    try {
      await updateProduct(selectedProduct.id, payload)
      setIsEditModalOpen(false)
      showNotification('Producto actualizado correctamente')
      loadProducts()
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al actualizar el producto')
    }
  }

  const handleDelete = async (id: number) => {
    if (!confirm('¿Estás seguro de que deseas eliminar este producto?')) return
    setError('')
    try {
      await deleteProduct(id)
      showNotification('Producto eliminado correctamente')
      loadProducts()
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Error al eliminar el producto')
    }
  }

  return (
    <RoleGuard allowedRoles={['admin']}>
      <main className="page-content p-6 max-w-7xl mx-auto bg-[#1E293B]">
        {/* Notificación de Éxito */}
        {successMessage && (
          <div className="fixed top-4 right-4 z-50 bg-emerald-500 text-white px-4 py-3 rounded-lg shadow-xl border border-emerald-400 flex items-center gap-2 animate-bounce">
            <span>✅</span>
            <span className="font-medium">{successMessage}</span>
          </div>
        )}

        {/* Notificación de Error */}
        {error && (
          <div className="mb-4 bg-rose-500/10 border border-rose-500/20 text-rose-200 px-4 py-3 rounded-lg flex items-center gap-2">
            <span>❌</span>
            <span className="text-sm font-medium">{error}</span>
          </div>
        )}

        {/* Encabezado y Filtros */}
        <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 mb-6">
          <div>
            <h1 className="text-2xl font-bold text-white tracking-tight">Panel de Productos</h1>
            <p className="text-sm text-slate-400">Administra el catálogo y estado de productos fabricados</p>
          </div>
          <button
            onClick={handleOpenCreateModal}
            className="flex items-center justify-center gap-2 bg-blue-600 hover:bg-blue-500 text-white font-medium px-4 py-2.5 rounded-lg shadow transition duration-200 text-sm self-start md:self-auto"
          >
            <span>➕</span> Nuevo Producto
          </button>
        </div>

        {/* Barra de Filtros */}
        <div className="bg-slate-900 border border-slate-800 rounded-xl p-4 mb-6 flex flex-col sm:flex-row gap-4 items-center justify-between">
          <div className="w-full sm:w-auto flex flex-col sm:flex-row gap-3 items-stretch sm:items-center">
            {/* Buscador */}
            <div className="relative">
              <input
                type="text"
                placeholder="Buscar por nombre o SKU..."
                value={searchName}
                onChange={(e) => setSearchName(e.target.value)}
                onKeyDown={(e) => e.key === 'Enter' && loadProducts(true)}
                className="w-full sm:w-64 bg-slate-950 border border-slate-800 focus:border-blue-500 rounded-lg px-3.5 py-2 pl-9 text-sm text-white placeholder-slate-500 focus:outline-none transition duration-150"
              />
              <span className="absolute left-3.5 top-2.5 text-slate-500 text-sm">🔍</span>
            </div>
            <button
              onClick={() => loadProducts(true)}
              className="bg-slate-800 hover:bg-slate-700 text-white text-sm font-medium px-3.5 py-2 rounded-lg transition"
            >
              Filtrar
            </button>
          </div>
          {!loading && unconfiguredStagesCount > 0 && (
            <div
              className="flex items-center gap-2 text-xs text-rose-300 bg-rose-500/10 border border-rose-500/25 px-3 py-1.5 rounded-lg self-start sm:self-auto"
              title="Productos resaltados en rojo: sin etapas configuradas o solo con etapas por defecto"
            >
              <span className="w-2 h-2 rounded-full bg-rose-500 shrink-0" />
              <span>
                <strong className="text-rose-200">{unconfiguredStagesCount}</strong>{' '}
                {unconfiguredStagesCount === 1
                  ? 'producto sin etapas personalizadas'
                  : 'productos sin etapas personalizadas'}
              </span>
            </div>
          )}
        </div>

        {/* Listado de Productos */}
        <div className="bg-slate-900 border border-slate-800 rounded-xl overflow-hidden shadow-lg flex flex-col h-[calc(100vh-360px)] md:h-[calc(100vh-310px)] min-h-[400px]">
          {loading ? (
            <div className="flex-1 flex flex-col items-center justify-center text-slate-400 gap-3">
              <div className="animate-spin rounded-full h-8 w-8 border-2 border-blue-500 border-t-transparent"></div>
              <span className="text-sm">Cargando productos de la base de datos...</span>
            </div>
          ) : filteredProducts.length === 0 ? (
            <div className="flex-1 flex flex-col items-center justify-center text-slate-400 gap-3">
              <span className="text-4xl">📦</span>
              <span className="text-sm font-medium">No se encontraron productos registrados</span>
              {searchName && (
                <button
                  onClick={() => {
                    setSearchName('')
                    loadProducts(true)
                  }}
                  className="text-xs text-blue-500 hover:underline mt-1"
                >
                  Limpiar filtros
                </button>
              )}
            </div>
          ) : (
            <>
              <div className="overflow-x-auto flex-1">
                <table className="w-full text-left border-collapse">
                  <thead>
                    <tr className="border-b border-slate-800 bg-slate-950/40 text-slate-400 font-semibold text-xs uppercase tracking-wider">
                      <th className="px-6 py-4">ID</th>
                      <th className="px-6 py-4">Logo</th>
                      <th className="px-6 py-4">Producto</th>
                      <th className="px-6 py-4">Descripción</th>
                      <th className="px-6 py-4 text-right">Acciones</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-800 text-sm">
                    {filteredProducts.slice((currentPage - 1) * pageSize, currentPage * pageSize).map((product) => {
                      const logoUrl = product.imagen_principal?.url || product.imagenes?.[0]?.url
                      const needsCustomStages = product.tiene_etapas_personalizadas === false
                      const hasZeroStages = product.etapas_count === 0
                      return (
                        <tr
                          key={product.id}
                          className={
                            needsCustomStages
                              ? 'bg-rose-950/35 hover:bg-rose-950/55 text-slate-200 transition duration-100'
                              : 'hover:bg-slate-800/40 text-slate-300 transition duration-100'
                          }
                        >
                          <td
                            className={`px-6 py-4 font-mono text-xs border-l-4 ${
                              needsCustomStages
                                ? 'border-l-rose-500 text-rose-300/80'
                                : 'border-l-transparent text-slate-500'
                            }`}
                          >
                            #{product.id}
                          </td>
                          <td className="px-6 py-4">
                            {logoUrl ? (
                              <div className="w-10 h-10 rounded-lg overflow-hidden border border-slate-700 bg-slate-950 relative flex items-center justify-center group shadow">
                                {/* eslint-disable-next-line @next/next/no-img-element */}
                                <img
                                  src={logoUrl}
                                  alt={product.nombre}
                                  className="w-full h-full object-cover"
                                />
                              </div>
                            ) : (
                              <div className="w-10 h-10 rounded-lg border border-slate-800/80 bg-slate-950/50 flex items-center justify-center text-slate-600 text-xs" title="Sin imagen">
                                📷
                              </div>
                            )}
                          </td>
                          <td className="px-6 py-4">
                            <span className="font-semibold text-white">{product.nombre}</span>
                            {product.sku && (
                              <span className="block text-[11px] font-mono text-blue-400 mt-0.5">
                                SKU: {product.sku}
                              </span>
                            )}
                            {needsCustomStages && (
                              <span
                                className="inline-flex items-center gap-1 mt-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-rose-500/15 text-rose-300 border border-rose-500/30"
                                title={
                                  hasZeroStages
                                    ? 'Este producto aún no tiene etapas de fabricación configuradas'
                                    : 'Este producto solo tiene etapas por defecto (sin etapas personalizadas de fabricación)'
                                }
                              >
                                {hasZeroStages ? 'Sin etapas' : 'Solo etapas default'}
                              </span>
                            )}
                          </td>
                          <td className="px-6 py-4 max-w-xs truncate text-slate-400" title={product.descripcion || ''}>
                            {product.descripcion || <span className="text-slate-600 italic">Sin descripción</span>}
                          </td>
                          <td className="px-6 py-4 text-right">
                            <div className="flex justify-end gap-2.5">
                              <button
                                onClick={() => handleOpenImagesModal(product)}
                                className="text-slate-400 hover:text-amber-400 p-1 hover:bg-slate-800 rounded transition flex items-center justify-center text-xs"
                                title="Gestionar imágenes"
                              >
                                🖼️
                              </button>
                              <button
                                onClick={() => handleOpenAtributosModal(product)}
                                className="relative text-slate-400 hover:text-white p-1 hover:bg-slate-800 rounded transition flex items-center justify-center text-xs"
                                title={`Gestionar atributos (${product.atributos?.length ?? 0})`}
                              >
                                🏷️
                                {(product.atributos?.length ?? 0) > 0 && (
                                  <span className="absolute -top-1 -right-1 min-w-[14px] h-[14px] px-0.5 rounded-full bg-blue-600 text-[9px] font-bold leading-[14px] text-white text-center">
                                    {product.atributos.length}
                                  </span>
                                )}
                              </button>
                              <button
                                onClick={() => handleOpenStagesModal(product)}
                                className={`relative p-1 rounded transition flex items-center justify-center text-xs ${
                                  needsCustomStages
                                    ? 'text-rose-300 hover:text-rose-100 bg-rose-500/15 hover:bg-rose-500/25 border border-rose-500/35'
                                    : 'text-slate-400 hover:text-white hover:bg-slate-800'
                                }`}
                                title={
                                  needsCustomStages
                                    ? hasZeroStages
                                      ? 'Gestionar etapas (0 — sin etapas)'
                                      : `Gestionar etapas (${product.etapas_count ?? 0} — solo etapas default)`
                                    : `Gestionar etapas (${product.etapas_count ?? 0})`
                                }
                              >
                                ⚙️
                                {(product.etapas_count ?? 0) > 0 && (
                                  <span
                                    className={`absolute -top-1 -right-1 min-w-[14px] h-[14px] px-0.5 rounded-full text-[9px] font-bold leading-[14px] text-white text-center ${
                                      needsCustomStages ? 'bg-rose-600' : 'bg-emerald-600'
                                    }`}
                                  >
                                    {product.etapas_count}
                                  </span>
                                )}
                              </button>
                              <button
                                onClick={() => handleOpenEditModal(product)}
                                className="text-slate-400 hover:text-white p-1 hover:bg-slate-800 rounded transition"
                                title="Editar producto"
                              >
                                ✏️
                              </button>
                              <button
                                onClick={() => handleDelete(product.id)}
                                className="text-rose-400 hover:text-rose-300 p-1 hover:bg-rose-500/10 rounded transition"
                                title="Eliminar producto"
                              >
                                🗑️
                              </button>
                            </div>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              </div>
              <Pagination
                currentPage={currentPage}
                totalItems={filteredProducts.length}
                pageSize={pageSize}
                onPageChange={setCurrentPage}
              />
            </>
          )}
        </div>

        {/* Modal de Creación */}
        {isCreateModalOpen && (
          <Modal isOpen={isCreateModalOpen} onClose={() => setIsCreateModalOpen(false)} className="max-w-lg p-6">
            <h2 className="text-xl font-bold text-white mb-4">Crear Nuevo Producto</h2>
            <form onSubmit={handleCreateSubmit} className="space-y-4">
              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Nombre del Producto *
                </label>
                <input
                  type="text"
                  required
                  value={formData.nombre}
                  onChange={(e) => setFormData({ ...formData, nombre: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  SKU / Código (Opcional - Tiendanube)
                </label>
                <input
                  type="text"
                  placeholder="ej. CUBRE-01"
                  value={formData.sku || ''}
                  onChange={(e) => setFormData({ ...formData, sku: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Descripción
                </label>
                <textarea
                  rows={3}
                  value={formData.descripcion || ''}
                  onChange={(e) => setFormData({ ...formData, descripcion: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition resize-none"
                />
              </div>
              <div className="flex justify-end gap-3 pt-2">
                <button
                  type="button"
                  onClick={() => setIsCreateModalOpen(false)}
                  className="bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white px-4 py-2 rounded-lg text-sm font-medium transition"
                >
                  Cancelar
                </button>
                <button
                  type="submit"
                  className="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded-lg text-sm font-medium shadow-md transition"
                >
                  Crear Producto
                </button>
              </div>
            </form>
          </Modal>
        )}

        {/* Modal de Edición (PATCH) */}
        {isEditModalOpen && (
          <Modal isOpen={isEditModalOpen} onClose={() => setIsEditModalOpen(false)} className="max-w-lg p-6">
            <h2 className="text-xl font-bold text-white mb-4">Editar Producto (Parcial)</h2>
            <form onSubmit={handleEditSubmit} className="space-y-4">
              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Nombre del Producto
                </label>
                <input
                  type="text"
                  required
                  value={formData.nombre}
                  onChange={(e) => setFormData({ ...formData, nombre: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  SKU / Código (Opcional - Tiendanube)
                </label>
                <input
                  type="text"
                  placeholder="ej. CUBRE-01"
                  value={formData.sku || ''}
                  onChange={(e) => setFormData({ ...formData, sku: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                />
              </div>
              <div>
                <label htmlFor="producto-familia" className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Familia (para estimar tiempos de producción)
                </label>
                <select
                  id="producto-familia"
                  value={familiaId}
                  onChange={(e) => setFamiliaId(e.target.value)}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition"
                >
                  <option value="">Sin familia</option>
                  {familias.map((f) => (
                    <option key={f.id} value={f.id}>
                      {f.nombre}
                    </option>
                  ))}
                </select>
              </div>
              <div>
                <label className="block text-xs font-semibold text-slate-400 uppercase tracking-wider mb-1.5">
                  Descripción
                </label>
                <textarea
                  rows={3}
                  value={formData.descripcion || ''}
                  onChange={(e) => setFormData({ ...formData, descripcion: e.target.value })}
                  className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2 text-sm text-white focus:outline-none focus:border-blue-500 transition resize-none"
                />
              </div>
              <div className="flex justify-end gap-3 pt-2">
                <button
                  type="button"
                  onClick={() => setIsEditModalOpen(false)}
                  className="bg-slate-800 hover:bg-slate-700 text-slate-300 hover:text-white px-4 py-2 rounded-lg text-sm font-medium transition"
                >
                  Cancelar
                </button>
                <button
                  type="submit"
                  className="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded-lg text-sm font-medium shadow-md transition"
                >
                  Guardar Cambios
                </button>
              </div>
            </form>
          </Modal>
        )}

        {/* Modal de Gestión de Etapas */}
        {isStagesModalOpen && selectedProductForStages && (
          <Modal
            isOpen={isStagesModalOpen}
            onClose={() => {
              if (hasUnsavedChanges && !confirm('Tienes cambios sin guardar en el servidor. ¿Deseas cerrar igualmente y descartar los cambios?')) return;
              setCopiedFromProductName(null)
              setIsStagesModalOpen(false)
            }}
            className="max-w-5xl h-[85vh] p-6 flex flex-col text-slate-300"
          >

            {/* Header */}
            <div className="flex justify-between items-center pb-4 border-b border-slate-800 mb-4">
              <div>
                <h2 className="text-xl font-bold text-white">Etapas de Fabricación</h2>
                <p className="text-xs text-slate-400">Configura el proceso para: <span className="text-blue-400 font-semibold">{selectedProductForStages.nombre}</span></p>
              </div>
              <div className="flex items-center gap-3">
                {hasUnsavedChanges && (
                  <span className="bg-amber-500/10 border border-amber-500/30 text-amber-200 text-[10px] px-2.5 py-1 rounded-full font-medium animate-pulse">
                    ⚠️ Cambios sin guardar
                  </span>
                )}
                <button
                  onClick={handleSaveChangesToServer}
                  disabled={loadingStages || !hasUnsavedChanges}
                  className="bg-emerald-600 hover:bg-emerald-500 disabled:bg-slate-800 disabled:text-slate-500 text-xs font-semibold px-3 py-1.5 rounded-lg shadow-md transition"
                >
                  {loadingStages ? 'Guardando...' : 'Guardar en Servidor'}
                </button>
              </div>
            </div>

            {/* Copiar etapas de otro producto (activos y archivados) */}
            <CopyProductStagesControl
              currentProductId={selectedProductForStages.id}
              disabled={loadingStages}
              onCopyStages={handleCopyStagesFromProduct}
              onError={setStagesError}
            />

            {/* Feedback banner tras copiar etapas */}
            {copiedFromProductName && (
              <div className="mb-4 bg-blue-500/10 border border-blue-500/30 text-blue-200 px-4 py-2.5 rounded-lg flex items-center justify-between gap-2 text-xs">
                <div className="flex items-center gap-2">
                  <span>📋</span>
                  <span>
                    Etapas copiadas de <strong className="text-white">{copiedFromProductName}</strong> — revisá/editá y guardá para aplicar.
                  </span>
                </div>
                <button
                  type="button"
                  onClick={() => setCopiedFromProductName(null)}
                  className="text-blue-300 hover:text-white px-1 transition"
                  title="Ocultar aviso"
                >
                  ✕
                </button>
              </div>
            )}

            {/* Error inside modal */}
            {stagesError && (
              <div className="mb-4 bg-rose-500/10 border border-rose-500/20 text-rose-200 px-4 py-2.5 rounded-lg flex items-center gap-2 text-xs">
                <span>❌</span>
                <span className="font-medium">{stagesError}</span>
              </div>
            )}

            {/* Flujo actual del proceso */}
            <div className="bg-slate-950/40 border border-slate-800 rounded-xl p-4 mb-6">
              <h3 className="text-xs font-bold text-slate-400 uppercase tracking-wider mb-3">Flujo actual del proceso</h3>
              {stages.length === 0 ? (
                <p className="text-xs text-slate-500 italic">No hay etapas creadas para este producto.</p>
              ) : (
                <div className="flex flex-wrap items-center gap-3">
                  {stages.map((stage, idx) => (
                    <div key={stage.id} className="flex items-center gap-3">
                      <div
                        className={`px-4 py-2 rounded-lg border text-sm font-semibold transition ${editingStage?.id === stage.id
                          ? 'bg-blue-600/10 border-blue-500 text-white'
                          : 'bg-slate-950 border border-slate-300 text-white'
                          }`}
                      >
                        {stage.nombre}
                      </div>
                      {idx < stages.length - 1 && (
                        <span className="text-slate-600 font-bold text-lg">→</span>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </div>

            {/* Main content body (Two Panes) */}
            <div className="flex-1 min-h-0 flex flex-col md:flex-row gap-6 overflow-hidden">

              {/* Left Pane: List of Stages */}
              <div className="flex-1 flex flex-col min-h-0 bg-slate-950/30 border border-slate-800/50 rounded-xl p-4 overflow-y-auto">
                <h3 className="text-sm font-semibold text-slate-300 mb-3 flex items-center gap-2">
                  <span>📋</span> Listado de Etapas ({stages.length})
                </h3>

                {loadingStages ? (
                  <div className="flex-1 flex flex-col items-center justify-center text-slate-400 gap-2">
                    <div className="animate-spin rounded-full h-6 w-6 border-2 border-blue-500 border-t-transparent"></div>
                    <span className="text-xs">Cargando etapas...</span>
                  </div>
                ) : stages.length === 0 ? (
                  <div className="flex-1 flex flex-col items-center justify-center text-slate-500 gap-2 py-10">
                    <span className="text-3xl">⚙️</span>
                    <span className="text-xs font-medium">Este producto aún no tiene etapas configuradas.</span>
                    <span className="text-[10px] text-slate-600">Usa el formulario para agregar la primera etapa.</span>
                  </div>
                ) : (
                  <div className="space-y-3">
                    {stages.map((stage) => {
                      const validDeps = stage.dependencias?.filter(d => d && d.nombre && d.nombre.trim() !== '') || [];
                      const hasDeps = validDeps.length > 0;
                      return (
                        <div
                          key={stage.id}
                          className={`p-3 rounded-lg border transition ${editingStage?.id === stage.id
                            ? 'bg-blue-600/10 border-blue-500/50'
                            : 'bg-slate-900 border-slate-800 hover:border-slate-700'
                            }`}
                        >
                          <div className="flex justify-between items-start gap-3">
                            <div className="flex items-center gap-2.5">
                              <span className="bg-slate-800 text-slate-300 border border-slate-700 w-6 h-6 rounded-md flex items-center justify-center text-xs font-mono font-bold">
                                {stage.orden}
                              </span>
                              <div>
                                <span className="font-semibold text-white text-sm">{stage.nombre}</span>
                                {hasDeps && (
                                  <div className="flex flex-wrap items-center gap-1.5 mt-1">
                                    <span className="text-[11px] text-slate-400 font-medium">Requiere:</span>
                                    {validDeps.map(dep => (
                                      <span key={dep.id} className="bg-slate-800 text-blue-300 text-[11px] font-semibold px-2 py-0.5 rounded border border-slate-700">
                                        {dep.nombre}
                                      </span>
                                    ))}
                                  </div>
                                )}
                                {stage.categorias && stage.categorias.length > 0 && (
                                  <div className="flex flex-wrap items-center gap-1 mt-1">
                                    {stage.categorias.map(cat => (
                                      <span key={cat.id} className="bg-purple-950/60 text-purple-300 border border-purple-800/60 text-[10px] font-semibold px-2 py-0.5 rounded-full">
                                        🏷️ {cat.nombre}
                                      </span>
                                    ))}
                                  </div>
                                )}
                              </div>
                            </div>

                            <div className="flex gap-1.5">
                              <button
                                type="button"
                                onClick={() => handleStartEditStage(stage)}
                                className="text-slate-400 hover:text-white p-1 hover:bg-slate-800 rounded text-xs transition"
                                title="Editar etapa"
                              >
                                ✏️
                              </button>
                              <button
                                type="button"
                                onClick={() => handleDeleteStage(stage.id)}
                                className="text-rose-400 hover:text-rose-300 p-1 hover:bg-rose-500/10 rounded text-xs transition"
                                title="Eliminar etapa"
                              >
                                🗑️
                              </button>
                            </div>
                          </div>
                        </div>
                      )
                    })}
                  </div>
                )}
              </div>

              {/* Right Pane: Form for Creating/Editing Stage */}
              <div className="w-full md:w-1/2 bg-slate-900 border border-slate-800 rounded-xl p-6 flex flex-col overflow-y-auto">
                <h3 className="text-lg font-bold text-white mb-1">
                  {editingStage ? 'Editar etapa' : 'Agregar nueva etapa'}
                </h3>
                <p className="text-xs text-slate-400 mb-4">
                  Completa el nombre, selecciona su categoría y decide si depende de otra etapa ya creada.
                </p>

                <form onSubmit={handleStageSubmit} className="space-y-4 flex-1 flex flex-col justify-between">
                  <div className="space-y-4">
                    {/* Nombre con Buscador en Catálogo */}
                    <div className="relative" ref={catalogDropdownRef}>
                      <label className="block text-xs font-semibold text-slate-400 mb-1.5 flex justify-between items-center">
                        <span>Nombre de la etapa</span>
                        {catalogStages.length > 0 && (
                          <span className="text-[10px] text-blue-400 font-normal">
                            {catalogStages.length} disponibles en catálogo
                          </span>
                        )}
                      </label>
                      <input
                        type="text"
                        required
                        placeholder="Escribe para buscar en catálogo..."
                        value={stageFormData.nombre}
                        onFocus={() => {
                          if (stageFormData.nombre.trim() !== '') {
                            setIsCatalogDropdownOpen(true)
                          }
                        }}
                        onChange={(e) => {
                          const val = e.target.value
                          const match = catalogStages.find(c => (c.nombre || '').toLowerCase() === val.trim().toLowerCase())
                          const autoCatIds = match?.categorias?.map(cat => cat.id) || []
                          setStageFormData(prev => ({
                            ...prev,
                            nombre: val,
                            categoria_ids: autoCatIds.length > 0 ? autoCatIds : prev.categoria_ids
                          }))
                          setIsCatalogDropdownOpen(val.trim() !== '')
                        }}
                        className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3.5 py-2.5 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-blue-500 transition"
                      />

                      {/* Desplegable de Sugerencias del Catálogo */}
                      {isCatalogDropdownOpen && stageFormData.nombre.trim() !== '' && (
                        <div className="absolute z-20 w-full mt-1 bg-slate-950 border border-slate-800 rounded-lg shadow-xl max-h-48 overflow-y-auto">
                          {(() => {
                            const matches = catalogStages.filter(c =>
                              (c.nombre || '').toLowerCase().includes(stageFormData.nombre.trim().toLowerCase())
                            );

                            return (
                              <>
                                {matches.map(item => (
                                  <button
                                    key={item.id}
                                    type="button"
                                    onClick={() => {
                                      const catIds = item.categorias?.map(c => c.id) || []
                                      setStageFormData(prev => ({
                                        ...prev,
                                        nombre: item.nombre,
                                        categoria_ids: catIds.length > 0 ? catIds : prev.categoria_ids
                                      }))
                                      setIsCatalogDropdownOpen(false)
                                    }}
                                    className="w-full text-left px-3.5 py-2 text-xs text-slate-300 hover:bg-blue-600/20 hover:text-white border-b border-slate-900 last:border-0 flex items-center justify-between transition"
                                  >
                                    <span className="font-semibold">{item.nombre}</span>
                                    {item.descripcion && (
                                      <span className="text-[10px] text-slate-500 truncate max-w-[150px]">
                                        {item.descripcion}
                                      </span>
                                    )}
                                  </button>
                                ))}

                                {!matches.some(c => c.nombre.toLowerCase() === stageFormData.nombre.trim().toLowerCase()) && (
                                  <div className="p-2.5 text-[11px] text-emerald-400 bg-emerald-950/30 border-t border-slate-900 flex items-center gap-1.5">
                                    <span>✨</span>
                                    <span>Se guardará &quot;<strong>{stageFormData.nombre}</strong>&quot; como nueva etapa global</span>
                                  </div>
                                )}
                              </>
                            )
                          })()}
                        </div>
                      )}
                    </div>

                    {/* Selector de Categorías */}
                    <div>
                      <label className="block text-xs font-semibold text-slate-400 mb-2 flex justify-between items-center">
                        <span>Categorías asignadas a esta etapa</span>
                        <span className="text-[10px] text-slate-500">Selecciona las categorías aplicables</span>
                      </label>
                      {availableCategorias.length === 0 ? (
                        <p className="text-xs text-slate-500 italic py-1">Cargando categorías...</p>
                      ) : (
                        <div className="flex flex-wrap gap-2">
                          {availableCategorias.map(cat => (
                            <ButtonCategoryAdd
                              key={cat.id}
                              label={cat.nombre}
                              selected={stageFormData.categoria_ids.includes(cat.id)}
                              onToggle={() => setStageFormData(prev => ({
                                ...prev,
                                categoria_ids: toggleSelected(prev.categoria_ids, cat.id)
                              }))}
                            />
                          ))}
                        </div>
                      )}
                    </div>

                    {/* Dependencias Checkboxes */}
                    <div>
                      <label className="block text-xs font-semibold text-slate-400 mb-2">
                        Selecciona qué etapas deben completarse primero:
                      </label>

                      {stages.filter(s => !editingStage || s.id !== editingStage.id).length === 0 ? (
                        <p className="text-xs text-slate-500 italic py-2">No hay otras etapas disponibles para establecer dependencias.</p>
                      ) : (
                        <div className="space-y-2 max-h-60 overflow-y-auto pr-1">
                          {stages
                            .filter(s => !editingStage || s.id !== editingStage.id)
                            .map(s => {
                              const isChecked = stageFormData.depende_de_ids.includes(s.id);
                              return (
                                <label
                                  key={s.id}
                                  className={`flex items-center gap-3 p-3.5 rounded-lg border cursor-pointer select-none transition ${isChecked
                                    ? 'bg-slate-950 border-blue-500 text-white'
                                    : 'bg-slate-950 border-slate-800 text-slate-400 hover:text-slate-200'
                                    }`}
                                >
                                  <input
                                    type="checkbox"
                                    checked={isChecked}
                                    onChange={() => handleToggleDependency(s.id)}
                                    className="rounded bg-slate-900 border-slate-800 text-blue-600 focus:ring-0 focus:ring-offset-0 cursor-pointer w-4 h-4"
                                  />
                                  <span className="text-sm font-semibold">{s.nombre}</span>
                                </label>
                              )
                            })}
                        </div>
                      )}
                    </div>

                    {/* Info Preview Box */}
                    {stageFormData.depende_de_ids.length > 0 && (
                      <div className="bg-slate-950 border border-slate-800/80 text-slate-400 px-4 py-3 rounded-lg flex items-start gap-2.5 text-xs leading-relaxed">
                        <span className="text-slate-400 font-bold">ⓘ</span>
                        <span>
                          Esta etapa solo podrá comenzar cuando terminen:{' '}
                          <span className="text-white font-semibold">
                            {stages
                              .filter(s => stageFormData.depende_de_ids.includes(s.id))
                              .map(s => s.nombre)
                              .join(', ')}
                          </span>
                        </span>
                      </div>
                    )}
                  </div>

                  <div className="pt-4 border-t border-slate-800 mt-6 flex gap-3">
                    {editingStage && (
                      <button
                        type="button"
                        onClick={handleCancelEditStage}
                        className="flex-1 bg-slate-850 hover:bg-slate-800 text-slate-300 px-4 py-3 rounded-lg text-sm font-semibold border border-slate-800 transition"
                      >
                        Cancelar Edición
                      </button>
                    )}
                    <button
                      type="submit"
                      disabled={loadingStages}
                      className="flex-1 bg-blue-600 hover:bg-blue-500 disabled:bg-blue-800 text-white px-4 py-3 rounded-lg text-sm font-bold shadow-md transition"
                    >
                      {editingStage ? 'Guardar Cambios' : 'Crear etapa'}
                    </button>
                  </div>
                </form>
              </div>
            </div>
          </Modal>
        )}

        {/* Modal de Gestión de Atributos */}
        <ProductoAtributosModal producto={selectedProductForAtributos} onSaved={handleAtributosSaved} />

        {/* Modal de Gestión de Imágenes */}
        {isImagesModalOpen && selectedProductForImages && (
          <Modal
            isOpen={isImagesModalOpen}
            onClose={() => {
              setIsImagesModalOpen(false)
              loadProducts()
            }}
            className="max-w-4xl p-6 flex flex-col text-slate-300"
          >
            <div className="flex justify-between items-center pb-4 border-b border-slate-800 mb-4">
              <div>
                <h2 className="text-xl font-bold text-white flex items-center gap-2">
                  <span>🖼️</span> Galería de Imágenes
                </h2>
                <p className="text-xs text-slate-400">
                  Administra el logo e imágenes secundarias de: <span className="text-blue-400 font-semibold">{selectedProductForImages.nombre}</span>
                </p>
              </div>
            </div>

            <ProductImageGallery
              productId={selectedProductForImages.id}
              productName={selectedProductForImages.nombre}
              onImagesUpdated={() => loadProducts()}
            />
          </Modal>
        )}
      </main>
    </RoleGuard>
  )
}
