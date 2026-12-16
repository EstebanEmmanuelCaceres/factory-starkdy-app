<?php

namespace App\Console\Commands;

use App\Services\MercadoLibreClient;
use App\Services\MercadoLibreOrderImporter;
use App\Services\MercadoLibreTokenService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Trae de Mercado Libre las órdenes recientes en las últimas horas y crea/actualiza los pedidos faltantes.
 * Corre cada 30 minutos como respaldo desde el scheduler (routes/console.php).
 */
class MercadoLibreSincronizar extends Command
{
    protected $signature = 'mercadolibre:sincronizar
        {--horas=24 : ventana hacia atrás, en horas (usar un valor grande para recuperar ventas viejas)}
        {--por-pagina=50 : órdenes por página de la API (máx. 50)}';

    protected $description = 'Importa las ventas pagadas de Mercado Libre que todavía no están en el sistema';

    private const MAX_PAGINAS = 50;

    public function handle(
        MercadoLibreTokenService $tokenService,
        MercadoLibreClient $client,
        MercadoLibreOrderImporter $importer
    ): int {
        $cuenta = $tokenService->obtenerCuentaActiva();
        if (!$cuenta) {
            $this->error('No hay ninguna cuenta activa de Mercado Libre conectada.');

            return self::FAILURE;
        }

        $desde = now()->subHours(max(1, (int) $this->option('horas')));
        $porPagina = min(50, max(1, (int) $this->option('por-pagina')));
        $conteo = ['creada' => 0, 'existente' => 0, 'cancelada' => 0, 'ignorada' => 0, 'error' => 0];

        for ($pagina = 0; $pagina < self::MAX_PAGINAS; $pagina++) {
            $offset = $pagina * $porPagina;
            $respuesta = $client->listarOrdenesRecientes($cuenta->ml_user_id, $desde, $offset, $porPagina, $cuenta);
            $ordenes = isset($respuesta['results']) && is_array($respuesta['results'])
                ? $respuesta['results']
                : $respuesta;

            foreach ($ordenes as $orden) {
                if (!is_array($orden)) {
                    continue;
                }

                try {
                    $resultado = $importer->sincronizar($orden, $cuenta);
                    if (array_key_exists($resultado, $conteo)) {
                        $conteo[$resultado]++;
                    } else {
                        $conteo['ignorada']++;
                    }
                } catch (Throwable $e) {
                    $conteo['error']++;
                    Log::error('MercadoLibre: no se pudo importar la orden', [
                        'orden' => $orden['id'] ?? null,
                        'error' => $e->getMessage(),
                    ]);
                    $this->warn('Orden ' . ($orden['id'] ?? '?') . ': ' . $e->getMessage());
                }
            }

            if (count($ordenes) < $porPagina) {
                break;
            }

            if ($pagina === self::MAX_PAGINAS - 1) {
                Log::warning('MercadoLibre: se alcanzó el tope de páginas al sincronizar, pueden quedar órdenes sin procesar', [
                    'max_paginas' => self::MAX_PAGINAS,
                    'por_pagina' => $porPagina,
                    'desde' => $desde->toAtomString(),
                ]);
                $this->warn('Se alcanzó el tope de ' . self::MAX_PAGINAS . ' páginas; pueden quedar órdenes sin sincronizar.');
            }
        }

        $this->info(sprintf(
            'Mercado Libre: %d nuevas, %d ya existentes, %d canceladas, %d ignoradas (sin pagar), %d con error',
            $conteo['creada'],
            $conteo['existente'],
            $conteo['cancelada'],
            $conteo['ignorada'],
            $conteo['error']
        ));

        return $conteo['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
