<?php

namespace App\Console\Commands;

use App\Models\Cliente;
use App\Services\TelefonoNormalizer;
use Illuminate\Console\Command;

class NormalizarTelefonosClientes extends Command
{
    protected $signature = 'clientes:normalizar-telefonos';

    protected $description = 'Normaliza a formato E.164 el teléfono de todos los clientes existentes';

    public function handle(): int
    {
        $procesados = 0;
        $actualizados = 0;
        $sinNormalizar = 0;

        Cliente::withTrashed()->chunkById(200, function ($clientes) use (&$procesados, &$actualizados, &$sinNormalizar): void {
            foreach ($clientes as $cliente) {
                $procesados++;
                $normalizado = TelefonoNormalizer::normalizar($cliente->telefono);

                if ($normalizado === null) {
                    $sinNormalizar++;
                }

                if ($cliente->telefono_e164 !== $normalizado) {
                    $cliente->telefono_e164 = $normalizado;
                    $cliente->saveQuietly();
                    $actualizados++;
                }
            }
        });

        $this->info("Clientes procesados: {$procesados}. Actualizados: {$actualizados}. Sin normalizar: {$sinNormalizar}.");

        return self::SUCCESS;
    }
}
