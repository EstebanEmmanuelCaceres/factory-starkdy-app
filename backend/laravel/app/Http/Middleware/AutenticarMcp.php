<?php

namespace App\Http\Middleware;

use App\Mcp\Support\TokenMcp;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Server\Registrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Acceso al endpoint MCP: acepta tanto tokens OAuth 2.1 de Passport (con scope 'mcp:use',
 * usados por Claude.ai / Claude Desktop) como tokens Bearer de Sanctum con permiso 'mcp:leer'
 * (creados con `php artisan mcp:token`, usados por Claude Code). En ambos casos exige que el
 * dueño siga siendo administrador.
 *
 * Responde siempre 401/403 en JSON para que `AddWwwAuthenticateHeader` agregue el header
 * `WWW-Authenticate` con `resource_metadata` y los clientes OAuth puedan descubrir el flujo.
 */
class AutenticarMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Primero Sanctum: Passport::TokenGuard limpia el header Authorization cuando el token
        //    no es un JWT válido, así que si se probara Passport antes rompería los tokens Sanctum.
        $usuarioSanctum = Auth::guard('sanctum')->user();
        if ($usuarioSanctum instanceof User && TokenMcp::es($usuarioSanctum->currentAccessToken())) {
            if (! $usuarioSanctum->isAdmin()) {
                return response()->json(['message' => 'El dueño del token ya no es administrador.'], 403);
            }

            Auth::shouldUse('sanctum');

            return $next($request);
        }

        // 2. OAuth 2.1 vía Passport (guard `api`)
        $usuarioPassport = Auth::guard('api')->user();
        if ($usuarioPassport instanceof User && $usuarioPassport->tokenCan(Registrar::OAUTH_SCOPE)) {
            if (! $usuarioPassport->isAdmin()) {
                return response()->json(['message' => 'El dueño del token ya no es administrador.'], 403);
            }

            Auth::shouldUse('api');

            return $next($request);
        }

        return response()->json(['message' => 'Falta un token MCP válido.'], 401);
    }
}
