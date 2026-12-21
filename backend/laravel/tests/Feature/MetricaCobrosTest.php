<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MetricaCobrosTest extends TestCase
{
    use RefreshDatabase;

    private int $codigoSeq = 1;

    private function usuario(string $slug, string $email): User
    {
        return User::create([
            'name' => ucfirst($slug) . " {$email}",
            'email' => $email,
            'password' => bcrypt('password'),
            'role_id' => Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)])->id,
        ]);
    }

    private function cliente(): Cliente
    {
        return Cliente::create([
            'nombre_cliente' => 'Cliente Test',
            'nombre_empresa' => 'Empresa Test',
            'telefono' => '1155550000',
        ]);
    }

    private function crearPedido(
        User $vendedor,
        Cliente $cliente,
        float $precio,
        string $createdAt,
        string $estado = 'en_progreso',
        string $tipo = Pedido::TIPO_VENTA,
        ?Pedido $origen = null
    ): Pedido {
        $atributos = [
            'cliente_id' => $cliente->id,
            'user_id' => $vendedor->id,
            'codigo' => 'PD-MC-' . ($this->codigoSeq++),
            'prioridad' => 'normal',
            'precio' => $tipo === Pedido::TIPO_REPOSICION ? 0 : $precio,
            'estado' => $estado,
            'tipo' => $tipo,
        ];

        if ($tipo === Pedido::TIPO_REPOSICION && $origen) {
            $atributos['pedido_origen_id'] = $origen->id;
            $atributos['motivo_reposicion'] = 'falla_produccion';
        }

        $pedido = Pedido::create($atributos);
        Pedido::whereKey($pedido->id)->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);

        return $pedido->fresh();
    }

    private function crearPago(
        Pedido $pedido,
        float $monto,
        string $fechaPago,
        ?User $vendedor = null,
        string $estado = Pago::ESTADO_PAGADO
    ): Pago {
        return Pago::create([
            'pedido_id' => $pedido->id,
            'vendedor_id' => $vendedor?->id ?? $pedido->user_id,
            'registrado_por' => $vendedor?->id ?? $pedido->user_id,
            'monto' => $monto,
            'estado' => $estado,
            'medio' => 'transferencia',
            'medio_pago' => 'transferencia',
            'tipo_cobro' => 'parcial',
            'fecha_pago' => $fechaPago,
            'pagado_at' => $fechaPago,
            'moneda' => 'ARS',
        ]);
    }

    public function test_cohorte_del_mes_cierra_total_igual_cobrado_mas_por_cobrar_aunque_el_pago_entre_en_otro_mes(): void
    {
        $admin = $this->usuario('admin', 'admin@test.com');
        $vendedor = $this->usuario('vendedor', 'bruno@test.com');
        $cliente = $this->cliente();

        // Pedido creado en Diciembre 2026 ($1.000.000): seña en Dic ($400.000) y saldo en Enero 2027 ($300.000)
        $pedidoDic = $this->crearPedido($vendedor, $cliente, 1_000_000, '2026-12-10 10:00:00');
        $this->crearPago($pedidoDic, 400_000, '2026-12-10 10:05:00');
        $this->crearPago($pedidoDic, 300_000, '2027-01-05 12:00:00');
        // Pago anulado del mismo pedido: no debe contar
        $this->crearPago($pedidoDic, 200_000, '2026-12-11 10:00:00', $vendedor, Pago::ESTADO_ANULADO);

        // Pedido creado en Noviembre 2026 ($2.000.000) cobrado en Diciembre 2026: NO debe inflar Diciembre
        $pedidoNov = $this->crearPedido($vendedor, $cliente, 2_000_000, '2026-11-20 10:00:00');
        $this->crearPago($pedidoNov, 2_000_000, '2026-12-03 15:00:00');

        $response = $this->actingAs($admin)
            ->getJson("/api/metricas/cobros?mes=12&anio=2026&vendedor_id={$vendedor->id}")
            ->assertOk();

        $response->assertJsonPath('data.total_pedidos', 1000000);
        $response->assertJsonPath('data.cantidad_pedidos', 1);
        $response->assertJsonPath('data.cobrado', 700000);
        $response->assertJsonPath('data.cantidad_pagos', 2);
        $response->assertJsonPath('data.por_cobrar', 300000);
        $response->assertJsonPath('data.comision.porcentaje', 2);
        $response->assertJsonPath('data.comision.tasa', 0.02);
        $response->assertJsonPath('data.comision.base_escala', 1000000);
        $response->assertJsonPath('data.comision.sobre_cobrado', 14000);
        $response->assertJsonPath('data.comision.sobre_por_cobrar', 6000);
        $response->assertJsonPath('data.comision.sobre_total', 20000);
    }

    public function test_excluye_pedidos_eliminados_cancelados_y_reposiciones(): void
    {
        $admin = $this->usuario('admin', 'admin@test.com');
        $vendedor = $this->usuario('vendedor', 'vend@test.com');
        $cliente = $this->cliente();

        // Venta activa válida
        $activo = $this->crearPedido($vendedor, $cliente, 500_000, '2026-12-05 10:00:00', 'enviado');
        $this->crearPago($activo, 200_000, '2026-12-05 11:00:00');

        // Venta eliminada (soft delete) con pago
        $eliminado = $this->crearPedido($vendedor, $cliente, 300_000, '2026-12-06 10:00:00');
        $this->crearPago($eliminado, 300_000, '2026-12-06 11:00:00');
        $eliminado->delete();

        // Venta cancelada con pago
        $cancelado = $this->crearPedido($vendedor, $cliente, 400_000, '2026-12-07 10:00:00', 'cancelado');
        $this->crearPago($cancelado, 150_000, '2026-12-07 11:00:00');

        // Reposición
        $this->crearPedido($vendedor, $cliente, 0, '2026-12-08 10:00:00', 'pendiente', Pedido::TIPO_REPOSICION, $activo);

        $this->actingAs($admin)
            ->getJson("/api/metricas/cobros?mes=12&anio=2026&vendedor_id={$vendedor->id}")
            ->assertOk()
            ->assertJsonPath('data.total_pedidos', 500000)
            ->assertJsonPath('data.cantidad_pedidos', 1)
            ->assertJsonPath('data.cobrado', 200000)
            ->assertJsonPath('data.cantidad_pagos', 1)
            ->assertJsonPath('data.por_cobrar', 300000);
    }

    public function test_pago_cargado_por_admin_se_asigna_al_vendedor_del_pedido_y_cuenta_en_sus_metricas(): void
    {
        $admin = $this->usuario('admin', 'admin@test.com');
        $vendedor = $this->usuario('vendedor', 'vend@test.com');
        $cliente = $this->cliente();

        $pedido = $this->crearPedido($vendedor, $cliente, 600_000, '2026-12-10 10:00:00');

        // Admin registra un pago vía PagoController::store
        $pagoRes = $this->actingAs($admin)->postJson("/api/pedidos/{$pedido->id}/pagos", [
            'monto' => 250_000,
            'medio_pago' => 'transferencia',
            'tipo_cobro' => 'seña',
            'fecha_pago' => '2026-12-10',
        ])->assertCreated();

        $pagoRes->assertJsonPath('data.vendedor_id', $vendedor->id);
        $pagoRes->assertJsonPath('data.registrado_por', $admin->id);

        // Incluso un pago histórico con pagos.vendedor_id = admin sobre un pedido del vendedor debe contar para el vendedor
        $this->crearPago($pedido, 150_000, '2026-12-12 10:00:00', $admin);

        $this->actingAs($admin)
            ->getJson("/api/metricas/cobros?mes=12&anio=2026&vendedor_id={$vendedor->id}")
            ->assertOk()
            ->assertJsonPath('data.total_pedidos', 600000)
            ->assertJsonPath('data.cobrado', 400000)
            ->assertJsonPath('data.cantidad_pagos', 2)
            ->assertJsonPath('data.por_cobrar', 200000);
    }

    public function test_escala_de_comision_en_los_tres_tramos_y_cero_sin_vendedor(): void
    {
        $admin = $this->usuario('admin', 'admin@test.com');
        $v2 = $this->usuario('vendedor', 'v2@test.com');
        $v3 = $this->usuario('vendedor', 'v3@test.com');
        $v4 = $this->usuario('vendedor', 'v4@test.com');
        $cliente = $this->cliente();

        // Tramo 2% (< 40M): 39.999.999 -> cobrado 20M, por cobrar 19.999.999
        $p2 = $this->crearPedido($v2, $cliente, 39_999_999, '2026-12-01 10:00:00');
        $this->crearPago($p2, 20_000_000, '2026-12-02 10:00:00');

        // Tramo 3% (40M .. < 51M): 45M -> cobrado 30M, por cobrar 15M
        $p3 = $this->crearPedido($v3, $cliente, 45_000_000, '2026-12-01 10:00:00');
        $this->crearPago($p3, 30_000_000, '2026-12-02 10:00:00');

        // Tramo 4% (>= 51M): 51M -> cobrado 40M, por cobrar 11M
        $p4 = $this->crearPedido($v4, $cliente, 51_000_000, '2026-12-01 10:00:00');
        $this->crearPago($p4, 40_000_000, '2026-12-02 10:00:00');

        // Verificar tramo 2%
        $this->actingAs($admin)
            ->getJson("/api/metricas/cobros?mes=12&anio=2026&vendedor_id={$v2->id}")
            ->assertOk()
            ->assertJsonPath('data.comision.porcentaje', 2)
            ->assertJsonPath('data.comision.tasa', 0.02)
            ->assertJsonPath('data.comision.sobre_cobrado', 400000)
            ->assertJsonPath('data.comision.sobre_por_cobrar', 399999.98)
            ->assertJsonPath('data.comision.sobre_total', 799999.98);

        // Verificar tramo 3%
        $this->actingAs($admin)
            ->getJson("/api/metricas/cobros?mes=12&anio=2026&vendedor_id={$v3->id}")
            ->assertOk()
            ->assertJsonPath('data.comision.porcentaje', 3)
            ->assertJsonPath('data.comision.tasa', 0.03)
            ->assertJsonPath('data.comision.sobre_cobrado', 900000)
            ->assertJsonPath('data.comision.sobre_por_cobrar', 450000)
            ->assertJsonPath('data.comision.sobre_total', 1350000);

        // Verificar tramo 4%
        $this->actingAs($admin)
            ->getJson("/api/metricas/cobros?mes=12&anio=2026&vendedor_id={$v4->id}")
            ->assertOk()
            ->assertJsonPath('data.comision.porcentaje', 4)
            ->assertJsonPath('data.comision.tasa', 0.04)
            ->assertJsonPath('data.comision.sobre_cobrado', 1600000)
            ->assertJsonPath('data.comision.sobre_por_cobrar', 440000)
            ->assertJsonPath('data.comision.sobre_total', 2040000);

        // Sin vendedor_id (toda la fábrica): comisiones en 0, base_escala = suma total
        $this->actingAs($admin)
            ->getJson('/api/metricas/cobros?mes=12&anio=2026')
            ->assertOk()
            ->assertJsonPath('data.vendedor_id', null)
            ->assertJsonPath('data.total_pedidos', 135999999)
            ->assertJsonPath('data.comision.porcentaje', 0)
            ->assertJsonPath('data.comision.tasa', 0)
            ->assertJsonPath('data.comision.base_escala', 135999999)
            ->assertJsonPath('data.comision.sobre_cobrado', 0)
            ->assertJsonPath('data.comision.sobre_por_cobrar', 0)
            ->assertJsonPath('data.comision.sobre_total', 0);

        // Un vendedor autenticado siempre ve solo sus propias métricas aunque pase otro vendedor_id
        $this->actingAs($v3)
            ->getJson("/api/metricas/cobros?mes=12&anio=2026&vendedor_id={$v4->id}")
            ->assertOk()
            ->assertJsonPath('data.vendedor_id', $v3->id)
            ->assertJsonPath('data.total_pedidos', 45000000)
            ->assertJsonPath('data.comision.porcentaje', 3);
    }
}
