<?php

namespace App\Providers;

use App\Mcp\Support\TokenMcp;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Un token del MCP sirve solo en el endpoint MCP, y uno de la app no sirve ahí
        Sanctum::authenticateAccessTokensUsing(
            fn($token, bool $valido) => $valido && TokenMcp::permitidoEn($token, request())
        );
    }
}
