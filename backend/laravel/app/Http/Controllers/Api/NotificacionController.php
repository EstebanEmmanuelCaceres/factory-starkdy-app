<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListarNotificacionesRequest;
use App\Http\Resources\NotificacionResource;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoints del buzón de notificaciones del usuario autenticado.
 */
class NotificacionController extends Controller
{
    public function __construct(
        private readonly NotificacionService $notificaciones
    ) {
    }

    /**
     * GET /api/notificaciones
     */
    public function index(ListarNotificacionesRequest $request): JsonResponse
    {
        $filtros = $request->filtros();
        $resultado = $this->notificaciones->listarParaUsuario(
            $request->user(),
            $filtros['limit'],
            $filtros['solo_no_leidas']
        );

        return response()->json([
            'status' => 'success',
            'data' => NotificacionResource::collection($resultado['notificaciones'])->resolve($request),
            'meta' => [
                'no_leidas' => $resultado['no_leidas'],
                'tipos_habilitados' => $resultado['tipos_habilitados'],
            ],
        ]);
    }

    /**
     * GET /api/notificaciones/no-leidas
     * Endpoint liviano para actualizar el contador de pestaña y campana sin traer el listado.
     */
    public function noLeidas(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'status' => 'success',
            'data' => [
                'no_leidas' => $this->notificaciones->contarNoLeidas($user),
                'tipos_habilitados' => $this->notificaciones->tiposHabilitadosParaUsuario($user),
            ],
        ]);
    }

    /**
     * PATCH /api/notificaciones/{id}/leer
     */
    public function marcarLeida(Request $request, int $id): JsonResponse
    {
        $entrega = $this->notificaciones->marcarLeida($request->user(), $id);

        if (!$entrega) {
            return response()->json([
                'status' => 'error',
                'message' => 'Notificación no encontrada.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => (new NotificacionResource($entrega))->resolve($request),
            'meta' => [
                'no_leidas' => $this->notificaciones->contarNoLeidas($request->user()),
            ],
        ]);
    }

    /**
     * PATCH /api/notificaciones/leer-todas
     */
    public function marcarTodasLeidas(Request $request): JsonResponse
    {
        $actualizadas = $this->notificaciones->marcarTodasLeidas($request->user());

        return response()->json([
            'status' => 'success',
            'data' => [
                'actualizadas' => $actualizadas,
                'no_leidas' => 0,
            ],
        ]);
    }
}
