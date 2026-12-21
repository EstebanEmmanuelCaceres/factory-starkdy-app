<?php

use App\Http\Middleware\AutenticarMcp;
use App\Mcp\Servers\ErpServer;
use App\Mcp\Support\TokenMcp;
use Laravel\Mcp\Facades\Mcp;

// Rutas OAuth 2.1 (/.well-known/* y /oauth/register) para Claude.ai / Claude Desktop.
Mcp::oauthRoutes();

// Conector MCP de solo lectura para Claude (acepta OAuth Passport y tokens `mcp:token` de Sanctum).
Mcp::web('/' . TokenMcp::RUTA, ErpServer::class)
    ->middleware([AutenticarMcp::class, 'throttle:60,1'])
    ->name('mcp.erp');
