<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pedido;
use App\Models\PedidoProducto;
use App\Models\ResponsableEtapa;
use App\Models\Cliente;
use App\Models\ComentarioPedido;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use App\Services\PedidoWorkflowService;
use App\Services\PedidoLineasService;
use App\Services\PedidoProgresoService;
use App\Services\LocalStorageService;
use App\Services\NotificacionService;
use App\Services\ReposicionService;
use App\Services\TelefonoNormalizer;
use App\Http\Requests\CrearReposicionRequest;
use App\Http\Resources\ReposicionResource;
use App\Http\Resources\PedidoSinDatosResource;
use App\Repositories\PedidoRepository;
use App\Models\User;
use App\Http\Resources\ProgresoPedidoResource;
use Illuminate\Support\Collection;

class PedidoController extends Controller
{
    public const ESTADOS = [
        'pendiente',
        'listo_para_produccion',
        'en_progreso',
        'completado',
        'enviado',
        'enviado_faltante',
        'cancelado',
    ];

    // Lo que se manda de cada comentario: autor e imágenes, sin el resto de los modelos
    private const RELACIONES_COMENTARIO = ['user:id,name', 'imagenes:id,comentario_id,url'];

    protected PedidoWorkflowService $workflowService;
    protected PedidoProgresoService $progresoService;

    public function __construct(
        PedidoWorkflowService $workflowService,
        PedidoProgresoService $progresoService,
        private PedidoLineasService $lineasService,
        private LocalStorageService $storageService,
        private ReposicionService $reposicionService,
        private NotificacionService $notificacionService,
    ) {
        $this->workflowService = $workflowService;
        $this->progresoService = $progresoService;
    }

    /**
     * Agrega a cada pedido el atributo 'progreso' (porcentaje del pedido y de cada producto).
     */
    private function adjuntarProgreso(Collection $pedidos): void
    {
        $progresos = $this->progresoService->progresosDe($pedidos);

        $pedidos->each(fn(Pedido $pedido) => $pedido->setAttribute(
            'progreso',
            (new ProgresoPedidoResource($progresos->get($pedido->id)))->resolve()
        ));
    }

    /**
     * Agrega a cada pedido 'productos_count', 'etapas_activas' (etapas en_progreso o pendiente, sin bloqueadas)
     * y 'etapa_actual' (la primera activa: prioriza en_progreso sobre pendiente, luego orden ASC).
     *
     * Para pedidos con más de 1 producto vistos por un operario con categorías asignadas:
     * filtra 'etapas_activas' a las etapas de sus categorías (o asignadas a él), con fallback a todas
     * si ninguna activa coincide con su categoría. Para pedidos de 1 solo producto mantiene el comportamiento estándar.
     *
     * Sin N+1: una consulta de tareas + una consulta de categorías de etapas para todo el lote.
     */
    private function adjuntarEtapasActivas(Collection $pedidos): void
    {
        if ($pedidos->isEmpty()) {
            return;
        }

        /** @var User|null $currentUser */
        $currentUser = auth()->user();
        $esOperario = $currentUser !== null && $currentUser->isOperator();
        $esAdminOEncargado = $currentUser !== null && $currentUser->isAdminOrEncargado();
        $userCategoryIds = ($currentUser && !$esAdminOEncargado)
            ? $currentUser->categorias()->pluck('categorias.id')->map(fn($id) => (int) $id)->all()
            : [];

        $tareasActivas = ResponsableEtapa::query()
            ->join('etapas_productos', 'etapas_productos.id', '=', 'responsables_etapas.etapa_producto_id')
            ->join('etapas', 'etapas.id', '=', 'etapas_productos.etapa_id')
            ->join('productos', 'productos.id', '=', 'etapas_productos.producto_id')
            ->whereIn('responsables_etapas.pedido_id', $pedidos->pluck('id'))
            ->whereIn('responsables_etapas.estado', ['en_progreso', 'pendiente'])
            ->orderByRaw("CASE WHEN responsables_etapas.estado = 'en_progreso' THEN 0 ELSE 1 END")
            ->orderBy('etapas_productos.orden')
            ->orderBy('responsables_etapas.id')
            ->get([
                'responsables_etapas.id',
                'responsables_etapas.pedido_id',
                'responsables_etapas.etapa_producto_id',
                'responsables_etapas.user_id',
                'responsables_etapas.estado',
                'etapas_productos.etapa_id',
                'etapas_productos.orden',
                'etapas_productos.producto_id',
                'etapas.nombre as etapa_nombre',
                'productos.nombre as producto_nombre',
            ]);

        $etapaIds = $tareasActivas->pluck('etapa_id')->unique()->values()->all();
        $categoriasPorEtapa = empty($etapaIds)
            ? collect()
            : DB::table('categoria_etapa')
                ->join('categorias', 'categorias.id', '=', 'categoria_etapa.categoria_id')
                ->whereIn('categoria_etapa.etapa_id', $etapaIds)
                ->orderBy('categorias.nombre')
                ->get([
                    'categoria_etapa.etapa_id',
                    'categorias.id',
                    'categorias.nombre',
                ])
                ->groupBy('etapa_id');

        $tareasPorPedido = $tareasActivas->groupBy('pedido_id');

        $pedidos->each(function (Pedido $pedido) use ($tareasPorPedido, $categoriasPorEtapa, $currentUser, $esOperario, $esAdminOEncargado, $userCategoryIds) {
            $productosCount = $pedido->relationLoaded('productos')
                ? $pedido->productos->unique('id')->count()
                : $pedido->productos()->distinct('productos.id')->count('productos.id');

            $activas = $tareasPorPedido->get($pedido->id, collect())
                ->map(function ($t) use ($categoriasPorEtapa, $currentUser, $esOperario, $esAdminOEncargado, $userCategoryIds) {
                    $cats = $categoriasPorEtapa->get($t->etapa_id, collect());
                    $catIds = $cats->pluck('id')->map(fn($id) => (int) $id)->all();
                    $primaryCat = $cats->first();

                    $asignadaAMi = $currentUser !== null && (int) $t->user_id === (int) $currentUser->id;
                    $coincideCategoria = !empty($userCategoryIds) && !empty(array_intersect($userCategoryIds, $catIds));
                    $esMiCategoria = $asignadaAMi || $coincideCategoria;

                    if (!$currentUser) {
                        $puedeOperar = false;
                    } elseif ($esAdminOEncargado || $asignadaAMi) {
                        $puedeOperar = true;
                    } elseif (empty($userCategoryIds)) {
                        $puedeOperar = $esOperario;
                    } else {
                        $puedeOperar = $coincideCategoria;
                    }

                    return [
                        'id' => (int) $t->id,
                        'etapa_producto_id' => (int) $t->etapa_producto_id,
                        'etapa_id' => (int) $t->etapa_id,
                        'nombre' => (string) $t->etapa_nombre,
                        'estado' => (string) $t->estado,
                        'orden' => (int) $t->orden,
                        'producto_id' => (int) $t->producto_id,
                        'producto_nombre' => (string) $t->producto_nombre,
                        'categoria_id' => $primaryCat ? (int) $primaryCat->id : null,
                        'categoria_nombre' => $primaryCat ? (string) $primaryCat->nombre : null,
                        'categorias' => $cats->map(fn($c) => [
                            'id' => (int) $c->id,
                            'nombre' => (string) $c->nombre,
                        ])->values()->all(),
                        'es_mi_categoria' => $esMiCategoria,
                        'puede_operar' => $puedeOperar,
                    ];
                })
                ->values();

            // Multi-producto (> 1 producto) para operario con categorías: filtrar a sus etapas (con fallback si ninguna coincide)
            if ($productosCount > 1 && $esOperario && !empty($userCategoryIds)) {
                $filtradas = $activas->filter(fn($etapa) => $etapa['es_mi_categoria'])->values();
                if ($filtradas->isNotEmpty()) {
                    $activas = $filtradas;
                }
            }

            $activasArray = $activas->all();

            $pedido->setAttribute('productos_count', $productosCount);
            $pedido->setAttribute('etapas_activas', $activasArray);
            $pedido->setAttribute('etapa_actual', $activasArray[0] ?? null);
        });
    }

    /**
     * Sincroniza origen, canal_marketing y prioridad cuando se envía origen o canal_marketing.
     * - 'tiendanube' unifica origen = 'tiendanube' y canal_marketing = 'tiendanube'.
     * - 'mercadolibre' unifica origen = 'mercadolibre', canal_marketing = 'mercadolibre' y fuerza prioridad = 'alta'.
     * - Si se define canal_marketing explícitamente, marca atribucion_tipo = 'manual' para que el observer no lo pise.
     */
    private function aplicarReglasOrigenYCanal(array $data, ?Pedido $existente = null): array
    {
        $tieneOrigen = array_key_exists('origen', $data) && $data['origen'] !== null && $data['origen'] !== '';
        $tieneCanal = array_key_exists('canal_marketing', $data) && $data['canal_marketing'] !== null && $data['canal_marketing'] !== '';

        if (!$tieneOrigen && !$tieneCanal) {
            return $data;
        }

        $origen = $tieneOrigen ? (string) $data['origen'] : null;
        $canal = $tieneCanal ? (string) $data['canal_marketing'] : null;

        if ($canal === Pedido::ORIGEN_TIENDANUBE || $origen === Pedido::ORIGEN_TIENDANUBE) {
            $data['origen'] = Pedido::ORIGEN_TIENDANUBE;
            $data['canal_marketing'] = Pedido::ORIGEN_TIENDANUBE;
            $data['atribucion_tipo'] = 'manual';
            $data['lead_atribucion_id'] = null;
        } elseif ($canal === Pedido::ORIGEN_MERCADOLIBRE || $origen === Pedido::ORIGEN_MERCADOLIBRE) {
            $data['origen'] = Pedido::ORIGEN_MERCADOLIBRE;
            $data['canal_marketing'] = Pedido::ORIGEN_MERCADOLIBRE;
            $data['prioridad'] = 'alta';
            $data['atribucion_tipo'] = 'manual';
            $data['lead_atribucion_id'] = null;
        } else {
            if ($tieneCanal) {
                $data['atribucion_tipo'] = 'manual';
                $data['lead_atribucion_id'] = null;
            }
            if (!$tieneOrigen && $existente !== null
                && $existente->tiendanube_order_id === null
                && $existente->mercadolibre_order_id === null
                && in_array($existente->origen, [Pedido::ORIGEN_TIENDANUBE, Pedido::ORIGEN_MERCADOLIBRE], true)
            ) {
                $data['origen'] = Pedido::ORIGEN_MANUAL;
            }
        }

        return $data;
    }

    /**
     * Normaliza las líneas del request (producto + cantidad + atributos).
     * Devuelve [líneas o null si no vinieron productos, respuesta 422 si hay errores].
     */
    private function lineasDelRequest(Request $request): array
    {
        if (!$request->has('productos')) {
            return [null, null];
        }

        [$lineas, $errores] = $this->lineasService->normalizar($request->input('productos', []));
        if (!empty($errores)) {
            return [null, response()->json([
                'status' => 'error',
                'message' => implode(' ', $errores),
                'errors' => ['productos' => $errores],
            ], 422)];
        }

        return [$lineas, null];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Pedido::select('id', 'cliente_id', 'user_id', 'codigo', 'prioridad', 'fecha_entrega', 'precio', 'comentario', 'tipo_pago', 'tipo', 'origen', 'tiendanube_order_id', 'mercadolibre_order_id', 'mercadolibre_pack_id', 'pedido_origen_id', 'motivo_reposicion', 'lead_atribucion_id', 'atribucion_tipo', 'canal_marketing', 'meta_campania_id', 'created_at', 'updated_at')
            ->withExists(['remito', 'guia']) // remito_exists y guia_exists: los botones dicen Generar o Cargar, o Descargar, según esto
            ->with([
                'pedidoOrigen:id,codigo',
                'cliente:id,nombre_empresa,nombre_cliente,telefono',
                'user:id,name',
                'metaCampania:id,nombre',
                'leadAtribucion:id,canal,meta_ad_id,headline,recibido_at',
                'productos',
                'productos.imagenPrincipal',
                'imagenPrincipal',
                'imagenes',
                'pago',
                'pagos',
                'comentarios:id,pedido_id,user_id,cuerpo,created_at,updated_at',
                'comentarios.user:id,name',
                'comentarios.imagenes:id,comentario_id,url',
            ]);

        $hasSearch = $request->has('search') && !empty(trim($request->input('search')));

        // Búsqueda opcional por código de pedido, nombre de empresa, nombre de cliente, correo del cliente o productos del pedido
        if ($hasSearch) {
            $searchTerm = mb_strtolower(trim($request->input('search')));
            $query->where(function ($q) use ($searchTerm) {
                $q->whereRaw('LOWER(codigo) LIKE ?', ['%' . $searchTerm . '%'])
                    ->orWhereHas('cliente', function ($cq) use ($searchTerm) {
                        $cq->whereRaw('LOWER(nombre_empresa) LIKE ?', ['%' . $searchTerm . '%'])
                            ->orWhereRaw('LOWER(nombre_cliente) LIKE ?', ['%' . $searchTerm . '%'])
                            ->orWhereRaw('LOWER(email) LIKE ?', ['%' . $searchTerm . '%']);
                    })
                    ->orWhereHas('productos', function ($pq) use ($searchTerm) {
                        $pq->whereRaw('LOWER(productos.nombre) LIKE ?', ['%' . $searchTerm . '%']);
                    });
            });
        }

        // Filtro por prioridad
        if ($request->has('prioridad') && !empty($request->input('prioridad'))) {
            $query->where('prioridad', $request->input('prioridad'));
        }

        // Filtro por tipo: 'venta' o 'reposicion'
        if (in_array($request->input('tipo'), [Pedido::TIPO_VENTA, Pedido::TIPO_REPOSICION], true)) {
            $query->where('tipo', $request->input('tipo'));
        }

        // Filtro por estado
        if ($request->has('estado') && !empty($request->input('estado'))) {
            $estadoInput = $request->input('estado');
            if ($estadoInput === 'activos' || $estadoInput === 'active') {
                $query->whereHas('ultimoEstado', function ($q) {
                    $q->whereNotIn('estado', [
                        'completado',
                        'finalizado',
                        'cancelado',
                        'enviado',
                        'enviado_faltante'
                    ]);
                });
            } elseif ($estadoInput !== 'todos' && $estadoInput !== 'all') {
                $query->whereHas('ultimoEstado', function ($q) use ($estadoInput) {
                    $q->where('estado', $estadoInput);
                });
            }
        } elseif (!$hasSearch) {
            // Por defecto (sin filtro explícito y sin búsqueda activa): Excluir pedidos completados, cancelados o enviados
            $query->whereHas('ultimoEstado', function ($q) {
                $q->whereNotIn('estado', [
                    'completado',
                    'finalizado',
                    'cancelado',
                    'enviado',
                    'enviado_faltante'
                ]);
            });
        }

        // Filtro por fecha de creación (desde / hasta)
        if ($request->has('fecha_desde') && !empty($request->input('fecha_desde'))) {
            $query->whereDate('created_at', '>=', $request->input('fecha_desde'));
        } elseif ($request->has('creacion_desde') && !empty($request->input('creacion_desde'))) {
            $query->whereDate('created_at', '>=', $request->input('creacion_desde'));
        }

        if ($request->has('fecha_hasta') && !empty($request->input('fecha_hasta'))) {
            $query->whereDate('created_at', '<=', $request->input('fecha_hasta'));
        } elseif ($request->has('creacion_hasta') && !empty($request->input('creacion_hasta'))) {
            $query->whereDate('created_at', '<=', $request->input('creacion_hasta'));
        }

        // Filtro por usuario asignado / creador
        if ($request->has('user_id') && !empty($request->input('user_id'))) {
            $query->where('user_id', $request->input('user_id'));
        }

        // Filtros de origen y atribución de marketing
        if ($request->filled('origen')) {
            $query->where('origen', $request->input('origen'));
        }
        if ($request->filled('canal_marketing')) {
            $query->where('canal_marketing', $request->input('canal_marketing'));
        }
        if ($request->filled('meta_campania_id')) {
            $query->where('meta_campania_id', $request->input('meta_campania_id'));
        }
        if ($request->filled('atribucion_tipo')) {
            $query->where('atribucion_tipo', $request->input('atribucion_tipo'));
        }

        // Restricción por rol:
        // - Vendedor: solo ve sus pedidos creados.
        // - Diseñador/a: ve todos los pedidos y tiene permisos de edición.
        // - Operarios: ven únicamente los pedidos fuera del estado 'pendiente'.
        // - Encargado / Supervisor / Admin: ven todos los pedidos.
        $currentUser = auth()->user();
        if ($currentUser) {
            $userRole = $currentUser->role?->slug;
            if ($userRole === 'vendedor') {
                $query->where('user_id', $currentUser->id);
            } elseif (in_array($userRole, ['operario', 'operator'])) {
                $query->whereHas('ultimoEstado', function ($q) {
                    $q->where('estado', '!=', 'pendiente');
                });
            }
        }

        $pedidos = $query->latest()->get();
        $this->adjuntarProgreso($pedidos);
        $this->adjuntarEtapasActivas($pedidos);

        $pedidos->makeHidden(['porcentaje_pagado']);
        if ($currentUser && in_array($currentUser->role?->slug, ['operario', 'operator'])) {
            $pedidos->makeHidden(['precio', 'monto_pagado', 'saldo_pendiente', 'pagos']);
        }
        $pedidos->each(function ($pedido) use ($currentUser) {
            if ($currentUser && in_array($currentUser->role?->slug, ['operario', 'operator'])) {
                $pedido->makeHidden(['precio', 'monto_pagado', 'saldo_pendiente', 'pagos']);
            }
            if ($pedido->relationLoaded('cliente') && $pedido->cliente) {
                $pedido->cliente->makeHidden(['total_pedidos', 'saldo_disponible', 'alcanzo_limite']);
            }
            if ($pedido->relationLoaded('comentarios')) {
                $pedido->comentarios->makeHidden(['pedido_id', 'user_id']);
            }
        });

        return response()->json([
            'status' => 'success',
            'data' => $pedidos
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $messages = [
            'cliente_id.required_without' => 'Falta seleccionar el cliente.',
            'cliente_id.exists' => 'El cliente seleccionado no existe en el sistema.',
            'cliente.nombre_cliente.required_with' => 'Falta el nombre del cliente.',
            'cliente.nombre_empresa.required_with' => 'Falta la empresa del cliente.',
            'cliente.rubro.required_with' => 'Falta seleccionar el rubro del cliente.',
            'cliente.rubro.in' => 'El rubro del cliente no es válido.',
            'precio.required' => 'Falta ingresar el precio del pedido.',
            'precio.numeric' => 'El precio del pedido debe ser un número válido.',
            'precio.min' => 'El precio del pedido no puede ser negativo.',
            'fecha_entrega.required' => 'Falta seleccionar la fecha estimada de entrega.',
            'fecha_entrega.date' => 'La fecha estimada de entrega debe ser una fecha válida.',
            'prioridad.required' => 'Falta seleccionar la prioridad del pedido.',
            'prioridad.in' => 'La prioridad seleccionada no es válida.',
            'codigo.required' => 'Falta el código del pedido.',
            'codigo.unique' => 'El código del pedido ya existe.',
            'productos.*.id.exists' => 'Uno de los productos seleccionados no existe.',
            'productos.*.cantidad.min' => 'La cantidad de cada producto debe ser al menos 1.',
            'comprobante_url_pago_inicial.url' => 'La URL del comprobante del pago inicial no es válida.',
            'origen.in' => 'El origen seleccionado no es válido.',
            'canal_marketing.in' => 'El canal de origen seleccionado no es válido.',
        ];

        $validator = Validator::make($request->all(), [
            'cliente_id' => 'required_without:cliente|nullable|exists:clientes,id',
            'cliente' => 'nullable|array',
            'cliente.nombre_cliente' => 'required_with:cliente|string|max:255',
            'cliente.nombre_empresa' => 'required_with:cliente|string|max:255',
            'cliente.rubro' => ['required_with:cliente', 'string', 'max:100', Rule::in(Cliente::RUBROS)],
            'cliente.email' => 'nullable|email|max:255',
            'cliente.telefono' => 'required_with:cliente|string|max:255',
            'cliente.dni' => 'nullable|string|max:255',
            'cliente.direccion' => 'nullable|string|max:255',
            'cliente.provincia' => 'nullable|string|max:255',
            'cliente.cp' => 'nullable|string|max:255',
            'cliente.localidad' => 'nullable|string|max:255',
            'cliente.ingreso' => 'nullable|numeric',
            'cliente.valor_total' => 'nullable|numeric',
            'cliente.saldo' => 'nullable|numeric',
            'cliente.observaciones' => 'nullable|string',
            'codigo' => 'required|string|max:255|unique:pedidos,codigo',
            'prioridad' => [
                Rule::requiredIf(fn() => $request->input('origen') !== Pedido::ORIGEN_MERCADOLIBRE && $request->input('canal_marketing') !== Pedido::ORIGEN_MERCADOLIBRE),
                'nullable',
                'string',
                'in:' . implode(',', Pedido::PRIORIDADES),
            ],
            'fecha_entrega' => 'required|date',
            'precio' => 'required|numeric|min:0',
            'comentario' => 'nullable|string',
            'descripcion' => 'nullable|string',
            'tipo_pago' => 'nullable|string|in:unico,parcial',
            'origen' => ['nullable', 'string', Rule::in(Pedido::ORIGENES)],
            'canal_marketing' => ['nullable', 'string', Rule::in(Pedido::CANALES_MARKETING)],
            'meta_campania_id' => 'nullable|string',
            'monto_pago_inicial' => 'nullable|numeric|min:0',
            'medio_pago_inicial' => 'nullable|string|max:255',
            'observaciones_pago_inicial' => 'nullable|string|max:1000',
            'comprobante_url_pago_inicial' => 'nullable|url|max:255',
            'productos' => 'nullable|array',
            'productos.*.id' => ['required', Rule::exists('productos', 'id')->whereNull('deleted_at')],
            'productos.*.cantidad' => 'required|integer|min:1',
            'productos.*.atributos' => 'nullable|array',
            'asignaciones' => 'nullable|array',
            'asignaciones.*.etapa_id' => 'nullable|integer',
            'asignaciones.*.user_id' => 'nullable|integer|exists:users,id',
        ], $messages);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => implode('. ', $validator->errors()->all()),
                'errors' => $validator->errors()
            ], 422);
        }

        $montoInicial = (float) ($request->input('monto_pago_inicial') ?? 0);
        $precioPedido = (float) ($request->input('precio') ?? 0);
        if ($montoInicial > 0 && round($montoInicial, 2) > round($precioPedido, 2)) {
            return response()->json([
                'status' => 'error',
                'message' => 'El monto del pago inicial ($' . number_format($montoInicial, 2) . ') no puede ser superior al precio total del pedido ($' . number_format($precioPedido, 2) . ').',
                'errors' => [
                    'monto_pago_inicial' => ['El pago inicial excede el precio total del pedido.']
                ]
            ], 422);
        }

        // Las líneas se validan antes de crear nada (cliente o pedido), para no dejar datos a medias
        [$lineas, $errorLineas] = $this->lineasDelRequest($request);
        if ($errorLineas) {
            return $errorLineas;
        }

        $clienteId = $request->input('cliente_id');
        if ($request->has('cliente') && is_array($request->input('cliente'))) {
            $clienteData = $request->input('cliente');
            $existingCliente = null;

            if (!empty($clienteData['email'])) {
                $existingCliente = Cliente::where('email', $clienteData['email'])->first();
            }

            if (!$existingCliente && !empty($clienteData['nombre_cliente']) && !empty($clienteData['nombre_empresa'])) {
                $existingCliente = Cliente::where('nombre_cliente', $clienteData['nombre_cliente'])
                    ->where('nombre_empresa', $clienteData['nombre_empresa'])
                    ->first();
            }

            if (!$existingCliente && !empty($clienteData['telefono'])) {
                $telefonoE164 = TelefonoNormalizer::normalizar($clienteData['telefono']);
                if ($telefonoE164 !== null) {
                    $existingCliente = Cliente::where('telefono_e164', $telefonoE164)
                        ->orderByDesc('id')
                        ->first();
                }
            }

            if ($existingCliente) {
                $clienteId = $existingCliente->id;
            } else {
                $newCliente = Cliente::create($clienteData);
                $clienteId = $newCliente->id;
            }
        }

        $cliente = Cliente::find($clienteId);
        if ($cliente && (float) ($cliente->saldo ?? 0) > 0) {
            $limite = (float) $cliente->saldo;
            $consumidoActual = (float) $cliente->total_pedidos;
            $nuevoPrecio = (float) ($request->input('precio') ?? 0);
            $totalConNuevo = $consumidoActual + $nuevoPrecio;

            if ($totalConNuevo > $limite) {
                $disponible = max(0, $limite - $consumidoActual);
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se puede crear el pedido: El monto del nuevo pedido ($' . number_format($nuevoPrecio, 2) . ') sumado a los pedidos existentes ($' . number_format($consumidoActual, 2) . ') supera el límite de crédito asignado ($' . number_format($limite, 2) . '). Crédito disponible: $' . number_format($disponible, 2) . '.',
                    'errors' => [
                        'cliente_id' => ['El cliente sobrepasa su límite de crédito asignado.']
                    ]
                ], 422);
            }
        }

        $data = $request->only(['codigo', 'prioridad', 'fecha_entrega', 'precio', 'comentario', 'tipo_pago', 'origen', 'canal_marketing', 'meta_campania_id']);
        $data = $this->aplicarReglasOrigenYCanal($data);
        // 'descripcion' es un alias de 'comentario'
        if ($request->filled('descripcion') && empty($data['comentario'])) {
            $data['comentario'] = $request->input('descripcion');
        }
        // El detalle de atributos de cada producto queda al final del comentario
        $data['comentario'] = $this->lineasService->comentarioConAtributos($data['comentario'] ?? null, $lineas ?? []);
        $data['tipo_pago'] = $data['tipo_pago'] ?? ($montoInicial >= $precioPedido && $precioPedido > 0 ? 'unico' : 'parcial');
        $data['cliente_id'] = $clienteId;
        $data['user_id'] = $request->input('user_id') ?? $request->input('vendedor_id') ?? Auth::id() ?? 1; // Asocia el vendedor/usuario del pedido
        $data['estado'] = 'pendiente';      // Por defecto al crear

        if (empty($data['fecha_entrega'])) {
            $data['fecha_entrega'] = now()->addDays(15)->toDateString();
        }

        $pedido = Pedido::create($data);

        if ($lineas !== null) {
            $this->lineasService->sincronizar($pedido, $lineas);
        }
        $this->syncAsignaciones($pedido, $request);

        // Registrar pago inicial si fue proporcionado
        if ($montoInicial > 0) {
            $medioPago = $request->input('medio_pago_inicial') ?: 'efectivo';
            $tipoCobro = ($montoInicial >= $precioPedido) ? 'unico' : 'seña';

            $pedido->pagos()->create([
                'monto' => $montoInicial,
                'medio_pago' => $medioPago,
                'medio' => $medioPago,
                'tipo_cobro' => $tipoCobro,
                'observaciones' => $request->input('observaciones_pago_inicial') ?: 'Pago registrado al crear el pedido',
                'comprobante_url' => $request->input('comprobante_url_pago_inicial') ?: null,
                'fecha_pago' => now(),
                'pagado_at' => now(),
                'estado' => 'pagado',
                'registrado_por' => Auth::id() ?? 1,
                'vendedor_id' => Auth::id() ?? 1,
                'moneda' => 'ARS',
            ]);
        }

        // Cargar relaciones para la respuesta
        $pedido->load(['cliente', 'user', 'productos', 'pago', 'pagos']);
        $this->adjuntarProgreso(collect([$pedido]));
        $this->adjuntarEtapasActivas(collect([$pedido]));

        // Solo dispara notificación de pedido creado (aunque haya incluido pago inicial)
        $this->notificacionService->notificarPedidoCreado($pedido, Auth::id());
        // Notifica al vendedor asignado si otra persona cargó la venta por él
        $this->notificacionService->notificarVentaAsignada($pedido, Auth::id());

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido creado correctamente',
            'data' => $pedido
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show($id): JsonResponse
    {
        $this->workflowService->desbloquearTareasSatisfechas($id);

        $pedido = Pedido::with([
            'cliente',
            'user',
            'metaCampania:id,nombre',
            'leadAtribucion:id,canal,meta_ad_id,headline,recibido_at',
            'productos',
            'productos.imagenPrincipal',
            'productos.imagenes',
            'imagenPrincipal',
            'imagenes',
            'pago',
            'pagos',
            'comentarios',
            'comentarios.user:id,name',
            'comentarios.imagenes:id,comentario_id,url',
            'pedidoOrigen:id,codigo',
            'reposiciones:id,codigo,pedido_origen_id,motivo_reposicion,created_at',
        ])->withExists(['remito', 'guia'])->find($id);

        if (!$pedido) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado'
            ], 404);
        }

        $currentUser = auth()->user();
        if ($currentUser) {
            $userRole = $currentUser->role?->slug;
            if (in_array($userRole, ['operario', 'operator', 'encargado', 'supervisor']) && $pedido->estado === 'pendiente') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'El pedido se encuentra pendiente y aún no ha sido habilitado para producción.'
                ], 403);
            }
            if (in_array($userRole, ['operario', 'operator'])) {
                $pedido->makeHidden(['precio', 'monto_pagado', 'saldo_pendiente', 'pagos']);
            }
        }

        $this->adjuntarProgreso(collect([$pedido]));
        $this->adjuntarEtapasActivas(collect([$pedido]));

        return response()->json([
            'status' => 'success',
            'data' => $pedido
        ]);
    }

    /**
     * Corrige manualmente la atribución de marketing de un pedido (PATCH /api/pedidos/{id}/atribucion).
     * Permitido a admin y al vendedor dueño del pedido.
     */
    public function actualizarAtribucion(Request $request, $id): JsonResponse
    {
        $pedido = Pedido::find($id);

        if (!$pedido) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado',
            ], 404);
        }

        $currentUser = auth()->user();
        $userRole = $currentUser?->role?->slug;
        $esAdmin = $userRole === 'admin';
        $esVendedorDueno = $userRole === 'vendedor' && (int) $pedido->user_id === (int) $currentUser->id;

        if (!$esAdmin && !$esVendedorDueno) {
            return response()->json([
                'status' => 'error',
                'message' => 'No tenés permiso para modificar la atribución de este pedido.',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'canal_marketing' => ['required', 'string', Rule::in(Pedido::CANALES_MARKETING)],
            'meta_campania_id' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => implode('. ', $validator->errors()->all()),
                'errors' => $validator->errors(),
            ], 422);
        }

        $canal = (string) $request->input('canal_marketing');
        $fill = [
            'canal_marketing' => $canal,
            'meta_campania_id' => $request->filled('meta_campania_id') ? (string) $request->input('meta_campania_id') : null,
            'atribucion_tipo' => 'manual',
            'lead_atribucion_id' => null,
        ];

        if ($canal === Pedido::ORIGEN_TIENDANUBE) {
            $fill['origen'] = Pedido::ORIGEN_TIENDANUBE;
        } elseif ($canal === Pedido::ORIGEN_MERCADOLIBRE) {
            $fill['origen'] = Pedido::ORIGEN_MERCADOLIBRE;
            $fill['prioridad'] = 'alta';
        } elseif ($pedido->tiendanube_order_id === null
            && $pedido->mercadolibre_order_id === null
            && in_array($pedido->origen, [Pedido::ORIGEN_TIENDANUBE, Pedido::ORIGEN_MERCADOLIBRE], true)
        ) {
            $fill['origen'] = Pedido::ORIGEN_MANUAL;
        }

        $pedido->forceFill($fill)->save();

        $pedido->load([
            'metaCampania:id,nombre',
            'leadAtribucion:id,canal,meta_ad_id,headline,recibido_at',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $pedido,
        ]);
    }

    /**
     * Update the specified resource in storage (PATCH).
     */
    public function update(Request $request, $id): JsonResponse
    {
        $pedido = Pedido::find($id);

        if (!$pedido) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado'
            ], 404);
        }

        $messages = [
            'cliente_id.exists' => 'El cliente seleccionado no existe en el sistema.',
            'precio.numeric' => 'El precio del pedido debe ser un número válido.',
            'precio.min' => 'El precio del pedido no puede ser negativo.',
            'fecha_entrega.date' => 'La fecha estimada de entrega debe ser una fecha válida.',
            'prioridad.in' => 'La prioridad seleccionada no es válida.',
            'codigo.unique' => 'El código del pedido ya existe.',
            'productos.*.id.exists' => 'Uno de los productos seleccionados no existe.',
        ];

        // Se permiten productos activos y los ya asociados a este pedido (aunque tengan soft delete)
        $productosActualesIds = $pedido->productos()->pluck('productos.id')->unique()->all();

        $validator = Validator::make($request->all(), [
            'cliente_id' => 'sometimes|required|exists:clientes,id',
            'codigo' => 'sometimes|required|string|max:255|unique:pedidos,codigo,' . $pedido->id,
            'estado' => 'sometimes|required|string',
            'prioridad' => 'sometimes|required|string|in:' . implode(',', Pedido::PRIORIDADES),
            'fecha_entrega' => 'sometimes|nullable|date',
            'precio' => 'sometimes|nullable|numeric|min:0',
            'comentario' => 'sometimes|nullable|string',
            'descripcion' => 'sometimes|nullable|string',
            'tipo_pago' => 'sometimes|nullable|string|in:unico,parcial',
            'origen' => ['sometimes', 'nullable', 'string', Rule::in(Pedido::ORIGENES)],
            'canal_marketing' => ['sometimes', 'nullable', 'string', Rule::in(Pedido::CANALES_MARKETING)],
            'meta_campania_id' => 'sometimes|nullable|string',
            'productos' => 'sometimes|array',
            'productos.*.id' => [
                'required',
                Rule::exists('productos', 'id')->where(function ($query) use ($productosActualesIds) {
                    $query->whereNull('deleted_at');
                    if (!empty($productosActualesIds)) {
                        $query->orWhereIn('id', $productosActualesIds);
                    }
                }),
            ],
            'productos.*.cantidad' => 'required|integer|min:1',
            'productos.*.atributos' => 'nullable|array',
            'asignaciones' => 'nullable|array',
            'asignaciones.*.etapa_id' => 'nullable|integer',
            'asignaciones.*.user_id' => 'nullable|integer|exists:users,id',
            'user_id' => 'sometimes|required|integer|exists:users,id',
        ], $messages);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => implode('. ', $validator->errors()->all()),
                'errors' => $validator->errors()
            ], 422);
        }

        // Cambiar el vendedor del pedido es solo de admin
        if ($request->has('user_id') && (int) $request->input('user_id') !== (int) $pedido->user_id && !$request->user()->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Solo un administrador puede cambiar el vendedor del pedido.'
            ], 403);
        }

        [$lineas, $errorLineas] = $this->lineasDelRequest($request);
        if ($errorLineas) {
            return $errorLineas;
        }

        // Una reposición no cambia de precio, cliente ni código (lanza 422)
        $this->reposicionService->validarEdicion($pedido, $request->only(['precio', 'cliente_id', 'codigo']));

        $updateData = $request->only(['cliente_id', 'codigo', 'estado', 'prioridad', 'fecha_entrega', 'precio', 'comentario', 'tipo_pago', 'user_id', 'origen', 'canal_marketing', 'meta_campania_id']);
        $updateData = $this->aplicarReglasOrigenYCanal($updateData, $pedido);
        // 'descripcion' es un alias de 'comentario'
        $comentarioEnviado = $request->has('comentario') || $request->has('descripcion');
        if ($request->has('descripcion') && !$request->has('comentario')) {
            $updateData['comentario'] = $request->input('descripcion');
        }
        // Si cambian los productos o el comentario, se regenera el detalle de atributos al final del comentario
        // (con las líneas nuevas o, si no vinieron, con las que ya tiene el pedido)
        if ($lineas !== null || $comentarioEnviado) {
            $updateData['comentario'] = $this->lineasService->comentarioConAtributos(
                $comentarioEnviado ? ($updateData['comentario'] ?? null) : $pedido->comentario,
                $lineas ?? $this->lineasService->lineasActuales($pedido)
            );
        }
        $pedido->update($updateData);
        $cambioVendedor = $pedido->wasChanged('user_id');

        // Los cobros del pedido pasan al nuevo vendedor (después se puede ajustar alguno puntual desde Cobros)
        if ($cambioVendedor) {
            $pedido->pagos()->update(['vendedor_id' => $pedido->user_id]);
        }

        if ($lineas !== null) {
            $this->lineasService->sincronizar($pedido, $lineas);
        }
        $this->syncAsignaciones($pedido, $request);
        $this->workflowService->desbloquearTareasSatisfechas($pedido->id);

        $pedido->refresh();
        $pedido->load(['cliente', 'user', 'productos', 'pago', 'pagos', 'ultimoEstado']);
        $this->adjuntarProgreso(collect([$pedido]));
        $this->adjuntarEtapasActivas(collect([$pedido]));

        if ($cambioVendedor) {
            $this->notificacionService->notificarVentaAsignada($pedido, Auth::id());
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido actualizado correctamente',
            'data' => $pedido
        ]);
    }

    /**
     * Crear una reposición del pedido: se vuelve a hacer porque llegó mal (no es una venta).
     * El contrato de entrada está en CrearReposicionRequest y las reglas en ReposicionService.
     */
    public function crearReposicion(CrearReposicionRequest $request, int $id): JsonResponse
    {
        $reposicion = $this->reposicionService->crear($id, $request->datos(), $request->user());

        return response()->json([
            'status' => 'success',
            'message' => "Reposición {$reposicion->codigo} creada",
            'data' => (new ReposicionResource($reposicion))->resolve($request),
        ], 201);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id): JsonResponse
    {
        $pedido = Pedido::find($id);

        if (!$pedido) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado'
            ], 404);
        }

        // Borrado lógico de las filas en la tabla intermedia pedido_productos
        PedidoProducto::where('pedido_id', $pedido->id)->delete();

        // Borrado lógico del pedido
        $pedido->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido eliminado correctamente'
        ]);
    }

    /**
     * Generar manualmente las tareas/etapas para el pedido.
     */
    public function generarTareasManual($id): JsonResponse
    {
        $pedido = Pedido::find($id);

        if (!$pedido) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado'
            ], 404);
        }

        $pedido->generarTareas();

        return response()->json([
            'status' => 'success',
            'message' => 'Etapas de fabricación generadas correctamente para el pedido'
        ]);
    }

    /**
     * Generar las tareas del pedido y aplicar las asignaciones de responsables.
     * Las etapas de los productos no se tocan desde acá: se configuran solo desde el producto.
     */
    private function syncAsignaciones(Pedido $pedido, Request $request): void
    {
        DB::transaction(function () use ($pedido, $request) {
            // Sincronizar tareas
            $pedido->generarTareas();

            // Sincronizar asignaciones
            if ($request->has('asignaciones')) {
                $incomingAsignaciones = $request->input('asignaciones') ?? [];
                foreach ($incomingAsignaciones as $incomingAsignacion) {
                    $etapaProductoId = null;
                    if (!empty($incomingAsignacion['etapa_producto_id'])) {
                        $etapaProductoId = $incomingAsignacion['etapa_producto_id'];
                    } elseif (!empty($incomingAsignacion['etapa_id'])) {
                        $etapaProductoId = $incomingAsignacion['etapa_id'];
                    }

                    if ($etapaProductoId) {
                        $userId = !empty($incomingAsignacion['user_id']) ? $incomingAsignacion['user_id'] : null;

                        $task = ResponsableEtapa::where('pedido_id', $pedido->id)
                            ->where('etapa_producto_id', $etapaProductoId)
                            ->first();

                        if ($task) {
                            $ep = $task->etapaProducto;
                            $etapaNombre = mb_strtolower($ep->etapa->nombre ?? '');
                            $isDiseno = ($ep && (int) $ep->etapa_id === 5) || str_contains($etapaNombre, 'diseño') || str_contains($etapaNombre, 'diseno');

                            if ($isDiseno && !empty($pedido->user_id)) {
                                $task->update(['user_id' => $pedido->user_id]);
                            } elseif (!empty($userId)) {
                                $task->update(['user_id' => $userId]);
                            }
                        }
                    }
                }
            }
        });
    }


    /**
     * Obtener comentarios de un pedido.
     */
    public function getComentarios($id): JsonResponse
    {
        $pedido = Pedido::find($id);
        if (!$pedido) {
            return response()->json(['status' => 'error', 'message' => 'Pedido no encontrado'], 404);
        }
        $comentarios = $pedido->comentarios()->with(self::RELACIONES_COMENTARIO)->get();
        return response()->json(['status' => 'success', 'data' => $comentarios]);
    }

    /**
     * Agregar un comentario a un pedido, con texto y/o imágenes.
     * Las imágenes se guardan como imágenes del pedido (con comentario_id), así también aparecen en la galería.
     */
    public function addComentario(Request $request, $id): JsonResponse
    {
        $pedido = Pedido::find($id);
        if (!$pedido) {
            return response()->json(['status' => 'error', 'message' => 'Pedido no encontrado'], 404);
        }

        $validator = Validator::make($request->all(), [
            'cuerpo' => 'nullable|required_without:imagenes|string|max:1000',
            'imagenes' => 'nullable|array|max:10',
            'imagenes.*' => 'image|mimes:jpeg,png,jpg,webp,gif|max:25600',
            'mencionados' => 'nullable|array',
            'mencionados.*' => 'integer|exists:users,id',
        ], [
            'cuerpo.required_without' => 'Escribí un comentario o adjuntá una imagen.',
            'imagenes.max' => 'Podés adjuntar hasta 10 imágenes por comentario.',
            'imagenes.*.uploaded' => 'No se pudo subir la imagen (verificá que no supere los 25 MB).',
            'imagenes.*.image' => 'El archivo adjunto debe ser una imagen válida.',
            'imagenes.*.mimes' => 'Formato de imagen no soportado (usá JPG, PNG, WEBP o GIF).',
            'imagenes.*.max' => 'Cada imagen no puede superar los 25 MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => implode(' ', $validator->errors()->all()),
                'errors' => $validator->errors()
            ], 422);
        }

        $comentario = DB::transaction(function () use ($request, $pedido) {
            $comentario = $pedido->comentarios()->create([
                'user_id' => auth()->id() ?? 1,
                'cuerpo' => (string) $request->input('cuerpo', ''),
            ]);

            $orden = (int) $pedido->imagenes()->max('orden');
            foreach ($request->file('imagenes', []) as $archivo) {
                $subida = $this->storageService->uploadImage($archivo, 'pedidos');
                $comentario->imagenes()->create([
                    'pedido_id' => $pedido->id,
                    'url' => $subida['url'],
                    'path_almacenamiento' => $subida['path_almacenamiento'],
                    'orden' => ++$orden,
                    'es_principal' => false, // la portada se elige desde la galería
                ]);
            }

            return $comentario;
        });

        $mencionadosIds = array_map('intval', (array) $request->input('mencionados', []));
        $this->notificacionService->notificarComentarioMenciones(
            $pedido,
            $comentario,
            $mencionadosIds,
            Auth::id()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Comentario agregado correctamente',
            // Las imágenes van completas para sumarlas a la galería del pedido sin volver a pedirla
            'data' => $comentario->load(['user:id,name', 'imagenes'])
        ], 201);
    }

    /**
     * Editar el texto de un comentario (solo su autor o un admin).
     */
    public function updateComentario(Request $request, $id, $comentarioId): JsonResponse
    {
        $comentario = ComentarioPedido::where('pedido_id', $id)->find($comentarioId);
        if (!$comentario) {
            return response()->json(['status' => 'error', 'message' => 'Comentario no encontrado'], 404);
        }
        if (!$this->puedeModificarComentario($comentario)) {
            return response()->json(['status' => 'error', 'message' => 'Solo el autor o un administrador pueden editar este comentario.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'cuerpo' => 'required|string|max:1000',
            'mencionados' => 'nullable|array',
            'mencionados.*' => 'integer|exists:users,id',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => implode(' ', $validator->errors()->all()),
                'errors' => $validator->errors()
            ], 422);
        }

        $cuerpoPrevio = (string) $comentario->cuerpo;
        $comentario->update(['cuerpo' => $request->input('cuerpo')]);

        $pedido = $comentario->pedido;
        if ($pedido) {
            $mencionadosIds = array_map('intval', (array) $request->input('mencionados', []));
            $this->notificacionService->notificarComentarioMenciones(
                $pedido,
                $comentario,
                $mencionadosIds,
                Auth::id(),
                $cuerpoPrevio
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Comentario actualizado',
            'data' => $comentario->only(['id', 'cuerpo', 'updated_at'])
        ]);
    }

    /**
     * Borrado lógico de un comentario (solo su autor o un admin).
     * Sus imágenes quedan en la galería del pedido; desde ahí se pueden borrar.
     */
    public function deleteComentario($id, $comentarioId): JsonResponse
    {
        $comentario = ComentarioPedido::where('pedido_id', $id)->find($comentarioId);
        if (!$comentario) {
            return response()->json(['status' => 'error', 'message' => 'Comentario no encontrado'], 404);
        }
        if (!$this->puedeModificarComentario($comentario)) {
            return response()->json(['status' => 'error', 'message' => 'Solo el autor o un administrador pueden eliminar este comentario.'], 403);
        }

        $comentario->delete();

        return response()->json(['status' => 'success', 'message' => 'Comentario eliminado']);
    }

    private function puedeModificarComentario(ComentarioPedido $comentario): bool
    {
        /** @var User|null $user */
        $user = Auth::user();
        return $user && ($comentario->user_id === $user->id || $user->isAdmin());
    }

    /**
     * Cambiar el estado de varios pedidos a la vez (admin o encargado).
     * Cada cambio queda en el historial igual que al editar un pedido.
     */
    public function cambiarEstado(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        if (!$user || !$user->isAdminOrEncargado()) {
            return response()->json(['status' => 'error', 'message' => 'Solo un administrador o encargado puede cambiar pedidos en lote.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer|distinct',
            'estado' => 'required|string|in:' . implode(',', self::ESTADOS),
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => implode(' ', $validator->errors()->all()),
                'errors' => $validator->errors()
            ], 422);
        }

        $estado = $request->input('estado');
        $pedidos = Pedido::with('ultimoEstado')->whereIn('id', $request->input('ids'))->get();

        DB::transaction(function () use ($pedidos, $estado) {
            foreach ($pedidos as $pedido) {
                $pedido->estado = $estado; // el mutator registra el cambio en pedido_historial_estado
                $this->workflowService->desbloquearTareasSatisfechas($pedido->id);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => "{$pedidos->count()} pedido(s) pasaron a {$estado}",
            'data' => ['ids' => $pedidos->pluck('id'), 'estado' => $estado],
        ]);
    }

    /**
     * Progreso de todos los pedidos en progreso (porcentaje por pedido y por producto).
     */
    public function progresos(Request $request): JsonResponse
    {
        $progresos = $this->progresoService->listarEnProgreso($request->user());

        return response()->json([
            'status' => 'success',
            'data' => ProgresoPedidoResource::collection($progresos),
        ]);
    }

    /**
     * Progreso de un pedido puntual.
     */
    public function progreso($id): JsonResponse
    {
        $pedido = Pedido::find($id);

        if (!$pedido) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => new ProgresoPedidoResource($this->progresoService->progresoDe($pedido)),
        ]);
    }

    /**
     * Regenerar las etapas (tareas) de un producto del pedido con la configuración actual del producto.
     * Solo admin (middleware en la ruta). Funciona en cualquier estado del pedido.
     */
    public function regenerarEtapasProducto($id, $productoId): JsonResponse
    {
        $pedido = Pedido::find($id);

        if (!$pedido) {
            return response()->json(['status' => 'error', 'message' => 'Pedido no encontrado'], 404);
        }

        if (!$pedido->productos()->where('productos.id', $productoId)->exists()) {
            return response()->json(['status' => 'error', 'message' => 'El producto no pertenece a este pedido'], 404);
        }

        $cambio = $this->workflowService->regenerarEtapasDeProducto($pedido, (int) $productoId);

        return response()->json([
            'status' => 'success',
            'message' => $cambio ? 'Etapas regeneradas con la última configuración del producto' : 'Las etapas ya estaban al día',
            'data' => ['actualizado' => $cambio, 'estado' => $pedido->refresh()->estado],
        ]);
    }

    /**
     * Completar en un solo pedido HTTP todas las etapas de un producto del pedido
     * (evita mandar una petición por etapa). Devuelve el progreso actualizado.
     */
    public function completarEtapasProducto($id, $productoId): JsonResponse
    {
        /** @var User|null $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser || !$currentUser->isAdminOrEncargado()) {
            return response()->json([
                'status' => 'error',
                'message' => 'No autorizado. Solo administradores o encargados pueden completar todas las etapas del producto.'
            ], 403);
        }

        $pedido = Pedido::find($id);

        if (!$pedido) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado'
            ], 404);
        }

        if (!$pedido->productos()->where('productos.id', $productoId)->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'El producto no pertenece a este pedido'
            ], 404);
        }

        if ($pedido->estado === 'pendiente') {
            return response()->json([
                'status' => 'error',
                'message' => 'El pedido está pendiente; habilitalo para producción antes de completar etapas.'
            ], 422);
        }

        $completadas = $this->workflowService->completarEtapasDeProducto($pedido, (int) $productoId, Auth::id());

        $pedido->refresh();

        return response()->json([
            'status' => 'success',
            'message' => $completadas > 0
                ? "Se completaron {$completadas} etapa(s) del producto"
                : 'El producto ya tenía todas sus etapas completadas',
            'data' => [
                'completadas' => $completadas,
                'estado' => $pedido->estado,
                'progreso' => new ProgresoPedidoResource($this->progresoService->progresoDe($pedido)),
            ],
        ]);
    }

    /**
     * Obtener pedidos completados con saldo pendiente de cobro.
     */
    public function completadosPorCobrar(): JsonResponse
    {
        $currentUser = auth()->user();

        $query = Pedido::select('id', 'cliente_id', 'user_id', 'codigo', 'prioridad', 'precio', 'created_at', 'updated_at')
            ->with([
                'cliente:id,nombre_empresa,nombre_cliente,telefono,email',
                'user:id,name',
                'pago',
                'pagos',
                'comentarios:id,pedido_id,user_id,cuerpo,created_at,updated_at',
                'comentarios.user:id,name'
            ])
            ->whereHas('ultimoEstado', function ($q) {
                $q->where('estado', 'completado');
            });

        // Restricción por rol: si es vendedor, solo sus pedidos
        if ($currentUser && $currentUser->role?->slug === 'vendedor') {
            $query->where('user_id', $currentUser->id);
        }

        $pedidos = $query->latest()->get()->filter(function ($pedido) {
            if ($pedido->relationLoaded('cliente') && $pedido->cliente) {
                $pedido->cliente->makeHidden(['total_pedidos', 'saldo_disponible', 'alcanzo_limite']);
            }
            $precio = (float) ($pedido->precio ?? 0);
            $paid = $pedido->pagos ? (float) $pedido->pagos->where('estado', 'pagado')->sum('monto') : 0.0;
            return ($precio - $paid) > 0.001;
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => $pedidos
        ]);
    }

    /**
     * Pedidos completados a los que les faltan datos de envío del cliente.
     * El vendedor ve solo los suyos; el resto de los roles, todos.
     */
    public function completadosSinDatos(PedidoRepository $pedidos): JsonResponse
    {
        $user = Auth::user();
        $vendedorId = $user?->role?->slug === 'vendedor' ? $user->id : null;

        return response()->json([
            'status' => 'success',
            'data' => PedidoSinDatosResource::collection($pedidos->completadosSinDatosEnvio($vendedorId))->resolve(),
        ]);
    }

    /**
     * Obtener pedidos completados y con pago completo listos para despacho (solo admin y encargado).
     */
    public function listosParaDespacho(): JsonResponse
    {
        /** @var User|null $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser || (!$currentUser->isAdminOrEncargado() && !$currentUser->isVendedor())) {
            return response()->json([
                'status' => 'error',
                'message' => 'No autorizado. Solo administradores, encargados o vendedores pueden acceder al módulo de despacho.'
            ], 403);
        }

        $query = Pedido::select('id', 'cliente_id', 'user_id', 'codigo', 'prioridad', 'fecha_entrega', 'precio', 'comentario', 'tipo_pago', 'tipo', 'origen', 'tiendanube_order_id', 'mercadolibre_order_id', 'mercadolibre_pack_id', 'canal_marketing', 'pedido_origen_id', 'motivo_reposicion', 'created_at', 'updated_at')
            ->withExists('remito') // remito_exists: el botón dice "Generar" o "Descargar" según esto
            ->with([
                'pedidoOrigen:id,codigo',
                'cliente:id,nombre_empresa,nombre_cliente,telefono,email,dni,direccion,localidad,provincia,cp,observaciones',
                'user:id,name',
                'productos',
                'productos.imagenPrincipal',
                'imagenPrincipal',
                'imagenes',
                'pago',
                'pagos',
                'comentarios:id,pedido_id,user_id,cuerpo,created_at,updated_at',
                'comentarios.user:id,name',
                'comentarios.imagenes:id,comentario_id,url',
            ])
            ->whereHas('ultimoEstado', function ($q) {
                $q->where('estado', 'completado');
            });

        // Restricción por rol: si es vendedor, solo ve sus propios pedidos listos para despacho
        if ($currentUser->isVendedor()) {
            $query->where('user_id', $currentUser->id);
        }

        $isEncargado = in_array($currentUser->role?->slug, ['encargado', 'encargada'], true);

        $pedidos = $query->latest()->get()->filter(function ($pedido) {
            $precio = (float) ($pedido->precio ?? 0);
            $paid = $pedido->pagos ? (float) $pedido->pagos->where('estado', 'pagado')->sum('monto') : 0.0;
            return $precio > 0 && ($precio - $paid) <= 0.001;
        })->values();

        $pedidos->each(function ($pedido) use ($isEncargado) {
            if ($pedido->relationLoaded('cliente') && $pedido->cliente) {
                $pedido->cliente->makeHidden(['total_pedidos', 'saldo_disponible', 'alcanzo_limite']);
            }
            if ($pedido->relationLoaded('comentarios')) {
                $pedido->comentarios->makeHidden(['pedido_id', 'user_id']);
            }
            if ($isEncargado) {
                // Preservar estado_pago = 'pagado' pero ocultar montos sensibles para encargada
                $pedido->makeHidden(['precio', 'monto_pagado', 'saldo_pendiente', 'porcentaje_pagado', 'pagos', 'pago']);
            }
        });

        return response()->json([
            'status' => 'success',
            'data' => $pedidos
        ]);
    }
}
