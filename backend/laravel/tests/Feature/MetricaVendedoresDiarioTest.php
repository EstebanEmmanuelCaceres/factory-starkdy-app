<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MetricaVendedoresDiarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_excluye_fines_de_semana_y_solo_incluye_rol_vendedor(): void
    {
        $rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $rolVendedor = Role::firstOrCreate(['slug' => 'vendedor'], ['name' => 'Vendedor']);
        $rolDisenador = Role::firstOrCreate(['slug' => 'disenador'], ['name' => 'Diseñador']);

        $admin = User::create([
            'name' => 'Admin Usuario',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'role_id' => $rolAdmin->id,
        ]);
        $vendedor = User::create([
            'name' => 'Vendedor Uno',
            'email' => 'vendedor@test.com',
            'password' => bcrypt('password'),
            'role_id' => $rolVendedor->id,
        ]);
        $disenador = User::create([
            'name' => 'Disenador Uno',
            'email' => 'disenador@test.com',
            'password' => bcrypt('password'),
            'role_id' => $rolDisenador->id,
        ]);

        $cliente = Cliente::create([
            'nombre_cliente' => 'Cliente Test',
            'nombre_empresa' => 'Empresa Test',
            'telefono' => '1122334455',
        ]);

        // Viernes 2026-11-27 (hábil), Sábado 2026-11-28 (fin de semana), Domingo 2026-11-29 (fin de semana), Lunes 2026-11-30 (hábil)
        $pedidoVendedor = Pedido::create([
            'cliente_id' => $cliente->id,
            'user_id' => $vendedor->id,
            'codigo' => 'PD-1001',
            'prioridad' => 'normal',
            'precio' => 10000,
            'estado' => 'en_progreso',
        ]);
        Pedido::whereKey($pedidoVendedor->id)->update(['created_at' => '2026-11-27 10:00:00']);

        Pago::create([
            'pedido_id' => $pedidoVendedor->id,
            'monto' => 6000,
            'estado' => 'pagado',
            'medio_pago' => 'transferencia',
            'tipo_cobro' => 'parcial',
            'fecha_pago' => '2026-11-27 12:00:00',
        ]);

        // Pedido y pago creados por admin y diseñador (NO deben aparecer en el gráfico)
        foreach ([$admin, $disenador] as $idx => $usuarioNoVendedor) {
            $pedidoOtro = Pedido::create([
                'cliente_id' => $cliente->id,
                'user_id' => $usuarioNoVendedor->id,
                'codigo' => 'PD-200' . $idx,
                'prioridad' => 'normal',
                'precio' => 25000,
                'estado' => 'en_progreso',
            ]);
            Pedido::whereKey($pedidoOtro->id)->update(['created_at' => '2026-11-30 11:00:00']);

            Pago::create([
                'pedido_id' => $pedidoOtro->id,
                'monto' => 25000,
                'estado' => 'pagado',
                'medio_pago' => 'efectivo',
                'tipo_cobro' => 'unico',
                'fecha_pago' => '2026-11-30 11:30:00',
            ]);
        }

        $response = $this->actingAs($admin)
            ->getJson('/api/metricas/vendedores-diario?fecha_desde=2026-11-26&fecha_hasta=2026-11-30')
            ->assertOk();

        // Jueves 26, Viernes 27, Lunes 30 (se excluyen Sábado 28 y Domingo 29)
        $response->assertJsonPath('data.fechas', ['2026-11-26', '2026-11-27', '2026-11-30']);

        // Únicamente el usuario con rol vendedor
        $vendedores = $response->json('data.vendedores');
        $this->assertCount(1, $vendedores);
        $this->assertSame($vendedor->id, $vendedores[0]['id']);
        $this->assertSame([0, 6000, 0], $vendedores[0]['series']['cobros']);
        $this->assertSame([0, 10000, 0], $vendedores[0]['series']['ventas']);
    }
}
