<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ActualizarNotificacionConfigRequest;
use App\Http\Requests\ActualizarNotificacionRoleConfigRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;

/**
 * Administración de qué tipos de notificaciones recibe cada rol y usuario (solo admin).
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
     * PATCH /api/admin/notificaciones/configuracion/roles/{role}
     */
    public function updateRol(ActualizarNotificacionRoleConfigRequest $request, Role $role): JsonResponse
    {
        $rol = $this->notificaciones->actualizarConfiguracionRol(
            $role,
            $request->configuracionNormalizada()
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Configuración de notificaciones del rol actualizada.',
            'data' => $rol,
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

    /**
     * DELETE /api/admin/notificaciones/configuracion/usuarios/{user}/overrides
     */
    public function resetOverridesUsuario(User $user): JsonResponse
    {
        $usuario = $this->notificaciones->restablecerOverridesUsuario($user);

        return response()->json([
            'status' => 'success',
            'message' => 'Overrides de notificaciones del usuario restablecidos.',
            'data' => $usuario,
        ]);
    }
}
