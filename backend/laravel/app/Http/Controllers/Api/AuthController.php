<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private readonly NotificacionService $notificacionService
    ) {
    }
    /**
     * Iniciar sesión y obtener token de acceso.
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required'    => 'El correo electrónico es obligatorio.',
            'email.email'       => 'El formato del correo no es válido.',
            'password.required' => 'La contraseña es obligatoria.',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        // Revocar tokens anteriores (opcional — un token activo por usuario)
        $user->tokens()->delete();

        $token = $user->createToken('factory-app-token')->plainTextToken;

        return response()->json([
            'message' => 'Sesión iniciada correctamente.',
            'user'    => $this->formatUser($user, true),
            'token'   => $token,
        ]);
    }

    /**
     * Registrar un nuevo usuario con el rol 'user'.
     */
    public function register(Request $request): JsonResponse
    {
        $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'min:8'],
        ], [
            'name.required'     => 'El nombre es obligatorio.',
            'email.required'    => 'El correo electrónico es obligatorio.',
            'email.email'       => 'El formato del correo no es válido.',
            'email.unique'      => 'Este correo electrónico ya está registrado.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min'      => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        $userRole = Role::where('slug', 'operario')->orWhere('name', 'operario')->first();

        if (! $userRole) {
            $userRole = Role::create(['name' => 'Operario', 'slug' => 'operario']);
        }

        $user = User::create([
            'name'     => $request->name,
            'email'    => $request->email,
            'password' => Hash::make($request->password),
            'role_id'  => $userRole->id,
        ]);

        $token = $user->createToken('factory-app-token')->plainTextToken;

        return response()->json([
            'message' => 'Usuario registrado correctamente.',
            'user'    => $this->formatUser($user, true),
            'token'   => $token,
        ], 201);
    }

    /**
     * Cerrar sesión y revocar el token actual.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Sesión cerrada exitosamente.',
        ]);
    }

    /**
     * Obtener datos del usuario autenticado.
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $this->formatUser($request->user(), true),
        ]);
    }

    /**
     * Obtener todos los usuarios de la base de datos.
     */
    public function users(): JsonResponse
    {
        $users = User::with('role')->get();

        return response()->json([
            'users' => $users->map(fn($user) => $this->formatUser($user)),
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    private function formatUser(User $user, bool $incluirNotificaciones = false): array
    {
        $data = [
            'id'         => $user->id,
            'name'       => $user->name,
            'email'      => $user->email,
            'role_id'    => $user->role_id,
            'role'       => $user->role?->slug,
            'role_label' => $user->role?->name ?? 'Desconocido',
            'created_at' => $user->created_at?->toDateString(),
        ];

        if ($incluirNotificaciones) {
            $data['notificaciones_habilitadas'] = $this->notificacionService->tiposHabilitadosParaUsuario($user);
        }

        return $data;
    }
}
