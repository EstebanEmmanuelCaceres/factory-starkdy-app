<?php

namespace Tests\Feature;

use App\Models\MetaAnuncio;
use App\Models\MetaCampania;
use App\Models\MetaInsightDiario;
use App\Services\MetaAnuncioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaSincronizacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta', [
            'graph_version' => 'v26.0',
            'system_user_token' => 'token-meta-prueba',
            'ad_account_id' => 'act_123456789',
        ]);
    }

    private function payloadAnuncio(string $id, array $override = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'name' => "Anuncio {$id}",
            'effective_status' => 'ACTIVE',
            'adset' => [
                'id' => "adset_{$id}",
                'name' => "Conjunto {$id}",
            ],
            'campaign' => [
                'id' => 'camp_100',
                'name' => 'Campaña Cubrepatentes',
                'objective' => 'OUTCOME_ENGAGEMENT',
                'effective_status' => 'ACTIVE',
            ],
        ], $override);
    }

    public function test_asegurar_anuncio_hace_upsert_de_campania_y_anuncio_y_reusa_cache_local(): void
    {
        Http::fake([
            'https://graph.facebook.com/v26.0/ad_001*' => Http::response($this->payloadAnuncio('ad_001')),
        ]);

        $service = app(MetaAnuncioService::class);
        $anuncio = $service->asegurarAnuncio('ad_001');

        $this->assertNotNull($anuncio);
        $this->assertSame('ad_001', $anuncio->id);
        $this->assertSame('Anuncio ad_001', $anuncio->nombre);
        $this->assertSame('adset_ad_001', $anuncio->adset_id);
        $this->assertSame('camp_100', $anuncio->meta_campania_id);
        $this->assertSame('Campaña Cubrepatentes', $anuncio->campania?->nombre);
        $this->assertSame('OUTCOME_ENGAGEMENT', $anuncio->campania?->objetivo);
        $this->assertSame(1, MetaCampania::count());
        $this->assertSame(1, MetaAnuncio::count());

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.facebook.com/v26.0/ad_001')
            && ($r->data()['access_token'] ?? null) === 'token-meta-prueba');

        // Segunda llamada: ya existe en base, no debe disparar nuevo HTTP
        $cacheado = $service->asegurarAnuncio('ad_001');
        $this->assertSame('ad_001', $cacheado?->id);
        Http::assertSentCount(1);
    }

    public function test_comando_sincronizar_anuncios_pagina_y_actualiza_sin_duplicar(): void
    {
        $urlPagina2 = 'https://graph.facebook.com/v26.0/act_123456789/ads?after=cursor_pag_2';

        Http::fake([
            $urlPagina2 => Http::response([
                'data' => [
                    $this->payloadAnuncio('ad_002', [
                        'campaign' => ['id' => 'camp_200', 'name' => 'Campaña Remeras', 'objective' => 'OUTCOME_SALES'],
                    ]),
                ],
            ]),
            'https://graph.facebook.com/v26.0/act_123456789/ads*' => Http::response([
                'data' => [$this->payloadAnuncio('ad_001')],
                'paging' => ['next' => $urlPagina2],
            ]),
        ]);

        $this->artisan('meta:sincronizar-anuncios')->assertSuccessful();

        $this->assertSame(2, MetaCampania::count());
        $this->assertSame(2, MetaAnuncio::count());
        $this->assertSame('Campaña Remeras', MetaAnuncio::find('ad_002')?->campania?->nombre);

        // Re-ejecución con datos actualizados: no duplica y actualiza campos
        Http::swap(new Factory());
        Http::fake([
            'https://graph.facebook.com/v26.0/act_123456789/ads*' => Http::response([
                'data' => [
                    $this->payloadAnuncio('ad_001', [
                        'name' => 'Anuncio ad_001 Editado',
                        'effective_status' => 'PAUSED',
                        'campaign' => ['name' => 'Campaña Cubrepatentes v2', 'effective_status' => 'PAUSED'],
                    ]),
                ],
            ]),
        ]);

        $this->artisan('meta:sincronizar-anuncios')->assertSuccessful();

        $this->assertSame(2, MetaCampania::count());
        $this->assertSame(2, MetaAnuncio::count());
        $this->assertSame('Anuncio ad_001 Editado', MetaAnuncio::find('ad_001')?->nombre);
        $this->assertSame('PAUSED', MetaAnuncio::find('ad_001')?->estado);
        $this->assertSame('Campaña Cubrepatentes v2', MetaCampania::find('camp_100')?->nombre);
    }

    public function test_comando_sincronizar_insights_pagina_extrae_conversaciones_y_re_ejecucion_actualiza_sin_duplicar(): void
    {
        $urlPagina2 = 'https://graph.facebook.com/v26.0/act_123456789/insights?after=cursor_ins_2';

        Http::fake([
            $urlPagina2 => Http::response([
                'data' => [
                    [
                        'date_start' => '2026-12-07',
                        'ad_id' => 'ad_002',
                        'spend' => '850.00',
                        'impressions' => '2100',
                        'clicks' => '45',
                        'account_currency' => 'ARS',
                        // Sin acción de conversación iniciada → debe quedar en 0
                        'actions' => [
                            ['action_type' => 'link_click', 'value' => '30'],
                        ],
                    ],
                ],
            ]),
            'https://graph.facebook.com/v26.0/act_123456789/insights*' => Http::response([
                'data' => [
                    [
                        'date_start' => '2026-12-06',
                        'ad_id' => 'ad_001',
                        'spend' => '1234.50',
                        'impressions' => '5000',
                        'clicks' => '120',
                        'account_currency' => 'ARS',
                        'actions' => [
                            ['action_type' => 'link_click', 'value' => '90'],
                            ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '14'],
                        ],
                    ],
                ],
                'paging' => ['next' => $urlPagina2],
            ]),
        ]);

        $this->artisan('meta:sincronizar-insights', [
            '--desde' => '2026-12-06',
            '--hasta' => '2026-12-08',
        ])->assertSuccessful();

        $this->assertSame(2, MetaInsightDiario::count());

        $fila1 = MetaInsightDiario::where('meta_ad_id', 'ad_001')->firstOrFail();
        $this->assertSame('2026-12-06', $fila1->fecha->toDateString());
        $this->assertSame('1234.50', $fila1->gasto);
        $this->assertSame('ARS', $fila1->moneda);
        $this->assertSame(5000, $fila1->impresiones);
        $this->assertSame(120, $fila1->clics);
        $this->assertSame(14, $fila1->conversaciones_iniciadas);

        $fila2 = MetaInsightDiario::where('meta_ad_id', 'ad_002')->firstOrFail();
        $this->assertSame('2026-12-07', $fila2->fecha->toDateString());
        $this->assertSame(0, $fila2->conversaciones_iniciadas);

        // Re-ejecución con valores corregidos: no duplica y actualiza
        Http::swap(new Factory());
        Http::fake([
            'https://graph.facebook.com/v26.0/act_123456789/insights*' => Http::response([
                'data' => [
                    [
                        'date_start' => '2026-12-06',
                        'ad_id' => 'ad_001',
                        'spend' => '1500.75',
                        'impressions' => '6200',
                        'clicks' => '140',
                        'account_currency' => 'ARS',
                        'actions' => [
                            ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '19'],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('meta:sincronizar-insights', [
            '--desde' => '2026-12-06',
            '--hasta' => '2026-12-08',
        ])->assertSuccessful();

        $this->assertSame(2, MetaInsightDiario::count());
        $fila1->refresh();
        $this->assertSame('1500.75', $fila1->gasto);
        $this->assertSame(6200, $fila1->impresiones);
        $this->assertSame(140, $fila1->clics);
        $this->assertSame(19, $fila1->conversaciones_iniciadas);
    }

    public function test_insights_sin_opciones_usa_ultimos_tres_dias_en_hora_argentina(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'America/Argentina/Buenos_Aires'));

        try {
            Http::fake([
                'https://graph.facebook.com/v26.0/act_123456789/insights*' => Http::response(['data' => []]),
            ]);

            $this->artisan('meta:sincronizar-insights')->assertSuccessful();

            Http::assertSent(function (Request $r): bool {
                $rango = json_decode((string) ($r->data()['time_range'] ?? ''), true);

                return $rango === ['since' => '2026-12-06', 'until' => '2026-12-08']
                    && ($r->data()['level'] ?? null) === 'ad'
                    && (string) ($r->data()['time_increment'] ?? '') === '1';
            });
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_reintenta_una_vez_ante_rate_limit_meta_17_80004_o_http_429(): void
    {
        // Caso código 17 seguido de éxito
        Http::fake([
            'https://graph.facebook.com/v26.0/ad_rl_17*' => Http::sequence()
                ->push(['error' => ['message' => 'User request limit reached', 'code' => 17]], 400)
                ->push($this->payloadAnuncio('ad_rl_17'), 200),
        ]);

        $anuncio = app(MetaAnuncioService::class)->asegurarAnuncio('ad_rl_17');
        $this->assertNotNull($anuncio);
        $this->assertSame('ad_rl_17', $anuncio->id);
        Http::assertSentCount(2);

        // Caso código 80004 persistente: reintenta una vez y retorna null sin lanzar excepción
        Http::swap(new Factory());
        Http::fake([
            'https://graph.facebook.com/v26.0/ad_rl_80004*' => Http::sequence()
                ->push(['error' => ['message' => 'Too many calls', 'code' => 80004]], 400)
                ->push(['error' => ['message' => 'Too many calls', 'code' => 80004]], 400),
        ]);

        $fallido = app(MetaAnuncioService::class)->asegurarAnuncio('ad_rl_80004');
        $this->assertNull($fallido);
        Http::assertSentCount(2);

        // Caso HTTP 429 seguido de éxito
        Http::swap(new Factory());
        Http::fake([
            'https://graph.facebook.com/v26.0/ad_rl_429*' => Http::sequence()
                ->push(['error' => ['message' => 'Too Many Requests']], 429)
                ->push($this->payloadAnuncio('ad_rl_429'), 200),
        ]);

        $recuperado = app(MetaAnuncioService::class)->asegurarAnuncio('ad_rl_429');
        $this->assertNotNull($recuperado);
        Http::assertSentCount(2);
    }

    public function test_sin_config_comandos_y_servicios_no_hacen_http_y_terminan_ok(): void
    {
        config()->set('services.meta', [
            'graph_version' => 'v26.0',
            'system_user_token' => null,
            'ad_account_id' => null,
        ]);

        Http::fake();

        $this->artisan('meta:sincronizar-anuncios')->assertSuccessful();
        $this->artisan('meta:sincronizar-insights')->assertSuccessful();

        $service = app(MetaAnuncioService::class);
        $this->assertNull($service->asegurarAnuncio('ad_sin_config'));
        $this->assertSame(0, $service->sincronizarCatalogo());

        Http::assertNothingSent();
        $this->assertSame(0, MetaCampania::count());
        $this->assertSame(0, MetaAnuncio::count());
        $this->assertSame(0, MetaInsightDiario::count());
    }
}
