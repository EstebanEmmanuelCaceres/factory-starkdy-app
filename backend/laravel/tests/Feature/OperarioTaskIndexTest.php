<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Etapa;
use App\Models\EtapaProducto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ResponsableEtapa;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperarioTaskIndexTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Cliente $cliente;
    private EtapaProducto $etapaProducto;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);

        $this->cliente = Cliente::create([
            'nombre_cliente' => 'Cliente Test',
            'nombre_empresa' => 'Empresa Test',
            'email' => 'cliente@test.local',
        ]);

        $producto = Producto::create([
            'nombre' => 'Producto Test',
            'sku' => 'SKU-TEST',
            'cantidad' => 10,
            'precio' => 100.0,
        ]);

        $etapa = Etapa::create(['nombre' => 'Corte']);

        $this->etapaProducto = EtapaProducto::create([
            'producto_id' => $producto->id,
            'etapa_id' => $etapa->id,
            'orden' => 1,
        ]);

        Sanctum::actingAs($this->admin);
    }

    private function createTaskWithDueDate(string $codigo, ?string $fechaEntrega): ResponsableEtapa
    {
        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->admin->id,
            'codigo' => $codigo,
            'prioridad' => 'normal',
            'estado' => 'listo_para_produccion',
            'fecha_entrega' => $fechaEntrega,
        ]);

        return ResponsableEtapa::create([
            'pedido_id' => $pedido->id,
            'etapa_producto_id' => $this->etapaProducto->id,
            'user_id' => $this->admin->id,
            'estado' => 'pendiente',
        ]);
    }

    public function test_returns_due_date_and_sorts_by_fecha_entrega_asc_and_desc_with_nulls_last(): void
    {
        $taskNull = $this->createTaskWithDueDate('PED-NULL', null);
        $taskLate = $this->createTaskWithDueDate('PED-LATE', '2026-08-20');
        $taskEarly = $this->createTaskWithDueDate('PED-EARLY', '2026-08-05');
        $taskMid = $this->createTaskWithDueDate('PED-MID', '2026-08-12');

        $ascResponse = $this->getJson('/api/operario/tasks?sort_by=fecha_entrega&sort_dir=asc')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $ascData = $ascResponse->json('data');
        $this->assertSame(
            [$taskEarly->id, $taskMid->id, $taskLate->id, $taskNull->id],
            array_column($ascData, 'id')
        );
        $this->assertSame('2026-08-05', $ascData[0]['pedido']['fecha_entrega']);
        $this->assertNull($ascData[3]['pedido']['fecha_entrega']);

        $descResponse = $this->getJson('/api/operario/tasks?sort_by=fecha_entrega&sort_dir=desc')
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $descData = $descResponse->json('data');
        $this->assertSame(
            [$taskLate->id, $taskMid->id, $taskEarly->id, $taskNull->id],
            array_column($descData, 'id')
        );
        $this->assertSame('2026-08-20', $descData[0]['pedido']['fecha_entrega']);
        $this->assertNull($descData[3]['pedido']['fecha_entrega']);
    }

    public function test_supports_optional_per_page_30_and_preserves_unpaginated_default(): void
    {
        for ($i = 1; $i <= 35; $i++) {
            $day = str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT);
            $this->createTaskWithDueDate("PED-{$i}", "2026-09-{$day}");
        }

        // Default (sin per_page): devuelve todas sin meta
        $unpaginated = $this->getJson('/api/operario/tasks')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonMissingPath('meta');

        $this->assertCount(35, $unpaginated->json('data'));

        // Con per_page=30: página 1 tiene 30, página 2 tiene 5
        $page1 = $this->getJson('/api/operario/tasks?per_page=30&page=1&sort_by=fecha_entrega&sort_dir=asc')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 30)
            ->assertJsonPath('meta.total', 35);

        $this->assertCount(30, $page1->json('data'));

        $page2 = $this->getJson('/api/operario/tasks?per_page=30&page=2&sort_by=fecha_entrega&sort_dir=asc')
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 30)
            ->assertJsonPath('meta.total', 35);

        $this->assertCount(5, $page2->json('data'));
    }
}
