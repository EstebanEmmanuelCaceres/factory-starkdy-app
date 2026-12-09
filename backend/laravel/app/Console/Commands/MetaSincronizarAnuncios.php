<?php

namespace App\Console\Commands;

use App\Services\MetaAnuncioService;
use App\Services\MetaMarketingClient;
use Illuminate\Console\Command;

/**
 * Sincroniza el catálogo completo de anuncios y campañas de Meta Ads.
 */
class MetaSincronizarAnuncios extends Command
{
    protected $signature = 'meta:sincronizar-anuncios';

    protected $description = 'Sincroniza el catálogo de anuncios y campañas desde Meta Marketing API';

    public function handle(MetaMarketingClient $client, MetaAnuncioService $service): int
    {
        if (!$client->estaConfigurado()) {
            $this->warn('Meta Marketing API no está configurada (faltan META_SYSTEM_USER_TOKEN y/o META_AD_ACCOUNT_ID).');

            return self::SUCCESS;
        }

        $total = $service->sincronizarCatalogo();

        $this->info("Meta Ads: {$total} anuncios sincronizados.");

        return self::SUCCESS;
    }
}
