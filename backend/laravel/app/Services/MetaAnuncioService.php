<?php

namespace App\Services;

use App\Models\LeadAtribucion;
use App\Models\MetaAnuncio;
use App\Models\MetaCampania;
use App\Models\Pedido;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sincroniza anuncios y campañas de Meta Ads hacia las tablas locales.
 */
class MetaAnuncioService
{
    public function __construct(
        private readonly MetaMarketingClient $client,
    ) {}

    /**
     * Devuelve el anuncio desde la base si ya existe; si no, lo consulta a Meta
     * y hace upsert de la campaña y el anuncio.
     */
    public function asegurarAnuncio(string $adId): ?MetaAnuncio
    {
        $adId = trim($adId);
        if ($adId === '') {
            return null;
        }

        $existente = MetaAnuncio::find($adId);
        if ($existente !== null) {
            return $existente;
        }

        if (!$this->client->estaConfigurado()) {
            return null;
        }

        $datos = $this->client->anuncio($adId);
        if ($datos === null || empty($datos['id'])) {
            return null;
        }

        return $this->upsertDesdeApi($datos);
    }

    /**
     * Sincroniza todos los anuncios de la cuenta con sus campañas.
     * Acepta un callback opcional para pasos posteriores (ej. propagar campaña a pedidos).
     *
     * @param  (callable(MetaAnuncio): void)|null  $despuesDeUpsert
     */
    public function sincronizarCatalogo(?callable $despuesDeUpsert = null): int
    {
        if (!$this->client->estaConfigurado()) {
            return 0;
        }

        $anuncios = $this->client->anunciosDeCuenta();
        $sincronizados = 0;

        foreach ($anuncios as $datos) {
            if (empty($datos['id'])) {
                continue;
            }

            try {
                $anuncio = $this->upsertDesdeApi($datos);
                if ($despuesDeUpsert !== null) {
                    $despuesDeUpsert($anuncio);
                }
                $sincronizados++;
            } catch (Throwable $e) {
                Log::warning('Meta: no se pudo sincronizar un anuncio puntual', [
                    'ad_id' => $datos['id'] ?? null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sincronizados;
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function upsertDesdeApi(array $datos): MetaAnuncio
    {
        $campaniaId = null;

        if (!empty($datos['campaign']) && is_array($datos['campaign']) && !empty($datos['campaign']['id'])) {
            $campania = $datos['campaign'];
            $campaniaId = (string) $campania['id'];

            MetaCampania::updateOrCreate(
                ['id' => $campaniaId],
                [
                    'nombre' => (string) ($campania['name'] ?? $campaniaId),
                    'objetivo' => isset($campania['objective']) ? (string) $campania['objective'] : null,
                    'estado' => isset($campania['effective_status']) ? (string) $campania['effective_status'] : null,
                ]
            );
        }

        $adset = is_array($datos['adset'] ?? null) ? $datos['adset'] : [];

        $anuncio = MetaAnuncio::updateOrCreate(
            ['id' => (string) $datos['id']],
            [
                'nombre' => (string) ($datos['name'] ?? $datos['id']),
                'adset_id' => isset($adset['id']) ? (string) $adset['id'] : null,
                'adset_nombre' => isset($adset['name']) ? (string) $adset['name'] : null,
                'meta_campania_id' => $campaniaId,
                'estado' => isset($datos['effective_status']) ? (string) $datos['effective_status'] : null,
            ]
        );

        if ($anuncio->meta_campania_id !== null) {
            $this->propagarCampaniaAPedidos($anuncio);
        }

        return $anuncio;
    }

    private function propagarCampaniaAPedidos(MetaAnuncio $anuncio): void
    {
        $atribucionIds = LeadAtribucion::where('meta_ad_id', $anuncio->id)->pluck('id');
        if ($atribucionIds->isEmpty()) {
            return;
        }

        Pedido::whereIn('lead_atribucion_id', $atribucionIds)
            ->where(function ($q): void {
                $q->whereNull('atribucion_tipo')
                    ->orWhere('atribucion_tipo', '!=', 'manual');
            })
            ->where(function ($q) use ($anuncio): void {
                $q->whereNull('meta_campania_id')
                    ->orWhere('meta_campania_id', '!=', $anuncio->meta_campania_id);
            })
            ->update(['meta_campania_id' => $anuncio->meta_campania_id]);
    }
}
