import { estaHabilitado, type AtributoOpciones, type AtributoTexto, type ValoresAtributos } from '@/lib/entities/atributos'
import type { Product, ProductVariant } from '@/lib/products'

// Las mismas reglas que aplica el backend en App\Services\PedidoLineasService

// Atributos que se cargan en el pedido (los tipos ocultos no se muestran)
export const atributosDelPedido = (product?: Pick<Product, 'atributos'> | null): (AtributoTexto | AtributoOpciones)[] =>
  (product?.atributos ?? []).filter(estaHabilitado)

const opcionPorDefecto = (atributo: AtributoOpciones) =>
  (atributo.opciones.find((o) => o.por_defecto) ?? atributo.opciones[0])?.valor

// Valores con los que arranca una línea nueva: cada atributo de opciones con su opción por defecto
export const valoresPorDefecto = (product?: Pick<Product, 'atributos'> | null): ValoresAtributos => {
  const valores: ValoresAtributos = {}
  for (const atributo of atributosDelPedido(product)) {
    if (atributo.tipo === 'opciones') {
      const valor = opcionPorDefecto(atributo)
      if (valor) valores[atributo.clave] = valor
    }
  }
  return valores
}

// Deja los valores como los guarda el backend: texto sin espacios de más (vacío no se guarda)
// y cada atributo de opciones con un valor válido (o personalizado si permite_personalizado está activo)
export const normalizarValores = (product: Pick<Product, 'atributos'> | null | undefined, valores: ValoresAtributos): ValoresAtributos => {
  const normalizados: ValoresAtributos = {}
  for (const atributo of atributosDelPedido(product)) {
    const valor = (valores[atributo.clave] ?? '').trim()
    if (atributo.tipo === 'texto') {
      if (valor) normalizados[atributo.clave] = valor
      continue
    }
    const elegido =
      atributo.opciones.some((o) => o.valor === valor) || (atributo.permite_personalizado && valor !== '')
        ? valor
        : opcionPorDefecto(atributo)
    if (elegido) normalizados[atributo.clave] = elegido
  }
  return normalizados
}

// Atributos de opciones con permite_personalizado que están vacíos (modo personalizado sin completar)
export const atributosPersonalizadosVacios = (
  product: Pick<Product, 'atributos'> | null | undefined,
  valores: ValoresAtributos = {}
): AtributoOpciones[] =>
  atributosDelPedido(product).filter((atributo): atributo is AtributoOpciones => {
    if (atributo.tipo !== 'opciones' || !atributo.permite_personalizado) return false
    return (valores[atributo.clave] ?? '').trim() === ''
  })

// Indica si algún atributo de opciones con permite_personalizado tiene un valor fuera de las opciones estándar
export const tieneValorPersonalizado = (
  product: Pick<Product, 'atributos'> | null | undefined,
  valores: ValoresAtributos = {}
): boolean =>
  atributosDelPedido(product).some((atributo) => {
    if (atributo.tipo !== 'opciones' || !atributo.permite_personalizado) return false
    const valor = (valores[atributo.clave] ?? '').trim()
    return valor === '' || !atributo.opciones.some((o) => o.valor === valor)
  })

// Identifica una línea: mismo producto con los mismos atributos (sin importar el orden de las claves)
export const claveLinea = (productId: number, valores: ValoresAtributos = {}) =>
  `${productId}|${JSON.stringify(Object.keys(valores).sort().map((clave) => [clave, valores[clave]]))}`

// Pares etiqueta/valor para mostrar. Si el producto ya no tiene el atributo, se muestra la clave tal cual.
export const resumenAtributos = (product: Pick<Product, 'atributos'> | null | undefined, valores: ValoresAtributos = {}) => {
  const definiciones = product?.atributos ?? []
  return Object.entries(valores)
    .filter(([, valor]) => valor !== '')
    .map(([clave, valor]) => ({
      clave,
      etiqueta: definiciones.find((a) => a.clave === clave)?.etiqueta ?? clave,
      valor,
    }))
}

// Separadores habituales entre el valor concreto y el texto descriptivo/marketing (ej. "Flexible · curvas, termos...")
const SEPARADOR_DESCRIPCION = /\s*[·•]\s*|\s+[—–|-]\s+/
const MAX_VALOR_RESUMEN = 28

// Acorta valores largos o con texto descriptivo para el chip resumen, indicando si hay contenido oculto al hacer clic.
export const acortarValorAtributo = (valor: string): { corto: string; acortado: boolean } => {
  const limpio = valor.trim()
  const match = limpio.match(SEPARADOR_DESCRIPCION)
  let corto = limpio
  let acortado = false

  if (match && match.index !== undefined && match.index > 0) {
    const cabeza = limpio.slice(0, match.index).trim()
    const resto = limpio.slice(match.index + match[0].length).trim()
    if (cabeza.length > 0 && resto.length > 0) {
      corto = cabeza
      acortado = true
    }
  }

  if (corto.length > MAX_VALOR_RESUMEN) {
    corto = corto.slice(0, MAX_VALOR_RESUMEN).trimEnd()
    acortado = true
  }

  return { corto, acortado }
}

// Busca la variante que coincide con los atributos de tipo 'opciones' elegidos.
export const buscarVariante = (
  product: Pick<Product, 'atributos' | 'variantes'> | null | undefined,
  valores: ValoresAtributos = {}
): ProductVariant | null => {
  const variantes = product?.variantes ?? []
  if (variantes.length === 0) return null

  const clavesOpciones = (product?.atributos ?? [])
    .filter((a): a is AtributoOpciones => a.tipo === 'opciones')
    .map((a) => a.clave)

  if (clavesOpciones.length === 0) {
    return variantes[0] ?? null
  }

  return (
    variantes.find((v) => {
      const vVals = v.valores ?? {}
      return clavesOpciones.every((clave) => (vVals[clave] ?? '') === (valores[clave] ?? ''))
    }) ?? null
  )
}

// Precio vigente de una variante (prioriza promocional > 0 sobre precio regular).
export const precioDeVariante = (variante: ProductVariant | null): number | null => {
  if (!variante) return null
  if (variante.precio_promocional != null && variante.precio_promocional > 0) {
    return variante.precio_promocional
  }
  return variante.precio ?? null
}
