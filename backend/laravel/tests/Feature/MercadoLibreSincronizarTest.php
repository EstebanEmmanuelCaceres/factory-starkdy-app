<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\MercadoLibreCuenta;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MercadoLibreSincronizarTest extends TestCase
{
    use RefreshDatabase;

    private const ML_USER_ID = '55443322';

    private User $admin;
    private MercadoLibreCuenta $cuenta;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mercadolibre', [
            'app_id' => '1234567890',
            'client_secret' => 'ml-secret-test',
            'redirect_uri' => 'https://api.test/api/mercadolibre/oauth/callback',
            'frontend_url' => 'https://app.test',
            'webhook_secret' => 'wh-secret-test',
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

        $this->cuenta = MercadoLibreCuenta::create([
            'ml_user_id' => self::ML_USER_ID,
            'nickname' => 'STARKDY_OFICIAL',
            'site_id' => 'MLA',
            'access_token' => 'APP_USR-test-token',
            'refresh_token' => 'TG-test-refresh',
            'expires_at' => now()->addHours(5),
            'activo' => true,
        ]);

        Producto::create(['nombre' => 'Cubrepatente', 'sku' => 'CUBRE-01']);
    }

    private function orden(int $id, array $override = []): array
    {
        return array_merge([
            'id' => $id,
            'pack_id' => null,
            'status' => 'paid',
            'currency_id' => 'ARS',
            'total_amount' => 7500.00,
            'date_created' => '2026-12-15T10:00:00.000-03:00',
            'date_closed' => '2026-12-15T10:05:00.000-03:00',
            'buyer' => [
                'id' => $id + 100,
                'nickname' => "BUYER_{$id}",
                'first_name' => 'Cliente',
                'last_name' => (string) $id,
                'email' => "cliente{$id}@example.com",
            ],
            'shipping' => ['id' => null],
            'order_items' => [
                [
                    'item' => [
                        'title' => 'Cubrepatente',
                        'seller_sku' => 'CUBRE-01',
                        'variation_attributes' => [],
                    ],
                    'quantity' => 1,
                    'unit_price' => 7500.00,
                ],
            ],
        ], $override);
    }

    public function test_comando_sincronizar_importa_ordenes_pagadas_y_pagina_resultados(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/search*' => Http::sequence()
                ->push(['results' => [$this->orden(3001), $this->orden(3002)]])
                ->push(['results' => [$this->orden(3003)]]),
            'api.mercadolibre.com/orders/*/billing_info' => Http::response([], 404),
        ]);

        $this->artisan('mercadolibre:sincronizar', ['--horas' => 48, '--por-pagina' => 2])
            ->assertSuccessful();

        $this->assertSame(3, Pedido::count());
        $this->assertSame(3, Pago::count());
        $this->assertSame(['ML-3001', 'ML-3002', 'ML-3003'], Pedido::orderBy('id')->pluck('codigo')->all());
    }

    public function test_comando_sincronizar_es_idempotente_y_cancela_ordenes_canceladas(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/search*' => Http::response([
                'results' => [
                    $this->orden(3010),
                    $this->orden(3011, ['status' => 'payment_required']),
                ],
            ]),
            'api.mercadolibre.com/orders/*/billing_info' => Http::response([], 404),
        ]);

        $this->artisan('mercadolibre:sincronizar')->assertSuccessful();
        $this->assertSame(1, Pedido::count());
        $this->assertSame(1, Cliente::count());

        // Segunda pasada: 3010 ahora cancelada
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/search*' => Http::response([
                'results' => [$this->orden(3010, ['status' => 'cancelled'])],
            ]),
        ]);

        $this->artisan('mercadolibre:sincronizar')->assertSuccessful();
        $this->assertSame(1, Pedido::count());
        $this->assertSame('cancelado', Pedido::first()->estado);
    }

    public function test_comando_sincronizar_falla_si_no_hay_cuenta_activa(): void
    {
        $this->cuenta->update(['activo' => false]);

        $this->artisan('mercadolibre:sincronizar')->assertFailed();
    }

    public function test_comando_importar_importa_orden_por_id(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/400001' => Http::response($this->orden(400001)),
            'api.mercadolibre.com/orders/400001/billing_info' => Http::response([], 404),
        ]);

        $this->artisan('mercadolibre:importar', ['orden' => '400001'])
            ->assertSuccessful()
            ->expectsOutputToContain('Orden Mercado Libre 400001: creada');

        $this->assertDatabaseHas('pedidos', [
            'mercadolibre_order_id' => '400001',
            'codigo' => 'ML-400001',
            'origen' => 'mercadolibre',
        ]);
    }

    public function test_comando_renovar_token_rota_tokens(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/oauth/token' => Http::response([
                'access_token' => 'APP_USR-renovado-cli',
                'refresh_token' => 'TG-refresh-cli-nuevo',
                'expires_in' => 21600,
            ]),
        ]);

        $this->artisan('mercadolibre:renovar-token')
            ->assertSuccessful()
            ->expectsOutputToContain('STARKDY_OFICIAL');

        $this->cuenta->refresh();
        $this->assertSame('APP_USR-renovado-cli', $this->cuenta->access_token);
        $this->assertSame('TG-refresh-cli-nuevo', $this->cuenta->refresh_token);
    }

    public function test_admin_comandos_lista_y_ejecuta_comandos_de_mercadolibre(): void
    {
        $index = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/comandos')
            ->assertOk()
            ->assertJsonCount(2, 'scheduler_mercadolibre');

        $comandos = collect($index->json('comandos'))->pluck('comando')->all();
        $this->assertContains('mercadolibre:sincronizar', $comandos);
        $this->assertContains('mercadolibre:importar', $comandos);
        $this->assertContains('mercadolibre:renovar-token', $comandos);

        // Ejecutar mercadolibre:sincronizar vía API admin
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/search*' => Http::response([
                'results' => [$this->orden(5001)],
            ]),
            'api.mercadolibre.com/orders/5001/billing_info' => Http::response([], 404),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/comandos/ejecutar', [
                'comando' => 'mercadolibre:sincronizar',
                'horas' => 12,
                'por_pagina' => 25,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('plataforma', 'mercadolibre')
            ->assertJsonPath('exit_code', 0);

        $this->assertDatabaseHas('pedidos', ['mercadolibre_order_id' => '5001']);

        // Ejecutar mercadolibre:importar vía API admin
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/5002' => Http::response($this->orden(5002)),
            'api.mercadolibre.com/orders/5002/billing_info' => Http::response([], 404),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/comandos/ejecutar', [
                'comando' => 'mercadolibre:importar',
                'orden' => '5002',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('plataforma', 'mercadolibre');

        $this->assertDatabaseHas('pedidos', ['mercadolibre_order_id' => '5002']);

        // Ejecutar mercadolibre:renovar-token vía API admin
        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/oauth/token' => Http::response([
                'access_token' => 'APP_USR-renovado-api',
                'refresh_token' => 'TG-refresh-api-nuevo',
                'expires_in' => 21600,
            ]),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/comandos/ejecutar', [
                'comando' => 'mercadolibre:renovar-token',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('plataforma', 'mercadolibre');

        $this->assertSame('APP_USR-renovado-api', $this->cuenta->fresh()->access_token);
    }

    public function test_scheduler_tiene_tareas_de_mercadolibre_configuradas(): void
    {
        $events = collect(app(Schedule::class)->events());

        $sync = $events->first(fn ($e) => str_contains((string) $e->command, 'mercadolibre:sincronizar'));
        $this->assertNotNull($sync);
        $this->assertSame('*/30 * * * *', $sync->expression);

        $refresh = $events->first(fn ($e) => str_contains((string) $e->command, 'mercadolibre:renovar-token'));
        $this->assertNotNull($refresh);
        $this->assertSame('0 */4 * * *', $refresh->expression);
    }
}
