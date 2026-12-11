<?php

namespace Tests\Unit;

use App\Models\Cliente;
use App\Models\Lead;
use App\Models\LeadAtribucion;
use App\Models\MetaAnuncio;
use App\Models\MetaCampania;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use App\Services\AtribucionService;
use App\Services\MetaAnuncioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AtribucionServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $vendedor;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta.ventana_atribucion_dias', 30);

        $role = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);
        $this->vendedor = User::create([
            'name' => 'Vendedor Test',
            'email' => 'vendedor@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);
    }

    private function crearPedido(Cliente $cliente, array $overrides = []): Pedido
    {
        static $seq = 1;

        return Pedido::create(array_merge([
            'cliente_id' => $cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-' . $seq++,
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(7)->toDateString(),
            'precio' => 25000,
        ], $overrides));
    }

    public function test_atribuye_dentro_de_ventana_30_dias_y_marca_lead_ganado(): void
    {
        $campania = MetaCampania::create(['id' => 'CAMP-1', 'nombre' => 'Remeras', 'estado' => 'ACTIVE']);
        MetaAnuncio::create(['id' => 'AD-1', 'nombre' => 'Ad 1', 'meta_campania_id' => $campania->id]);

        $cliente = Cliente::create([
            'nombre_cliente' => 'Ana',
            'nombre_empresa' => 'Ana Store',
            'telefono' => '011 15-1234-5678',
        ]);

        $lead = Lead::create([
            'telefono_e164' => '+5491112345678',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => now()->subDays(10),
            'ultimo_contacto_at' => now()->subDays(10),
        ]);

        $atribucion = LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => 'AD-1',
            'recibido_at' => now()->subDays(10),
        ]);

        $pedido = $this->crearPedido($cliente);
        $pedido->refresh();

        $this->assertSame('auto', $pedido->atribucion_tipo);
        $this->assertSame('ctwa', $pedido->canal_marketing);
        $this->assertSame($atribucion->id, $pedido->lead_atribucion_id);
        $this->assertSame('CAMP-1', $pedido->meta_campania_id);

        $lead->refresh();
        $this->assertSame(Lead::ESTADO_GANADO, $lead->estado);
        $this->assertSame($cliente->id, $lead->cliente_id);
    }

    public function test_fuera_de_ventana_30_dias_queda_sin_dato(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'Beto',
            'nombre_empresa' => 'Beto SRL',
            'telefono' => '011 15-2222-3333',
        ]);

        $lead = Lead::create([
            'telefono_e164' => '+5491122223333',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => now()->subDays(45),
            'ultimo_contacto_at' => now()->subDays(45),
        ]);

        LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => 'AD-OLD',
            'recibido_at' => now()->subDays(31),
        ]);

        $pedido = $this->crearPedido($cliente);
        $pedido->refresh();

        $this->assertSame('sin_dato', $pedido->atribucion_tipo);
        $this->assertNull($pedido->canal_marketing);
        $this->assertNull($pedido->lead_atribucion_id);
        $this->assertSame(Lead::ESTADO_NUEVO, $lead->fresh()->estado);
    }

    public function test_prefiere_ctwa_sobre_organico_dentro_de_la_ventana(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'Carla',
            'nombre_empresa' => 'Carla Deco',
            'telefono' => '+5491133334444',
        ]);

        $lead = Lead::create([
            'telefono_e164' => '+5491133334444',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => now()->subDays(12),
            'ultimo_contacto_at' => now()->subDays(2),
        ]);

        $ctwa = LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => 'AD-PAGO',
            'recibido_at' => now()->subDays(12),
        ]);

        LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_ORGANICO,
            'recibido_at' => now()->subDays(2),
        ]);

        $pedido = $this->crearPedido($cliente);
        $pedido->refresh();

        $this->assertSame('auto', $pedido->atribucion_tipo);
        $this->assertSame('ctwa', $pedido->canal_marketing);
        $this->assertSame($ctwa->id, $pedido->lead_atribucion_id);
    }

    public function test_atribucion_manual_no_se_pisa_al_recalcular(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'Diego',
            'nombre_empresa' => 'Diego SA',
            'telefono' => '+5491144445555',
        ]);

        $lead = Lead::create([
            'telefono_e164' => '+5491144445555',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => now()->subDays(3),
            'ultimo_contacto_at' => now()->subDays(3),
        ]);

        LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => 'AD-X',
            'recibido_at' => now()->subDays(3),
        ]);

        $pedido = $this->crearPedido($cliente);
        $pedido->forceFill([
            'atribucion_tipo' => 'manual',
            'canal_marketing' => 'recomendacion',
            'lead_atribucion_id' => null,
            'meta_campania_id' => null,
        ])->saveQuietly();

        app(AtribucionService::class)->atribuir($pedido->fresh());

        $pedido->refresh();
        $this->assertSame('manual', $pedido->atribucion_tipo);
        $this->assertSame('recomendacion', $pedido->canal_marketing);
        $this->assertNull($pedido->lead_atribucion_id);
    }

    public function test_tiendanube_sin_lead_se_atribuye_como_tiendanube(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'Elena',
            'nombre_empresa' => 'Elena',
            'telefono' => '+5491155556666',
        ]);

        $pedido = $this->crearPedido($cliente, ['origen' => 'tiendanube']);
        $pedido->refresh();

        $this->assertSame('auto', $pedido->atribucion_tipo);
        $this->assertSame('tiendanube', $pedido->canal_marketing);
        $this->assertNull($pedido->lead_atribucion_id);
        $this->assertNull($pedido->meta_campania_id);
    }

    public function test_mercadolibre_sin_lead_se_atribuye_como_mercadolibre_y_prioridad_alta(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'Martina',
            'nombre_empresa' => 'Martina',
            'telefono' => '+5491155557777',
        ]);

        $pedido = $this->crearPedido($cliente, ['origen' => 'mercadolibre', 'prioridad' => 'normal']);
        $pedido->refresh();

        $this->assertSame('auto', $pedido->atribucion_tipo);
        $this->assertSame('mercadolibre', $pedido->canal_marketing);
        $this->assertSame('alta', $pedido->prioridad);
        $this->assertNull($pedido->lead_atribucion_id);
        $this->assertNull($pedido->meta_campania_id);
    }

    public function test_sin_lead_ni_tiendanube_queda_sin_dato(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'Fede',
            'nombre_empresa' => 'Fede',
            'telefono' => 'Sin teléfono',
        ]);

        $pedido = $this->crearPedido($cliente);
        $pedido->refresh();

        $this->assertSame('sin_dato', $pedido->atribucion_tipo);
        $this->assertNull($pedido->canal_marketing);
        $this->assertNull($pedido->lead_atribucion_id);
    }

    public function test_meta_anuncio_service_propaga_campania_a_pedidos_no_manuales(): void
    {
        config()->set('services.meta.system_user_token', 'tok-test');
        config()->set('services.meta.ad_account_id', 'act_123');

        $cliente = Cliente::create([
            'nombre_cliente' => 'Gaby',
            'nombre_empresa' => 'Gaby',
            'telefono' => '+5491166667777',
        ]);

        $lead = Lead::create([
            'telefono_e164' => '+5491166667777',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => now()->subDay(),
            'ultimo_contacto_at' => now()->subDay(),
        ]);

        LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => 'AD-NEW-99',
            'recibido_at' => now()->subDay(),
        ]);

        // Pedido creado antes de que se sincronice el anuncio en meta_anuncios
        $pedido = $this->crearPedido($cliente);
        $this->assertNull($pedido->fresh()->meta_campania_id);

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'id' => 'AD-NEW-99',
                'name' => 'Anuncio Nuevo',
                'effective_status' => 'ACTIVE',
                'campaign' => [
                    'id' => 'CAMP-NEW-99',
                    'name' => 'Campaña Nueva',
                    'objective' => 'OUTCOME_ENGAGEMENT',
                    'effective_status' => 'ACTIVE',
                ],
            ]),
        ]);

        app(MetaAnuncioService::class)->asegurarAnuncio('AD-NEW-99');

        $this->assertSame('CAMP-NEW-99', $pedido->fresh()->meta_campania_id);
    }

    public function test_comando_atribucion_recalcular_actualiza_no_manuales(): void
    {
        $cliente = Cliente::create([
            'nombre_cliente' => 'Hugo',
            'nombre_empresa' => 'Hugo',
            'telefono' => '+5491177778888',
        ]);

        // Crear pedido antes del lead -> queda sin_dato
        $pedido = $this->crearPedido($cliente);
        $this->assertSame('sin_dato', $pedido->fresh()->atribucion_tipo);

        $lead = Lead::create([
            'telefono_e164' => '+5491177778888',
            'estado' => Lead::ESTADO_NUEVO,
            'primer_contacto_at' => Carbon::now()->subHours(2),
            'ultimo_contacto_at' => Carbon::now()->subHours(2),
        ]);

        LeadAtribucion::create([
            'lead_id' => $lead->id,
            'canal' => LeadAtribucion::CANAL_ORGANICO,
            'recibido_at' => Carbon::now()->subHours(2),
        ]);

        $this->artisan('atribucion:recalcular')->assertSuccessful();

        $pedido->refresh();
        $this->assertSame('auto', $pedido->atribucion_tipo);
        $this->assertSame('organico', $pedido->canal_marketing);
    }
}
