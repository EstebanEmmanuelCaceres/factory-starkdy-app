<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CambiarVendedorPedidoTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $slug, string $email): User
    {
        return User::create([
            'name' => ucfirst($slug) . " $email",
            'email' => $email,
            'password' => bcrypt('password'),
            'role_id' => Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)])->id,
        ]);
    }

    private function pedidoDe(User $vendedor): Pedido
    {
        $cliente = Cliente::create(['nombre_cliente' => 'Ana', 'nombre_empresa' => 'Kiosco', 'telefono' => '1']);

        return Pedido::create([
            'cliente_id' => $cliente->id, 'user_id' => $vendedor->id, 'codigo' => 'PD-1',
            'prioridad' => 'normal', 'precio' => 100, 'estado' => 'pendiente',
        ]);
    }

    public function test_el_admin_cambia_el_vendedor_del_pedido(): void
    {
        $admin = $this->usuario('admin', 'a@example.com');
        $pedido = $this->pedidoDe($this->usuario('vendedor', 'v1@example.com'));
        $otro = $this->usuario('vendedor', 'v2@example.com');

        $this->actingAs($admin)->patchJson("/api/pedidos/{$pedido->id}", ['user_id' => $otro->id])
            ->assertOk()
            ->assertJsonPath('data.user.id', $otro->id);

        $this->assertSame($otro->id, $pedido->fresh()->user_id);
    }

    public function test_otros_roles_no_pueden_cambiar_el_vendedor(): void
    {
        $vendedor = $this->usuario('vendedor', 'v1@example.com');
        $pedido = $this->pedidoDe($vendedor);
        $otro = $this->usuario('vendedor', 'v2@example.com');

        foreach ([$vendedor, $this->usuario('encargado', 'e@example.com')] as $quien) {
            $this->actingAs($quien)->patchJson("/api/pedidos/{$pedido->id}", ['user_id' => $otro->id])->assertForbidden();
        }

        $this->assertSame($vendedor->id, $pedido->fresh()->user_id);
    }

    public function test_el_vendedor_tiene_que_existir(): void
    {
        $admin = $this->usuario('admin', 'a@example.com');
        $pedido = $this->pedidoDe($this->usuario('vendedor', 'v1@example.com'));

        $this->actingAs($admin)->patchJson("/api/pedidos/{$pedido->id}", ['user_id' => 99999])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');
    }

    public function test_los_cobros_del_pedido_pasan_al_nuevo_vendedor_y_se_pueden_ajustar_despues(): void
    {
        $admin = $this->usuario('admin', 'a@example.com');
        $viejo = $this->usuario('vendedor', 'v1@example.com');
        $nuevo = $this->usuario('vendedor', 'v2@example.com');
        $pedido = $this->pedidoDe($viejo);
        $cobro = Pago::create([
            'pedido_id' => $pedido->id, 'vendedor_id' => $viejo->id, 'monto' => 50, 'estado' => 'pagado',
            'medio' => 'efectivo', 'medio_pago' => 'efectivo', 'tipo_cobro' => 'seña', 'fecha_pago' => '2026-11-27',
        ]);

        $this->actingAs($admin)->patchJson("/api/pedidos/{$pedido->id}", ['user_id' => $nuevo->id])->assertOk();
        $this->assertSame($nuevo->id, $cobro->fresh()->vendedor_id);

        // El cobro que no tenía que pasarse se deja con el vendedor anterior
        $this->actingAs($admin)->patchJson("/api/admin/cobros/{$cobro->id}", ['vendedor_id' => $viejo->id])->assertOk();

        $this->assertSame(0, Pago::delVendedor($nuevo->id)->count());
        $this->assertSame(1, Pago::delVendedor($viejo->id)->count());

        $this->actingAs($admin)
            ->getJson('/api/metricas/vendedores-diario?fecha_desde=2026-11-26&fecha_hasta=2026-11-30')
            ->assertOk();
    }
}
