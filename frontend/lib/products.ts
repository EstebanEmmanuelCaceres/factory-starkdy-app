import api from './api'
import type { ProductImage } from './entities/productImages'
import type { AtributoProducto, ValoresAtributos } from './entities/atributos'

export interface ProductVariant {
  id: number
  producto_id: number
  tiendanube_variant_id?: string | null
  sku?: string | null
  valores: ValoresAtributos
  precio: number | null
  precio_promocional: number | null
  stock: number | null
  activo: boolean
}

export interface Product {
  id: number
  nombre: string
  sku?: string | null
  familia_id?: number | null
  tiendanube_product_id?: string | null
  tiendanube_handle?: string | null
  descripcion: string | null
  created_at: string
  updated_at: string
  deleted_at?: string | null
  imagenes?: ProductImage[]
  imagen_principal?: ProductImage | null
  precio: number | null
  atributos: AtributoProducto[]
  variantes?: ProductVariant[]
  tiene_etapas_personalizadas?: boolean
  etapas_count?: number
}

export function productMatchesQuery(
  product: Pick<Product, 'nombre' | 'sku' | 'variantes'>,
  query: string
): boolean {
  const q = query.trim().toLowerCase()
  if (!q) return true
  if ((product.nombre || '').toLowerCase().includes(q)) return true
  if ((product.sku || '').toLowerCase().includes(q)) return true
  return (product.variantes || []).some((v) => (v.sku || '').toLowerCase().includes(q))
}

export interface CreateProductInput {
  nombre: string
  sku?: string | null
  descripcion?: string | null
}

export interface UpdateProductInput {
  nombre?: string
  sku?: string | null
  // Familia para estimar tiempos de producción (ver /dashboard/produccion)
  familia_id?: number | null
  descripcion?: string | null
  // Lista completa: reemplaza los atributos que tenía el producto
  atributos?: AtributoProducto[]
}

export async function fetchProducts(filters?: {
  nombre?: string
  sku?: string
  search?: string
  incluir_archivados?: boolean
}): Promise<Product[]> {
  const params: Record<string, string> = {}
  if (filters?.nombre) params.nombre = filters.nombre
  if (filters?.sku) params.sku = filters.sku
  if (filters?.search) params.search = filters.search
  if (filters?.incluir_archivados) params.incluir_archivados = '1'
  const { data } = await api.get<{ status: string; data: Product[] }>('/productos', {
    params: Object.keys(params).length > 0 ? params : undefined
  })
  return data.data
}

export async function createProduct(input: CreateProductInput): Promise<Product> {
  const { data } = await api.post<{ status: string; data: Product }>('/productos', input)
  return data.data
}

export async function getProduct(id: number): Promise<Product> {
  const { data } = await api.get<{ status: string; data: Product }>(`/productos/${id}`)
  return data.data
}

export async function updateProduct(id: number, input: UpdateProductInput): Promise<Product> {
  const { data } = await api.patch<{ status: string; data: Product }>(`/productos/${id}`, input)
  return data.data
}

export async function deleteProduct(id: number): Promise<void> {
  await api.delete(`/productos/${id}`)
}
