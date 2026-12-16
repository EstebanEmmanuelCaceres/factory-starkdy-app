<?php

namespace App\Mcp\Support;

use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Reglas de los tokens del conector MCP. Son tokens de Sanctum con un único permiso: 'mcp:leer'.
 *
 * Las rutas de la API solo piden estar autenticado y no miran los permisos del token, así que la
 * separación se hace al validar el token (ver AppServiceProvider): uno del MCP sirve únicamente en
 * el endpoint MCP, y uno de la app no sirve en el MCP.
 */
final class TokenMcp
{
    public const PERMISO = 'mcp:leer';

    /** Bajo /api a propósito: en el VPS, Caddy solo manda /api/* a Laravel */
    public const RUTA = 'api/mcp';

    public static function es(mixed $token): bool
    {
        // Comparación literal: can() daría true para los tokens de la app, que tienen '*'
        return $token instanceof PersonalAccessToken
            && in_array(self::PERMISO, $token->abilities ?? [], true);
    }

    public static function permitidoEn(PersonalAccessToken $token, Request $request): bool
    {
        return self::es($token) === $request->is(self::RUTA);
    }
}
