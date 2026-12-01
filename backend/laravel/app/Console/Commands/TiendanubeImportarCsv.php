<?php

namespace App\Console\Commands;

use App\Models\Producto;
use App\Services\TiendanubeProductImporter;
use Illuminate\Console\Command;

class TiendanubeImportarCsv extends Command
{
    protected $signature = 'tiendanube:importar-csv
        {archivo : Ruta al archivo CSV exportado de Tiendanube}
        {--reemplazar : Dar de baja lógica los productos activos que no estén en el CSV}
        {--incluir-ocultos : Importar también productos marcados como Oculto / Mostrar en tienda = NO}';

    protected $description = 'Importa productos y sus variantes/permutaciones desde un CSV exportado de Tiendanube';

    public function handle(TiendanubeProductImporter $importer): int
    {
        $ruta = (string) $this->argument('archivo');
        if (!is_file($ruta) || !is_readable($ruta)) {
            $this->error("No se puede leer el archivo: {$ruta}");

            return self::FAILURE;
        }

        $raw = file_get_contents($ruta);
        if ($raw === false) {
            $this->error("No se pudo abrir el archivo: {$ruta}");

            return self::FAILURE;
        }

        // Quitar BOM UTF-8 si existe y normalizar archivos ISO-8859-1 / Windows-1252 a UTF-8
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if ($raw === '') {
            $this->error('El archivo CSV está vacío.');

            return self::FAILURE;
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            $this->error("No se pudo abrir el archivo: {$ruta}");

            return self::FAILURE;
        }
        fwrite($handle, $raw);
        rewind($handle);

        // Detectar delimitador (; en exportaciones estándar de Tiendanube)
        $primeraLinea = fgets($handle);
        if ($primeraLinea === false) {
            fclose($handle);
            $this->error('El archivo CSV está vacío.');

            return self::FAILURE;
        }
        $delimitador = substr_count($primeraLinea, ';') >= substr_count($primeraLinea, ',') ? ';' : ',';

        rewind($handle);
        $cabeceras = fgetcsv($handle, 0, $delimitador);
        if (!is_array($cabeceras) || empty($cabeceras)) {
            fclose($handle);
            $this->error('No se pudieron leer las cabeceras del CSV.');

            return self::FAILURE;
        }
        $cabeceras = array_map(fn ($c) => trim((string) $c), $cabeceras);

        if (!in_array('Identificador de URL', $cabeceras, true)) {
            fclose($handle);
            $this->error('El CSV no parece ser una exportación de Tiendanube (falta la columna "Identificador de URL").');

            return self::FAILURE;
        }

        // Agrupar filas por Identificador de URL conservando el orden
        $grupos = [];
        while (($fila = fgetcsv($handle, 0, $delimitador)) !== false) {
            if ($fila === [null] || count($fila) === 0) {
                continue;
            }
            $asociativa = [];
            foreach ($cabeceras as $idx => $col) {
                $asociativa[$col] = isset($fila[$idx]) ? (string) $fila[$idx] : '';
            }
            $slug = trim($asociativa['Identificador de URL'] ?? '');
            if ($slug === '') {
                continue;
            }
            $grupos[$slug][] = $asociativa;
        }
        fclose($handle);

        $soloVisibles = !$this->option('incluir-ocultos');
        $importadosIds = [];
        $totalVariantes = 0;
        $omitidos = 0;

        foreach ($grupos as $slug => $filas) {
            $producto = $importer->importarGrupoCsv($filas, $soloVisibles);
            if (!$producto) {
                $omitidos++;
                continue;
            }
            $importadosIds[] = $producto->id;
            $totalVariantes += $producto->variantes->count();
        }

        $bajas = 0;
        if ($this->option('reemplazar')) {
            if (!empty($importadosIds)) {
                $bajas = Producto::whereNotIn('id', $importadosIds)->delete();
            } else {
                $this->warn('No se importó ningún producto; se omitió --reemplazar para evitar dar de baja todo el catálogo.');
            }
        }

        $this->info(sprintf(
            'Importación finalizada: %d productos importados (%d variantes), %d omitidos (ocultos), %d dados de baja lógica.',
            count($importadosIds),
            $totalVariantes,
            $omitidos,
            $bajas
        ));

        return self::SUCCESS;
    }
}
