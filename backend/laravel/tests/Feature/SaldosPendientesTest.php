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

        // Admin puede filtrar explícitamente por vendedor B
        $respFiltroB = $this->actingAs($this->admin)
            ->getJson('/api/clientes/saldos-pendientes?vendedor_id=' . $this->vendedorB->id)
            ->assertOk();

        $this->assertCount(2, $respFiltroB->json('data'));
        $this->assertSame($clienteCompartido->id, $respFiltroB->json('data.0.id'));
        $this->assertEquals(80000.0, $respFiltroB->json('data.0.saldo_pendiente'));
        $this->assertSame($clienteSoloB->id, $respFiltroB->json('data.1.id'));
        $this->assertEquals(50000.0, $respFiltroB->json('data.1.saldo_pendiente'));
        $respFiltroB->assertJsonPath('meta.resumen.total_saldo_pendiente', 130000);

        // Admin puede filtrar explícitamente por vendedor A (solo ve Cliente Compartido con sus 40000)
        $respFiltroA = $this->actingAs($this->admin)
            ->getJson('/api/clientes/saldos-pendientes?vendedor_id=' . $this->vendedorA->id)
            ->assertOk();

        $this->assertCount(1, $respFiltroA->json('data'));
        $this->assertSame($clienteCompartido->id, $respFiltroA->json('data.0.id'));
        $this->assertEquals(40000.0, $respFiltroA->json('data.0.saldo_pendiente'));

        // Vendedor A no puede ver datos de vendedor B aunque pase vendedor_id en query
        $respIntentoBypass = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?vendedor_id=' . $this->vendedorB->id)
            ->assertOk();

        $this->assertCount(1, $respIntentoBypass->json('data'));
        $this->assertSame($clienteCompartido->id, $respIntentoBypass->json('data.0.id'));
        $this->assertEquals(40000.0, $respIntentoBypass->json('data.0.saldo_pendiente'));

        // vendedor_id inexistente devuelve 422
        $this->actingAs($this->admin)
            ->getJson('/api/clientes/saldos-pendientes?vendedor_id=999999')
            ->assertStatus(422);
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

    public function test_filtra_por_rango_de_fecha_de_creacion_y_recalcula_totales_pedidos_pagos_y_resumen(): void
    {
        $clienteMulti = Cliente::create([
            'nombre_cliente' => 'Cliente Multi',
            'nombre_empresa' => 'Multi SA',
            'telefono' => '1010',
        ]);
        $clienteOctubre = Cliente::create([
            'nombre_cliente' => 'Cliente Octubre',
            'nombre_empresa' => 'Octubre SA',
            'telefono' => '2020',
        ]);
        $clienteDiciembre = Cliente::create([
            'nombre_cliente' => 'Cliente Diciembre',
            'nombre_empresa' => 'Diciembre SA',
            'telefono' => '3030',
        ]);

        // Cliente Multi tiene 2 pedidos: uno en octubre (debe 30k) y uno en noviembre (debe 60k)
        $pMultiOct = $this->crearPedido($clienteMulti, $this->vendedorA, 'PD-M-OCT', 50000);
        Pedido::whereKey($pMultiOct->id)->update(['created_at' => '2026-10-15 10:00:00']);
        $this->crearPago($pMultiOct, 20000, 'pagado', $this->vendedorA);

        $pMultiNov = $this->crearPedido($clienteMulti, $this->vendedorA, 'PD-M-NOV', 100000);
        Pedido::whereKey($pMultiNov->id)->update(['created_at' => '2026-11-10 23:59:59']);
        $this->crearPago($pMultiNov, 40000, 'pagado', $this->vendedorA);

        // Cliente Octubre solo tiene pedido en octubre (debe 80k)
        $pOct = $this->crearPedido($clienteOctubre, $this->vendedorA, 'PD-OCT', 80000);
        Pedido::whereKey($pOct->id)->update(['created_at' => '2026-10-20 00:00:00']);

        // Cliente Diciembre solo tiene pedido en diciembre (debe 90k)
        $pDic = $this->crearPedido($clienteDiciembre, $this->vendedorA, 'PD-DIC', 90000);
        Pedido::whereKey($pDic->id)->update(['created_at' => '2026-12-01 00:00:00']);

        // 1. Rango completo (fecha_desde + fecha_hasta) en noviembre -> solo Cliente Multi con su pedido de noviembre
        $respAmbos = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?fecha_desde=2026-11-01&fecha_hasta=2026-11-10')
            ->assertOk();

        $this->assertCount(1, $respAmbos->json('data'));
        $this->assertSame($clienteMulti->id, $respAmbos->json('data.0.id'));
        $this->assertEquals(100000.0, $respAmbos->json('data.0.total_pedidos'));
        $this->assertEquals(40000.0, $respAmbos->json('data.0.total_pagado'));
        $this->assertEquals(60000.0, $respAmbos->json('data.0.saldo_pendiente'));
        $this->assertSame(1, $respAmbos->json('data.0.cantidad_pedidos'));
        $this->assertCount(1, $respAmbos->json('data.0.pedidos'));
        $this->assertSame('PD-M-NOV', $respAmbos->json('data.0.pedidos.0.codigo'));
        $this->assertCount(1, $respAmbos->json('data.0.pagos'));
        $this->assertSame('PD-M-NOV', $respAmbos->json('data.0.pagos.0.pedido_codigo'));
        $respAmbos->assertJsonPath('meta.resumen.total_clientes', 1);
        $respAmbos->assertJsonPath('meta.resumen.total_pedidos', 100000);
        $respAmbos->assertJsonPath('meta.resumen.total_pagado', 40000);
        $respAmbos->assertJsonPath('meta.resumen.total_saldo_pendiente', 60000);

        // 2. Solo fecha_desde -> incluye noviembre (Cliente Multi: 60k) y diciembre (Cliente Diciembre: 90k)
        $respDesde = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?fecha_desde=2026-11-01&campo_fecha=creacion')
            ->assertOk();

        $this->assertCount(2, $respDesde->json('data'));
        $this->assertSame($clienteDiciembre->id, $respDesde->json('data.0.id'));
        $this->assertSame($clienteMulti->id, $respDesde->json('data.1.id'));
        $this->assertEquals(60000.0, $respDesde->json('data.1.saldo_pendiente'));
        $respDesde->assertJsonPath('meta.resumen.total_clientes', 2);
        $respDesde->assertJsonPath('meta.resumen.total_saldo_pendiente', 150000);

        // 3. Solo fecha_hasta -> incluye octubre (Cliente Octubre: 80k, Cliente Multi solo PD-M-OCT: 30k)
        $respHasta = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?fecha_hasta=2026-10-31')
            ->assertOk();

        $this->assertCount(2, $respHasta->json('data'));
        $this->assertSame($clienteOctubre->id, $respHasta->json('data.0.id'));
        $this->assertSame($clienteMulti->id, $respHasta->json('data.1.id'));
        $this->assertEquals(30000.0, $respHasta->json('data.1.saldo_pendiente'));
        $this->assertCount(1, $respHasta->json('data.1.pedidos'));
        $this->assertSame('PD-M-OCT', $respHasta->json('data.1.pedidos.0.codigo'));
        $this->assertCount(1, $respHasta->json('data.1.pagos'));
        $this->assertSame('PD-M-OCT', $respHasta->json('data.1.pagos.0.pedido_codigo'));
        $respHasta->assertJsonPath('meta.resumen.total_clientes', 2);
        $respHasta->assertJsonPath('meta.resumen.total_saldo_pendiente', 110000);
    }

    public function test_filtra_por_rango_de_fecha_de_finalizacion_y_excluye_no_finalizados_y_fuera_de_rango(): void
    {
        $cEnCurso = Cliente::create(['nombre_cliente' => 'En Curso', 'nombre_empresa' => 'Curso SA', 'telefono' => '1']);
        $cCompletado = Cliente::create(['nombre_cliente' => 'Completado', 'nombre_empresa' => 'Comp SA', 'telefono' => '2']);
        $cEnviadoFaltante = Cliente::create(['nombre_cliente' => 'Enviado Faltante', 'nombre_empresa' => 'Falt SA', 'telefono' => '3']);
        $cEnviadoFuera = Cliente::create(['nombre_cliente' => 'Enviado Fuera', 'nombre_empresa' => 'Fuera SA', 'telefono' => '4']);

        // Pedido en progreso cuyo historial está dentro del rango -> debe excluirse al filtrar por finalización
        $pCurso = $this->crearPedido($cEnCurso, $this->vendedorA, 'PD-FIN-1', 100000, 'en_progreso');
        Pedido::whereKey($pCurso->id)->update(['created_at' => '2026-11-01 08:00:00']);
        $pCurso->historialEstados()->update(['created_at' => '2026-11-12 12:00:00']);

        // Completado dentro del rango (creado en octubre, finalizado en noviembre)
        $pComp = $this->crearPedido($cCompletado, $this->vendedorA, 'PD-FIN-2', 120000, 'completado');
        Pedido::whereKey($pComp->id)->update(['created_at' => '2026-10-05 09:00:00']);
        $pComp->historialEstados()->update(['created_at' => '2026-11-10 00:00:00']);
        $this->crearPago($pComp, 20000, 'pagado', $this->vendedorA);

        // Enviado faltante dentro del rango
        $pFalt = $this->crearPedido($cEnviadoFaltante, $this->vendedorA, 'PD-FIN-3', 70000, 'enviado_faltante');
        Pedido::whereKey($pFalt->id)->update(['created_at' => '2026-10-10 09:00:00']);
        $pFalt->historialEstados()->update(['created_at' => '2026-11-15 23:59:59']);

        // Enviado fuera de rango (finalizado en diciembre)
        $pFuera = $this->crearPedido($cEnviadoFuera, $this->vendedorA, 'PD-FIN-4', 90000, 'enviado');
        Pedido::whereKey($pFuera->id)->update(['created_at' => '2026-11-02 09:00:00']);
        $pFuera->historialEstados()->update(['created_at' => '2026-12-01 10:00:00']);

        // Rango de finalización 2026-11-10 a 2026-11-15 -> solo Completado (100k) y Enviado Faltante (70k)
        $respRango = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?campo_fecha=finalizacion&fecha_desde=2026-11-10&fecha_hasta=2026-11-15')
            ->assertOk();

        $this->assertCount(2, $respRango->json('data'));
        $this->assertSame($cCompletado->id, $respRango->json('data.0.id'));
        $this->assertEquals(100000.0, $respRango->json('data.0.saldo_pendiente'));
        $this->assertSame('PD-FIN-2', $respRango->json('data.0.pedidos.0.codigo'));
        $this->assertCount(1, $respRango->json('data.0.pagos'));
        $this->assertSame($cEnviadoFaltante->id, $respRango->json('data.1.id'));
        $this->assertEquals(70000.0, $respRango->json('data.1.saldo_pendiente'));
        $respRango->assertJsonPath('meta.resumen.total_clientes', 2);
        $respRango->assertJsonPath('meta.resumen.total_saldo_pendiente', 170000);

        // Solo fecha_desde en finalizacion -> incluye también Enviado Fuera (diciembre), sigue excluyendo En Curso
        $respDesde = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?campo_fecha=finalizacion&fecha_desde=2026-11-15')
            ->assertOk();

        $this->assertCount(2, $respDesde->json('data'));
        $this->assertSame($cEnviadoFuera->id, $respDesde->json('data.0.id'));
        $this->assertSame($cEnviadoFaltante->id, $respDesde->json('data.1.id'));

        // Sin fecha_desde ni fecha_hasta, campo_fecha=finalizacion no filtra pedidos en curso
        $respSinFechas = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?campo_fecha=finalizacion')
            ->assertOk();

        $this->assertCount(4, $respSinFechas->json('data'));
    }

    public function test_validacion_422_en_filtros_de_fecha(): void
    {
        // fecha_hasta anterior a fecha_desde
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?fecha_desde=2026-11-20&fecha_hasta=2026-11-10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fecha_hasta']);

        // campo_fecha inválido
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?campo_fecha=entrega')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['campo_fecha']);

        // fechas con formato inválido
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?fecha_desde=no-es-fecha&fecha_hasta=tampoco')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fecha_desde', 'fecha_hasta']);
    }

    public function test_filtra_por_estado_y_recalcula_totales_pedidos_pagos_y_resumen(): void
    {
        $clienteMixto = Cliente::create([
            'nombre_cliente' => 'Cliente Mixto',
            'nombre_empresa' => 'Mixto SA',
            'telefono' => '4040',
        ]);
        $clienteSoloEnviado = Cliente::create([
            'nombre_cliente' => 'Cliente Enviado',
            'nombre_empresa' => 'Enviado SA',
            'telefono' => '5050',
        ]);

        // Cliente Mixto: un pedido en_progreso (debe 30k) y otro completado (debe 60k)
        $pEnProgreso = $this->crearPedido($clienteMixto, $this->vendedorA, 'PD-EST-1', 50000, 'en_progreso');
        $this->crearPago($pEnProgreso, 20000, 'pagado', $this->vendedorA);

        $pCompletado = $this->crearPedido($clienteMixto, $this->vendedorA, 'PD-EST-2', 100000, 'completado');
        $this->crearPago($pCompletado, 40000, 'pagado', $this->vendedorA);

        // Cliente Solo Enviado: un pedido enviado (debe 80k)
        $this->crearPedido($clienteSoloEnviado, $this->vendedorA, 'PD-EST-3', 80000, 'enviado');

        // Filtrar por estado=activos -> excluye completado, finalizado, cancelado, enviado y enviado_faltante
        // Solo debe incluir Cliente Mixto con su pedido en_progreso (PD-EST-1: 50k - 20k = 30k)
        $respActivos = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?estado=activos')
            ->assertOk();

        $this->assertCount(1, $respActivos->json('data'));
        $this->assertSame($clienteMixto->id, $respActivos->json('data.0.id'));
        $this->assertEquals(50000.0, $respActivos->json('data.0.total_pedidos'));
        $this->assertEquals(20000.0, $respActivos->json('data.0.total_pagado'));
        $this->assertEquals(30000.0, $respActivos->json('data.0.saldo_pendiente'));
        $this->assertCount(1, $respActivos->json('data.0.pedidos'));
        $this->assertSame('PD-EST-1', $respActivos->json('data.0.pedidos.0.codigo'));
        $this->assertCount(1, $respActivos->json('data.0.pagos'));
        $this->assertSame('PD-EST-1', $respActivos->json('data.0.pagos.0.pedido_codigo'));
        $respActivos->assertJsonPath('meta.resumen.total_clientes', 1);
        $respActivos->assertJsonPath('meta.resumen.total_saldo_pendiente', 30000);

        // Filtrar por estado=completado -> solo Cliente Mixto con su pedido completado (60k) y su pago (40k)
        $respComp = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?estado=completado')
            ->assertOk();

        $this->assertCount(1, $respComp->json('data'));
        $this->assertSame($clienteMixto->id, $respComp->json('data.0.id'));
        $this->assertEquals(100000.0, $respComp->json('data.0.total_pedidos'));
        $this->assertEquals(40000.0, $respComp->json('data.0.total_pagado'));
        $this->assertEquals(60000.0, $respComp->json('data.0.saldo_pendiente'));
        $this->assertCount(1, $respComp->json('data.0.pedidos'));
        $this->assertSame('PD-EST-2', $respComp->json('data.0.pedidos.0.codigo'));
        $this->assertCount(1, $respComp->json('data.0.pagos'));
        $this->assertSame('PD-EST-2', $respComp->json('data.0.pagos.0.pedido_codigo'));
        $respComp->assertJsonPath('meta.resumen.total_clientes', 1);
        $respComp->assertJsonPath('meta.resumen.total_saldo_pendiente', 60000);

        // Filtrar por estado=enviado -> solo Cliente Enviado (80k)
        $respEnv = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?estado=enviado')
            ->assertOk();

        $this->assertCount(1, $respEnv->json('data'));
        $this->assertSame($clienteSoloEnviado->id, $respEnv->json('data.0.id'));
        $this->assertEquals(80000.0, $respEnv->json('data.0.saldo_pendiente'));
        $respEnv->assertJsonPath('meta.resumen.total_clientes', 1);
        $respEnv->assertJsonPath('meta.resumen.total_saldo_pendiente', 80000);

        // Estado sin coincidencias devuelve lista vacía y resumen en 0
        $respPend = $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?estado=pendiente')
            ->assertOk();

        $this->assertCount(0, $respPend->json('data'));
        $respPend->assertJsonPath('meta.resumen.total_clientes', 0);
        $respPend->assertJsonPath('meta.resumen.total_saldo_pendiente', 0);

        // Validación 422 para estados inválidos o cancelado
        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?estado=cancelado')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['estado']);

        $this->actingAs($this->vendedorA)
            ->getJson('/api/clientes/saldos-pendientes?estado=invalido')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['estado']);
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
