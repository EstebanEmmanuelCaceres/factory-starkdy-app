<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Notificacion;
use App\Models\NotificacionRoleConfig;
use App\Models\NotificacionUserConfig;
use App\Models\NotificacionUsuario;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificacionesExtendidasTest extends TestCase
{
    use RefreshDatabase;

    private Role $rolAdmin;
    private Role $rolEncargado;
    private Role $rolEncargada;
    private Role $rolVendedor;
    private Role $rolOperario;

    private User $admin;
    private User $encargado;
    private User $encargada;
    private User $vendedorA;
    private User $vendedorB;
    private User $operario;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $this->rolEncargado = Role::firstOrCreate(['slug' => 'encargado'], ['name' => 'Encargado']);
        $this->rolEncargada = Role::firstOrCreate(['slug' => 'encargada'], ['name' => 'Encargada']);
        $this->rolVendedor = Role::firstOrCreate(['slug' => 'vendedor'], ['name' => 'Vendedor']);
        $this->rolOperario = Role::firstOrCreate(['slug' => 'operario'], ['name' => 'Operario']);

        $this->admin = User::create([
            'name' => 'Admin Principal',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'role_id' => $this->rolAdmin->id,
        ]);
        $this->encargado = User::create([
            'name' => 'Carlos Encargado',
            'email' => 'encargado@test.com',
            'password' => bcrypt('password'),
            'role_id' => $this->rolEncargado->id,
        ]);
        $this->encargada = User::create([
            'name' => 'Lucia Encargada',
            'email' => 'encargada@test.com',
            'password' => bcrypt('password'),
            'role_id' => $this->rolEncargada->id,
        ]);
        $this->vendedorA = User::create([
            'name' => 'Juan Carlos',
            'email' => 'juancarlos@test.com',
            'password' => bcrypt('password'),
            'role_id' => $this->rolVendedor->id,
        ]);
        $this->vendedorB = User::create([
            'name' => 'Juan',
            'email' => 'juan@test.com',
            'password' => bcrypt('password'),
            'role_id' => $this->rolVendedor->id,
        ]);
        $this->operario = User::create([
            'name' => 'Mario Operario',
            'email' => 'operario@test.com',
            'password' => bcrypt('password'),
            'role_id' => $this->rolOperario->id,
        ]);

        $this->cliente = Cliente::create([
            'nombre_cliente' => 'Cliente Demo',
            'nombre_empresa' => 'Empresa Demo SRL',
            'telefono' => '1122334455',
        ]);
    }

    public function test_precedencia_tres_niveles_configuracion_por_rol_usuario_y_reset(): void
    {
        // Solo admin puede editar roles o resetear overrides
        $this->actingAs($this->vendedorA)
            ->patchJson("/api/admin/notificaciones/configuracion/roles/{$this->rolVendedor->id}", [
                'config' => [Notificacion::TIPO_PEDIDO_CREADO => true],
            ])
            ->assertForbidden();

        $this->actingAs($this->vendedorA)
            ->deleteJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedorA->id}/overrides")
            ->assertForbidden();

        // Consulta inicial: 5 tipos, roles y usuarios con overrides vacíos
        $indexResp = $this->actingAs($this->admin)
            ->getJson('/api/admin/notificaciones/configuracion')
            ->assertOk()
            ->assertJsonCount(5, 'data.tipos');

        $roles = collect($indexResp->json('data.roles'))->keyBy('slug');
        $this->assertTrue($roles['encargado']['config'][Notificacion::TIPO_PEDIDO_CREADO]);
        $this->assertTrue($roles['encargada']['config'][Notificacion::TIPO_PEDIDO_CREADO]);
        $this->assertFalse($roles['vendedor']['config'][Notificacion::TIPO_PEDIDO_CREADO]);
        $this->assertTrue($roles['vendedor']['config'][Notificacion::TIPO_VENTA_ASIGNADA]);
        $this->assertTrue($roles['vendedor']['config'][Notificacion::TIPO_VENCIMIENTO_PROXIMO]);
        $this->assertTrue($roles['operario']['config'][Notificacion::TIPO_COMENTARIO_MENCION]);

        // Nivel 2: habilitar pedido_creado para rol vendedor -> ambos vendedores heredan true
        $this->actingAs($this->admin)
            ->patchJson("/api/admin/notificaciones/configuracion/roles/{$this->rolVendedor->id}", [
                'config' => [Notificacion::TIPO_PEDIDO_CREADO => true],
            ])
            ->assertOk()
            ->assertJsonPath('data.config.pedido_creado', true);

        $this->assertDatabaseHas('notificacion_role_configs', [
            'role_id' => $this->rolVendedor->id,
            'tipo' => Notificacion::TIPO_PEDIDO_CREADO,
            'habilitado' => true,
        ]);

        $usuarios = collect($this->actingAs($this->admin)
            ->getJson('/api/admin/notificaciones/configuracion')
            ->json('data.usuarios'))->keyBy('id');

        $this->assertTrue($usuarios[$this->vendedorA->id]['config'][Notificacion::TIPO_PEDIDO_CREADO]);
        $this->assertTrue($usuarios[$this->vendedorB->id]['config'][Notificacion::TIPO_PEDIDO_CREADO]);

        // Nivel 1: override individual en vendedorA = false pisa el true del rol
        $this->actingAs($this->admin)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedorA->id}", [
                'config' => [
                    Notificacion::TIPO_PEDIDO_CREADO => false,
                    Notificacion::TIPO_COBRO_REGISTRADO => true,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.config.pedido_creado', false)
            ->assertJsonPath('data.config.cobro_registrado', true)
            ->assertJsonPath('data.overrides.pedido_creado', false)
            ->assertJsonPath('data.overrides.cobro_registrado', true);

        // Enviar null para un tipo borra solo ese override y vuelve a heredar del rol (true)
        $this->actingAs($this->admin)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedorA->id}", [
                'config' => [Notificacion::TIPO_PEDIDO_CREADO => null],
            ])
            ->assertOk()
            ->assertJsonPath('data.config.pedido_creado', true)
            ->assertJsonPath('data.config.cobro_registrado', true)
            ->assertJsonPath('data.overrides.cobro_registrado', true);

        $this->assertDatabaseMissing('notificacion_user_configs', [
            'user_id' => $this->vendedorA->id,
            'tipo' => Notificacion::TIPO_PEDIDO_CREADO,
        ]);

        // DELETE /overrides limpia todos los overrides del usuario y recalcula desde su rol
        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedorA->id}/overrides")
            ->assertOk()
            ->assertJsonPath('data.config.pedido_creado', true)
            ->assertJsonPath('data.config.cobro_registrado', false);

        $this->assertSame(0, NotificacionUserConfig::where('user_id', $this->vendedorA->id)->count());
    }

    public function test_encargado_y_encargada_reciben_pedido_creado_por_defecto_y_respetan_config_de_rol(): void
    {
        $this->actingAs($this->vendedorA)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PD-ENC-1',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(10)->toDateString(),
                'precio' => 80000,
            ])
            ->assertCreated();

        foreach ([$this->admin, $this->encargado, $this->encargada] as $usuario) {
            $this->actingAs($usuario)
                ->getJson('/api/notificaciones/no-leidas')
                ->assertOk()
                ->assertJsonPath('data.no_leidas', 1);
        }

        // Deshabilitar pedido_creado para el rol encargado -> ya no recibe nuevos pedidos
        $this->actingAs($this->admin)
            ->patchJson("/api/admin/notificaciones/configuracion/roles/{$this->rolEncargado->id}", [
                'config' => [Notificacion::TIPO_PEDIDO_CREADO => false],
            ])
            ->assertOk();

        $this->actingAs($this->vendedorA)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PD-ENC-2',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(10)->toDateString(),
                'precio' => 90000,
            ])
            ->assertCreated();

        $this->actingAs($this->encargado)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);

        $this->actingAs($this->encargada)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 2);
    }

    public function test_venta_asignada_al_crear_y_reasignar_sin_auto_notificacion(): void
    {
        // Admin crea pedido asignado a vendedorA -> vendedorA recibe venta_asignada
        $resp = $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'user_id' => $this->vendedorA->id,
                'codigo' => 'PD-VA-1',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(8)->toDateString(),
                'precio' => 120000,
            ])
            ->assertCreated();
        $pedidoId = $resp->json('data.id');

        $this->actingAs($this->vendedorA)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipo', Notificacion::TIPO_VENTA_ASIGNADA)
            ->assertJsonPath('data.0.titulo', 'Venta asignada Empresa Demo SRL')
            ->assertJsonPath('data.0.entidad_tipo', Notificacion::ENTIDAD_PEDIDO)
            ->assertJsonPath('data.0.entidad_id', $pedidoId)
            ->assertJsonPath('data.0.metadata.pedido_id', $pedidoId)
            ->assertJsonPath('data.0.metadata.empresa_nombre', 'Empresa Demo SRL')
            ->assertJsonPath('data.0.metadata.pedido_codigo', 'PD-VA-1');

        $notifVenta = Notificacion::where('tipo', Notificacion::TIPO_VENTA_ASIGNADA)->first();
        $this->assertStringContainsString('Empresa Demo SRL', $notifVenta->mensaje);
        $this->assertStringNotContainsString('PD-VA-1', $notifVenta->mensaje);

        // vendedorB NO recibió venta_asignada
        $this->actingAs($this->vendedorB)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);

        // vendedorA crea su propio pedido -> NO se auto-notifica venta_asignada
        $this->actingAs($this->vendedorA)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'user_id' => $this->vendedorA->id,
                'codigo' => 'PD-VA-SELF',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(8)->toDateString(),
                'precio' => 50000,
            ])
            ->assertCreated();

        $this->assertSame(1, Notificacion::where('tipo', Notificacion::TIPO_VENTA_ASIGNADA)->count());

        // Admin reasigna el primer pedido a vendedorB -> vendedorB recibe venta_asignada
        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoId}", [
                'user_id' => $this->vendedorB->id,
            ])
            ->assertOk();

        $this->assertSame(2, Notificacion::where('tipo', Notificacion::TIPO_VENTA_ASIGNADA)->count());
        $this->actingAs($this->vendedorB)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipo', Notificacion::TIPO_VENTA_ASIGNADA)
            ->assertJsonPath('data.0.metadata.pedido_id', $pedidoId);

        // Actualizar otro campo sin cambiar user_id -> NO vuelve a notificar
        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoId}", [
                'prioridad' => 'alta',
            ])
            ->assertOk();

        $this->assertSame(2, Notificacion::where('tipo', Notificacion::TIPO_VENTA_ASIGNADA)->count());

        // Si vendedorA deshabilita venta_asignada, reasignar a vendedorA no crea notificación
        $this->actingAs($this->admin)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedorA->id}", [
                'config' => [Notificacion::TIPO_VENTA_ASIGNADA => false],
            ])
            ->assertOk();

        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoId}", [
                'user_id' => $this->vendedorA->id,
            ])
            ->assertOk();

        $this->assertSame(2, Notificacion::where('tipo', Notificacion::TIPO_VENTA_ASIGNADA)->count());
    }

    public function test_comentario_mencion_por_ids_fallback_texto_edicion_dedup_y_sin_auto_notificacion(): void
    {
        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedorA->id,
            'codigo' => 'PD-MEN-1',
            'prioridad' => 'normal',
            'precio' => 75000,
            'estado' => 'en_progreso',
        ]);

        // 1. Mención por texto con nombre compuesto ("@juan carlos") + auto-mención del actor + email que no debe matchear
        $comentarioResp = $this->actingAs($this->admin)
            ->postJson("/api/pedidos/{$pedido->id}/comentarios", [
                'cuerpo' => 'Hola @juan carlos, revisar con @Admin Principal y contacto@juan.com',
            ])
            ->assertCreated();
        $comentarioId = $comentarioResp->json('data.id');

        // Solo vendedorA ("Juan Carlos") recibe; ni "Juan" (prefijo) ni admin (actor) reciben
        $this->actingAs($this->vendedorA)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipo', Notificacion::TIPO_COMENTARIO_MENCION)
            ->assertJsonPath('data.0.titulo', 'Te mencionaron en Empresa Demo SRL')
            ->assertJsonPath('data.0.metadata.pedido_id', $pedido->id)
            ->assertJsonPath('data.0.metadata.comentario_id', $comentarioId)
            ->assertJsonPath('data.0.metadata.empresa_nombre', 'Empresa Demo SRL')
            ->assertJsonPath('data.0.metadata.pedido_codigo', 'PD-MEN-1');

        $notifMencion = Notificacion::where('tipo', Notificacion::TIPO_COMENTARIO_MENCION)->first();
        $this->assertStringContainsString('Empresa Demo SRL', $notifMencion->mensaje);
        $this->assertStringNotContainsString('PD-MEN-1', $notifMencion->mensaje);

        $this->actingAs($this->vendedorB)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);

        $this->actingAs($this->admin)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);

        // 2. Edición del comentario manteniendo @juan carlos y sumando @Mario Operario (vía mencionados[])
        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedido->id}/comentarios/{$comentarioId}", [
                'cuerpo' => 'Hola @juan carlos y @Mario Operario, revisar urgente',
                'mencionados' => [$this->vendedorA->id, $this->operario->id],
            ])
            ->assertOk();

        // vendedorA sigue con 1 (no duplicado), operario ahora tiene 1
        $this->actingAs($this->vendedorA)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 1);

        $this->actingAs($this->operario)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tipo', Notificacion::TIPO_COMENTARIO_MENCION)
            ->assertJsonPath('data.0.metadata.comentario_id', $comentarioId);

        // 3. Usuario con comentario_mencion deshabilitado no recibe
        $this->actingAs($this->admin)
            ->patchJson("/api/admin/notificaciones/configuracion/usuarios/{$this->vendedorB->id}", [
                'config' => [Notificacion::TIPO_COMENTARIO_MENCION => false],
            ])
            ->assertOk();

        $this->actingAs($this->admin)
            ->postJson("/api/pedidos/{$pedido->id}/comentarios", [
                'cuerpo' => 'Aviso para @Juan',
                'mencionados' => [$this->vendedorB->id],
            ])
            ->assertCreated();

        $this->actingAs($this->vendedorB)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);
    }

    public function test_comando_vencimientos_alcance_deduplicacion_reprogramacion_y_dry_run(): void
    {
        $tz = 'America/Argentina/Buenos_Aires';
        $hoy = Carbon::today($tz);

        // Pedidos en ventana (0 y 2 días)
        $pedidoHoyA = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedorA->id,
            'codigo' => 'PD-VENC-HOY',
            'prioridad' => 'normal',
            'fecha_entrega' => $hoy->toDateString(),
            'precio' => 50000,
            'estado' => 'en_progreso',
        ]);

        $pedidoEn2DiasB = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedorB->id,
            'codigo' => 'PD-VENC-2D',
            'prioridad' => 'normal',
            'fecha_entrega' => $hoy->copy()->addDays(2)->toDateString(),
            'precio' => 60000,
            'estado' => 'pendiente',
        ]);

        // Pedidos que NO deben notificarse: fuera de ventana, cancelado, enviado, enviado_faltante, eliminado
        Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedorA->id,
            'codigo' => 'PD-VENC-LEJOS',
            'prioridad' => 'normal',
            'fecha_entrega' => $hoy->copy()->addDays(5)->toDateString(),
            'precio' => 50000,
            'estado' => 'en_progreso',
        ]);

        foreach (['cancelado', 'enviado', 'enviado_faltante'] as $idx => $estadoExcluido) {
            Pedido::create([
                'cliente_id' => $this->cliente->id,
                'user_id' => $this->vendedorA->id,
                'codigo' => "PD-VENC-EX-{$idx}",
                'prioridad' => 'normal',
                'fecha_entrega' => $hoy->copy()->addDay()->toDateString(),
                'precio' => 50000,
                'estado' => $estadoExcluido,
            ]);
        }

        $pedidoBorrado = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedorA->id,
            'codigo' => 'PD-VENC-DEL',
            'prioridad' => 'normal',
            'fecha_entrega' => $hoy->copy()->addDay()->toDateString(),
            'precio' => 50000,
            'estado' => 'en_progreso',
        ]);
        $pedidoBorrado->delete();

        // 1. --dry-run no crea ninguna notificación
        $this->artisan('notificaciones:vencimientos', ['--dias' => 2, '--dry-run' => true])
            ->assertSuccessful();
        $this->assertSame(0, Notificacion::count());

        // 2. Ejecución real -> crea exactamente 2 notificaciones (pedidoHoyA y pedidoEn2DiasB)
        $this->artisan('notificaciones:vencimientos', ['--dias' => 2])
            ->assertSuccessful();

        $this->assertSame(2, Notificacion::where('tipo', Notificacion::TIPO_VENCIMIENTO_PROXIMO)->count());

        // Alcance: encargado y encargada ven los 2; admin (default false) ve 0; cada vendedor ve solo el suyo
        $this->actingAs($this->encargado)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 2);

        $this->actingAs($this->encargada)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 2);

        $this->actingAs($this->admin)
            ->getJson('/api/notificaciones/no-leidas')
            ->assertOk()
            ->assertJsonPath('data.no_leidas', 0);

        $this->actingAs($this->vendedorA)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.titulo', 'Vencimiento próximo Empresa Demo SRL')
            ->assertJsonPath('data.0.metadata.pedido_id', $pedidoHoyA->id)
            ->assertJsonPath('data.0.metadata.empresa_nombre', 'Empresa Demo SRL')
            ->assertJsonPath('data.0.metadata.pedido_codigo', 'PD-VENC-HOY');

        $notifVenc = Notificacion::where('tipo', Notificacion::TIPO_VENCIMIENTO_PROXIMO)->first();
        $this->assertStringContainsString('Empresa Demo SRL', $notifVenc->mensaje);
        $this->assertStringNotContainsString('PD-VENC-HOY', $notifVenc->mensaje);

        $this->actingAs($this->vendedorB)
            ->getJson('/api/notificaciones')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.metadata.pedido_id', $pedidoEn2DiasB->id);

        // 3. Re-ejecutar no duplica (clave_unica)
        $this->artisan('notificaciones:vencimientos', ['--dias' => 2])
            ->assertSuccessful();
        $this->assertSame(2, Notificacion::where('tipo', Notificacion::TIPO_VENCIMIENTO_PROXIMO)->count());

        // 4. Si se reprograma fecha_entrega de pedidoHoyA a mañana (nueva clave_unica), vuelve a avisar
        $pedidoHoyA->update(['fecha_entrega' => $hoy->copy()->addDay()->toDateString()]);
        $this->artisan('notificaciones:vencimientos', ['--dias' => 2])
            ->assertSuccessful();
        $this->assertSame(3, Notificacion::where('tipo', Notificacion::TIPO_VENCIMIENTO_PROXIMO)->count());
    }
}
