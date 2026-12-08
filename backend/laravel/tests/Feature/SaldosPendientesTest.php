<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaldosPendientesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $encargado;
    private User $vendedorA;
    private User $vendedorB;
    private User $operario;
    private User $disenador;

    protected function setUp(): void
    {
        parent::setUp();

        $rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $rolEncargado = Role::firstOrCreate(['slug' => 'encargado'], ['name' => 'Encargado']);
        $rolVendedor = Role::firstOrCreate(['slug' => 'vendedor'], ['name' => 'Vendedor']);
        $rolOperario = Role::firstOrCreate(['slug' => 'operario'], ['name' => 'Operario']);
        $rolDisenador = Role::firstOrCreate(['slug' => 'disenador'], ['name' => 'Diseñador']);

        $this->admin = $this->crearUsuario('Admin', 'admin@test.com', $rolAdmin->id);
        $this->encargado = $this->crearUsuario('Encargado', 'encargado@test.com', $rolEncargado->id);
        $this->vendedorA = $this->crearUsuario('Vendedor A', 'vendedora@test.com', $rolVendedor->id);
        $this->vendedorB = $this->crearUsuario('Vendedor B', 'vendedorb@test.com', $rolVendedor->id);
        $this->operario = $this->crearUsuario('Operario', 'operario@test.com', $rolOperario->id);
        $this->disenador = $this->crearUsuario('Disenador', 'disenador@test.com', $rolDisenador->id);
    }

    public function test_ignora_ingreso_legacy_y_excluye_saldados_sin_pedidos_cancelados_y_reposiciones(): void
    {
        // 1. Cliente con ingreso legacy igual al pago (antes daba saldo negativo -150000)
        $clienteSaldadoConIngreso = Cliente::create([
            'nombre_cliente' => 'Maccari',
            'nombre_empresa' => 'Maccari SA',
            'telefono' => '1111',
            'ingreso' => 150000,
        ]);
        $pedSaldado = $this->crearPedido($clienteSaldadoConIngreso, $this->vendedorA, 'PD-001', 150000);
        $this->crearPago($pedSaldado, 150000, 'pagado', $this->vendedorA);

        // 2. Cliente con ingreso legacy y saldo pendiente real (antes duplicaba la seña y subestimaba la deuda)
        $clienteConIngresoYDeuda = Cliente::create([
            'nombre_cliente' => 'Go Wa Motors',
            'nombre_empresa' => 'Go Wa',
            'telefono' => '2222',
            'ingreso' => 50000,
        ]);
        $pedParcial = $this->crearPedido($clienteConIngresoYDeuda, $this->vendedorA, 'PD-002', 125000);
        $this->crearPago($pedParcial, 50000, 'pagado', $this->vendedorA);
        $this->crearPago($pedParcial, 25000, 'anulado', $this->vendedorA); // no debe contarse

        // 3. Cliente sin pedidos
        Cliente::create([
            'nombre_cliente' => 'Sin Pedidos',
            'nombre_empresa' => 'Vacia',
            'telefono' => '3333',
        ]);

        // 4. Cliente cuyo único pedido está cancelado (aunque tenga un pago en estado pagado)
        $clienteCancelado = Cliente::create([
            'nombre_cliente' => 'Cancelado',
            'nombre_empresa' => 'Cancel SA',
            'telefono' => '4444',
        ]);
        $pedCancelado = $this->crearPedido($clienteCancelado, $this->vendedorA, 'PD-003', 200000, 'cancelado');
        $this->crearPago($pedCancelado, 100000, 'pagado', $this->vendedorA);

        // 5. Cliente cuya única orden es una reposición
        $clienteRepo = Cliente::create([
            'nombre_cliente' => 'Reposicion',
            'nombre_empresa' => 'Repo SA',
            'telefono' => '5555',
        ]);
        $this->crearPedido($clienteRepo, $this->vendedorA, 'PD-004-R1', 80000, 'en_progreso', Pedido::TIPO_REPOSICION);

        $response = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes')
            ->assertOk();

        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($clienteConIngresoYDeuda->id, $data[0]['id']);
        $this->assertEquals(125000.0, $data[0]['total_pedidos']);
        $this->assertEquals(50000.0, $data[0]['total_pagado']);
        $this->assertEquals(75000.0, $data[0]['saldo_pendiente']);
        $this->assertEquals(40.0, $data[0]['porcentaje_pagado']);
        $this->assertCount(1, $data[0]['pagos']);
        $this->assertSame('PD-002', $data[0]['pagos'][0]['pedido_codigo']);
        $this->assertEquals(50000.0, $data[0]['pagos'][0]['monto']);

        // Verifica resumen en meta
        $response->assertJsonPath('meta.resumen.total_clientes', 1);
        $response->assertJsonPath('meta.resumen.total_saldo_pendiente', 75000);
    }

    public function test_vendedor_solo_ve_saldos_de_sus_pedidos_y_admin_encargado_ven_todos(): void
    {
        $clienteCompartido = Cliente::create([
            'nombre_cliente' => 'Cliente Compartido',
            'nombre_empresa' => 'Compartida SRL',
            'telefono' => '6666',
        ]);
        $clienteSoloB = Cliente::create([
            'nombre_cliente' => 'Cliente B',
            'nombre_empresa' => 'Empresa B',
            'telefono' => '7777',
        ]);

        // Pedido del vendedor A sobre cliente compartido: debe 40000
        $pedA = $this->crearPedido($clienteCompartido, $this->vendedorA, 'PD-A1', 100000);
        $this->crearPago($pedA, 60000, 'pagado', $this->vendedorA);

        // Pedido del vendedor B sobre cliente compartido: debe 80000
        $pedB1 = $this->crearPedido($clienteCompartido, $this->vendedorB, 'PD-B1', 80000);
        $this->crearPago($pedB1, 0, 'anulado', $this->vendedorB);

        // Pedido del vendedor B sobre otro cliente: debe 50000
        $this->crearPedido($clienteSoloB, $this->vendedorB, 'PD-B2', 50000);

        // Vendedor A solo ve cliente compartido con SUS 40000 y SU pago
        $respVendedorA = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes')
            ->assertOk();

        $this->assertCount(1, $respVendedorA->json('data'));
        $this->assertSame($clienteCompartido->id, $respVendedorA->json('data.0.id'));
        $this->assertEquals(100000.0, $respVendedorA->json('data.0.total_pedidos'));
        $this->assertEquals(60000.0, $respVendedorA->json('data.0.total_pagado'));
        $this->assertEquals(40000.0, $respVendedorA->json('data.0.saldo_pendiente'));

        // Admin y encargado ven ambos clientes con los totales globales
        foreach ([$this->admin, $this->encargado] as $usuarioGlobal) {
            $respGlobal = $this->actingAs($usuarioGlobal)
                ->getJson('/api/clientes/saldos-pendientes')
                ->assertOk();

            $this->assertCount(2, $respGlobal->json('data'));
            // Por defecto ordena por saldo_pendiente desc: Compartido (120000) primero, Cliente B (50000) segundo
            $this->assertSame($clienteCompartido->id, $respGlobal->json('data.0.id'));
            $this->assertEquals(120000.0, $respGlobal->json('data.0.saldo_pendiente'));
            $this->assertSame($clienteSoloB->id, $respGlobal->json('data.1.id'));
            $this->assertEquals(50000.0, $respGlobal->json('data.1.saldo_pendiente'));
        }
    }

    public function test_ordenamiento_busqueda_y_validaciones(): void
    {
        $cAlpha = Cliente::create(['nombre_cliente' => 'Ana', 'nombre_empresa' => 'Zeta', 'telefono' => '1']);
        $cBeta = Cliente::create(['nombre_cliente' => 'Bruno', 'nombre_empresa' => 'Alfa', 'telefono' => '2']);
        $cGamma = Cliente::create(['nombre_cliente' => 'Carlos', 'nombre_empresa' => 'Medio', 'telefono' => '3']);

        // Ana: 100k, pagó 90k -> saldo 10k (90%)
        $p1 = $this->crearPedido($cAlpha, $this->vendedorA, 'PD-10', 100000);
        $this->crearPago($p1, 90000, 'pagado', $this->vendedorA);

        // Bruno: 200k, pagó 50k -> saldo 150k (25%)
        $p2 = $this->crearPedido($cBeta, $this->vendedorA, 'PD-20', 200000);
        $this->crearPago($p2, 50000, 'pagado', $this->vendedorA);

        // Carlos: 50k, pagó 0 -> saldo 50k (0%)
        $this->crearPedido($cGamma, $this->vendedorA, 'PD-30', 50000);

        // Orden saldo_pendiente asc: Ana (10k), Carlos (50k), Bruno (150k)
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?ordenar_por=saldo_pendiente&direccion=asc')
            ->assertOk()
            ->assertJsonPath('data.0.nombre_cliente', 'Ana')
            ->assertJsonPath('data.1.nombre_cliente', 'Carlos')
            ->assertJsonPath('data.2.nombre_cliente', 'Bruno');

        // Orden porcentaje_pagado desc: Ana (90%), Bruno (25%), Carlos (0%)
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?ordenar_por=porcentaje_pagado&direccion=desc')
            ->assertOk()
            ->assertJsonPath('data.0.nombre_cliente', 'Ana')
            ->assertJsonPath('data.1.nombre_cliente', 'Bruno')
            ->assertJsonPath('data.2.nombre_cliente', 'Carlos');

        // Orden nombre_empresa asc: Alfa (Bruno), Medio (Carlos), Zeta (Ana)
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?ordenar_por=nombre_empresa&direccion=asc')
            ->assertOk()
            ->assertJsonPath('data.0.nombre_empresa', 'Alfa')
            ->assertJsonPath('data.1.nombre_empresa', 'Medio')
            ->assertJsonPath('data.2.nombre_empresa', 'Zeta');

        // Búsqueda por empresa
        $respSearch = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?search=alfa')
            ->assertOk();
        $this->assertCount(1, $respSearch->json('data'));
        $this->assertSame('Bruno', $respSearch->json('data.0.nombre_cliente'));

        // Validación de parámetro inválido
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?ordenar_por=campo_invalido')
            ->assertStatus(422);
    }

    public function test_devuelve_fechas_de_creacion_y_finalizacion_y_ordena_por_ellas(): void
    {
        $cEnCurso = Cliente::create(['nombre_cliente' => 'En Curso', 'nombre_empresa' => 'Curso SA', 'telefono' => '1']);
        $cCompletado = Cliente::create(['nombre_cliente' => 'Completado', 'nombre_empresa' => 'Comp SA', 'telefono' => '2']);
        $cEnviado = Cliente::create(['nombre_cliente' => 'Enviado', 'nombre_empresa' => 'Env SA', 'telefono' => '3']);

        $pCurso = $this->crearPedido($cEnCurso, $this->vendedorA, 'PD-F1', 100000, 'en_progreso');
        Pedido::whereKey($pCurso->id)->update(['created_at' => '2026-11-01 10:00:00']);

        $pComp = $this->crearPedido($cCompletado, $this->vendedorA, 'PD-F2', 100000, 'completado');
        Pedido::whereKey($pComp->id)->update(['created_at' => '2026-11-05 10:00:00']);
        $pComp->historialEstados()->update(['created_at' => '2026-11-10 15:00:00']);

        $pEnv = $this->crearPedido($cEnviado, $this->vendedorA, 'PD-F3', 100000, 'enviado');
        Pedido::whereKey($pEnv->id)->update(['created_at' => '2026-11-03 10:00:00']);
        $pEnv->historialEstados()->update(['created_at' => '2026-11-20 18:00:00']);

        // Ordenar por fecha de creación asc: En Curso (01/11), Enviado (03/11), Completado (05/11)
        $respCreacion = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?ordenar_por=ultimo_pedido&direccion=asc')
            ->assertOk()
            ->assertJsonPath('data.0.nombre_cliente', 'En Curso')
            ->assertJsonPath('data.1.nombre_cliente', 'Enviado')
            ->assertJsonPath('data.2.nombre_cliente', 'Completado');

        // En Curso no tiene fecha de finalización; los otros dos sí y traen sus pedidos
        $this->assertNull($respCreacion->json('data.0.ultima_finalizacion_at'));
        $this->assertNull($respCreacion->json('data.0.pedidos.0.fecha_finalizacion'));
        $this->assertNotNull($respCreacion->json('data.1.ultima_finalizacion_at'));
        $this->assertSame('PD-F3', $respCreacion->json('data.1.pedidos.0.codigo'));
        $this->assertNotNull($respCreacion->json('data.2.ultima_finalizacion_at'));

        // Ordenar por fecha de finalización desc: Enviado (20/11), Completado (10/11), En Curso (null al final)
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?ordenar_por=ultima_finalizacion&direccion=desc')
            ->assertOk()
            ->assertJsonPath('data.0.nombre_cliente', 'Enviado')
            ->assertJsonPath('data.1.nombre_cliente', 'Completado')
            ->assertJsonPath('data.2.nombre_cliente', 'En Curso');

        // Ordenar por fecha de finalización asc: Completado (10/11), Enviado (20/11), En Curso (null al final)
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?ordenar_por=ultima_finalizacion&direccion=asc')
            ->assertOk()
            ->assertJsonPath('data.0.nombre_cliente', 'Completado')
            ->assertJsonPath('data.1.nombre_cliente', 'Enviado')
            ->assertJsonPath('data.2.nombre_cliente', 'En Curso');
    }

    public function test_roles_no_autorizados_reciben_403(): void
    {
        $this->actingAs($this->operario)
            ->getJson('/api/clientes/saldos-pendientes')
            ->assertStatus(403);

        $this->actingAs($this->disenador)
            ->getJson('/api/clientes/saldos-pendientes')
            ->assertStatus(403);
    }

    private function crearUsuario(string $name, string $email, int $roleId): User
    {
        return User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'role_id' => $roleId,
        ]);
    }

    private function crearPedido(
        Cliente $cliente,
        User $vendedor,
        string $codigo,
        float $precio,
        string $estado = 'en_progreso',
        string $tipo = Pedido::TIPO_VENTA
    ): Pedido {
        return Pedido::create([
            'cliente_id' => $cliente->id,
            'user_id' => $vendedor->id,
            'codigo' => $codigo,
            'prioridad' => 'normal',
            'precio' => $precio,
            'estado' => $estado,
            'tipo' => $tipo,
        ]);
    }

    private function crearPago(Pedido $pedido, float $monto, string $estado, User $vendedor): Pago
    {
        return Pago::create([
            'pedido_id' => $pedido->id,
            'monto' => $monto,
            'estado' => $estado,
            'medio_pago' => 'transferencia',
            'tipo_cobro' => 'parcial',
            'vendedor_id' => $vendedor->id,
            'registrado_por' => $vendedor->id,
            'fecha_pago' => now(),
        ]);
    }
}
