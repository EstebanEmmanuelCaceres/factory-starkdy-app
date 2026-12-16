<?php

namespace App\Console\Commands;

use App\Services\MercadoLibreTokenService;
use Illuminate\Console\Command;
use Throwable;

class MercadoLibreRenovarToken extends Command
{
    protected $signature = 'mercadolibre:renovar-token';

    protected $description = 'Renueva el access token OAuth de la cuenta activa de Mercado Libre';

    public function handle(MercadoLibreTokenService $tokenService): int
    {
        $cuenta = $tokenService->obtenerCuentaActiva();
        if (!$cuenta) {
            $this->error('No hay ninguna cuenta activa de Mercado Libre conectada.');

            return self::FAILURE;
        }

        try {
            $cuenta = $tokenService->renovarCuenta($cuenta);
            $expira = $cuenta->expires_at?->toDateTimeString() ?? 'N/A';
            $nickname = $cuenta->nickname ?: $cuenta->ml_user_id;

            $this->info("Token de Mercado Libre renovado para {$nickname} (ml_user_id {$cuenta->ml_user_id}). Próximo vencimiento: {$expira}");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Error al renovar el token de Mercado Libre: ' . $e->getMessage());

            return self::FAILURE;
        }
    }
}
