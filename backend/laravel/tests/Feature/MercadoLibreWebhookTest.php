<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MercadoLibreCuenta;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MercadoLibreWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const APP_ID = '777888999';
    private const WEBHOOK_SECRET = 'ml-wh-secret-test';
    private const ML_USER_ID = '55443322';

    private User $admin;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mercadolibre', [
            'app_id' => self::APP_ID,
            'client_secret' => 'ml-secret-test',
            'redirect_uri' => 'https://api.test/api/mercadolibre/oauth/callback',
            'frontend_url' => 'https://app.test',
            'webhook_secret' => self::WEBHOOK_SECRET,
            'user_id' => null,
            'site_id' => 'MLA',
        ]);

        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);

        MercadoLibreCuenta::create([
            'ml_user_id' => self::ML_USER_ID,
            'nickname' => 'STARKDY_OFICIAL',
            'site_id' => 'MLA',
            'access_token' => 'APP_USR-test-token',
            'refresh_token' => 'TG-test-refresh',
            'expires_at' => now()->addHours(5),
            'activo' => true,
        ]);

        $this->producto = Producto::create(['nombre' => 'Cubrepatente', 'sku' => 'CUBRE-01']);
    }

    private function orden(array $override = []): array
    {
        return array_merge([
            'id' => 2000001001,
            'pack_id' => null,
            'status' => 'paid',
            'currency_id' => 'ARS',
            'total_amount' => 18000.00,
            'date_created' => '2026-12-15T12:00:00.000-03:00',
            'date_closed' => '2026-12-15T12:01:00.000-03:00',
            'buyer' => [
                'id' => 111222,
                'nickname' => 'COMPRADOR_ML',
                'first_name' => 'Martín',
                'last_name' => 'Pérez',
                'email' => 'martin@example.com',
                'phone' => ['area_code' => '223', 'number' => '5551234'],
            ],
            'shipping' => ['id' => 44556677],
            'order_items' => [
                [
                    'item' => [
                        'id' => 'MLA123456',
                        'title' => 'Cubrepatente Negro',
                        'seller_sku' => 'CUBRE-01',
                        'variation_attributes' => [
                            ['name' => 'Color', 'value_name' => 'Negro'],
                        ],
                    ],
                    'quantity' => 2,
                    'unit_price' => 9000.00,
                ],
            ],
        ], $override);
    }

    private function envio(array $override = []): array
    {
        return array_merge([
            'id' => 44556677,
            'logistic' => ['type' => 'xd_drop_off'],
            'destination' => [
                'receiver_name' => 'Martín Pérez',
                'receiver_phone' => '+5492235551234',
                'shipping_address' => [
                    'street_name' => 'Av. Colón',
                    'street_number' => '1500',
                    'zip_code' => '7600',
                    'city' => ['name' => 'Mar del Plata'],
                    'state' => ['name' => 'Buenos Aires'],
                    'comment' => 'Timbre 2B',
                ],
            ],
        ], $override);
    }

    private function facturacion(array $override = []): array
    {
        return array_merge([
            'buyer' => [
                'billing_info' => [
                    'name' => 'Martín',
                    'last_name' => 'Pérez',
                    'identification' => [
                        'type' => 'DNI',
                        'number' => '32111222',
                    ],
                ],
            ],
        ], $override);
    }

    private function postWebhook(array $payload = [], ?string $token = self::WEBHOOK_SECRET)
    {
        $url = '/api/webhooks/mercadolibre';
        if ($token !== null) {
            $url .= '?token=' . urlencode($token);
        }

        return $this->postJson($url, array_merge([
            'resource' => '/orders/2000001001',
            'user_id' => (int) self::ML_USER_ID,
            'topic' => 'orders_v2',
            'application_id' => (int) self::APP_ID,
        ], $payload));
    }

    public function test_rechaza_webhook_con_token_invalido_o_ausente(): void
    {
        Http::swap(new Factory());
        Http::fake();

        $this->postWebhook([], 'token-incorrecto')->assertStatus(401);
        $this->postWebhook([], null)->assertStatus(401);

        $this->assertSame(0, Pedido::count());
        Http::assertNothingSent();
    }

    public function test_rechaza_webhook_con_application_id_invalido(): void
    {
        Http::swap(new Factory());
        Http::fake();

        $this->postWebhook(['application_id' => 999999])->assertStatus(401);

        $this->assertSame(0, Pedido::count());
        Http::assertNothingSent();
    }

    public function test_ignora_topico_distinto_a_orders_v2_sin_llamar_a_la_api(): void
    {
        Http::swap(new Factory());
        Http::fake();

        $this->postWebhook([
            'topic' => 'questions',
            'resource' => '/questions/12345',
        ])->assertOk()->assertJsonPath('status', 'ignored');

        $this->assertSame(0, Pedido::count());
        Http::assertNothingSent();
    }

    public function test_orden_pagada_crea_cliente_pedido_lineas_tareas_y_pago(): void
    {
        $this->producto->asignarEtapasPorDefecto();

        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/2000001001' => Http::response($this->orden()),
            'api.mercadolibre.com/shipments/44556677' => Http::response($this->envio()),
            'api.mercadolibre.com/orders/2000001001/billing_info' => Http::response($this->facturacion()),
        ]);

        $this->postWebhook()->assertOk()->assertJsonPath('status', 'ok');

        $cliente = Cliente::where('dni', '32111222')->first();
        $this->assertNotNull($cliente);
        $this->assertSame('Martín Pérez', $cliente->nombre_cliente);
        $this->assertSame('martin@example.com', $cliente->email);
        $this->assertSame('Av. Colón 1500', $cliente->direccion);
        $this->assertSame('Mar del Plata', $cliente->localidad);

        $pedido = Pedido::with(['productos', 'pagos'])->where('mercadolibre_order_id', '2000001001')->first();
        $this->assertNotNull($pedido);
        $this->assertSame('ML-2000001001', $pedido->codigo);
        $this->assertSame('mercadolibre', $pedido->origen);
        $this->assertSame('mercadolibre', $pedido->canal_marketing);
        $this->assertSame('alta', $pedido->prioridad);
        $this->assertSame('pendiente', $pedido->estado);
        $this->assertSame($cliente->id, $pedido->cliente_id);
        $this->assertEquals(18000.00, (float) $pedido->precio);
        $this->assertStringContainsString('Venta Mercado Libre #2000001001', $pedido->comentario);
        $this->assertStringContainsString('Timbre 2B', $pedido->comentario);

        $this->assertCount(1, $pedido->productos);
        $this->assertSame(2, (int) $pedido->productos->first()->pivot->cantidad);
        $this->assertGreaterThan(0, $pedido->tareas()->count());

        $this->assertCount(1, $pedido->pagos);
        $pago = $pedido->pagos->first();
        $this->assertSame(Pago::ESTADO_PAGADO, $pago->estado);
        $this->assertSame('mercadopago', $pago->medio_pago);
        $this->assertSame('mercadolibre:2000001001', $pago->referencia_externa);
        $this->assertEquals(18000.00, (float) $pago->monto);
    }

    public function test_producto_sin_mapear_crea_pedido_y_registra_fallback_en_comentario(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/2000001002' => Http::response($this->orden([
                'id' => 2000001002,
                'shipping' => ['id' => null],
                'order_items' => [
                    [
                        'item' => [
                            'title' => 'Accesorio Desconocido',
                            'seller_sku' => 'SKU-INEXISTENTE',
                            'variation_attributes' => [],
                        ],
                        'quantity' => 3,
                        'unit_price' => 2000.00,
                    ],
                ],
                'total_amount' => 6000.00,
            ])),
            'api.mercadolibre.com/orders/2000001002/billing_info' => Http::response([], 404),
        ]);

        $this->postWebhook(['resource' => '/orders/2000001002'])->assertOk();

        $pedido = Pedido::with('productos')->where('mercadolibre_order_id', '2000001002')->first();
        $this->assertNotNull($pedido);
        $this->assertCount(0, $pedido->productos);
        $this->assertStringContainsString('PRODUCTOS SIN MAPEAR', $pedido->comentario);
        $this->assertStringContainsString('Accesorio Desconocido x3 (SKU SKU-INEXISTENTE)', $pedido->comentario);
    }

    public function test_consolida_pack_con_multiples_ordenes_en_un_solo_pedido(): void
    {
        $llavero = Producto::create(['nombre' => 'Llavero', 'sku' => 'LLAV-01']);

        $orden1 = $this->orden([
            'id' => 2000002001,
            'pack_id' => 9000005001,
            'total_amount' => 9000.00,
            'order_items' => [
                [
                    'item' => ['title' => 'Cubrepatente', 'seller_sku' => 'CUBRE-01', 'variation_attributes' => []],
                    'quantity' => 1,
                    'unit_price' => 9000.00,
                ],
            ],
        ]);
        $orden2 = $this->orden([
            'id' => 2000002002,
            'pack_id' => 9000005001,
            'total_amount' => 3000.00,
            'order_items' => [
                [
                    'item' => ['title' => 'Llavero', 'seller_sku' => 'LLAV-01', 'variation_attributes' => []],
                    'quantity' => 2,
                    'unit_price' => 1500.00,
                ],
            ],
        ]);

        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/2000002001' => Http::response($orden1),
            'api.mercadolibre.com/orders/2000002002' => Http::response($orden2),
            'api.mercadolibre.com/packs/9000005001' => Http::response([
                'id' => 9000005001,
                'orders' => [
                    ['id' => 2000002001],
                    ['id' => 2000002002],
                ],
            ]),
            'api.mercadolibre.com/shipments/44556677' => Http::response($this->envio()),
            'api.mercadolibre.com/orders/2000002001/billing_info' => Http::response($this->facturacion()),
        ]);

        // Llegan ambos webhooks del mismo pack
        $this->postWebhook(['resource' => '/orders/2000002001'])->assertOk();
        $this->postWebhook(['resource' => '/orders/2000002002'])->assertOk();

        $this->assertSame(1, Pedido::count());
        $this->assertSame(1, Pago::count());

        $pedido = Pedido::with('productos')->first();
        $this->assertSame('pack:9000005001', $pedido->mercadolibre_order_id);
        $this->assertSame('9000005001', $pedido->mercadolibre_pack_id);
        $this->assertSame('ML-P9000005001', $pedido->codigo);
        $this->assertEquals(12000.00, (float) $pedido->precio);
        $this->assertCount(2, $pedido->productos);
        $this->assertTrue($pedido->productos->contains('id', $this->producto->id));
        $this->assertTrue($pedido->productos->contains('id', $llavero->id));
    }

    public function test_webhook_duplicado_es_idempotente(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/2000001001' => Http::response($this->orden()),
            'api.mercadolibre.com/shipments/44556677' => Http::response($this->envio()),
            'api.mercadolibre.com/orders/2000001001/billing_info' => Http::response($this->facturacion()),
        ]);

        $this->postWebhook()->assertOk();
        $this->postWebhook()->assertOk();

        $this->assertSame(1, Pedido::count());
        $this->assertSame(1, Pago::count());
        $this->assertSame(1, Cliente::count());
    }

    public function test_orden_cancelada_cancela_pedido_existente(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/2000001001' => Http::sequence()
                ->push($this->orden(['status' => 'paid']))
                ->push($this->orden(['status' => 'cancelled'])),
            'api.mercadolibre.com/shipments/44556677' => Http::response($this->envio()),
            'api.mercadolibre.com/orders/2000001001/billing_info' => Http::response($this->facturacion()),
        ]);

        $this->postWebhook()->assertOk();
        $this->assertSame('pendiente', Pedido::first()->estado);

        $this->postWebhook()->assertOk();
        $this->assertSame('cancelado', Pedido::first()->estado);
    }

    public function test_ignora_orden_en_estado_payment_required(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/2000001001' => Http::response($this->orden(['status' => 'payment_required'])),
        ]);

        $this->postWebhook()->assertOk()->assertJsonPath('status', 'ok');

        $this->assertSame(0, Pedido::count());
        $this->assertSame(0, Pago::count());
    }

    public function test_degrada_graciosamente_ante_404_y_403_en_shipments_y_billing_info(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/2000001001' => Http::response($this->orden()),
            'api.mercadolibre.com/shipments/44556677' => Http::response(['message' => 'Not found'], 404),
            'api.mercadolibre.com/orders/2000001001/billing_info' => Http::response(['message' => 'Forbidden'], 403),
        ]);

        $this->postWebhook()->assertOk()->assertJsonPath('status', 'ok');

        $pedido = Pedido::where('mercadolibre_order_id', '2000001001')->first();
        $this->assertNotNull($pedido);
        $this->assertSame('ML-2000001001', $pedido->codigo);
        $this->assertSame(1, Pago::count());
        $this->assertSame(1, Cliente::count());
    }
}
