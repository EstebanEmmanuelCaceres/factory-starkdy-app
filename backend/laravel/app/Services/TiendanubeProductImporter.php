<?php

namespace App\Services;

use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Rules\AtributosProducto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Importa y sincroniza productos + variantes desde Tiendanube (tanto desde la API / webhooks
 * como desde el archivo CSV exportado de Tiendanube).
 *
 * - Genera productos.atributos (tipo 'opciones') compatible con App\Rules\AtributosProducto y PedidoLineasService.
 * - Conserva los atributos internos que no son de opciones (por ej. 'texto') agregados manualmente en la fábrica,
 *   así como la configuración de valor personalizado (permite_personalizado y placeholder) de atributos existentes.
 * - Guarda cada combinación exacta con su precio, SKU, stock y tiendanube_variant_id en producto_variantes.
 * - Asigna las etapas por defecto (diseño → produccion → finalizado) a todo producto nuevo.
 */
class TiendanubeProductImporter
{
    /**
     * Importa o actualiza un producto recibido desde la API de Tiendanube (GET /products/{id} o /products).
     *
     * @param array<string, mixed> $payload
     * @param bool $soloVisibles Si es true y el producto no está publicado: ignora nuevos y da de baja lógica los existentes.
     */
    public function importarDesdeApi(array $payload, bool $soloVisibles = true): ?Producto
    {
        $tnId = isset($payload['id']) ? (string) $payload['id'] : null;
        $handle = $this->textoLocalizado($payload['handle'] ?? null);
        $nombre = $this->textoLocalizado($payload['name'] ?? null);
        $publicado = (bool) ($payload['published'] ?? true);

        if (!$publicado && $soloVisibles) {
            if ($tnId) {
                $this->eliminarPorTiendanubeId($tnId);
            } elseif ($handle) {
                Producto::where('tiendanube_handle', $handle)->first()?->delete();
            }

            return null;
        }

        if ($nombre === '') {
            return null;
        }

        $descripcionHtml = $this->textoLocalizado($payload['description'] ?? null);
        $descripcion = $this->limpiarHtml($descripcionHtml);
        if ($descripcion === '') {
            $descripcion = $this->textoLocalizado($payload['seo_description'] ?? null);
        }

        $nombresProps = [];
        foreach ($payload['attributes'] ?? [] as $attr) {
            $etiqueta = $this->textoLocalizado($attr);
            if ($etiqueta !== '') {
                $nombresProps[] = $etiqueta;
            }
        }

        $variantes = [];
        foreach ($payload['variants'] ?? [] as $v) {
            $pares = [];
            $valoresRaw = $v['values'] ?? [];
            foreach ($nombresProps as $idx => $etiqueta) {
                $val = $this->textoLocalizado($valoresRaw[$idx] ?? null);
                if ($val !== '') {
                    $pares[$etiqueta] = $val;
                }
            }

            $precio = $this->parsearNumero($v['price'] ?? null);
            $precioPromo = $this->parsearNumero($v['promotional_price'] ?? null);
            $sku = trim((string) ($v['sku'] ?? ''));
            $stock = isset($v['stock']) && is_numeric($v['stock']) ? (int) $v['stock'] : null;

            $variantes[] = [
                'tiendanube_variant_id' => isset($v['id']) ? (string) $v['id'] : null,
                'sku' => $sku !== '' ? mb_substr($sku, 0, 100) : null,
                'propiedades' => $pares,
                'precio' => $precio,
                'precio_promocional' => $precioPromo,
                'stock' => $stock,
            ];
        }

        return $this->guardarNormalizado([
            'tiendanube_product_id' => $tnId,
            'tiendanube_handle' => $handle !== '' ? $handle : null,
            'nombre' => $nombre,
            'descripcion' => $descripcion !== '' ? $descripcion : null,
            'variantes' => $variantes,
        ]);
    }

    /**
     * Importa un grupo de filas del CSV de Tiendanube pertenecientes al mismo "Identificador de URL".
     *
     * @param array<int, array<string, string>> $filas
     */
    public function importarGrupoCsv(array $filas, bool $soloVisibles = true): ?Producto
    {
        if (empty($filas)) {
            return null;
        }

        $cabecera = $filas[0];
        $handle = trim((string) ($cabecera['Identificador de URL'] ?? ''));
        $nombre = trim((string) ($cabecera['Nombre'] ?? ''));
        $mostrar = mb_strtoupper(trim((string) ($cabecera['Mostrar en tienda'] ?? 'SI')));
        $visibilidad = mb_strtolower(trim((string) ($cabecera['Visibilidad'] ?? 'visible')));
        $publicado = $mostrar !== 'NO' && $visibilidad !== 'oculto';

        if (!$publicado && $soloVisibles) {
            return null;
        }

        if ($nombre === '') {
            return null;
        }

        $descripcion = $this->limpiarHtml((string) ($cabecera['Descripción'] ?? ''));
        if ($descripcion === '') {
            $descripcion = trim((string) ($cabecera['Descripción para SEO'] ?? ''));
        }

        $variantes = [];
        foreach ($filas as $fila) {
            $pares = [];
            for ($i = 1; $i <= 3; $i++) {
                $etiqueta = trim((string) ($fila["Nombre de propiedad {$i}"] ?? ''));
                $valor = trim((string) ($fila["Valor de propiedad {$i}"] ?? ''));
                if ($etiqueta !== '' && $valor !== '') {
                    $pares[$etiqueta] = $valor;
                }
            }

            $precio = $this->parsearNumero($fila['Precio'] ?? null);
            $precioPromo = $this->parsearNumero($fila['Precio promocional'] ?? null);
            $sku = trim((string) ($fila['SKU'] ?? ''));
            $stockRaw = trim((string) ($fila['Stock'] ?? ''));
            $stock = $stockRaw !== '' && is_numeric($stockRaw) ? (int) $stockRaw : null;

            $variantes[] = [
                'tiendanube_variant_id' => null,
                'sku' => $sku !== '' ? mb_substr($sku, 0, 100) : null,
                'propiedades' => $pares,
                'precio' => $precio,
                'precio_promocional' => $precioPromo,
                'stock' => $stock,
            ];
        }

        return $this->guardarNormalizado([
            'tiendanube_product_id' => null,
            'tiendanube_handle' => $handle !== '' ? $handle : null,
            'nombre' => $nombre,
            'descripcion' => $descripcion !== '' ? $descripcion : null,
            'variantes' => $variantes,
        ]);
    }

    /**
     * Baja lógica de un producto eliminado o despublicado en Tiendanube.
     */
    public function eliminarPorTiendanubeId(int|string $tiendanubeProductId): bool
    {
        $producto = Producto::where('tiendanube_product_id', (string) $tiendanubeProductId)->first();
        if (!$producto) {
            return false;
        }

        $producto->delete();

        return true;
    }

    /**
     * Guarda o actualiza el producto y sus variantes en una transacción.
     *
     * @param array{
     *   tiendanube_product_id: ?string,
     *   tiendanube_handle: ?string,
     *   nombre: string,
     *   descripcion: ?string,
     *   variantes: array<int, array{
     *     tiendanube_variant_id: ?string,
     *     sku: ?string,
     *     propiedades: array<string, string>,
     *     precio: ?float,
     *     precio_promocional: ?float,
     *     stock: ?int
     *   }>
     * } $data
     */
    private function guardarNormalizado(array $data): Producto
    {
        return DB::transaction(function () use ($data) {
            $producto = $this->buscarExistente($data['tiendanube_product_id'], $data['tiendanube_handle']);
            if ($producto) {
                $producto = Producto::withTrashed()
                    ->whereKey($producto->id)
                    ->lockForUpdate()
                    ->first();
            }
            $esNuevo = !$producto;

            [$atributosOpciones, $variantesNormalizadas] = $this->construirAtributosYVariantes($data['variantes']);

            // Preservar configuración de fábrica en atributos existentes con la misma clave
            // (permite_personalizado, placeholder y prefijo_etiqueta) y atributos internos no-opciones
            $atributosInternos = [];
            if ($producto && is_array($producto->atributos)) {
                $existentesPorClave = [];
                foreach ($producto->atributos as $attr) {
                    $clave = $attr['clave'] ?? null;
                    if (is_string($clave) && $clave !== '') {
                        $existentesPorClave[$clave] = $attr;
                    }
                }

                foreach ($atributosOpciones as &$attrOpcion) {
                    $existente = $existentesPorClave[$attrOpcion['clave']] ?? null;
                    if (!$existente) {
                        continue;
                    }

                    if (is_string($existente['prefijo_etiqueta'] ?? null)) {
                        $prefijo = mb_substr(trim($existente['prefijo_etiqueta']), 0, 50);
                        if ($prefijo !== '') {
                            $attrOpcion['prefijo_etiqueta'] = $prefijo;
                        }
                    }

                    $permitePersonalizado = ($existente['permite_personalizado'] ?? false) === true
                        || ($existente['tipo'] ?? null) === 'texto';

                    if ($permitePersonalizado) {
                        $attrOpcion['permite_personalizado'] = true;

                        if (is_string($existente['placeholder'] ?? null)) {
                            $placeholder = mb_substr(trim($existente['placeholder']), 0, AtributosProducto::MAX_PLACEHOLDER);
                            if ($placeholder !== '') {
                                $attrOpcion['placeholder'] = $placeholder;
                            }
                        }
                    }
                }
                unset($attrOpcion);

                $clavesTn = array_column($atributosOpciones, 'clave');
                foreach ($producto->atributos as $attr) {
                    $tipo = $attr['tipo'] ?? null;
                    $clave = $attr['clave'] ?? null;
                    if ($tipo !== 'opciones' && $clave && !in_array($clave, $clavesTn, true)) {
                        $atributosInternos[] = $attr;
                    }
                }
            }

            $atributosFinales = array_merge($atributosOpciones, $atributosInternos);
            $precioBase = $this->calcularPrecioBase($variantesNormalizadas);

            // Evitar colisión de SKU con otro producto activo (ej. al restaurar un producto tras soft-delete)
            $skuProducto = $producto?->sku;
            if ($skuProducto !== null && $skuProducto !== '') {
                $skuEnUso = Producto::where('sku', $skuProducto)
                    ->when($producto, fn ($q) => $q->where('id', '!=', $producto->id))
                    ->exists();
                if ($skuEnUso) {
                    $skuProducto = null;
                }
            }

            // Si el producto tiene 1 sola variante con SKU y el producto no tiene SKU propio, copiarlo
            if (count($variantesNormalizadas) === 1 && !empty($variantesNormalizadas[0]['sku'])) {
                $skuCandidato = $variantesNormalizadas[0]['sku'];
                $enUso = Producto::where('sku', $skuCandidato)
                    ->when($producto, fn ($q) => $q->where('id', '!=', $producto->id))
                    ->exists();
                if (!$enUso) {
                    $skuProducto = $skuCandidato;
                }
            }

            $campos = [
                'nombre' => mb_substr($data['nombre'], 0, 255),
                'descripcion' => $data['descripcion'],
                'precio' => $precioBase,
                'atributos' => $atributosFinales,
                'sku' => $skuProducto,
            ];

            if ($data['tiendanube_product_id'] !== null) {
                $campos['tiendanube_product_id'] = $data['tiendanube_product_id'];
            }
            if ($data['tiendanube_handle'] !== null) {
                $campos['tiendanube_handle'] = $data['tiendanube_handle'];
            }

            if ($esNuevo) {
                $producto = Producto::create($campos);
                $producto->asignarEtapasPorDefecto();
            } else {
                // Actualizar campos y limpiar deleted_at en la misma sentencia para evitar colisiones con índices únicos parciales
                $producto->fill($campos);
                if ($producto->trashed()) {
                    $producto->{$producto->getDeletedAtColumn()} = null;
                }
                $producto->save();
            }

            // Reemplazar variantes del producto de forma limpia
            ProductoVariante::where('producto_id', $producto->id)->delete();

            foreach ($variantesNormalizadas as $var) {
                ProductoVariante::create([
                    'producto_id' => $producto->id,
                    'tiendanube_variant_id' => $var['tiendanube_variant_id'],
                    'sku' => $var['sku'],
                    'valores' => (object) $var['valores'],
                    'precio' => $var['precio'],
                    'precio_promocional' => $var['precio_promocional'],
                    'stock' => $var['stock'],
                    'activo' => true,
                ]);
            }

            return $producto->fresh(['variantes']);
        });
    }

    private function buscarExistente(?string $tnId, ?string $handle): ?Producto
    {
        if ($tnId !== null && $tnId !== '') {
            $porId = Producto::where('tiendanube_product_id', $tnId)->first()
                ?? Producto::onlyTrashed()
                    ->where('tiendanube_product_id', $tnId)
                    ->orderByDesc('deleted_at')
                    ->orderByDesc('id')
                    ->first();
            if ($porId) {
                return $porId;
            }
        }

        if ($handle !== null && $handle !== '') {
            $soloSinTnId = $tnId !== null && $tnId !== '';

            $activo = Producto::where('tiendanube_handle', $handle)
                ->when($soloSinTnId, fn ($q) => $q->whereNull('tiendanube_product_id'))
                ->first();
            if ($activo) {
                return $activo;
            }

            return Producto::onlyTrashed()
                ->where('tiendanube_handle', $handle)
                ->when($soloSinTnId, fn ($q) => $q->whereNull('tiendanube_product_id'))
                ->orderByDesc('deleted_at')
                ->orderByDesc('id')
                ->first();
        }

        return null;
    }

    /**
     * Construye:
     * 1) Lista de atributos tipo 'opciones' compatible con App\Rules\AtributosProducto.
     * 2) Lista de variantes deduplicadas con `valores` usando exactamente las claves y textos canónicos.
     *
     * @param array<int, array<string, mixed>> $variantesRaw
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function construirAtributosYVariantes(array $variantesRaw): array
    {
        // 1. Descubrir propiedades en orden de aparición y asignar claves únicas válidas
        $etiquetaAClave = [];
        $clavesUsadas = [];
        $etiquetaPorClave = [];
        // opcionesPorClave[clave][valor_normalizado] = valor_canonico
        $opcionesPorClave = [];

        foreach ($variantesRaw as $v) {
            foreach ($v['propiedades'] ?? [] as $etiquetaRaw => $valorRaw) {
                $etiqueta = mb_substr(trim((string) $etiquetaRaw), 0, 100);
                $valor = mb_substr(trim((string) $valorRaw), 0, 100);
                if ($etiqueta === '' || $valor === '') {
                    continue;
                }

                $etiquetaNorm = mb_strtolower($etiqueta);
                if (!isset($etiquetaAClave[$etiquetaNorm])) {
                    $clave = $this->generarClaveUnica($etiqueta, $clavesUsadas);
                    $clavesUsadas[] = $clave;
                    $etiquetaAClave[$etiquetaNorm] = $clave;
                    $etiquetaPorClave[$clave] = $etiqueta;
                    $opcionesPorClave[$clave] = [];
                }

                $clave = $etiquetaAClave[$etiquetaNorm];
                $valorNorm = mb_strtolower($valor);
                if (!isset($opcionesPorClave[$clave][$valorNorm])) {
                    $opcionesPorClave[$clave][$valorNorm] = $valor;
                }
            }
        }

        // 2. Normalizar variantes con claves y valores canónicos, deduplicando por combinación
        $variantesPorFirma = [];
        $primeraConPrecio = null;

        foreach ($variantesRaw as $v) {
            $valores = [];
            foreach ($v['propiedades'] ?? [] as $etiquetaRaw => $valorRaw) {
                $etiqueta = mb_substr(trim((string) $etiquetaRaw), 0, 100);
                $valor = mb_substr(trim((string) $valorRaw), 0, 100);
                if ($etiqueta === '' || $valor === '') {
                    continue;
                }
                $clave = $etiquetaAClave[mb_strtolower($etiqueta)] ?? null;
                if (!$clave) {
                    continue;
                }
                $valorCanonico = $opcionesPorClave[$clave][mb_strtolower($valor)] ?? $valor;
                $valores[$clave] = $valorCanonico;
            }

            ksort($valores);
            $firma = json_encode($valores, JSON_UNESCAPED_UNICODE);

            $variante = [
                'tiendanube_variant_id' => $v['tiendanube_variant_id'] ?? null,
                'sku' => $v['sku'] ?? null,
                'valores' => $valores,
                'precio' => $v['precio'] ?? null,
                'precio_promocional' => $v['precio_promocional'] ?? null,
                'stock' => $v['stock'] ?? null,
            ];

            // Si llega una combinación repetida, preferir la que tiene precio > 0 o tiendanube_variant_id
            if (!isset($variantesPorFirma[$firma]) || (($variante['precio'] ?? 0) > 0 && ($variantesPorFirma[$firma]['precio'] ?? 0) <= 0)) {
                $variantesPorFirma[$firma] = $variante;
            }

            if ($primeraConPrecio === null && ($variante['precio'] ?? 0) > 0) {
                $primeraConPrecio = $valores;
            }
        }

        // 3. Armar atributos tipo 'opciones' marcando por defecto la primera combinación con precio > 0
        $atributos = [];
        foreach ($etiquetaPorClave as $clave => $etiqueta) {
            $valoresUnicos = array_values($opcionesPorClave[$clave]);
            if (empty($valoresUnicos)) {
                continue;
            }

            $valorDefault = $primeraConPrecio[$clave] ?? $valoresUnicos[0];
            $opciones = [];
            foreach ($valoresUnicos as $val) {
                $opcion = [
                    'valor' => $val,
                    'recargo' => 0,
                ];
                if ($val === $valorDefault) {
                    $opcion['por_defecto'] = true;
                }
                $opciones[] = $opcion;
            }

            $atributos[] = [
                'clave' => $clave,
                'etiqueta' => $etiqueta,
                'tipo' => 'opciones',
                'opciones' => $opciones,
            ];
        }

        return [$atributos, array_values($variantesPorFirma)];
    }

    private function generarClaveUnica(string $etiqueta, array $usadas): string
    {
        $base = Str::slug($etiqueta, '_');
        $base = preg_replace('/[^a-z0-9_]/', '', $base) ?: 'atributo';
        $base = substr($base, 0, 45);

        $candidata = $base;
        $n = 2;
        while (in_array($candidata, $usadas, true)) {
            $candidata = substr($base, 0, 45) . '_' . $n;
            $n++;
        }

        return $candidata;
    }

    /**
     * Precio base del producto: mínimo precio > 0 de sus variantes (o 0 si todas son 0/null).
     *
     * @param array<int, array<string, mixed>> $variantes
     */
    private function calcularPrecioBase(array $variantes): ?float
    {
        $preciosPositivos = [];
        foreach ($variantes as $v) {
            $p = $v['precio_promocional'] ?? null;
            if ($p === null || $p <= 0) {
                $p = $v['precio'] ?? null;
            }
            if ($p !== null && $p > 0) {
                $preciosPositivos[] = (float) $p;
            }
        }

        if (empty($preciosPositivos)) {
            return 0.0;
        }

        return min($preciosPositivos);
    }

    /**
     * Extrae texto de un campo de Tiendanube que puede venir como string o como mapa {"es": "..."}.
     */
    private function textoLocalizado(mixed $valor): string
    {
        if (is_string($valor)) {
            return trim($valor);
        }
        if (is_array($valor)) {
            foreach (['es', 'es_AR', 'pt', 'en'] as $lang) {
                if (!empty($valor[$lang]) && is_string($valor[$lang])) {
                    return trim($valor[$lang]);
                }
            }
            foreach ($valor as $v) {
                if (is_string($v) && trim($v) !== '') {
                    return trim($v);
                }
            }
        }

        return '';
    }

    private function limpiarHtml(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $texto = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = preg_replace('/\s+/', ' ', $texto) ?? '';

        return trim($texto);
    }

    /**
     * Parsea precios como "95,000.00", "1,400,000.00", "95000.00" o 95000.
     */
    private function parsearNumero(mixed $valor): ?float
    {
        if ($valor === null) {
            return null;
        }
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }

        $str = trim((string) $valor);
        if ($str === '') {
            return null;
        }

        // Quitar separador de miles (coma antes de 3 dígitos) y espacios/moneda
        $str = str_replace(['$', ' '], '', $str);
        if (str_contains($str, ',') && str_contains($str, '.')) {
            // Formato US/Tiendanube CSV: "1,400,000.00" vs AR: "1.400.000,00"
            if (strrpos($str, '.') > strrpos($str, ',')) {
                $str = str_replace(',', '', $str);
            } else {
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            }
        } elseif (str_contains($str, ',')) {
            // Solo comas: si termina en ",dd" es decimal; si no, separador de miles
            if (preg_match('/,\d{1,2}$/', $str)) {
                $str = str_replace(',', '.', $str);
            } else {
                $str = str_replace(',', '', $str);
            }
        }

        return is_numeric($str) ? (float) $str : null;
    }
}
