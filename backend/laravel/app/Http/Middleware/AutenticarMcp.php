<?php

namespace App\Http\Middleware;

use App\Mcp\Support\TokenMcp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acceso al endpoint MCP: token de Sanctum con permiso 'mcp:leer' cuyo dueño siga siendo administrador.
 * Responde siempre 401/403 en JSON ('auth:sanctum' puede redirigir a una ruta de login que acá no existe).
 */
class AutenticarMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = Auth::guard('sanctum')->user();

        if (! $usuario || ! TokenMcp::es($usuario->currentAccessToken())) {
            return response()->json(['message' => 'Falta un token MCP válido.'], 401);
        }
        if (! $usuario->isAdmin()) {
            return response()->json(['message' => 'El dueño del token ya no es administrador.'], 403);
        }

        Auth::shouldUse('sanctum');

        return $next($request);
    }
}
