<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ResponsableEtapa;
use App\Models\User;
use App\Services\PedidoWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\JsonResponse;

class OperarioTaskController extends Controller
{
    protected PedidoWorkflowService $workflowService;

    public function __construct(PedidoWorkflowService $workflowService)
    {
        $this->workflowService = $workflowService;
    }

    /**
     * Listar tareas pendientes asignadas al operario autenticado.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();

        $query = ResponsableEtapa::with([
            'pedido.cliente',
            'pedido.imagenes',
            'pedido.imagenPrincipal',
            'pedido.productos.imagenes',
            'pedido.productos.imagenPrincipal',
            'etapaProducto.producto.imagenes',
            'etapaProducto.producto.imagenPrincipal',
            'etapaProducto.etapa.categorias',
            'etapaProducto.dependencias.etapa',
            'user'
        ])
            ->whereIn('responsables_etapas.estado', ['pendiente', 'en_progreso', 'bloqueada'])
            ->whereHas('pedido.ultimoEstado', function ($q) {
                $q->where('estado', '!=', 'pendiente');
            });

        if ($user && $user->role?->slug === 'encargado') {
            $query->where('responsables_etapas.user_id', $user->id);
        } elseif ($user && !$user->isAdminOrEncargado()) {
            $userCategoryIds = $user->categorias()->pluck('categorias.id')->toArray();

            $query->where(function ($q) use ($user, $userCategoryIds) {
                $q->where('responsables_etapas.user_id', $user->id);

                if (!empty($userCategoryIds)) {
                    $q->orWhereHas('etapaProducto.etapa.categorias', function ($cq) use ($userCategoryIds) {
                        $cq->whereIn('categorias.id', $userCategoryIds);
                    });
                }
            });
        } elseif ($request->filled('user_id')) {
            $targetUser = User::find($request->input('user_id'));
            if ($targetUser) {
                if ($targetUser->role?->slug === 'encargado') {
                    $query->where('responsables_etapas.user_id', $targetUser->id);
                } elseif (!$targetUser->isAdminOrEncargado()) {
                    $targetCategoryIds = $targetUser->categorias()->pluck('categorias.id')->toArray();
                    $query->where(function ($q) use ($targetUser, $targetCategoryIds) {
                        $q->where('responsables_etapas.user_id', $targetUser->id);

                        if (!empty($targetCategoryIds)) {
                            $q->orWhereHas('etapaProducto.etapa.categorias', function ($cq) use ($targetCategoryIds) {
                                $cq->whereIn('categorias.id', $targetCategoryIds);
                            });
                        }
                    });
                }
            }
        }

        if ($request->filled('categoria_id')) {
            $categoriaId = (int) $request->input('categoria_id');
            $query->whereHas('etapaProducto.etapa.categorias', function ($cq) use ($categoriaId) {
                $cq->where('categorias.id', $categoriaId);
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = strtolower((string) $request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        if ($sortBy === 'fecha_entrega') {
            $query
                ->leftJoin('pedidos', 'pedidos.id', '=', 'responsables_etapas.pedido_id')
                ->select('responsables_etapas.*')
                ->orderByRaw('CASE WHEN pedidos.fecha_entrega IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('pedidos.fecha_entrega', $sortDir)
                ->orderBy('responsables_etapas.created_at', 'asc')
                ->orderBy('responsables_etapas.id', 'asc');
        } else {
            $query
                ->orderBy('responsables_etapas.created_at', $sortDir)
                ->orderBy('responsables_etapas.id', 'asc');
        }

        $paginator = null;
        if ($request->filled('per_page')) {
            $perPage = max(1, min(100, (int) $request->input('per_page')));
            $paginator = $query->paginate($perPage);
            $tasks = $paginator->getCollection();
        } else {
            $tasks = $query->get();
        }

        foreach ($tasks as $task) {
            $depsInfo = [];
            $ep = $task->etapaProducto;

            if ($ep) {
                $deps = $ep->dependencias;

                if ($deps && $deps->count() > 0) {
                    foreach ($deps as $dep) {
                        $tareaPrevia = ResponsableEtapa::where('pedido_id', $task->pedido_id)
                            ->where('etapa_producto_id', $dep->id)
                            ->first();

                        $depsInfo[] = [
                            'id' => $dep->id,
                            'nombre' => $dep->etapa->nombre ?? 'Etapa',
                            'estado' => $tareaPrevia ? $tareaPrevia->estado : 'pendiente'
                        ];
                    }
                }
                // Sin dependencias = etapa inicial del producto: no tiene etapas previas
            }

            $task->setAttribute('dependencias_info', $depsInfo);
            // Compatibilidad de estructura: mapear etapa para que contenga producto, categorías y nombre de etapa maestro
            if ($ep) {
                $task->setAttribute('etapa', [
                    'id' => $ep->id,
                    'nombre' => $ep->etapa->nombre ?? '',
                    'orden' => $ep->orden,
                    'producto_id' => $ep->producto_id,
                    'producto' => $ep->producto,
                    'categorias' => $ep->etapa?->categorias
                        ?->map(fn($c) => ['id' => $c->id, 'nombre' => $c->nombre])
                        ->values()
                        ->all() ?? [],
                ]);
            }
        }

        $response = [
            'status' => 'success',
            'data' => $tasks->values(),
        ];

        if ($paginator !== null) {
            $response['meta'] = [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ];
        }

        return response()->json($response);
    }

    /**
     * Puede operar la tarea: admin/encargado/supervisor, quien la tiene asignada,
     * o un usuario con alguna de las categorías de la etapa (misma regla que el listado).
     */
    private function puedeOperarTarea(?User $user, ResponsableEtapa $task): bool
    {
        if (!$user) {
            return false;
        }

        if ($user->isAdminOrEncargado() || (int) $task->user_id === (int) $user->id) {
            return true;
        }

        $userCategoryIds = $user->categorias()->pluck('categorias.id')->toArray();
        if (empty($userCategoryIds)) {
            return $user->isOperator();
        }

        return $task->etapaProducto()
            ->whereHas('etapa.categorias', function ($q) use ($userCategoryIds) {
                $q->whereIn('categorias.id', $userCategoryIds);
            })
            ->exists();
    }

    /**
     * Marcar una tarea como "en_progreso".
     */
    public function start($id): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        $task = ResponsableEtapa::find($id);

        if (!$task || !$this->puedeOperarTarea($user, $task)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tarea no encontrada o no corresponde a tus categorías'
            ], 404);
        }

        // Se decide por las dependencias reales: si estaba 'bloqueada' pero ya se cumplieron, pasa a 'pendiente'
        if ($task->isBlockedByDependencies()) {
            if ($task->estado !== 'bloqueada') {
                $task->update(['estado' => 'bloqueada']);
            }
            return response()->json([
                'status' => 'error',
                'message' => 'Esta tarea se encuentra bloqueada porque requiere que se completen las etapas previas'
            ], 422);
        }

        if ($task->estado !== 'pendiente') {
            return response()->json([
                'status' => 'error',
                'message' => 'La tarea ya se encuentra en progreso o completada'
            ], 422);
        }

        // El operario que la toma queda como responsable (los encargados no se la quedan al operar)
        $assignedUserId = ($user && (empty($task->user_id) || !$user->isAdminOrEncargado())) ? $user->id : null;

        $task = $this->workflowService->iniciarTarea($task, $assignedUserId);

        return response()->json([
            'status' => 'success',
            'message' => 'Tarea iniciada correctamente',
            'data' => $task
        ]);
    }

    /**
     * Marcar una tarea asignada como "completado" e insertar en el historial.
     */
    public function complete(Request $request, $id): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (!$user || (!$user->isAdmin() && !$user->isOperator())) {
            return response()->json([
                'status' => 'error',
                'message' => 'Solo los operarios y administradores pueden completar etapas'
            ], 403);
        }

        $task = ResponsableEtapa::find($id);

        if (!$task) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tarea no encontrada'
            ], 404);
        }

        // Se decide por las dependencias reales: si estaba 'bloqueada' pero ya se cumplieron, pasa a 'pendiente'
        if ($task->isBlockedByDependencies()) {
            if ($task->estado !== 'bloqueada') {
                $task->update(['estado' => 'bloqueada']);
            }
            return response()->json([
                'status' => 'error',
                'message' => 'No puedes completar esta etapa porque requiere que se completen las etapas previas'
            ], 422);
        }

        if ($task->estado === 'completado') {
            return response()->json([
                'status' => 'error',
                'message' => 'La tarea ya ha sido completada anteriormente'
            ], 422);
        }

        // Quien la completa queda como responsable, así aparece en su historial
        $assignedUserId = ($user && (empty($task->user_id) || !$user->isAdminOrEncargado())) ? $user->id : null;

        $task = $this->workflowService->completarTarea($task, $assignedUserId, 'Tarea completada por operario');

        return response()->json([
            'status' => 'success',
            'message' => 'Tarea completada correctamente',
            'data' => [
                'task' => $task
            ]
        ]);
    }

    /**
     * Revertir una tarea completada a "sin completar" (pendiente).
     */
    public function uncomplete(Request $request, $id): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        $task = ResponsableEtapa::find($id);

        if (!$task) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tarea no encontrada'
            ], 404);
        }

        if ($task->estado !== 'completado') {
            return response()->json([
                'status' => 'error',
                'message' => 'Solo se pueden desmarcar tareas que se encuentran completadas'
            ], 422);
        }

        $task->update([
            'fecha_fin' => null,
        ]);

        $task = $this->workflowService->cambiarEstadoTarea(
            $task,
            'pendiente',
            $user?->id,
            'Tarea desmarcada (vuelta a sin completar)'
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Tarea marcada como sin completar',
            'data' => [
                'task' => $task
            ]
        ]);
    }

    /**
     * Consultar el historial de producción del operario autenticado.
     */
    public function historial(Request $request): JsonResponse
    {
        $userId = Auth::id();

        $query = ResponsableEtapa::with([
            'pedido.cliente',
            'pedido.lineas:id,pedido_id,producto_id,cantidad',
            'etapaProducto.producto',
            'etapaProducto.etapa.categorias',
            'user',
        ])
            ->where('user_id', $userId)
            ->where('estado', 'completado');

        if ($request->filled('fecha_desde')) {
            $desde = $request->input('fecha_desde');
            $query->where(function ($q) use ($desde) {
                $q->whereDate('fecha_fin', '>=', $desde)
                    ->orWhere(function ($q2) use ($desde) {
                        $q2->whereNull('fecha_fin')->whereDate('updated_at', '>=', $desde);
                    });
            });
        }

        if ($request->filled('fecha_hasta')) {
            $hasta = $request->input('fecha_hasta');
            $query->where(function ($q) use ($hasta) {
                $q->whereDate('fecha_fin', '<=', $hasta)
                    ->orWhere(function ($q2) use ($hasta) {
                        $q2->whereNull('fecha_fin')->whereDate('updated_at', '<=', $hasta);
                    });
            });
        }

        $historial = $query
            ->orderByRaw('COALESCE(fecha_fin, updated_at) DESC')
            ->orderBy('id', 'desc')
            ->get();

        foreach ($historial as $task) {
            $ep = $task->etapaProducto;
            if ($ep) {
                $task->setAttribute('etapa', [
                    'id' => $ep->id,
                    'etapa_id' => $ep->etapa_id,
                    'nombre' => $ep->etapa->nombre ?? '',
                    'orden' => $ep->orden,
                    'producto_id' => $ep->producto_id,
                    'producto' => $ep->producto,
                    'categorias' => $ep->etapa?->categorias
                        ?->map(fn($c) => ['id' => $c->id, 'nombre' => $c->nombre])
                        ->values()
                        ->all() ?? [],
                ]);

                $cantidadProducto = null;
                if ($task->pedido && $task->pedido->relationLoaded('lineas')) {
                    $sum = (int) $task->pedido->lineas
                        ->where('producto_id', $ep->producto_id)
                        ->sum('cantidad');
                    if ($sum > 0) {
                        $cantidadProducto = $sum;
                    }
                }
                $task->setAttribute('cantidad_producto', $cantidadProducto);
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => $historial
        ]);
    }

    /**
     * Cancelar una tarea iniciada (restablecer a pendiente).
     */
    public function cancel($id): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();
        $task = ResponsableEtapa::find($id);

        if (!$task || !$this->puedeOperarTarea($user, $task)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tarea no encontrada o no corresponde a tus categorías'
            ], 404);
        }

        if ($task->estado !== 'en_progreso') {
            return response()->json([
                'status' => 'error',
                'message' => 'Solo se pueden cancelar tareas que se encuentran en progreso'
            ], 422);
        }

        $estadoAnterior = $task->estado;
        $task->update([
            'estado' => 'pendiente',
            'fecha_inicio' => null,
        ]);

        $this->workflowService->logStateChange($task, $estadoAnterior, 'pendiente', 'Tarea pausada y restablecida a pendiente', $user?->id);
        $this->workflowService->sincronizarEstadoPedido($task->pedido_id);

        return response()->json([
            'status' => 'success',
            'message' => 'Tarea cancelada y restablecida a pendiente',
            'data' => $task
        ]);
    }

    /**
     * Listar las últimas 10 tareas para una categoría seleccionada (disponible para todos los roles).
     */
    public function tasksPorCategoria(Request $request): JsonResponse
    {
        $categoriaId = $request->input('categoria_id');

        if (!$categoriaId) {
            return response()->json([
                'status' => 'success',
                'data' => []
            ]);
        }

        // 1. Obtener los nombres de los usuarios habilitados para esta categoría
        $usuariosHabilitados = User::whereHas('categorias', function ($q) use ($categoriaId) {
            $q->where('categorias.id', $categoriaId);
        })->pluck('name')->toArray();

        // 2. Obtener las últimas 10 tareas pertenecientes a la categoría seleccionada
        $query = ResponsableEtapa::with([
            'pedido.cliente',
            'etapaProducto.producto',
            'etapaProducto.etapa',
            'etapaProducto.dependencias.etapa',
            'user'
        ])
            ->whereIn('estado', ['pendiente'])
            ->whereHas('etapaProducto.etapa.categorias', function ($q) use ($categoriaId) {
                $q->where('categorias.id', $categoriaId);
            })
            ->whereHas('pedido.ultimoEstado', function ($q) {
                $q->where('estado', '!=', 'pendiente');
            });

        $tasks = $query->orderBy('created_at', 'desc')->take(10)->get();

        $formattedTasks = [];

        foreach ($tasks as $task) {
            $ep = $task->etapaProducto;
            $fechaFinEtapaAnterior = null;

            if ($ep) {
                $deps = $ep->dependencias;

                if ($deps && $deps->count() > 0) {
                    $tareaPrevia = ResponsableEtapa::where('pedido_id', $task->pedido_id)
                        ->whereIn('etapa_producto_id', $deps->pluck('id'))
                        ->where('estado', 'completado')
                        ->whereNotNull('fecha_fin')
                        ->orderBy('fecha_fin', 'desc')
                        ->first();

                    if ($tareaPrevia) {
                        $fechaFinEtapaAnterior = $tareaPrevia->fecha_fin;
                    }
                }
            }

            $cliente = $task->pedido?->cliente;
            $nombrePedido = $cliente?->nombre_empresa
                ?: ($cliente?->nombre_cliente
                    ?: ('Pedido #' . $task->pedido_id));

            $formattedTasks[] = [
                'id' => $task->id,
                'pedido_id' => $task->pedido_id,
                'nombre_pedido' => $nombrePedido,
                'nombre_etapa' => $ep?->etapa?->nombre ?? 'N/A',
                'user_asignado' => $task->user?->name ?? 'Sin Asignar',
                'usuarios_habilitados' => $usuariosHabilitados,
                'fecha_fin_etapa_anterior' => $fechaFinEtapaAnterior,
                'estado' => $task->estado,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => $formattedTasks
        ]);
    }
}
