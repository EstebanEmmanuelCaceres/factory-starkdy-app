<?php

namespace App\Console\Commands;

use App\Models\Producto;
use App\Services\TiendanubeClient;
use App\Services\TiendanubeProductImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sincroniza todo el catálogo de productos desde la API de Tiendanube.
 * Vincula por tiendanube_product_id o tiendanube_handle (ideal para enlazar productos importados por CSV).
 */
class TiendanubeSincronizarProductos extends Command
{
    protected $signature = 'tiendanube:sincronizar-productos
        {--por-pagina=100 : productos por página de la API (máx. 200)}
        {--reemplazar : Dar de baja lógica los productos locales que no estén en Tiendanube}
        {--incluir-ocultos : Importar también productos no publicados}';

    protected $description = 'Sincroniza el catálogo completo de productos y variantes desde la API de Tiendanube';

    private const MAX_PAGINAS = 50;

    public function handle(TiendanubeClient $client, TiendanubeProductImporter $importer): int
    {
        $porPagina = min(200, max(1, (int) $this->option('por-pagina')));
        $soloVisibles = !$this->option('incluir-ocultos');
        $importadosIds = [];
        $totalVariantes = 0;
        $omitidos = 0;
        $errores = 0;

        for ($pagina = 1; $pagina <= self::MAX_PAGINAS; $pagina++) {
            $productos = $client->productos($pagina, $porPagina);

            foreach ($productos as $payload) {
                try {
                    $producto = $importer->importarDesdeApi($payload, $soloVisibles);
                    if (!$producto) {
                        $omitidos++;
                        continue;
                    }
                    $importadosIds[] = $producto->id;
                    $totalVariantes += $producto->variantes->count();
                } catch (Throwable $e) {
                    $errores++;
                    Log::error('Tiendanube: error sincronizando producto', [
                        'producto' => $payload['id'] ?? null,
                        'error' => $e->getMessage(),
                    ]);
                    $this->warn('Producto ' . ($payload['id'] ?? '?') . ': ' . $e->getMessage());
                }
            }

            if (count($productos) < $porPagina) {
                break;
            }
        }

        $bajas = 0;
        if ($this->option('reemplazar') && $errores === 0 && !empty($importadosIds)) {
            $bajas = Producto::whereNotIn('id', $importadosIds)->delete();
        }

        $this->info(sprintf(
            'Catálogo Tiendanube: %d productos sincronizados (%d variantes), %d omitidos, %d dados de baja, %d errores.',
            count($importadosIds),
            $totalVariantes,
            $omitidos,
            $bajas,
            $errores
        ));

        return $errores > 0 ? self::FAILURE : self::SUCCESS;
    }
}
