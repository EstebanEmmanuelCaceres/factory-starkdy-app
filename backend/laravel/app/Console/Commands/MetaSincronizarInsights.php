<?php

namespace App\Console\Commands;

use App\Models\MetaInsightDiario;
use App\Services\MetaMarketingClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Sincroniza métricas diarias (gasto, impresiones, clics, conversaciones iniciadas)
 * por anuncio desde Meta Marketing API.
 */
class MetaSincronizarInsights extends Command
{
    private const TIMEZONE = 'America/Argentina/Buenos_Aires';

    protected $signature = 'meta:sincronizar-insights
        {--desde= : Fecha inicial YYYY-MM-DD (por defecto hace 2 días en hora Argentina)}
        {--hasta= : Fecha final YYYY-MM-DD (por defecto hoy en hora Argentina)}';

    protected $description = 'Sincroniza métricas diarias de gasto e interacciones desde Meta Marketing API';

    public function handle(MetaMarketingClient $client): int
    {
        if (!$client->estaConfigurado()) {
            $this->warn('Meta Marketing API no está configurada (faltan META_SYSTEM_USER_TOKEN y/o META_AD_ACCOUNT_ID).');

            return self::SUCCESS;
        }

        $hoy = Carbon::now(self::TIMEZONE);
        $desdeOpt = $this->option('desde');
        $hastaOpt = $this->option('hasta');

        $desde = is_string($desdeOpt) && $desdeOpt !== ''
            ? Carbon::parse($desdeOpt, self::TIMEZONE)->toDateString()
            : $hoy->copy()->subDays(2)->toDateString();

        $hasta = is_string($hastaOpt) && $hastaOpt !== ''
            ? Carbon::parse($hastaOpt, self::TIMEZONE)->toDateString()
            : $hoy->toDateString();

        $filas = $client->insights($desde, $hasta);

        if ($filas === []) {
            $this->info("Meta Insights ({$desde} a {$hasta}): sin filas para sincronizar.");

            return self::SUCCESS;
        }

        $ahora = now();
        $lote = array_map(fn (array $fila): array => [
            'fecha' => $fila['fecha'],
            'meta_ad_id' => $fila['meta_ad_id'],
            'gasto' => $fila['gasto'],
            'moneda' => $fila['moneda'],
            'impresiones' => $fila['impresiones'],
            'clics' => $fila['clics'],
            'conversaciones_iniciadas' => $fila['conversaciones_iniciadas'],
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ], $filas);

        MetaInsightDiario::upsert(
            $lote,
            ['fecha', 'meta_ad_id'],
            ['gasto', 'moneda', 'impresiones', 'clics', 'conversaciones_iniciadas', 'updated_at']
        );

        $total = count($lote);
        $this->info("Meta Insights ({$desde} a {$hasta}): {$total} registros sincronizados.");

        return self::SUCCESS;
    }
}
