<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Notificacion;
use App\Models\NotificacionUsuario;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use App\Services\TiendanubeOrderImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificacionesTest extends TestCase
{
    use RefreshDatabase;

    private User $adminA;
    private User $adminB;
    private User $vendedor;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $rolVendedor = Role::firstOrCreate(['slug' => 'vendedor'], ['name' => 'Vendedor']);

        $this->adminA = User::create([
            'name' => 'Admin A',
            'email' => 'admina@test.com',
            'password' => bcrypt('password'),
            'role_id' => $rolAdmin->id,
        ]);
        $this->adminB = User::create([
            'name' => 'Admin B',
            'email' => 'adminb@test.com',
            'password' => bcrypt('password'),
            'role_id' => $rolAdmin->id,
        ]);
        $this->vendedor = User::create([
            'name' => 'Bruno Vendedor',
            'email' => 'vendedor@test.com',
            'password' => bcrypt('password'),
            'role_id' => $rolVendedor->id,
        ]);

        $this->cliente = Cliente::create([
            'nombre_cliente' => 'Juan Perez',
            'nombre_empresa' => 'Acme SRL',
            'telefono' => '1122334455',
        ]);
    }

    public function test_vendedor_crea_pedido_con_pago_inicial_solo_notifica_pedido_a_todos_los_admins(): void
    {
        $this->actingAs($this->vendedor)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PD-NOTIF-1',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(10)->toDateString(),
                'precio' => 150000,
                'monto_pago_inicial' => 50000,
                'medio_pago_inicial' => 'transferencia',
            ])
            ->assertCreated();

        // Solo 1 evento (pedido_creado), NO cobro_registrado por el pago inicial
        $this->assertSame(1, Notificacion::count());
        $notif = Notificacion::first();
        $this->assertSame(Notificacion::TIPO_PEDIDO_CREADO, $notif->tipo);
        $this->assertSame($this->vendedor->id, $notif->actor_id);
        $this->assertSame('Nuevo pedido Acme SRL', $notif->titulo);
        $this->assertStringContainsString('Acme SRL', $notif->mensaje);
        $this->assertStringNotContainsString('PD-NOTIF-1', $notif->titulo);
        $this->assertStringNotContainsString('PD-NOTIF-1', $notif->mensaje);
        $this->assertSame('Acme SRL', $notif->metadata['empresa_nombre'] ?? null);
        $this->assertSame('PD-NOTIF-1', $notif->metadata['pedido_codigo'] ?? null);

        // Ambos admins la reciben; el vendedor no
        $this->actingAs($this->adminA)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 1);

        $this->actingAs($this->adminB)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 1);

        $this->actingAs($this->vendedor)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);
    }

    public function test_admin_crea_pedido_o_cobro_no_se_auto_notifica_pero_los_demas_admins_si_reciben(): void
    {
        // Admin A crea pedido
        $pedidoResp = $this->actingAs($this->adminA)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PD-NOTIF-2',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(10)->toDateString(),
                'precio' => 200000,
            ])
            ->assertCreated();

        $pedidoId = $pedidoResp->json('data.id');

        // Admin A crea cobro desde el módulo Admin Cobros
        $this->actingAs($this->adminA)
            ->postJson('/api/admin/cobros', [
                'pedido_id' => $pedidoId,
                'monto' => 80000,
                'medio_pago' => 'transferencia',
                'tipo_cobro' => 'parcial',
            ])
            ->assertCreated();

        // Admin A NO recibe ninguna de sus 2 acciones
        $this->actingAs($this->adminA)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);

        // Admin B SÍ recibe ambas (cobro y pedido)
        $respB = $this->actingAs($this->adminB)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonPath('meta.no_leidas', 2);

        $tipos = collect($respB->json('data'))->pluck('tipo')->all();
        $this->assertContains(Notificacion::TIPO_PEDIDO_CREADO, $tipos);
        $this->assertContains(Notificacion::TIPO_COBRO_REGISTRADO, $tipos);
    }

    public function test_vendedor_carga_cobro_posterior_notifica_a_todos_los_admins(): void
    {
        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PD-NOTIF-3',
            'prioridad' => 'normal',
            'precio' => 100000,
            'estado' => 'en_progreso',
        ]);

        $this->actingAs($this->vendedor)
            ->postJson("/api/pedidos/{$pedido->id}/pagos", [
                'monto' => 40000,
                'medio_pago' => 'efectivo',
                'tipo_cobro' => 'parcial',
            ])
            ->assertCreated();

        $this->assertSame(1, Notificacion::where('tipo', Notificacion::TIPO_COBRO_REGISTRADO)->count());
        $notifCobro = Notificacion::where('tipo', Notificacion::TIPO_COBRO_REGISTRADO)->first();
        $this->assertSame('Nuevo cobro en Acme SRL', $notifCobro->titulo);
        $this->assertStringContainsString('Acme SRL', $notifCobro->mensaje);
        $this->assertStringNotContainsString('PD-NOTIF-3', $notifCobro->titulo);
        $this->assertStringNotContainsString('PD-NOTIF-3', $notifCobro->mensaje);
        $this->assertSame('Acme SRL', $notifCobro->metadata['empresa_nombre'] ?? null);
        $this->assertSame('PD-NOTIF-3', $notifCobro->metadata['pedido_codigo'] ?? null);

        $this->actingAs($this->adminA)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 1);

        $this->actingAs($this->adminB)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 1);
    }

    public function test_tiendanube_notifica_a_todos_los_admins_sin_duplicar_en_reintentos(): void
    {
        /** @var TiendanubeOrderImporter $importer */
        $importer = app(TiendanubeOrderImporter::class);

        // 1. Orden nueva ya pagada desde Tiendanube -> solo 1 notificación (pedido_creado) para TODOS los admins
        $importer->importar([
            'id' => 99001,
            'number' => 1001,
            'total' => '95000.00',
            'currency' => 'ARS',
            'payment_status' => 'paid',
            'gateway_name' => 'Mercado Pago',
            'contact_name' => 'Cliente TN',
            'contact_email' => 'tn1@test.com',
            'products' => [],
        ]);

        $this->assertSame(1, Notificacion::count());
        $this->assertSame(Notificacion::TIPO_PEDIDO_CREADO, Notificacion::first()->tipo);
        $this->assertNull(Notificacion::first()->actor_id);
        $this->assertSame(2, NotificacionUsuario::count()); // adminA y adminB

        // 2. Orden que entra impaga y después se paga -> primero pedido_creado, luego cobro_registrado
        $ordenImpaga = [
            'id' => 99002,
            'number' => 1002,
            'total' => '120000.00',
            'currency' => 'ARS',
            'payment_status' => 'pending',
            'contact_name' => 'Cliente TN 2',
            'contact_email' => 'tn2@test.com',
            'products' => [],
        ];
        $importer->importar($ordenImpaga);
        $this->assertSame(2, Notificacion::count());

        // Llega el pago
        $ordenPagada = array_merge($ordenImpaga, ['payment_status' => 'paid', 'gateway_name' => 'Transferencia']);
        $importer->importar($ordenPagada);
        $this->assertSame(3, Notificacion::count());
        $this->assertSame(1, Notificacion::where('tipo', Notificacion::TIPO_COBRO_REGISTRADO)->count());
        $notifCobroTn = Notificacion::where('tipo', Notificacion::TIPO_COBRO_REGISTRADO)->first();
        $this->assertSame('Nuevo cobro en Cliente TN 2', $notifCobroTn->titulo);
        $this->assertStringContainsString('Cliente TN 2', $notifCobroTn->mensaje);
        $this->assertSame('Cliente TN 2', $notifCobroTn->metadata['empresa_nombre'] ?? null);

        // Reintento duplicado del webhook paid -> NO genera otra notificación
        $importer->importar($ordenPagada);
        $this->assertSame(3, Notificacion::count());

        // Ambos admins tienen 3 no leídas
        $this->actingAs($this->adminA)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertJsonPath('data.no_leidas', 3);
        $this->actingAs($this->adminB)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertJsonPath('data.no_leidas', 3);
    }

    public function test_reposicion_no_genera_notificaciones(): void
    {
        $producto = Producto::create([
            'nombre' => 'Remera',
            'precio' => 10000,
        ]);

        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PD-ORIG-1',
            'prioridad' => 'normal',
            'precio' => 10000,
            'estado' => 'enviado',
        ]);
        $linea = $pedido->lineas()->create([
            'producto_id' => $producto->id,
            'cantidad' => 1,
            'atributos' => [],
        ]);

        $this->actingAs($this->adminA)
            ->postJson("/api/pedidos/{$pedido->id}/reposicion", [
                'motivo' => 'falla_produccion',
                'lineas' => [
                    ['linea_id' => $linea->id, 'cantidad' => 1],
                ],
            ])
            ->assertCreated();

        $this->assertSame(0, Notificacion::count());
    }

    public function test_marcar_una_y_todas_como_leidas_con_aislamiento_por_usuario(): void
    {
        // Crear 2 pedidos por vendedor -> 2 notificaciones para adminA y 2 para adminB
        foreach (['PD-L1', 'PD-L2'] as $codigo) {
            $this->actingAs($this->vendedor)
                ->postJson('/api/pedidos', [
                    'cliente_id' => $this->cliente->id,
                    'codigo' => $codigo,
                    'prioridad' => 'normal',
                    'fecha_entrega' => now()->addDays(5)->toDateString(),
                    'precio' => 50000,
                ])
                ->assertCreated();
        }

        $listaA = $this->actingAs($this->adminA)
            ->getJson('/api/notificaciones?solo_no_leidas=1')
            ->assertOk()
            ->assertJsonPath('meta.no_leidas', 2)
            ->json('data');

        $entregaDeAdminA = $listaA[0]['id'];

        // Admin B NO puede marcar la entrega de Admin A -> 404
        $this->actingAs($this->adminB)
            ->patchJson("/api/notificaciones/{$entregaDeAdminA}/leer")
            ->assertNotFound();

        // Admin A marca 1 como leída -> le queda 1, Admin B sigue con 2
        $this->actingAs($this->adminA)
            ->patchJson("/api/notificaciones/{$entregaDeAdminA}/leer")
            ->assertOk()
            ->assertJsonPath('data.leida', true)
            ->assertJsonPath('meta.no_leidas', 1);

        $this->actingAs($this->adminB)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertJsonPath('data.no_leidas', 2);

        // Admin A marca todas como leídas -> queda en 0
        $this->actingAs($this->adminA)
            ->patchJson('/api/notificaciones/leer-todas')
            ->assertOk()
            ->assertJsonPath('data.actualizadas', 1)
            ->assertJsonPath('data.no_leidas', 0);
    }

    public function test_solo_admin_puede_gestionar_configuracion_de_notificaciones(): void
    {
        // Vendedor (no admin) recibe 403 en lectura y actualización
        $this->actingAs($this->vendedor)
            ->getJson('/api/admin/notificaciones/configuracion')
            ->assertForbidden();

        $this->actingAs($this->vendedor)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedor->id}", [
                'config' => [Notificacion::TIPO_PEDIDO_CREADO => true],
            ])
            ->assertForbidden();

        // Admin puede consultar catálogo y configuración por defecto
        $resp = $this->actingAs($this->adminA)
            ->getJson('/api/admin/notificaciones/configuracion')
            ->assertOk()
            ->assertJsonCount(5, 'data.tipos');

        $usuarios = collect($resp->json('data.usuarios'))->keyBy('id');
        $this->assertTrue($usuarios[$this->adminA->id]['config'][Notificacion::TIPO_PEDIDO_CREADO]);
        $this->assertTrue($usuarios[$this->adminA->id]['config'][Notificacion::TIPO_COBRO_REGISTRADO]);
        $this->assertFalse($usuarios[$this->vendedor->id]['config'][Notificacion::TIPO_PEDIDO_CREADO]);
        $this->assertFalse($usuarios[$this->vendedor->id]['config'][Notificacion::TIPO_COBRO_REGISTRADO]);

        // Tipo inválido devuelve 422
        $this->actingAs($this->adminA)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedor->id}", [
                'config' => ['tipo_inexistente' => true],
            ])
            ->assertUnprocessable();
    }

    public function test_configuracion_por_usuario_controla_creacion_y_listado_de_notificaciones(): void
    {
        // Admin A habilita pedido_creado para vendedor y deshabilita cobro_registrado para adminB
        $this->actingAs($this->adminA)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedor->id}", [
                'config' => [Notificacion::TIPO_PEDIDO_CREADO => true],
            ])
            ->assertOk()
            ->assertJsonPath('data.config.pedido_creado', true)
            ->assertJsonPath('data.config.cobro_registrado', false);

        $this->actingAs($this->adminA)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->adminB->id}", [
                'config' => [Notificacion::TIPO_COBRO_REGISTRADO => false],
            ])
            ->assertOk()
            ->assertJsonPath('data.config.pedido_creado', true)
            ->assertJsonPath('data.config.cobro_registrado', false);

        // /auth/me refleja notificaciones_habilitadas (incluye el override pedido_creado + defaults del rol vendedor)
        $meHabilitadas = $this->actingAs($this->vendedor)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->json('user.notificaciones_habilitadas');
        $this->assertContains(Notificacion::TIPO_PEDIDO_CREADO, $meHabilitadas);

        // Admin A crea un pedido -> vendedor y adminB lo reciben
        $pedidoResp = $this->actingAs($this->adminA)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PD-CFG-1',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 100000,
            ])
            ->assertCreated();
        $pedidoId = $pedidoResp->json('data.id');

        // Admin A registra un cobro -> adminB NO lo recibe (deshabilitado), vendedor NO lo recibe
        $this->actingAs($this->adminA)
            ->postJson('/api/admin/cobros', [
                'pedido_id' => $pedidoId,
                'monto' => 30000,
                'medio_pago' => 'transferencia',
                'tipo_cobro' => 'parcial',
            ])
            ->assertCreated();

        $respVendedor = $this->actingAs($this->vendedor)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipo', Notificacion::TIPO_PEDIDO_CREADO)
            ->assertJsonPath('meta.no_leidas', 1);
        $this->assertContains(Notificacion::TIPO_PEDIDO_CREADO, $respVendedor->json('meta.tipos_habilitados'));

        $this->actingAs($this->adminB)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipo', Notificacion::TIPO_PEDIDO_CREADO)
            ->assertJsonPath('meta.no_leidas', 1);

        // Si el admin luego deshabilita pedido_creado para vendedor, desaparece de su listado y contador
        $this->actingAs($this->adminA)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedor->id}", [
                'config' => [Notificacion::TIPO_PEDIDO_CREADO => false],
            ])
            ->assertOk();

        $respVendedorDeshab = $this->actingAs($this->vendedor)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.no_leidas', 0);
        $this->assertNotContains(Notificacion::TIPO_PEDIDO_CREADO, $respVendedorDeshab->json('meta.tipos_habilitados'));

        $respNoLeidasDeshab = $this->actingAs($this->vendedor)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);
        $this->assertNotContains(Notificacion::TIPO_PEDIDO_CREADO, $respNoLeidasDeshab->json('data.tipos_habilitados'));
    }

    public function test_metadata_notificaciones_y_endpoint_detalle_cobro_para_modales(): void
    {
        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PD-MODAL-1',
            'prioridad' => 'normal',
            'precio' => 100000,
            'estado' => 'en_progreso',
        ]);

        // Admin A registra un cobro
        $cobroResp = $this->actingAs($this->adminA)
            ->postJson('/api/admin/cobros', [
                'pedido_id' => $pedido->id,
                'monto' => 45000,
                'medio_pago' => 'transferencia',
                'tipo_cobro' => 'parcial',
            ])
            ->assertCreated();
        $cobroId = $cobroResp->json('data.id');

        // Admin B ve metadata con cobro_id, pago_id y pedido_id
        $this->actingAs($this->adminB)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonPath('data.0.entidad_tipo', Notificacion::ENTIDAD_PAGO)
            ->assertJsonPath('data.0.entidad_id', $cobroId)
            ->assertJsonPath('data.0.metadata.cobro_id', $cobroId)
            ->assertJsonPath('data.0.metadata.pago_id', $cobroId)
            ->assertJsonPath('data.0.metadata.pedido_id', $pedido->id);

        // Admin puede consultar GET /api/cobros/{cobro}
        $this->actingAs($this->adminB)
            ->getJson("/api/cobros/{$cobroId}")
            ->assertOk()
            ->assertJsonPath('data.id', $cobroId)
            ->assertJsonPath('data.pedido.id', $pedido->id)
            ->assertJsonPath('data.monto', 45000);

        // Vendedor sin cobro_registrado habilitado recibe 403
        $this->actingAs($this->vendedor)
            ->getJson("/api/cobros/{$cobroId}")
            ->assertForbidden();

        // Al habilitar cobro_registrado para vendedor, puede abrir el detalle del cobro
        $this->actingAs($this->adminA)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedor->id}", [
                'config' => [Notificacion::TIPO_COBRO_REGISTRADO => true],
            ])
            ->assertOk();

        $this->actingAs($this->vendedor)
            ->getJson("/api/cobros/{$cobroId}")
            ->assertOk()
            ->assertJsonPath('data.id', $cobroId)
            ->assertJsonPath('data.pedido.codigo', 'PD-MODAL-1');
    }

    public function test_notificaciones_usan_fallback_de_nombre_cliente_cuando_nombre_empresa_esta_vacio(): void
    {
        $clienteSinEmpresa = Cliente::create([
            'nombre_cliente' => 'Maria Gomez',
            'nombre_empresa' => '',
            'telefono' => '1199887766',
        ]);

        $this->actingAs($this->vendedor)
            ->postJson('/api/pedidos', [
                'cliente_id' => $clienteSinEmpresa->id,
                'codigo' => 'PD-FALLBACK-1',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(6)->toDateString(),
                'precio' => 70000,
            ])
            ->assertCreated();

        $notif = Notificacion::where('tipo', Notificacion::TIPO_PEDIDO_CREADO)->latest('id')->first();
        $this->assertNotNull($notif);
        $this->assertSame('Nuevo pedido Maria Gomez', $notif->titulo);
        $this->assertStringContainsString('Maria Gomez', $notif->mensaje);
        $this->assertStringNotContainsString('PD-FALLBACK-1', $notif->titulo);
        $this->assertStringNotContainsString('PD-FALLBACK-1', $notif->mensaje);
        $this->assertSame('Maria Gomez', $notif->metadata['empresa_nombre'] ?? null);
        $this->assertSame('PD-FALLBACK-1', $notif->metadata['pedido_codigo'] ?? null);
    }
}
