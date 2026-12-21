<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ActualizarNotificacionConfigRequest;
use App\Models\User;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;

/**
 * Administración de qué tipos de notificaciones recibe cada usuario (solo admin).
 */
class NotificacionConfigController extends Controller
{
    public function __construct(
        private readonly NotificacionService $notificaciones
    ) {
    }

    /**
     * GET /api/admin/notificaciones/configuracion
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->notificaciones->listarConfiguracionUsuarios(),
        ]);
    }

    /**
     * PATCH /api/admin/notificaciones/configuracion/usuarios/{user}
     */
    public function updateUsuario(ActualizarNotificacionConfigRequest $request, User $user): JsonResponse
    {
        $usuario = $this->notificaciones->actualizarConfiguracionUsuario(
            $user,
            $request->configuracionNormalizada()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Configuración de notificaciones actualizada.',
            'data' => $usuario,
        ]);
    }
}
