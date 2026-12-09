<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Lead;
use App\Models\LeadAtribucion;
use App\Models\WhatsappEvento;
use App\Models\WhatsappNumero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const APP_SECRET = 'meta-app-secret-test';
    private const VERIFY_TOKEN = 'meta-verify-token-test';
    private const PHONE_NUMBER_ID = '106540352242922';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta', [
            'graph_version' => 'v26.0',
            'app_secret' => self::APP_SECRET,
            'verify_token' => self::VERIFY_TOKEN,
            'system_user_token' => null,
            'ad_account_id' => null,
            'waba_id' => null,
            'dataset_id' => null,
            'ventana_atribucion_dias' => 30,
        ]);
    }

    private function payloadMensaje(array $messageOverride = [], array $overrides = []): array
    {
        $message = array_merge([
            'from' => '5491112345678',
            'id' => 'wamid.HBgNNTQ5MTExMjM0NTY3OBUCABEYEjA1',
            'timestamp' => '1765210000',
            'type' => 'text',
            'text' => ['body' => 'Hola, quiero consultar precio'],
        ], $messageOverride);

        $value = array_merge([
            'messaging_product' => 'whatsapp',
            'metadata' => [
                'display_phone_number' => '+54 9 11 5555-0000',
                'phone_number_id' => self::PHONE_NUMBER_ID,
            ],
            'contacts' => [
                [
                    'profile' => ['name' => 'Juan Pérez'],
                    'wa_id' => $message['from'],
                ],
            ],
            'messages' => [$message],
        ], $overrides);

        return [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'WABA_123',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => $value,
                        ],
                    ],
                ],
            ],
        ];
    }

    private function postWebhook(array $payload, ?string $firma = null)
    {
        $body = json_encode($payload);
        $firma ??= 'sha256=' . hash_hmac('sha256', $body, self::APP_SECRET);

        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $firma,
        ], $body);
    }

    public function test_get_verify_devuelve_challenge_cuando_token_es_valido(): void
    {
        $response = $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=' . self::VERIFY_TOKEN . '&hub.challenge=123456789');

        $response->assertOk();
        $this->assertSame('123456789', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
    }

    public function test_get_verify_devuelve_403_cuando_token_o_modo_son_invalidos(): void
    {
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=incorrecto&hub.challenge=123')
            ->assertStatus(403);

        $this->get('/api/webhooks/whatsapp?hub.mode=unsubscribe&hub.verify_token=' . self::VERIFY_TOKEN . '&hub.challenge=123')
            ->assertStatus(403);
    }

    public function test_post_rechaza_firma_invalida_con_401(): void
    {
        $this->postWebhook($this->payloadMensaje(), 'sha256=invalida')
            ->assertStatus(401);

        $this->assertSame(0, WhatsappEvento::count());
        $this->assertSame(0, Lead::count());
    }

    public function test_post_rechaza_cuando_falta_app_secret(): void
    {
        config()->set('services.meta.app_secret', null);

        $this->postWebhook($this->payloadMensaje())
            ->assertStatus(401);

        $this->assertSame(0, WhatsappEvento::count());
    }

    public function test_mensaje_con_referral_ctwa_crea_evento_numero_lead_y_atribucion(): void
    {
        Http::fake();

        $payload = $this->payloadMensaje([
            'id' => 'wamid.CTWA.001',
            'type' => 'image',
            'referral' => [
                'source_type' => 'ad',
                'source_id' => '23850000001234',
                'ctwa_clid' => 'AR_CTWA_CLID_999',
                'source_url' => 'https://fb.me/anuncio-cubrepatente',
                'headline' => 'Cubrepatentes personalizados',
                'body' => 'Consultá por mayorista',
                'media_type' => 'image',
            ],
        ]);

        $this->postWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $evento = WhatsappEvento::where('wamid', 'wamid.CTWA.001')->first();
        $this->assertNotNull($evento);
        $this->assertNotNull($evento->procesado_at);
        $this->assertSame(0, $evento->intentos);

        $numero = WhatsappNumero::where('phone_number_id', self::PHONE_NUMBER_ID)->first();
        $this->assertNotNull($numero);
        $this->assertSame('+5491155550000', $numero->numero);

        $lead = Lead::where('telefono_e164', '+5491112345678')->first();
        $this->assertNotNull($lead);
        $this->assertSame('5491112345678', $lead->wa_id);
        $this->assertSame('Juan Pérez', $lead->nombre_perfil);
        $this->assertSame($numero->id, $lead->whatsapp_numero_id);
        $this->assertSame('nuevo', $lead->estado);

        $atribucion = LeadAtribucion::where('lead_id', $lead->id)->first();
        $this->assertNotNull($atribucion);
        $this->assertSame('ctwa', $atribucion->canal);
        $this->assertSame('23850000001234', $atribucion->meta_ad_id);
        $this->assertSame('AR_CTWA_CLID_999', $atribucion->ctwa_clid);
        $this->assertSame('https://fb.me/anuncio-cubrepatente', $atribucion->source_url);
        $this->assertSame('Cubrepatentes personalizados', $atribucion->headline);
        $this->assertSame('Consultá por mayorista', $atribucion->body);
        $this->assertSame('image', $atribucion->media_type);
        $this->assertSame('wamid.CTWA.001', $atribucion->wamid);
    }

    public function test_idempotencia_mismo_wamid_no_duplica_evento_ni_atribucion(): void
    {
        $payload = $this->payloadMensaje([
            'id' => 'wamid.DUP.001',
            'referral' => [
                'source_type' => 'ad',
                'source_id' => '23850000009999',
            ],
        ]);

        $this->postWebhook($payload)->assertOk();
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(1, WhatsappEvento::count());
        $this->assertSame(1, Lead::count());
        $this->assertSame(1, LeadAtribucion::count());
    }

    public function test_primer_mensaje_sin_referral_crea_organico_y_segundo_no_duplica(): void
    {
        $this->postWebhook($this->payloadMensaje([
            'id' => 'wamid.ORG.001',
            'timestamp' => '1765210000',
        ]))->assertOk();

        $this->postWebhook($this->payloadMensaje([
            'id' => 'wamid.ORG.002',
            'timestamp' => '1765213600',
        ]))->assertOk();

        $this->assertSame(2, WhatsappEvento::count());
        $this->assertSame(1, Lead::count());
        $this->assertSame(1, LeadAtribucion::count());

        $atribucion = LeadAtribucion::first();
        $this->assertSame('organico', $atribucion->canal);
        $this->assertNull($atribucion->meta_ad_id);

        $lead = Lead::first();
        $this->assertSame(1765210000, $lead->primer_contacto_at->timestamp);
        $this->assertSame(1765213600, $lead->ultimo_contacto_at->timestamp);
    }

    public function test_vincula_lead_a_cliente_existente_con_telefono_escrito_distinto(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'María López',
            'nombre_empresa' => 'ML Deco',
            'telefono' => '011 15-1234-5678',
        ]);

        $this->assertSame('+5491112345678', $cliente->telefono_e164);

        $this->postWebhook($this->payloadMensaje([
            'id' => 'wamid.CLI.001',
            'from' => '541112345678', // wa_id AR sin el 9
        ]))->assertOk();

        $lead = Lead::where('telefono_e164', '+5491112345678')->first();
        $this->assertNotNull($lead);
        $this->assertSame($cliente->id, $lead->cliente_id);
    }

    public function test_payload_statuses_responde_200_sin_guardar_eventos(): void
    {
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'id' => 'WABA_123',
                    'changes' => [
                        [
                            'field' => 'messages',
                            'value' => [
                                'messaging_product' => 'whatsapp',
                                'metadata' => [
                                    'display_phone_number' => '+54 9 11 5555-0000',
                                    'phone_number_id' => self::PHONE_NUMBER_ID,
                                ],
                                'statuses' => [
                                    [
                                        'id' => 'wamid.STATUS.001',
                                        'status' => 'delivered',
                                        'timestamp' => '1765210500',
                                        'recipient_id' => '5491112345678',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->postWebhook($payload)
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertSame(0, WhatsappEvento::count());
        $this->assertSame(0, Lead::count());
    }

    public function test_comando_reprocesar_procesa_pendientes_con_menos_de_5_intentos(): void
    {
        $value = $this->payloadMensaje(['id' => 'wamid.REP.001'])['entry'][0]['changes'][0]['value'];

        $pendiente = WhatsappEvento::create([
            'wamid' => 'wamid.REP.001',
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'tipo' => 'message',
            'payload' => $value,
            'intentos' => 2,
        ]);

        $agotado = WhatsappEvento::create([
            'wamid' => 'wamid.REP.MAX',
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'tipo' => 'message',
            'payload' => [],
            'intentos' => 5,
        ]);

        $this->artisan('whatsapp:reprocesar')->assertSuccessful();

        $this->assertNotNull($pendiente->fresh()->procesado_at);
        $this->assertNull($agotado->fresh()->procesado_at);
        $this->assertSame(5, $agotado->fresh()->intentos);
        $this->assertSame(1, Lead::count());
    }

    public function test_comando_normalizar_telefonos_clientes_hace_backfill_idempotente(): void
    {
        $c1 = Cliente::create([
            'nombre_cliente' => 'Uno',
            'nombre_empresa' => 'Uno',
            'telefono' => '0351 15 123-4567',
        ]);
        $c2 = Cliente::create([
            'nombre_cliente' => 'Dos',
            'nombre_empresa' => 'Dos',
            'telefono' => 'Sin teléfono',
        ]);

        // Simular estado previo al backfill
        DB::table('clientes')->where('id', $c1->id)->update(['telefono_e164' => null]);

        $this->artisan('clientes:normalizar-telefonos')
            ->expectsOutputToContain('Sin normalizar: 1')
            ->assertSuccessful();

        $this->assertSame('+5493511234567', $c1->fresh()->telefono_e164);
        $this->assertNull($c2->fresh()->telefono_e164);
    }
}
