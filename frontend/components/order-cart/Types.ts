import type { ValoresAtributos } from '@/lib/entities/atributos'
import type { CanalMarketing } from '@/lib/pedidos'

export type Prioridad = 'normal' | 'alta'

export type MedioPago = 'transferencia' | 'efectivo' | 'mercadopago' | 'tarjeta' | 'cheque' | 'otros' | 'otro'

export interface ClienteResumen {
    id: number | null
    nombre_cliente: string
    nombre_empresa: string
}

export interface OrderLine {
    productId: number
    // Valores de los atributos del producto {clave: valor}; ver components/PedidoAtributos
    attributes: ValoresAtributos
    quantity: number
    unitPriceOverride: number | null
    totalPrice?: number | null
    notes: string
    fileName: string
}

export interface DiscountValue {
    mode: 'monto' | 'porcentaje'
    value: number
}

export interface PaymentValue {
    amount: number
    method: MedioPago
    comprobanteUrl: string | null
}

function toLocalISODate(d: Date): string {
    const y = d.getFullYear()
    const m = String(d.getMonth() + 1).padStart(2, '0')
    const day = String(d.getDate()).padStart(2, '0')
    return `${y}-${m}-${day}`
}

function addDays(d: Date, days: number): Date {
    const copy = new Date(d)
    copy.setDate(copy.getDate() + days)
    return copy
}

export const getInitials = (name = '') =>
    name.trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase()

export interface OrderFormValues {
    client: ClienteResumen | null
    deliveryDate: string
    priority: Prioridad
    canalMarketing: CanalMarketing | ''
    comment: string
    lines: OrderLine[]
    discount: DiscountValue
    payment: PaymentValue
    // Total del pedido cargado a mano; null = se usa la suma de los productos
    customTotal: number | null
}

export function getDefaultOrderValues(): OrderFormValues {
    return {
        client: null,
        deliveryDate: toLocalISODate(addDays(new Date(), 15)),
        priority: 'normal',
        canalMarketing: '',
        comment: '',
        lines: [],
        discount: { mode: 'monto', value: 0 },
        payment: { amount: 0, method: 'transferencia', comprobanteUrl: null },
        customTotal: null,
    }
}

export const getDefaultLine = (productId: number, precio: number | null, qty = 10): OrderLine => ({
    productId,
    attributes: {},
    quantity: qty,
    unitPriceOverride: precio,
    totalPrice: precio != null ? precio * qty : null,
    notes: '',
    fileName: '',
})

export const getLineSubtotal = (line: OrderLine) => {
    if (line.totalPrice != null) return line.totalPrice
    return (line.unitPriceOverride ?? 0) * (line.quantity || 0)
}

export const getOrderLinesSubtotal = (lines: OrderLine[] = []) =>
    lines.reduce((acc, line) => acc + getLineSubtotal(line), 0)

export function getOrderTotal(lines: OrderLine[] = [], discount: DiscountValue, customTotal?: number | null): number {
    if (customTotal != null && !isNaN(customTotal)) {
        return Math.max(customTotal, 0)
    }
    const subtotal = getOrderLinesSubtotal(lines)
    const discountAmount = discount?.mode === 'porcentaje'
        ? subtotal * (discount.value || 0) / 100
        : discount?.value || 0
    return Math.max(subtotal - discountAmount, 0)
}
