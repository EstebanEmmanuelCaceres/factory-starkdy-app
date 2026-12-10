<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Lead;
use App\Models\LeadAtribucion;
use App\Models\MetaAnuncio;
use App\Models\MetaCampania;
use App\Models\MetaInsightDiario;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsappNumero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReporteCampaniasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendedor1;
    private User $vendedor2;
    private User $encargado;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $rolAdmin = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $rolVendedor = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);
        $rolEncargado = Role::create(['name' => 'Encargado', 'slug' => 'encargado']);

        $this->admin = User::create([
            'name' => 'Admin Principal',
            'email' => 'admin@test.com',
            'password' => bcrypt('secret'),
            'role_id' => $rolAdmin->id,
        ]);
        $this->vendedor1 = User::create([
            'name' => 'Vendedor Uno',
            'email' => 'v1@test.com',
            'password' => bcrypt('secret'),
            'role_id' => $rolVendedor->id,
        ]);
        $this->vendedor2 = User::create([
            'name' => 'Vendedor Dos',
            'email' => 'v2@test.com',
            'password' => bcrypt('secret'),
            'role_id' => $rolVendedor->id,
        ]);
        $this->encargado = User::create([
            'name' => 'Encargado',
            'email' => 'encargado@test.com',
            'password' => bcrypt('secret'),
            'role_id' => $rolEncargado->id,
        ]);

        $this->cliente = Cliente::create([
            'nombre' => 'Cliente Test',
            'email' => 'cliente@test.com',
            'telefono' => '1155551111',
        ]);
    }

    private function crearPedido(array $atributos, string $estado = 'pendiente'): Pedido
    {
        $createdAt = $atributos['created_at'] ?? Carbon::parse('2026-12-05 12:00:00');
        unset($atributos['created_at']);

        $pedido = new Pedido(array_merge([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor1->id,
            'codigo' => 'PED-' . uniqid(),
            'prioridad' => 'normal',
            'precio' => 10000,
            'tipo' => Pedido::TIPO_VENTA,
            'origen' => 'whatsapp',
        ], $atributos));
        $pedido->pendingInitialState = $estado;
        $pedido->created_at = $createdAt;
        $pedido->updated_at = $createdAt;
        $pedido->saveQuietly();

        $pedido->historialEstados()->create([
            'estado' => $estado,
            'created_at' => $createdAt,
        ]);

        // Asegurar columnas de atribución sin interferencia de observers
        DB::table('pedidos')->where('id', $pedido->id)->update([
            'lead_atribucion_id' => $atributos['lead_atribucion_id'] ?? null,
            'atribucion_tipo' => $atributos['atribucion_tipo'] ?? 'sin_dato',
            'canal_marketing' => $atributos['canal_marketing'] ?? null,
            'meta_campania_id' => $atributos['meta_campania_id'] ?? null,
            'created_at' => $createdAt,
        ]);

        return $pedido->fresh();
    }

    private function crearPago(Pedido $pedido, float $monto, string $estado = 'pagado'): Pago
    {
        return Pago::create([
            'pedido_id' => $pedido->id,
            'monto' => $monto,
            'metodo_pago' => 'transferencia',
            'estado' => $estado,
            'fecha_pago' => '2026-12-05',
            'pagado_at' => $estado === 'pagado' ? '2026-12-05 13:00:00' : null,
        ]);
    }

    private function sembrarEscenarioCompleto(): array
    {
        $camp1 = MetaCampania::create(['id' => 'camp_1', 'nombre' => 'Campaña Cubrepatentes', 'estado' => 'ACTIVE']);
        $camp2 = MetaCampania::create(['id' => 'camp_2', 'nombre' => 'Campaña Remeras', 'estado' => 'ACTIVE']);

        $ad1 = MetaAnuncio::create(['id' => 'ad_1', 'nombre' => 'Video Cubrepatente', 'meta_campania_id' => $camp1->id, 'estado' => 'ACTIVE']);
        $ad2 = MetaAnuncio::create(['id' => 'ad_2', 'nombre' => 'Carrusel Remeras', 'meta_campania_id' => $camp2->id, 'estado' => 'ACTIVE']);

        // Insights dentro del rango 2026-12-01..2026-12-10
        MetaInsightDiario::create([
            'fecha' => '2026-12-04',
            'meta_ad_id' => $ad1->id,
            'gasto' => 6000,
            'moneda' => 'ARS',
            'impresiones' => 10000,
            'clics' => 200,
            'conversaciones_iniciadas' => 12,
        ]);
        MetaInsightDiario::create([
            'fecha' => '2026-12-05',
            'meta_ad_id' => $ad1->id,
            'gasto' => 4000,
            'moneda' => 'ARS',
            'impresiones' => 8000,
            'clics' => 150,
            'conversaciones_iniciadas' => 8,
        ]);
        MetaInsightDiario::create([
            'fecha' => '2026-12-05',
            'meta_ad_id' => $ad2->id,
            'gasto' => 5000,
            'moneda' => 'ARS',
            'impresiones' => 5000,
            'clics' => 90,
            'conversaciones_iniciadas' => 5,
        ]);
        // Insight fuera de rango (no debe sumarse)
        MetaInsightDiario::create([
            'fecha' => '2026-11-20',
            'meta_ad_id' => $ad1->id,
            'gasto' => 99999,
            'moneda' => 'ARS',
            'impresiones' => 100,
            'clics' => 10,
            'conversaciones_iniciadas' => 99,
        ]);

        $num1 = WhatsappNumero::create([
            'phone_number_id' => 'pn_1',
            'numero' => '+5491100000001',
            'nombre' => 'WhatsApp Ventas 1',
            'vendedor_id' => $this->vendedor1->id,
            'activo' => true,
        ]);
        $num2 = WhatsappNumero::create([
            'phone_number_id' => 'pn_2',
            'numero' => '+5491100000002',
            'nombre' => 'WhatsApp Ventas 2',
            'vendedor_id' => $this->vendedor2->id,
            'activo' => true,
        ]);

        $lead1 = Lead::create([
            'telefono_e164' => '+5491111111111',
            'whatsapp_numero_id' => $num1->id,
            'estado' => 'ganado',
            'primer_contacto_at' => '2026-12-04 10:00:00',
            'ultimo_contacto_at' => '2026-12-04 10:00:00',
        ]);
        $lead2 = Lead::create([
            'telefono_e164' => '+5491122222222',
            'whatsapp_numero_id' => $num1->id,
            'estado' => 'nuevo',
            'primer_contacto_at' => '2026-12-05 11:00:00',
            'ultimo_contacto_at' => '2026-12-05 11:00:00',
        ]);
        $lead3 = Lead::create([
            'telefono_e164' => '+5491133333333',
            'whatsapp_numero_id' => $num2->id,
            'estado' => 'nuevo',
            'primer_contacto_at' => '2026-12-05 12:00:00',
            'ultimo_contacto_at' => '2026-12-05 12:00:00',
        ]);

        // 2 leads CTWA para ad_1 (camp_1) en num1 (vendedor1)
        $atr1 = LeadAtribucion::create([
            'lead_id' => $lead1->id,
            'whatsapp_numero_id' => $num1->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => $ad1->id,
            'wamid' => 'wamid_1',
            'recibido_at' => '2026-12-04 10:00:00',
        ]);
        LeadAtribucion::create([
            'lead_id' => $lead2->id,
            'whatsapp_numero_id' => $num1->id,
            'canal' => LeadAtribucion::CANAL_CTWA,
            'meta_ad_id' => $ad1->id,
            'wamid' => 'wamid_2',
            'recibido_at' => '2026-12-05 11:00:00',
        ]);
        // 1 lead orgánico en num2 (vendedor2)
        LeadAtribucion::create([
            'lead_id' => $lead3->id,
            'whatsapp_numero_id' => $num2->id,
            'canal' => LeadAtribucion::CANAL_ORGANICO,
            'meta_ad_id' => null,
            'wamid' => 'wamid_3',
            'recibido_at' => '2026-12-05 12:00:00',
        ]);

        // Pedido 1: atribuido a camp_1 (ad_1 / num1 / vendedor1), precio 40000, pago pagado 25000 + pago pendiente 15000
        $p1 = $this->crearPedido([
            'user_id' => $this->vendedor1->id,
            'precio' => 40000,
            'lead_atribucion_id' => $atr1->id,
            'atribucion_tipo' => 'auto',
            'canal_marketing' => 'ctwa',
            'meta_campania_id' => $camp1->id,
            'created_at' => '2026-12-05 14:00:00',
        ]);
        $this->crearPago($p1, 25000, 'pagado');
        $this->crearPago($p1, 15000, 'pendiente');

        // Pedido 2: sin_dato (vendedor2), precio 20000, pagado 20000
        $pSinDato = $this->crearPedido([
            'user_id' => $this->vendedor2->id,
            'precio' => 20000,
            'atribucion_tipo' => 'sin_dato',
            'created_at' => '2026-12-06 10:00:00',
        ]);
        $this->crearPago($pSinDato, 20000, 'pagado');

        // Pedido 3: reposición (debe excluirse siempre)
        $this->crearPedido([
            'user_id' => $this->vendedor1->id,
            'precio' => 50000,
            'tipo' => Pedido::TIPO_REPOSICION,
            'atribucion_tipo' => 'auto',
            'canal_marketing' => 'ctwa',
            'meta_campania_id' => $camp1->id,
            'created_at' => '2026-12-06 11:00:00',
        ]);

        // Pedido 4: cancelado (debe excluirse siempre)
        $this->crearPedido([
            'user_id' => $this->vendedor1->id,
            'precio' => 30000,
            'atribucion_tipo' => 'auto',
            'canal_marketing' => 'ctwa',
            'meta_campania_id' => $camp1->id,
            'created_at' => '2026-12-06 12:00:00',
        ], 'cancelado');

        return compact('camp1', 'camp2', 'ad1', 'ad2', 'num1', 'num2');
    }

    public function test_reporte_agrupado_por_campania_calcula_metricas_exactas_y_excluye_reposiciones_y_cancelados(): void
    {
        $this->sembrarEscenarioCompleto();
        Sanctum::actingAs($this->admin);

        $res = $this->getJson('/api/metricas/campanias?desde=2026-12-01&hasta=2026-12-10&agrupar=campania')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.agrupar', 'campania')
            ->assertJsonPath('data.desde', '2026-12-01')
            ->assertJsonPath('data.hasta', '2026-12-10');

        $data = $res->json('data');
        $this->assertNotNull($data['ultima_sincronizacion_meta']);

        // Totales: gasto = 6000+4000+5000 = 15000, conv = 12+8+5 = 25, leads_ctwa = 2, leads_org = 1
        // Pedidos atribuidos = 1 (40000 facturado, 25000 cobrado), sin_dato = 1 (50% del total de 2 pedidos)
        $this->assertEquals(15000.0, $data['totales']['gasto']);
        $this->assertSame(25, $data['totales']['conversaciones_meta']);
        $this->assertSame(2, $data['totales']['leads_ctwa']);
        $this->assertSame(1, $data['totales']['leads_organico']);
        $this->assertSame(1, $data['totales']['pedidos']);
        $this->assertEquals(40000.0, $data['totales']['facturado']);
        $this->assertEquals(25000.0, $data['totales']['cobrado']);
        $this->assertEquals(15000.0, $data['totales']['costo_por_pedido']);
        $this->assertEquals(2.67, $data['totales']['roas']); // 40000 / 15000
        $this->assertEquals(0.5, $data['totales']['tasa_conversion']); // 1 / 2
        $this->assertSame(1, $data['totales']['pedidos_sin_dato']);
        $this->assertEquals(50.0, $data['totales']['porcentaje_sin_dato']);

        $this->assertSame(1, $data['sin_dato']['pedidos']);
        $this->assertEquals(20000.0, $data['sin_dato']['facturado']);
        $this->assertEquals(20000.0, $data['sin_dato']['cobrado']);

        $filas = collect($data['filas'])->keyBy('id');

        // camp_1: gasto 10000, conv 20, leads_ctwa 2, pedidos 1, facturado 40000, cobrado 25000, cpp 10000, roas 4, tasa 0.5
        $c1 = $filas->get('camp_1');
        $this->assertNotNull($c1);
        $this->assertSame('Campaña Cubrepatentes', $c1['nombre']);
        $this->assertEquals(10000.0, $c1['gasto']);
        $this->assertSame(20, $c1['conversaciones_meta']);
        $this->assertSame(2, $c1['leads_ctwa']);
        $this->assertSame(1, $c1['pedidos']);
        $this->assertEquals(40000.0, $c1['facturado']);
        $this->assertEquals(25000.0, $c1['cobrado']);
        $this->assertEquals(10000.0, $c1['costo_por_pedido']);
        $this->assertEquals(4.0, $c1['roas']);
        $this->assertEquals(0.5, $c1['tasa_conversion']);

        // camp_2: gasto 5000, 0 pedidos, 0 leads -> cpp null, roas 0, tasa null
        $c2 = $filas->get('camp_2');
        $this->assertNotNull($c2);
        $this->assertEquals(5000.0, $c2['gasto']);
        $this->assertSame(0, $c2['pedidos']);
        $this->assertNull($c2['costo_por_pedido']);
        $this->assertEquals(0.0, $c2['roas']);
        $this->assertNull($c2['tasa_conversion']);
    }

    public function test_division_por_cero_devuelve_null_en_roas_cpp_y_tasa_conversion(): void
    {
        $camp = MetaCampania::create(['id' => 'camp_cero', 'nombre' => 'Campaña Sin Gasto', 'estado' => 'ACTIVE']);
        $this->crearPedido([
            'precio' => 12000,
            'atribucion_tipo' => 'manual',
            'canal_marketing' => 'ctwa',
            'meta_campania_id' => $camp->id,
            'created_at' => '2026-12-05 10:00:00',
        ]);

        Sanctum::actingAs($this->admin);

        $res = $this->getJson('/api/metricas/campanias?desde=2026-12-01&hasta=2026-12-10&agrupar=campania')
            ->assertOk();

        $fila = collect($res->json('data.filas'))->firstWhere('id', 'camp_cero');
        $this->assertNotNull($fila);
        $this->assertEquals(0.0, $fila['gasto']);
        $this->assertNull($fila['roas']); // gasto 0 -> roas null
        $this->assertNull($fila['tasa_conversion']); // leads_ctwa 0 -> tasa null
        $this->assertEquals(0.0, $fila['costo_por_pedido']); // 0 / 1 = 0
        $this->assertNull($res->json('data.totales.roas'));
        $this->assertNull($res->json('data.totales.tasa_conversion'));
    }

    public function test_reporte_soporta_agrupaciones_por_anuncio_numero_y_vendedor(): void
    {
        $ctx = $this->sembrarEscenarioCompleto();
        Sanctum::actingAs($this->admin);

        // Agrupación por anuncio
        $resAnuncio = $this->getJson('/api/metricas/campanias?desde=2026-12-01&hasta=2026-12-10&agrupar=anuncio')
            ->assertOk();
        $ad1 = collect($resAnuncio->json('data.filas'))->firstWhere('id', 'ad_1');
        $this->assertSame('Video Cubrepatente', $ad1['nombre']);
        $this->assertEquals(10000.0, $ad1['gasto']);
        $this->assertSame(2, $ad1['leads_ctwa']);
        $this->assertSame(1, $ad1['pedidos']);
        $this->assertEquals(4.0, $ad1['roas']);

        // Agrupación por número WhatsApp
        $resNumero = $this->getJson('/api/metricas/campanias?desde=2026-12-01&hasta=2026-12-10&agrupar=numero')
            ->assertOk();
        $filasNum = collect($resNumero->json('data.filas'))->keyBy('id');
        $n1 = $filasNum->get($ctx['num1']->id);
        $this->assertSame('WhatsApp Ventas 1', $n1['nombre']);
        $this->assertNull($n1['gasto']);
        $this->assertNull($n1['conversaciones_meta']);
        $this->assertNull($n1['roas']);
        $this->assertNull($n1['costo_por_pedido']);
        $this->assertSame(2, $n1['leads_ctwa']);
        $this->assertSame(1, $n1['pedidos']);
        $this->assertEquals(0.5, $n1['tasa_conversion']);

        $n2 = $filasNum->get($ctx['num2']->id);
        $this->assertSame(1, $n2['leads_organico']);
        $this->assertSame(0, $n2['pedidos']);

        // Agrupación por vendedor
        $resVendedor = $this->getJson('/api/metricas/campanias?desde=2026-12-01&hasta=2026-12-10&agrupar=vendedor')
            ->assertOk();
        $filasVend = collect($resVendedor->json('data.filas'))->keyBy('id');
        $v1 = $filasVend->get($this->vendedor1->id);
        $this->assertSame('Vendedor Uno', $v1['nombre']);
        $this->assertNull($v1['gasto']);
        $this->assertSame(2, $v1['leads_ctwa']);
        $this->assertSame(1, $v1['pedidos']);
        $this->assertEquals(40000.0, $v1['facturado']);
        $this->assertEquals(0.5, $v1['tasa_conversion']);
    }

    public function test_solo_admin_puede_acceder_a_metricas_de_campanias(): void
    {
        Sanctum::actingAs($this->vendedor1);
        $this->getJson('/api/metricas/campanias')->assertForbidden();

        Sanctum::actingAs($this->encargado);
        $this->getJson('/api/metricas/campanias')->assertForbidden();
    }

    public function test_whatsapp_numeros_listado_y_actualizacion_solo_admin(): void
    {
        $numero = WhatsappNumero::create([
            'phone_number_id' => 'pn_admin_1',
            'numero' => '+5491199990000',
            'nombre' => null,
            'vendedor_id' => null,
            'activo' => true,
        ]);

        // Vendedor y encargado -> 403
        Sanctum::actingAs($this->vendedor1);
        $this->getJson('/api/whatsapp-numeros')->assertForbidden();
        $this->patchJson("/api/whatsapp-numeros/{$numero->id}", ['nombre' => 'Intento'])->assertForbidden();

        Sanctum::actingAs($this->encargado);
        $this->getJson('/api/whatsapp-numeros')->assertForbidden();

        // Admin -> OK
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/whatsapp-numeros')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.phone_number_id', 'pn_admin_1');

        $this->patchJson("/api/whatsapp-numeros/{$numero->id}", [
            'nombre' => 'Línea Comercial Norte',
            'vendedor_id' => $this->vendedor1->id,
            'activo' => false,
        ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.nombre', 'Línea Comercial Norte')
            ->assertJsonPath('data.vendedor_id', $this->vendedor1->id)
            ->assertJsonPath('data.vendedor.name', 'Vendedor Uno')
            ->assertJsonPath('data.activo', false);
    }
}
