<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Lead;
use App\Models\LeadAtribucion;
use App\Models\MetaAnuncio;
use App\Models\MetaCampania;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PedidoAtribucionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendedorA;
    private User $vendedorB;
    private User $encargado;

    protected function setUp(): void
    {
        parent::setUp();

        $rolAdmin = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $rolVendedor = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);
        $rolEncargado = Role::create(['name' => 'Encargado', 'slug' => 'encargado']);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolAdmin->id,
        ]);

        $this->vendedorA = User::create([
            'name' => 'Vendedor A',
            'email' => 'vendedora@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolVendedor->id,
        ]);

        $this->vendedorB = User::create([
            'name' => 'Vendedor B',
            'email' => 'vendedorb@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolVendedor->id,
        ]);

        $this->encargado = User::create([
            'name' => 'Encargado',
            'email' => 'encargado@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolEncargado->id,
        ]);
    }

    public function test_crear_pedido_por_api_con_telefono_de_lead_atribuye_automaticamente(): void
    {
        $campania = MetaCampania::create([
            'id' => 'CAMP-API-1',
            'nombre' => 'Cubrepatentes Mayo',
            'estado' => 'ACTIVE',
        ]);
        MetaAnuncio::create([
            'id' => 'AD-API-1',
            'nombre' => 'Video Cubrepatentes',
            'meta_campania_id' => $campania->id,
        ]);

        $lead = Lead::create([
            'telefono_e164' => '+5491112345678',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => now()->subDays(2),
            'ultimo_contacto_at' => now()->subDays(2),
        ]);

        $atribucion = LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => 'AD-API-1',
            'headline' => 'Promo Cubrepatentes',
            'recibido_at' => now()->subDays(2),
        ]);

        $response = $this->actingAs($this->vendedorA)->postJson('/api/pedidos', [
            'cliente' => [
                'nombre_cliente' => 'Lucía',
                'nombre_empresa' => 'Lucía Motors',
                'rubro' => 'Automotor',
                'telefono' => '011 15-1234-5678',
            ],
            'codigo' => 'PED-API-001',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(10)->toDateString(),
            'precio' => 45000,
        ]);

        $response->assertCreated();

        $pedido = Pedido::where('codigo', 'PED-API-001')->first();
        $this->assertNotNull($pedido);
        $this->assertSame('auto', $pedido->atribucion_tipo);
        $this->assertSame('ctwa', $pedido->canal_marketing);
        $this->assertSame($atribucion->id, $pedido->lead_atribucion_id);
        $this->assertSame('CAMP-API-1', $pedido->meta_campania_id);
        $this->assertSame(Lead::ESTADO_GANADO, $lead->fresh()->estado);
    }

    public function test_patch_atribucion_manual_permite_admin_y_vendedor_dueno_y_rechaza_otros(): void
    {
        $campania = MetaCampania::create([
            'id' => 'CAMP-MAN-1',
            'nombre' => 'Campaña Manual',
            'estado' => 'ACTIVE',
        ]);

        $cliente = Cliente::create([
            'nombre_cliente' => 'Martín',
            'nombre_empresa' => 'Martín SRL',
            'telefono' => 'Sin teléfono',
        ]);

        $pedido = Pedido::create([
            'cliente_id' => $cliente->id,
            'user_id' => $this->vendedorA->id,
            'codigo' => 'PED-MAN-001',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 30000,
        ]);

        // Otro vendedor -> 403
        $this->actingAs($this->vendedorB)
            ->patchJson("/api/pedidos/{$pedido->id}/atribucion", [
                'canal_marketing' => 'local',
            ])
            ->assertStatus(403);

        // Encargado -> 403
        $this->actingAs($this->encargado)
            ->patchJson("/api/pedidos/{$pedido->id}/atribucion", [
                'canal_marketing' => 'local',
            ])
            ->assertStatus(403);

        // Vendedor dueño -> 200
        $this->actingAs($this->vendedorA)
            ->patchJson("/api/pedidos/{$pedido->id}/atribucion", [
                'canal_marketing' => 'recomendacion',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.atribucion_tipo', 'manual')
            ->assertJsonPath('data.canal_marketing', 'recomendacion')
            ->assertJsonPath('data.lead_atribucion_id', null);

        // Admin -> 200 con meta_campania_id
        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedido->id}/atribucion", [
                'canal_marketing' => 'ctwa',
                'meta_campania_id' => $campania->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.atribucion_tipo', 'manual')
            ->assertJsonPath('data.canal_marketing', 'ctwa')
            ->assertJsonPath('data.meta_campania_id', 'CAMP-MAN-1')
            ->assertJsonPath('data.meta_campania.nombre', 'Campaña Manual');
    }

    public function test_filtros_de_atribucion_en_get_pedidos(): void
    {
        $campania = MetaCampania::create([
            'id' => 'CAMP-FIL-1',
            'nombre' => 'Campaña Filtro',
            'estado' => 'ACTIVE',
        ]);
        MetaAnuncio::create([
            'id' => 'AD-FIL-1',
            'nombre' => 'Anuncio Filtro',
            'meta_campania_id' => $campania->id,
        ]);

        $c1 = Cliente::create(['nombre_cliente' => 'C1', 'nombre_empresa' => 'E1', 'telefono' => '+5491188881111']);
        $c2 = Cliente::create(['nombre_cliente' => 'C2', 'nombre_empresa' => 'E2', 'telefono' => 'Sin teléfono']);

        $lead = Lead::create([
            'telefono_e164' => '+5491188881111',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => now()->subDay(),
            'ultimo_contacto_at' => now()->subDay(),
        ]);
        LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => 'AD-FIL-1',
            'headline' => 'Titular Anuncio',
            'recibido_at' => now()->subDay(),
        ]);

        $p1 = Pedido::create([
            'cliente_id' => $c1->id,
            'user_id' => $this->admin->id,
            'codigo' => 'PED-FIL-1',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 10000,
        ]);

        $p2 = Pedido::create([
            'cliente_id' => $c2->id,
            'user_id' => $this->admin->id,
            'codigo' => 'PED-FIL-2',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 20000,
        ]);

        $this->actingAs($this->admin)
            ->getJson('/api/pedidos?canal_marketing=ctwa')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $p1->id)
            ->assertJsonPath('data.0.meta_campania.nombre', 'Campaña Filtro')
            ->assertJsonPath('data.0.lead_atribucion.headline', 'Titular Anuncio');

        $this->actingAs($this->admin)
            ->getJson('/api/pedidos?meta_campania_id=CAMP-FIL-1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $p1->id);

        $this->actingAs($this->admin)
            ->getJson('/api/pedidos?atribucion_tipo=sin_dato')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $p2->id);
    }

    public function test_get_meta_campanias_devuelve_activas_primero_y_por_nombre(): void
    {
        MetaCampania::create(['id' => 'C-3', 'nombre' => 'Zeta Activa', 'estado' => 'ACTIVE']);
        MetaCampania::create(['id' => 'C-1', 'nombre' => 'Alfa Pausada', 'estado' => 'PAUSED']);
        MetaCampania::create(['id' => 'C-2', 'nombre' => 'Beta Activa', 'estado' => 'ACTIVE']);

        $response = $this->actingAs($this->vendedorA)
            ->getJson('/api/meta/campanias')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $ids = array_column($response->json('data'), 'id');
        $this->assertSame(['C-2', 'C-3', 'C-1'], $ids);
    }

    public function test_store_reutiliza_cliente_por_telefono_normalizado_como_tercer_criterio(): void
    {
        $existente = Cliente::create([
            'nombre_cliente' => 'Sofía Original',
            'nombre_empresa' => 'Sofía Original',
            'telefono' => '011 15-9999-8888',
        ]);

        $this->actingAs($this->vendedorA)->postJson('/api/pedidos', [
            'cliente' => [
                'nombre_cliente' => 'Sofía Otro Nombre',
                'nombre_empresa' => 'Otra Empresa',
                'rubro' => 'Comercio y retail',
                'telefono' => '+54 9 11 9999 8888',
            ],
            'codigo' => 'PED-TEL-001',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 15000,
        ])->assertCreated();

        $this->assertSame(1, Cliente::count());
        $this->assertSame($existente->id, Pedido::where('codigo', 'PED-TEL-001')->value('cliente_id'));
    }
}
