<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cliente de Meta Marketing API (Graph API).
 * Credenciales en config/services.php → 'meta' (variables META_* del .env).
 */
class MetaMarketingClient
{
    private const CAMPOS_ANUNCIO = 'id,name,effective_status,adset{id,name},campaign{id,name,objective,effective_status}';
    private const CAMPOS_INSIGHTS = 'ad_id,spend,impressions,clicks,actions,account_currency';
    private const ACCION_CONVERSACIONES = 'onsite_conversion.messaging_conversation_started_7d';
    private const CODIGOS_RATE_LIMIT = [17, 80004];
    private const MAX_PAGINAS = 100;

    public function __construct(
        private readonly ?int $rateLimitEsperaMs = null,
    ) {}

    public function estaConfigurado(): bool
    {
        return !empty(config('services.meta.system_user_token'))
            && !empty(config('services.meta.ad_account_id'));
    }

    /**
     * Obtiene un anuncio puntual con su adset y campaña.
     *
     * @return array<string, mixed>|null
     */
    public function anuncio(string $adId): ?array
    {
        if (!$this->estaConfigurado()) {
            return null;
        }

        $adId = trim($adId);
        if ($adId === '') {
            return null;
        }

        return $this->getJson($this->url($adId), [
            'fields' => self::CAMPOS_ANUNCIO,
            'access_token' => $this->token(),
        ]);
    }

    /**
     * Obtiene todos los anuncios de la cuenta publicitaria paginando con paging.next.
     *
     * @return array<int, array<string, mixed>>
     */
    public function anunciosDeCuenta(): array
    {
        if (!$this->estaConfigurado()) {
            return [];
        }

        $adAccountId = ltrim((string) config('services.meta.ad_account_id'), '/');

        return $this->paginar($this->url("{$adAccountId}/ads"), [
            'fields' => self::CAMPOS_ANUNCIO,
            'limit' => 200,
            'access_token' => $this->token(),
        ]);
    }

    /**
     * Obtiene métricas diarias por anuncio entre $desde y $hasta (YYYY-MM-DD),
     * paginando con paging.next y extrayendo conversaciones_iniciadas desde actions.
     *
     * @return array<int, array{
     *     fecha: string,
     *     meta_ad_id: string,
     *     gasto: float,
     *     moneda: string,
     *     impresiones: int,
     *     clics: int,
     *     conversaciones_iniciadas: int
     * }>
     */
    public function insights(string $desde, string $hasta): array
    {
        if (!$this->estaConfigurado()) {
            return [];
        }

        $adAccountId = ltrim((string) config('services.meta.ad_account_id'), '/');
        $filasCrudas = $this->paginar($this->url("{$adAccountId}/insights"), [
            'level' => 'ad',
            'time_increment' => 1,
            'time_range' => json_encode(['since' => $desde, 'until' => $hasta], JSON_THROW_ON_ERROR),
            'fields' => self::CAMPOS_INSIGHTS,
            'limit' => 500,
            'access_token' => $this->token(),
        ]);

        $resultado = [];

        foreach ($filasCrudas as $fila) {
            if (empty($fila['ad_id'])) {
                continue;
            }

            $moneda = strtoupper(substr((string) ($fila['account_currency'] ?? 'ARS'), 0, 3));

            $resultado[] = [
                'fecha' => (string) ($fila['date_start'] ?? $desde),
                'meta_ad_id' => (string) $fila['ad_id'],
                'gasto' => (float) ($fila['spend'] ?? 0),
                'moneda' => $moneda !== '' ? $moneda : 'ARS',
                'impresiones' => (int) ($fila['impressions'] ?? 0),
                'clics' => (int) ($fila['clicks'] ?? 0),
                'conversaciones_iniciadas' => self::extraerConversacionesIniciadas($fila['actions'] ?? []),
            ];
        }

        return $resultado;
    }

    public static function extraerConversacionesIniciadas(mixed $actions): int
    {
        if (!is_array($actions)) {
            return 0;
        }

        foreach ($actions as $accion) {
            if (!is_array($accion)) {
                continue;
            }

            if (($accion['action_type'] ?? null) === self::ACCION_CONVERSACIONES) {
                return (int) ($accion['value'] ?? 0);
            }
        }

        return 0;
    }

    /**
     * @param  array<string, mixed>  $queryInicial
     * @return array<int, array<string, mixed>>
     */
    private function paginar(string $urlInicial, array $queryInicial): array
    {
        $items = [];
        $url = $urlInicial;
        $query = $queryInicial;

        for ($pagina = 1; $pagina <= self::MAX_PAGINAS; $pagina++) {
            $payload = $this->getJson($url, $query);

            if ($payload === null) {
                break;
            }

            $data = $payload['data'] ?? [];
            if (is_array($data)) {
                foreach ($data as $item) {
                    if (is_array($item)) {
                        $items[] = $item;
                    }
                }
            }

            $next = $payload['paging']['next'] ?? null;
            if (!is_string($next) || $next === '') {
                break;
            }

            $url = $next;
            $query = [];

            if ($pagina === self::MAX_PAGINAS) {
                Log::warning('Meta Marketing API: se alcanzó el tope de páginas al paginar', [
                    'max_paginas' => self::MAX_PAGINAS,
                    'url_inicial' => $urlInicial,
                ]);
            }
        }

        return $items;
    }

    /**
     * Ejecuta un GET a Graph API con un único reintento ante rate limit (HTTP 429 o códigos Meta 17 / 80004).
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    private function getJson(string $url, array $query = []): ?array
    {
        for ($intento = 1; $intento <= 2; $intento++) {
            try {
                $peticion = Http::acceptJson()->timeout(20);
                $respuesta = $query === []
                    ? $peticion->get($url)
                    : $peticion->get($url, $query);
            } catch (Throwable $e) {
                Log::warning('Meta Marketing API: error de red al consultar endpoint', [
                    'url' => $this->sanitizarUrlParaLog($url),
                    'intento' => $intento,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }

            $json = $respuesta->json();
            $esRateLimit = $this->esRateLimit($respuesta, $json);

            if ($esRateLimit) {
                Log::warning('Meta Marketing API: rate limit detectado', [
                    'url' => $this->sanitizarUrlParaLog($url),
                    'status' => $respuesta->status(),
                    'meta_error_code' => is_array($json) ? ($json['error']['code'] ?? null) : null,
                    'intento' => $intento,
                ]);

                if ($intento === 1) {
                    $esperaMs = $this->esperaRateLimitMs();
                    if ($esperaMs > 0) {
                        usleep($esperaMs * 1000);
                    }

                    continue;
                }

                return null;
            }

            if ($respuesta->failed() || !is_array($json) || isset($json['error'])) {
                Log::warning('Meta Marketing API: respuesta con error', [
                    'url' => $this->sanitizarUrlParaLog($url),
                    'status' => $respuesta->status(),
                    'meta_error' => is_array($json) ? ($json['error'] ?? null) : null,
                ]);

                return null;
            }

            return $json;
        }

        return null;
    }

    private function esRateLimit(Response $respuesta, mixed $json): bool
    {
        if ($respuesta->status() === 429) {
            return true;
        }

        if (is_array($json) && isset($json['error']['code'])) {
            return in_array((int) $json['error']['code'], self::CODIGOS_RATE_LIMIT, true);
        }

        return false;
    }

    private function esperaRateLimitMs(): int
    {
        if ($this->rateLimitEsperaMs !== null) {
            return max(0, $this->rateLimitEsperaMs);
        }

        return app()->runningUnitTests() ? 0 : 2000;
    }

    private function url(string $path): string
    {
        $version = trim((string) (config('services.meta.graph_version') ?: 'v26.0'), '/');

        return "https://graph.facebook.com/{$version}/" . ltrim($path, '/');
    }

    private function token(): string
    {
        return (string) config('services.meta.system_user_token');
    }

    private function sanitizarUrlParaLog(string $url): string
    {
        return (string) preg_replace('/(access_token=)[^&]+/', '$1[REDACTED]', $url);
    }
}
