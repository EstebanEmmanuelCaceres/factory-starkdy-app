<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\MercadoLibreCuenta;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Convierte órdenes de Mercado Libre en Pedidos de la fábrica.
 *
 * Es idempotente: identifica cada pedido por pedidos.mercadolibre_order_id (o 'pack:{pack_id}'
 * cuando un carrito multi-ítem se consolida en un único pedido).
 */
class MercadoLibreOrderImporter
{
    public const ORIGEN = Pedido::ORIGEN_MERCADOLIBRE;
    private const DEFAULT_VENDEDOR_ID = 14;

    public function __construct(
        private readonly MercadoLibreClient $client,
        private readonly PedidoLineasService $lineasService,
        private readonly MercadoLibreTokenService $tokenService,
    ) {
    }

    /**
     * Descarga la orden desde la API de Mercado Libre y la sincroniza en el ERP.
     *
     * @return 'creada'|'existente'|'cancelada'|'ignorada'
     */
    public function importarPorId(string|int $orderId, ?string $mlUserId = null): string
    {
        $cuenta = $this->tokenService->obtenerCuentaActiva($mlUserId);
        $orden = $this->client->obtenerOrden($orderId, $cuenta);

        return $this->sincronizar($orden, $cuenta);
    }

    /**
     * Procesa una orden obtenida de Mercado Libre. Solo se importan las órdenes en estado 'paid';
     * las 'cancelled' cancelan el pedido si existía y el resto se ignora hasta que se paguen.
     *
     * @param array<string, mixed> $orden
     * @return 'creada'|'existente'|'cancelada'|'ignorada'
     */
    public function sincronizar(array $orden, ?MercadoLibreCuenta $cuenta = null): string
    {
        $status = $orden['status'] ?? null;

        if ($status === 'cancelled') {
            $pedido = $this->buscarPedidoPorOrden($orden);
            if (!$pedido || $pedido->estado === 'cancelado') {
                return 'ignorada';
            }

            $identificador = !empty($orden['pack_id']) ? (string) $orden['pack_id'] : (string) $orden['id'];
            $this->cancelar($identificador);

            return 'cancelada';
        }

        if ($status !== 'paid') {
            return 'ignorada';
        }

        [, $creada] = $this->importarConResultado($orden, $cuenta);

        return $creada ? 'creada' : 'existente';
    }

    /**
     * Crea (o completa) el pedido correspondiente a una orden (o pack consolidado) de Mercado Libre.
     *
     * @param array<string, mixed> $orden
     */
    public function importar(array $orden, ?MercadoLibreCuenta $cuenta = null): Pedido
    {
        return $this->importarConResultado($orden, $cuenta)[0];
    }

    /**
     * Orden o pack cancelado en Mercado Libre → pedido cancelado (si ya existe).
     */
    public function cancelar(string|int $orderIdOrPackId): ?Pedido
    {
        $id = (string) $orderIdOrPackId;
        $pedido = Pedido::where('mercadolibre_order_id', $id)
            ->orWhere('mercadolibre_order_id', 'pack:' . $id)
            ->orWhere('mercadolibre_pack_id', $id)
            ->first();

        if ($pedido && $pedido->estado !== 'cancelado') {
            $pedido->estado = 'cancelado';
            $pedido->save();
        }

        return $pedido;
    }

    /**
     * @param array<string, mixed> $orden
     * @return array{0: Pedido, 1: bool} [pedido, fueCreado]
     */
    private function importarConResultado(array $orden, ?MercadoLibreCuenta $cuenta = null): array
    {
        $packId = !empty($orden['pack_id']) ? (string) $orden['pack_id'] : null;

        if ($packId !== null) {
            return Cache::lock("ml_pack_import:{$packId}", 20)->block(10, function () use ($orden, $packId, $cuenta): array {
                return $this->ejecutarImportacion($orden, $packId, $cuenta);
            });
        }

        return $this->ejecutarImportacion($orden, null, $cuenta);
    }

    /**
     * @param array<string, mixed> $orden
     * @return array{0: Pedido, 1: bool}
     */
    private function ejecutarImportacion(array $orden, ?string $packId, ?MercadoLibreCuenta $cuenta): array
    {
        $ordenes = [$orden];
        $esPackConsolidado = false;

        if ($packId !== null) {
            $ordenesPack = $this->resolverOrdenesDelPack($packId, $orden, $cuenta);
            if (count($ordenesPack) > 1) {
                $ordenes = $ordenesPack;
                $esPackConsolidado = true;
            }
        }

        $mlOrderId = $esPackConsolidado ? 'pack:' . $packId : (string) $orden['id'];
        $codigo = $esPackConsolidado ? 'ML-P' . $packId : 'ML-' . $orden['id'];

        // Verificar existencia antes de realizar llamadas extra de enriquecimiento
        $existente = Pedido::withTrashed()->where('mercadolibre_order_id', $mlOrderId)->first();
        if ($existente) {
            if ($existente->trashed()) {
                return [$existente, false];
            }

            return DB::transaction(function () use ($existente, $ordenes, $mlOrderId): array {
                $this->asegurarPago($existente, $ordenes, $mlOrderId);

                return [$existente->fresh(), false];
            });
        }

        // Enriquecimiento fuera de la transacción de DB; ante cualquier error se degrada graciosamente
        $envio = $this->obtenerEnvioSeguro($ordenes, $cuenta);
        $facturacion = $this->obtenerFacturacionSegura($orden, $cuenta);

        return DB::transaction(function () use ($orden, $ordenes, $mlOrderId, $packId, $codigo, $envio, $facturacion): array {
            $pedido = Pedido::withTrashed()->where('mercadolibre_order_id', $mlOrderId)->first();
            $creada = false;

            if (!$pedido) {
                $pedido = $this->crearPedido($orden, $ordenes, $mlOrderId, $packId, $codigo, $envio, $facturacion);
                $creada = true;
            } elseif ($pedido->trashed()) {
                return [$pedido, false];
            }

            $this->asegurarPago($pedido, $ordenes, $mlOrderId);

            return [$pedido->fresh(), $creada];
        });
    }

    /**
     * Intenta consultar /packs/{pack_id} y las órdenes hermanas. Si falla o solo hay 1 orden,
     * devuelve únicamente la orden original para hacer fallback a orden individual.
     *
     * @param array<string, mixed> $ordenActual
     * @return array<int, array<string, mixed>>
     */
    private function resolverOrdenesDelPack(string $packId, array $ordenActual, ?MercadoLibreCuenta $cuenta): array
    {
        try {
            $pack = $this->client->obtenerPack($packId, $cuenta);
        } catch (\Throwable $e) {
            Log::warning('Mercado Libre: no se pudo consultar pack, se importa como orden individual', [
                'pack_id' => $packId,
                'order_id' => $ordenActual['id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return [$ordenActual];
        }

        $ids = collect($pack['orders'] ?? [])
            ->map(fn ($o) => is_array($o) ? (string) ($o['id'] ?? '') : (string) $o)
            ->filter(fn ($id) => $id !== '')
            ->unique()
            ->values();

        if ($ids->count() <= 1) {
            return [$ordenActual];
        }

        $actualId = (string) ($ordenActual['id'] ?? '');
        $ordenes = [];

        foreach ($ids as $id) {
            if ($id === $actualId) {
                $ordenes[] = $ordenActual;
                continue;
            }

            try {
                $hermana = $this->client->obtenerOrden($id, $cuenta);
                if (($hermana['status'] ?? null) !== 'cancelled') {
                    $ordenes[] = $hermana;
                }
            } catch (\Throwable $e) {
                Log::warning('Mercado Libre: no se pudo obtener orden hermana del pack, se continúa con fallback', [
                    'pack_id' => $packId,
                    'sibling_order_id' => $id,
                    'error' => $e->getMessage(),
                ]);

                return [$ordenActual];
            }
        }

        return count($ordenes) > 1 ? $ordenes : [$ordenActual];
    }

    /**
     * @param array<int, array<string, mixed>> $ordenes
     * @return array<string, mixed>
     */
    private function obtenerEnvioSeguro(array $ordenes, ?MercadoLibreCuenta $cuenta): array
    {
        $shippingId = null;
        foreach ($ordenes as $ord) {
            if (!empty($ord['shipping']['id'])) {
                $shippingId = $ord['shipping']['id'];
                break;
            }
        }

        if ($shippingId === null) {
            return [];
        }

        try {
            return $this->client->obtenerEnvio($shippingId, $cuenta);
        } catch (\Throwable $e) {
            Log::warning('Mercado Libre: no se pudieron obtener datos de envío', [
                'shipping_id' => $shippingId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @param array<string, mixed> $orden
     * @return array<string, mixed>
     */
    private function obtenerFacturacionSegura(array $orden, ?MercadoLibreCuenta $cuenta): array
    {
        if (empty($orden['id'])) {
            return [];
        }

        try {
            return $this->client->obtenerDatosFacturacion($orden['id'], $cuenta);
        } catch (\Throwable $e) {
            Log::warning('Mercado Libre: no se pudieron obtener datos de facturación', [
                'order_id' => $orden['id'],
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @param array<string, mixed> $ordenPrincipal
     * @param array<int, array<string, mixed>> $ordenes
     * @param array<string, mixed> $envio
     * @param array<string, mixed> $facturacion
     */
    private function crearPedido(
        array $ordenPrincipal,
        array $ordenes,
        string $mlOrderId,
        ?string $packId,
        string $codigo,
        array $envio,
        array $facturacion,
    ): Pedido {
        $cliente = $this->clienteDe($ordenPrincipal, $envio, $facturacion);
        $todosLosItems = $this->recolectarItems($ordenes);
        [$lineas, $sinMapear] = $this->lineasDe($todosLosItems);
        $total = $this->calcularTotalProductos($ordenes);

        $pedido = new Pedido([
            'cliente_id' => $cliente->id,
            'user_id' => $this->usuarioResponsableId(),
            'codigo' => $codigo,
            'prioridad' => 'alta',
            'fecha_entrega' => now()->addDays(15)->toDateString(),
            'precio' => $total,
            'comentario' => $this->comentarioDe($ordenPrincipal, $ordenes, $todosLosItems, $envio, $facturacion, $sinMapear),
            'tipo_pago' => 'unico',
            'estado' => 'pendiente',
            'origen' => self::ORIGEN,
            'canal_marketing' => 'mercadolibre',
            'atribucion_tipo' => 'manual',
            'mercadolibre_order_id' => $mlOrderId,
            'mercadolibre_pack_id' => $packId,
        ]);
        $pedido->save();

        $this->lineasService->sincronizar($pedido, $lineas);

        if (!empty($lineas)) {
            $pedido->generarTareas();
        }

        if (!empty($sinMapear)) {
            Log::warning('Mercado Libre: productos sin SKU coincidente en el sistema', [
                'mercadolibre_order_id' => $mlOrderId,
                'pack_id' => $packId,
                'productos' => $sinMapear,
            ]);
        }

        return $pedido;
    }

    /**
     * @param array<int, array<string, mixed>> $ordenes
     */
    private function asegurarPago(Pedido $pedido, array $ordenes, string $mlOrderId): void
    {
        $referencia = 'mercadolibre:' . $mlOrderId;
        if (!$pedido->pagos()->where('referencia_externa', $referencia)->exists()) {
            $ordenPrincipal = $ordenes[0] ?? [];
            $fechaRaw = $ordenPrincipal['date_closed'] ?? $ordenPrincipal['date_created'] ?? null;
            $fecha = !empty($fechaRaw) ? Carbon::parse($fechaRaw) : now();
            $usuarioId = $pedido->user_id;

            $pedido->pagos()->create([
                'monto' => (float) $pedido->precio,
                'moneda' => $ordenPrincipal['currency_id'] ?? 'ARS',
                'medio' => 'mercadopago',
                'medio_pago' => 'mercadopago',
                'tipo_cobro' => 'unico',
                'estado' => Pago::ESTADO_PAGADO,
                'referencia_externa' => $referencia,
                'observaciones' => 'Cobro registrado automáticamente desde Mercado Libre',
                'fecha_pago' => $fecha,
                'pagado_at' => $fecha,
                'registrado_por' => $usuarioId,
                'vendedor_id' => $usuarioId,
            ]);
        }

        if ($pedido->tipo_pago !== 'unico') {
            $pedido->tipo_pago = 'unico';
            $pedido->save();
        }
    }

    /**
     * @param array<string, mixed> $orden
     * @param array<string, mixed> $envio
     * @param array<string, mixed> $facturacion
     */
    private function clienteDe(array $orden, array $envio, array $facturacion): Cliente
    {
        $buyer = $orden['buyer'] ?? [];
        $billing = $facturacion['buyer']['billing_info'] ?? $facturacion['billing_info'] ?? [];
        $direccionEnvio = $envio['destination']['shipping_address'] ?? $envio['receiver_address'] ?? [];

        $dni = $billing['identification']['number']
            ?? $billing['doc_number']
            ?? $buyer['billing_info']['doc_number']
            ?? null;
        $dni = $dni !== null ? trim((string) $dni) : null;
        if ($dni === '') {
            $dni = null;
        }

        $email = isset($buyer['email']) ? trim((string) $buyer['email']) : null;
        if ($email === '') {
            $email = null;
        }

        $telefono = $this->extraerTelefono($buyer, $envio);

        $nombreBilling = trim(($billing['name'] ?? '') . ' ' . ($billing['last_name'] ?? ''));
        $nombreReceiver = trim((string) ($envio['destination']['receiver_name'] ?? $envio['receiver_address']['receiver_name'] ?? ''));
        $nombreBuyer = trim(($buyer['first_name'] ?? '') . ' ' . ($buyer['last_name'] ?? ''));
        $nickname = trim((string) ($buyer['nickname'] ?? ''));

        $nombre = $nombreBilling ?: ($nombreReceiver ?: ($nombreBuyer ?: ($nickname ?: 'Cliente Mercado Libre')));

        // Prioridad de búsqueda: DNI/CUIT → email lowercase → telefono_e164
        $existente = null;
        if ($dni !== null) {
            $existente = Cliente::where('dni', $dni)->first();
        }
        if (!$existente && $email !== null) {
            $existente = Cliente::whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($email)])->first();
        }
        if (!$existente && $telefono !== null) {
            $telefonoE164 = TelefonoNormalizer::normalizar($telefono);
            if ($telefonoE164 !== null) {
                $existente = Cliente::where('telefono_e164', $telefonoE164)
                    ->orderByDesc('id')
                    ->first();
            }
        }

        if ($existente) {
            return $existente;
        }

        $calle = trim(($direccionEnvio['street_name'] ?? '') . ' ' . ($direccionEnvio['street_number'] ?? ''));
        $localidad = $direccionEnvio['city']['name'] ?? $direccionEnvio['neighborhood']['name'] ?? null;
        $provincia = $direccionEnvio['state']['name'] ?? null;
        $cp = isset($direccionEnvio['zip_code']) && trim((string) $direccionEnvio['zip_code']) !== ''
            ? trim((string) $direccionEnvio['zip_code'])
            : null;

        return Cliente::create([
            'nombre_cliente' => $nombre,
            'nombre_empresa' => $nombre,
            'telefono' => $telefono ?? 'Sin teléfono',
            'email' => $email,
            'dni' => $dni,
            'direccion' => $calle !== '' ? $calle : null,
            'localidad' => $localidad ? trim((string) $localidad) : null,
            'provincia' => $provincia ? trim((string) $provincia) : null,
            'cp' => $cp,
        ]);
    }

    /**
     * @param array<string, mixed> $buyer
     * @param array<string, mixed> $envio
     */
    private function extraerTelefono(array $buyer, array $envio): ?string
    {
        $candidatos = [
            $envio['destination']['receiver_phone'] ?? null,
            $envio['receiver_address']['receiver_phone'] ?? null,
        ];

        $buyerPhone = $buyer['phone'] ?? null;
        if (is_array($buyerPhone)) {
            $compuesto = trim(($buyerPhone['area_code'] ?? '') . ' ' . ($buyerPhone['number'] ?? ''));
            if ($compuesto !== '') {
                $candidatos[] = $compuesto;
            }
        } elseif (is_string($buyerPhone)) {
            $candidatos[] = $buyerPhone;
        }

        foreach ($candidatos as $c) {
            if (is_string($c) && trim($c) !== '') {
                return trim($c);
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $ordenes
     * @return array<int, array<string, mixed>>
     */
    private function recolectarItems(array $ordenes): array
    {
        $items = [];
        foreach ($ordenes as $ord) {
            foreach ($ord['order_items'] ?? [] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * @param array<int, array<string, mixed>> $orderItems
     * @return array{0: array<int, array{producto_id: int, cantidad: int, atributos: array}>, 1: string[]}
     */
    private function lineasDe(array $orderItems): array
    {
        $lineas = [];
        $sinMapear = [];

        foreach ($orderItems as $ordenItem) {
            $itemData = $ordenItem['item'] ?? [];
            $cantidad = max(1, (int) ($ordenItem['quantity'] ?? 1));
            $sellerSku = trim((string) ($itemData['seller_sku'] ?? ''));
            $customField = trim((string) ($itemData['seller_custom_field'] ?? ''));
            $titulo = trim((string) ($itemData['title'] ?? ''));

            [$producto, $atributos] = $this->resolverProductoYAtributos($itemData, $sellerSku, $customField, $titulo);

            if (!$producto) {
                $skuLabel = $sellerSku !== '' ? $sellerSku : $customField;
                $sinMapear[] = ($titulo !== '' ? $titulo : 'Producto')
                    . ' x' . $cantidad
                    . ($skuLabel !== '' ? " (SKU {$skuLabel})" : ' (sin SKU)');
                continue;
            }

            ksort($atributos);
            $clave = $producto->id . '|' . json_encode($atributos, JSON_UNESCAPED_UNICODE);

            if (isset($lineas[$clave])) {
                $lineas[$clave]['cantidad'] += $cantidad;
            } else {
                $lineas[$clave] = [
                    'producto_id' => $producto->id,
                    'cantidad' => $cantidad,
                    'atributos' => $atributos,
                ];
            }
        }

        return [array_values($lineas), $sinMapear];
    }

    /**
     * Prioridad: seller_sku → seller_custom_field → título exacto único.
     *
     * @param array<string, mixed> $itemData
     * @return array{0: ?Producto, 1: array<string, string>}
     */
    private function resolverProductoYAtributos(array $itemData, string $sellerSku, string $customField, string $titulo): array
    {
        $skus = array_values(array_unique(array_filter([$sellerSku, $customField], fn ($s) => $s !== '')));

        foreach ($skus as $sku) {
            $variante = ProductoVariante::where('sku', $sku)->with('producto')->first();
            if ($variante && $variante->producto) {
                return [$variante->producto, (array) $variante->valores];
            }

            $producto = Producto::where('sku', $sku)->first();
            if ($producto) {
                return [$producto, $this->mapearVariationAttributes($producto, $itemData['variation_attributes'] ?? [])];
            }
        }

        if ($titulo !== '') {
            $porNombre = Producto::whereRaw('LOWER(nombre) = ?', [mb_strtolower($titulo)])->limit(2)->get();
            if ($porNombre->count() === 1) {
                $producto = $porNombre->first();

                return [$producto, $this->mapearVariationAttributes($producto, $itemData['variation_attributes'] ?? [])];
            }
        }

        return [null, []];
    }

    /**
     * Empareja variation_attributes de Mercado Libre ([{name, value_name}]) con atributos del producto.
     *
     * @return array<string, string>
     */
    private function mapearVariationAttributes(Producto $producto, mixed $variationAttributes): array
    {
        if (!is_array($variationAttributes) || empty($variationAttributes)) {
            return [];
        }

        $defsOpciones = collect($producto->atributos ?? [])
            ->filter(fn ($a) => ($a['tipo'] ?? null) === 'opciones')
            ->values();

        if ($defsOpciones->isEmpty()) {
            return [];
        }

        $resultado = [];
        foreach ($variationAttributes as $attr) {
            if (!is_array($attr)) {
                continue;
            }
            $attrName = mb_strtolower(trim((string) ($attr['name'] ?? '')));
            $rawVal = trim((string) ($attr['value_name'] ?? ''));
            if ($rawVal === '') {
                continue;
            }
            $normVal = mb_strtolower($rawVal);

            // Buscar definición de atributo por nombre/clave o por coincidencia de opción
            $def = $defsOpciones->first(function ($d) use ($attrName) {
                return $attrName !== '' && (
                    mb_strtolower(trim((string) ($d['nombre'] ?? ''))) === $attrName
                    || mb_strtolower(trim((string) ($d['clave'] ?? ''))) === $attrName
                );
            });

            if (!$def) {
                $def = $defsOpciones->first(function ($d) use ($normVal) {
                    return collect($d['opciones'] ?? [])->contains(
                        fn ($o) => mb_strtolower(trim((string) ($o['valor'] ?? ''))) === $normVal
                    );
                });
            }

            if (!$def) {
                continue;
            }

            $opcion = collect($def['opciones'] ?? [])->first(
                fn ($o) => mb_strtolower(trim((string) ($o['valor'] ?? ''))) === $normVal
            );

            if ($opcion) {
                $resultado[$def['clave']] = $opcion['valor'];
            } elseif (($def['permite_personalizado'] ?? false) === true) {
                $resultado[$def['clave']] = mb_substr($rawVal, 0, 1000);
            }
        }

        return $resultado;
    }

    /**
     * Suma el total de productos (total_amount) de las órdenes del pedido.
     *
     * @param array<int, array<string, mixed>> $ordenes
     */
    private function calcularTotalProductos(array $ordenes): float
    {
        $total = 0.0;
        foreach ($ordenes as $ord) {
            if (isset($ord['total_amount'])) {
                $total += (float) $ord['total_amount'];
            } else {
                foreach ($ord['order_items'] ?? [] as $item) {
                    $total += (float) ($item['unit_price'] ?? 0) * max(1, (int) ($item['quantity'] ?? 1));
                }
            }
        }

        return round($total, 2);
    }

    /**
     * @param array<string, mixed> $ordenPrincipal
     * @param array<int, array<string, mixed>> $ordenes
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $envio
     * @param array<string, mixed> $facturacion
     * @param string[] $sinMapear
     */
    private function comentarioDe(
        array $ordenPrincipal,
        array $ordenes,
        array $items,
        array $envio,
        array $facturacion,
        array $sinMapear,
    ): string {
        $packId = !empty($ordenPrincipal['pack_id']) ? (string) $ordenPrincipal['pack_id'] : null;
        $orderIds = collect($ordenes)->pluck('id')->filter()->map(fn ($id) => (string) $id)->implode(', ');

        if ($packId !== null && count($ordenes) > 1) {
            $encabezado = "Venta Mercado Libre Pack #{$packId} (Órdenes: {$orderIds})";
        } else {
            $encabezado = 'Venta Mercado Libre #' . ($ordenPrincipal['id'] ?? '');
            if ($packId !== null) {
                $encabezado .= " (Pack #{$packId})";
            }
        }

        $buyerNickname = $ordenPrincipal['buyer']['nickname'] ?? null;
        if (!empty($buyerNickname)) {
            $encabezado .= " - Comprador: {$buyerNickname}";
        }

        $partes = [$encabezado];

        $detalle = collect($items)
            ->map(function ($ordenItem) {
                $item = $ordenItem['item'] ?? [];
                $variaciones = collect($item['variation_attributes'] ?? [])
                    ->map(fn ($a) => trim(($a['name'] ?? '') . ': ' . ($a['value_name'] ?? ''), ': '))
                    ->filter()
                    ->implode(', ');
                $varianteTexto = $variaciones !== '' ? " [{$variaciones}]" : '';
                $skuVal = $item['seller_sku'] ?? $item['seller_custom_field'] ?? '';
                $skuTexto = !empty($skuVal) ? " (SKU: {$skuVal})" : '';
                $precio = isset($ordenItem['unit_price'])
                    ? ' - $' . number_format((float) $ordenItem['unit_price'], 2, ',', '.')
                    : '';

                return '- ' . ($item['title'] ?? 'Producto') . $varianteTexto . $skuTexto . ' x' . ($ordenItem['quantity'] ?? 1) . $precio;
            })
            ->implode("\n");

        if ($detalle !== '') {
            $partes[] = "PRODUCTOS COMPRADOS EN MERCADO LIBRE:\n" . $detalle;
        }

        // Resumen de envío
        $dir = $envio['destination']['shipping_address'] ?? $envio['receiver_address'] ?? [];
        $dirTexto = trim(($dir['street_name'] ?? '') . ' ' . ($dir['street_number'] ?? ''));
        $locTexto = trim(($dir['city']['name'] ?? '') . ', ' . ($dir['state']['name'] ?? ''), ', ');
        $cpTexto = !empty($dir['zip_code']) ? ' (CP ' . $dir['zip_code'] . ')' : '';
        $logistica = $envio['logistic']['type'] ?? $envio['logistic_type'] ?? null;
        $shippingId = $envio['id'] ?? ($ordenPrincipal['shipping']['id'] ?? null);

        $envioLineas = [];
        if ($shippingId) {
            $envioLineas[] = 'Envío #' . $shippingId . ($logistica ? " ({$logistica})" : '');
        }
        if ($dirTexto || $locTexto) {
            $envioLineas[] = 'Dirección: ' . trim($dirTexto . ' - ' . $locTexto . $cpTexto, ' -');
        }
        if (!empty($dir['comment'])) {
            $envioLineas[] = 'Referencia envío: ' . $dir['comment'];
        }
        if (!empty($envioLineas)) {
            $partes[] = implode("\n", $envioLineas);
        }

        // Resumen de facturación si está disponible
        $billing = $facturacion['buyer']['billing_info'] ?? $facturacion['billing_info'] ?? [];
        $docType = $billing['identification']['type'] ?? $billing['doc_type'] ?? null;
        $docNum = $billing['identification']['number'] ?? $billing['doc_number'] ?? null;
        if ($docNum) {
            $partes[] = 'Facturación: ' . ($docType ? "{$docType} " : '') . $docNum;
        }

        if (!empty($sinMapear)) {
            $partes[] = 'PRODUCTOS SIN MAPEAR (pendientes de cargar a mano): ' . implode('; ', $sinMapear);
        }

        return implode("\n\n", $partes);
    }

    /**
     * @param array<string, mixed> $orden
     */
    private function buscarPedidoPorOrden(array $orden): ?Pedido
    {
        $orderId = (string) ($orden['id'] ?? '');
        $packId = !empty($orden['pack_id']) ? (string) $orden['pack_id'] : null;

        return Pedido::where(function ($q) use ($orderId, $packId) {
            if ($orderId !== '') {
                $q->where('mercadolibre_order_id', $orderId);
            }
            if ($packId !== null) {
                $q->orWhere('mercadolibre_order_id', 'pack:' . $packId)
                    ->orWhere('mercadolibre_pack_id', $packId);
            }
        })->first();
    }

    /**
     * Vendedor/usuario al que se asocia el pedido: MERCADOLIBRE_USER_ID, vendedor por defecto (ID 14), o el primer admin.
     */
    private function usuarioResponsableId(): ?int
    {
        $configurado = config('services.mercadolibre.user_id');
        if ($configurado && User::whereKey((int) $configurado)->exists()) {
            return (int) $configurado;
        }

        if (User::whereKey(self::DEFAULT_VENDEDOR_ID)->exists()) {
            return self::DEFAULT_VENDEDOR_ID;
        }

        return (User::whereHas('role', fn ($q) => $q->where('slug', 'admin'))->first() ?? User::first())?->id;
    }
}
