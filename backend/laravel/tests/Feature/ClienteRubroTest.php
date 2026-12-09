<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClienteRubroTest extends TestCase
{
    use RefreshDatabase;

    private User $vendedor;

    protected function setUp(): void
    {
        parent::setUp();

        $rolVendedor = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);
        $this->vendedor = User::create([
            'name' => 'Vendedor',
            'email' => 'vendedor-rubro@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolVendedor->id,
        ]);
    }

    public function test_crear_cliente_requiere_rubro(): void
    {
        $response = $this->actingAs($this->vendedor)->postJson('/api/clientes', [
            'nombre_cliente' => 'Juan Pérez',
            'nombre_empresa' => 'Taller Juan',
            'telefono' => '+54 9 11 1234-5678',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['rubro']);

        $responseEmpty = $this->actingAs($this->vendedor)->postJson('/api/clientes', [
            'nombre_cliente' => 'Juan Pérez',
            'nombre_empresa' => 'Taller Juan',
            'telefono' => '+54 9 11 1234-5678',
            'rubro' => '',
        ]);

        $responseEmpty->assertStatus(422)
            ->assertJsonValidationErrors(['rubro']);
    }

    public function test_crear_cliente_rechaza_rubro_invalido(): void
    {
        $response = $this->actingAs($this->vendedor)->postJson('/api/clientes', [
            'nombre_cliente' => 'Juan Pérez',
            'nombre_empresa' => 'Taller Juan',
            'telefono' => '+54 9 11 1234-5678',
            'rubro' => 'Rubro Inventado',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['rubro']);
    }

    public function test_crear_cliente_persiste_rubro_valido(): void
    {
        $response = $this->actingAs($this->vendedor)->postJson('/api/clientes', [
            'nombre_cliente' => 'María Gómez',
            'nombre_empresa' => 'Constructora MG',
            'telefono' => '+54 9 11 5555-6666',
            'rubro' => 'Construcción e industria',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.rubro', 'Construcción e industria');

        $this->assertDatabaseHas('clientes', [
            'nombre_cliente' => 'María Gómez',
            'rubro' => 'Construcción e industria',
        ]);
    }

    public function test_actualizar_cliente_valida_rubro_y_permite_legacy_sin_rubro(): void
    {
        $legacy = Cliente::create([
            'nombre_cliente' => 'Cliente Legacy',
            'nombre_empresa' => 'Empresa Legacy',
            'telefono' => '1122334455',
        ]);
        $this->assertNull($legacy->rubro);

        // Actualizar otro campo sin tocar rubro sigue funcionando
        $this->actingAs($this->vendedor)
            ->patchJson("/api/clientes/{$legacy->id}", [
                'localidad' => 'Lanús',
            ])
            ->assertOk()
            ->assertJsonPath('data.localidad', 'Lanús');

        // Rubro inválido se rechaza
        $this->actingAs($this->vendedor)
            ->patchJson("/api/clientes/{$legacy->id}", [
                'rubro' => 'No existe',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['rubro']);

        // Rubro válido se guarda
        $this->actingAs($this->vendedor)
            ->patchJson("/api/clientes/{$legacy->id}", [
                'rubro' => 'Gastronomía',
            ])
            ->assertOk()
            ->assertJsonPath('data.rubro', 'Gastronomía');
    }

    public function test_crear_pedido_con_cliente_inline_requiere_rubro_valido(): void
    {
        $basePedido = [
            'codigo' => 'PED-RUBRO-1',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(7)->toDateString(),
            'precio' => 25000,
        ];

        $this->actingAs($this->vendedor)
            ->postJson('/api/pedidos', array_merge($basePedido, [
                'cliente' => [
                    'nombre_cliente' => 'Carlos',
                    'nombre_empresa' => 'Carlos Motos',
                    'telefono' => '1199887766',
                ],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cliente.rubro']);

        $this->actingAs($this->vendedor)
            ->postJson('/api/pedidos', array_merge($basePedido, [
                'cliente' => [
                    'nombre_cliente' => 'Carlos',
                    'nombre_empresa' => 'Carlos Motos',
                    'telefono' => '1199887766',
                    'rubro' => 'Motos',
                ],
            ]))
            ->assertCreated();

        $this->assertDatabaseHas('clientes', [
            'nombre_cliente' => 'Carlos',
            'rubro' => 'Motos',
        ]);
    }
}
