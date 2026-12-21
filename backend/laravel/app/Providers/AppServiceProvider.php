<?php

namespace App\Providers;

use App\Mcp\Support\TokenMcp;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Passport;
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

        // OAuth 2.1 (Passport) para conectores MCP externos (Claude.ai / Claude Desktop)
        Passport::authorizationView('oauth.authorize');
        Passport::tokensExpireIn(now()->addDays(15));
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::tokensCan([
            Registrar::OAUTH_SCOPE => 'Consultar el ERP en modo solo lectura (pedidos, producción, saldos y stock)',
        ]);
    }
}
