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
use Tests\TestCase;

class ProductoDefaultEtapasTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_product_starts_without_automatic_etapas(): void
    {
        $producto = Producto::create([
            'nombre' => 'Producto Nuevo Demo',
            'precio' => 5000.0,
        ]);

        // Verificar que no se asignan etapas ni dependencias automáticamente al producto
        $this->assertDatabaseCount('etapas_productos', 0);
        $this->assertDatabaseCount('etapa_producto_dependencias', 0);
        $this->assertCount(0, EtapaProducto::where('producto_id', $producto->id)->get());
        $this->assertFalse($producto->tieneEtapasPersonalizadas());
    }

    public function test_pedido_tasks_follow_the_locked_unlocked_sequence(): void
    {
        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $user = User::create([
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);
        $cliente = Cliente::create([
            'nombre_cliente' => 'Cliente Demo',
            'email' => 'cliente@example.com',
        ]);

        $producto = Producto::create([
            'nombre' => 'Silla Gamer',
            'precio' => 25000.0,
        ]);
        $producto->asignarEtapasPorDefecto();

        $pedido = Pedido::create([
            'codigo' => 'PED-TEST-100',
            'cliente_id' => $cliente->id,
            'user_id' => $user->id,
            'prioridad' => 'normal',
            'estado' => 'presupuestado',
            'monto_total' => 25000.0,
        ]);

        $pedido->productos()->attach($producto->id, ['cantidad' => 1]);
        $pedido->generarTareas();

        // Obtener tareas generadas
        $tareaDiseno = ResponsableEtapa::where('pedido_id', $pedido->id)
            ->whereHas('etapaProducto.etapa', function ($q) {
                $q->where('nombre', 'diseño');
            })->first();

        $tareaProduccion = ResponsableEtapa::where('pedido_id', $pedido->id)
            ->whereHas('etapaProducto.etapa', function ($q) {
                $q->where('nombre', 'produccion');
            })->first();

        $tareaFinalizado = ResponsableEtapa::where('pedido_id', $pedido->id)
            ->whereHas('etapaProducto.etapa', function ($q) {
                $q->where('nombre', 'finalizado');
            })->first();

        // 1. Estado inicial
        $this->assertEquals('pendiente', $tareaDiseno->estado, 'Diseño debe estar disponible (pendiente).');
        $this->assertEquals('bloqueada', $tareaProduccion->estado, 'Producción debe estar bloqueada.');
        $this->assertEquals('bloqueada', $tareaFinalizado->estado, 'Finalizado debe estar bloqueado.');

        $workflowService = app(\App\Services\PedidoWorkflowService::class);

        // 2. Marcar diseño como completado
        $workflowService->completarTarea($tareaDiseno, null, 'Diseño completado');

        $tareaProduccion->refresh();
        $tareaFinalizado->refresh();

        $this->assertEquals('pendiente', $tareaProduccion->estado, 'Producción debe desbloquearse (pendiente).');
        $this->assertEquals('bloqueada', $tareaFinalizado->estado, 'Finalizado aún debe seguir bloqueado.');

        // 3. Marcar producción como completada
        $workflowService->completarTarea($tareaProduccion, null, 'Producción completada');

        $tareaFinalizado->refresh();
        $this->assertEquals('pendiente', $tareaFinalizado->estado, 'Finalizado debe desbloquearse (pendiente).');

        // 4. Marcar la última tarea (finalizado) como completada y verificar que el pedido pasa a "completado"
        $workflowService->completarTarea($tareaFinalizado, null, 'Finalizado completado');
        $pedido->refresh();
        $this->assertEquals('completado', $pedido->estado, 'El pedido debe marcarse como completado cuando todas las tareas de sus productos finalizaron.');
    }
}
