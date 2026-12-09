import {
  type ClienteSaldoPendiente,
  type PedidoProductoSaldoPendiente,
  type PedidoSaldoPendiente,
} from './clientes'

export interface SaldoPedidoExportItem {
  cliente: Pick<
    ClienteSaldoPendiente,
    'nombre_empresa' | 'nombre_cliente' | 'email' | 'telefono'
  >
  pedido: PedidoSaldoPendiente
}

const SALDOS_EXPORT_HEADERS = [
  'Fecha de creacion',
  'Nombre de cliente',
  'Productos',
  'Responsables',
]

/**
 * Envuelve cada campo entre comillas dobles escapando comillas internas (formato lista_produccion.csv).
 */
function quoteCsvField(value: string | number | null | undefined): string {
  const str = value === null || value === undefined ? '' : String(value).trim()
  return `"${str.replace(/"/g, '""')}"`
}

/**
 * Formatea una fecha ISO como DD/MM/YYYY con ceros a la izquierda (ej: 06/11/2026).
 */
function formatDateForCsv(dateStr: string | null): string {
  if (!dateStr) return ''
  const isoStr = dateStr.includes(' ') && !dateStr.includes('T') ? dateStr.replace(' ', 'T') : dateStr
  const d = new Date(isoStr)
  if (isNaN(d.getTime())) return dateStr
  const day = String(d.getDate()).padStart(2, '0')
  const month = String(d.getMonth() + 1).padStart(2, '0')
  const year = d.getFullYear()
  return `${day}/${month}/${year}`
}

/**
 * Formatea la lista numerada de productos de un pedido:
 *   1. Sticker DTF UV (x100) [medida: 5x5]
 *   2. Cubrepatente Personalizados (x4)
 */
function formatProductosForCsv(productos?: PedidoProductoSaldoPendiente[]): string {
  if (!productos || productos.length === 0) return ''

  return productos
    .map((prod, idx) => {
      const attrs = prod.atributos && typeof prod.atributos === 'object'
        ? Object.entries(prod.atributos)
            .filter(([, val]) => val !== null && val !== undefined && String(val).trim() !== '')
            .map(([key, val]) => `${key}: ${String(val).trim()}`)
        : []
      const attrsText = attrs.length > 0 ? ` [${attrs.join(', ')}]` : ''
      return `${idx + 1}. ${prod.nombre} (x${prod.cantidad})${attrsText}`
    })
    .join('\n')
}

/**
 * Genera el contenido CSV con el formato de lista_produccion.csv:
 * "Fecha de creacion","Nombre de cliente","Productos","Responsables"
 */
export function buildSaldosPedidosCsv(
  items: SaldoPedidoExportItem[],
  separator = ','
): string {
  const headerRow = SALDOS_EXPORT_HEADERS.map((h) => quoteCsvField(h)).join(separator)

  const rows = items.map(({ cliente, pedido }) => {
    const nombreCliente = (cliente.nombre_empresa || cliente.nombre_cliente || '').trim()
    const productosStr = formatProductosForCsv(pedido.productos)
    const responsablesStr = (pedido.responsables ?? []).join(', ')

    const fields = [
      formatDateForCsv(pedido.created_at),
      nombreCliente,
      productosStr,
      responsablesStr,
    ]
    return fields.map((f) => quoteCsvField(f)).join(separator)
  })

  // Incluye BOM UTF-8 (\uFEFF) para que Excel en Windows reconozca tildes y eñes automáticamente
  return '\uFEFF' + [headerRow, ...rows].join('\r\n')
}

/**
 * Descarga en el navegador el archivo CSV con los pedidos seleccionados.
 */
export function downloadSaldosPedidosCsv(
  items: SaldoPedidoExportItem[],
  filenamePrefix = 'lista_produccion'
): void {
  if (items.length === 0) return

  const csvContent = buildSaldosPedidosCsv(items)
  const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)

  const dateStr = new Date().toISOString().split('T')[0]
  const link = document.createElement('a')
  link.href = url
  link.setAttribute('download', `${filenamePrefix}_${dateStr}.csv`)
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}
