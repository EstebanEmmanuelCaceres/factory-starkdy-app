<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminTiendanubeComandosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendedor;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.tiendanube', [
            'store_id' => '1234567',
            'access_token' => 'token-de-prueba',
            'user_agent' => 'StarkDY Test',
            'client_secret' => 'secreto-test',
            'webhook_url' => 'https://fabrica.test/api/webhooks/tiendanube',
            'app_id' => null,
            'user_id' => null,
        ]);

        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $vendedorRole = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role_id' => $adminRole->id,
        ]);

        $this->vendedor = User::create([
            'name' => 'Vendedor',
            'email' => 'vendedor@example.com',
            'password' => bcrypt('password'),
            'role_id' => $vendedorRole->id,
        ]);
    }

    public function test_solo_admin_puede_consultar_y_ejecutar_comandos(): void
    {
        $this->actingAs($this->vendedor, 'sanctum')
            ->getJson('/api/admin/comandos')
            ->assertForbidden();

        $this->actingAs($this->vendedor, 'sanctum')
            ->postJson('/api/admin/comandos/ejecutar', [
                'comando' => 'tiendanube:webhooks',
                'accion' => 'listar',
            ])
            ->assertForbidden();
    }

    public function test_admin_consulta_estado_y_scheduler(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/comandos')
            ->assertOk()
            ->assertJsonPath('estado.api_configurada', true)
            ->assertJsonPath('estado.store_id', '1234567')
            ->assertJsonPath('estado.client_secret_configurado', true)
            ->assertJsonCount(2, 'scheduler');
    }

    public function test_rechaza_comandos_fuera_de_la_lista_blanca(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/comandos/ejecutar', [
                'comando' => 'migrate:fresh',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['comando']);
    }

    public function test_ejecuta_sincronizar_productos_con_ocultos(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.tiendanube.com/v1/1234567/products*' => Http::response([
                [
                    'id' => 9001,
                    'handle' => ['es' => 'producto-oculto-test'],
                    'name' => ['es' => 'Producto Oculto Test'],
                    'published' => false,
                    'attributes' => [],
                    'variants' => [
                        ['id' => 90011, 'price' => '15000.00', 'sku' => 'OCULTO-1', 'values' => []],
                    ],
                ],
            ]),
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/comandos/ejecutar', [
                'comando' => 'tiendanube:sincronizar-productos',
                'por_pagina' => 50,
                'incluir_ocultos' => true,
                'reemplazar' => false,
            ]);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('exit_code', 0);

        $this->assertStringContainsString('1 productos sincronizados', (string) $response->json('output'));
        $this->assertDatabaseHas('productos', [
            'tiendanube_product_id' => '9001',
            'nombre' => 'Producto Oculto Test',
        ]);
    }

    public function test_ejecuta_webhooks_listar(): void
    {
        Http::swap(new Factory());
        Http::fake([
            'api.tiendanube.com/v1/1234567/webhooks' => Http::response([
                ['id' => 55, 'event' => 'product/created', 'url' => 'https://fabrica.test/api/webhooks/tiendanube'],
            ]),
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/comandos/ejecutar', [
                'comando' => 'tiendanube:webhooks',
                'accion' => 'listar',
            ]);

        $response->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertStringContainsString('product/created', (string) $response->json('output'));
    }

    public function test_ejecuta_importar_csv_subiendo_archivo(): void
    {
        $csv = "Identificador de URL;Nombre;Mostrar en tienda;Visibilidad;Precio;SKU\n"
            . "mesa-test;Mesa Test;SI;visible;120000.00;MESA-01\n";

        $file = UploadedFile::fake()->createWithContent('catalogo.csv', $csv);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/admin/comandos/ejecutar', [
                'comando' => 'tiendanube:importar-csv',
                'archivo' => $file,
                'incluir_ocultos' => '0',
                'reemplazar' => '0',
            ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('productos', [
            'tiendanube_handle' => 'mesa-test',
            'nombre' => 'Mesa Test',
        ]);
    }

    public function test_scheduler_tiene_sincronizar_productos_a_las_12_hora_argentina(): void
    {
        $schedule = app(Schedule::class);
        $evento = collect($schedule->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'tiendanube:sincronizar-productos'));

        $this->assertNotNull($evento, 'tiendanube:sincronizar-productos debe estar registrado en el scheduler');
        $this->assertSame('0 12 * * *', $evento->expression);
        $this->assertSame('America/Argentina/Buenos_Aires', $evento->timezone);
    }
}
