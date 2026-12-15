<?php

use App\Http\Middleware\AutenticarMcp;
use App\Mcp\Servers\ErpServer;
use App\Mcp\Support\TokenMcp;
use Laravel\Mcp\Facades\Mcp;

// Conector MCP de solo lectura para Claude. Los tokens se crean con `php artisan mcp:token crear`.
Mcp::web('/' . TokenMcp::RUTA, ErpServer::class)
    ->middleware([AutenticarMcp::class, 'throttle:60,1'])
    ->name('mcp.erp');
