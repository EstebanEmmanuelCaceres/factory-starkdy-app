<?php

namespace App\Console\Commands;

use App\Services\MercadoLibreTokenService;
use Illuminate\Console\Command;
use Throwable;

class MercadoLibreConectar extends Command
{
    protected $signature = 'mercadolibre:conectar {code : código de autorización OAuth de Mercado Libre}';

    protected $description = 'Conecta una cuenta de Mercado Libre intercambiando un código OAuth manualmente';

    public function handle(MercadoLibreTokenService $tokenService): int
    {
        $code = trim((string) $this->argument('code'));

        try {
            $cuenta = $tokenService->intercambiarCodigo($code, null, false);

            $expira = $cuenta->expires_at?->toDateTimeString() ?? 'N/A';
            $nickname = $cuenta->nickname ?: '(sin nickname)';
            $this->info("Cuenta Mercado Libre conectada: {$nickname} (ml_user_id {$cuenta->ml_user_id}, vence {$expira})");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('No se pudo conectar Mercado Libre: ' . $e->getMessage());

            return self::FAILURE;
        }
    }
}
