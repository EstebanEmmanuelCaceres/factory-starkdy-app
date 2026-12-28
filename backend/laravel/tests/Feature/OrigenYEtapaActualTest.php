<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Etapa;
use App\Models\EtapaProducto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ResponsableEtapa;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrigenYEtapaActualTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendedor;
    private User $operario;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $rolAdmin = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $rolVendedor = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);
        $rolOperario = Role::create(['name' => 'Operario', 'slug' => 'operario']);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolAdmin->id,
        ]);

        $this->vendedor = User::create([
            'name' => 'Vendedor',
            'email' => 'vendedor@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolVendedor->id,
        ]);

        $this->operario = User::create([
            'name' => 'Operario',
            'email' => 'operario@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolOperario->id,
        ]);

        $this->cliente = Cliente::create([
            'nombre_cliente' => 'Cliente Demo',
            'nombre_empresa' => 'Empresa Demo',
            'telefono' => 'Sin teléfono',
        ]);
    }

    public function test_tiendanube_manual_y_webhook_usan_el_mismo_origen_tiendanube(): void
    {
        // Pedido manual con canal_marketing = 'tiendanube'
        $response = $this->actingAs($this->vendedor)->postJson('/api/pedidos', [
            'cliente_id' => $this->cliente->id,
            'codigo' => 'PED-TN-MAN-1',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(10)->toDateString(),
            'precio' => 25000,
            'canal_marketing' => 'tiendanube',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.origen', 'tiendanube')
            ->assertJsonPath('data.canal_marketing', 'tiendanube')
            ->assertJsonPath('data.atribucion_tipo', 'manual');

        // Pedido simulando webhook Tiendanube
        Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'TN-999',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(10)->toDateString(),
            'precio' => 30000,
            'origen' => 'tiendanube',
            'tiendanube_order_id' => '999',
        ]);

        // Valor obsoleto 'tiendanube_web' es rechazado
        $this->actingAs($this->vendedor)->postJson('/api/pedidos', [
            'cliente_id' => $this->cliente->id,
            'codigo' => 'PED-TN-WEB-OLD',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(10)->toDateString(),
            'precio' => 10000,
            'canal_marketing' => 'tiendanube_web',
        ])->assertStatus(422);

        // Ambos aparecen juntos al filtrar por origen o canal_marketing = 'tiendanube'
        $this->actingAs($this->admin)
            ->getJson('/api/pedidos?origen=tiendanube')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->admin)
            ->getJson('/api/pedidos?canal_marketing=tiendanube')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_mercadolibre_en_creacion_edicion_y_atribucion_asigna_prioridad_alta_automaticamente(): void
    {
        // 1) Creación enviando canal_marketing = 'mercadolibre' con prioridad = 'normal' -> fuerza 'alta'
        $res1 = $this->actingAs($this->vendedor)->postJson('/api/pedidos', [
            'cliente_id' => $this->cliente->id,
            'codigo' => 'PED-ML-1',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(7)->toDateString(),
            'precio' => 40000,
            'canal_marketing' => 'mercadolibre',
        ]);

        $res1->assertCreated()
            ->assertJsonPath('data.origen', 'mercadolibre')
            ->assertJsonPath('data.canal_marketing', 'mercadolibre')
            ->assertJsonPath('data.prioridad', 'alta')
            ->assertJsonPath('data.atribucion_tipo', 'manual');

        // 2) Creación enviando origen = 'mercadolibre' sin prioridad -> fuerza 'alta'
        $res2 = $this->actingAs($this->vendedor)->postJson('/api/pedidos', [
            'cliente_id' => $this->cliente->id,
            'codigo' => 'PED-ML-2',
            'fecha_entrega' => now()->addDays(7)->toDateString(),
            'precio' => 50000,
            'origen' => 'mercadolibre',
        ]);

        $res2->assertCreated()
            ->assertJsonPath('data.origen', 'mercadolibre')
            ->assertJsonPath('data.canal_marketing', 'mercadolibre')
            ->assertJsonPath('data.prioridad', 'alta');

        // 3) PATCH /atribucion a mercadolibre en un pedido normal -> pasa a prioridad 'alta'
        $pedidoNormal = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-NORM-1',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(7)->toDateString(),
            'precio' => 20000,
        ]);

        $this->actingAs($this->vendedor)
            ->patchJson("/api/pedidos/{$pedidoNormal->id}/atribucion", [
                'canal_marketing' => 'mercadolibre',
            ])
            ->assertOk()
            ->assertJsonPath('data.origen', 'mercadolibre')
            ->assertJsonPath('data.canal_marketing', 'mercadolibre')
            ->assertJsonPath('data.prioridad', 'alta');

        // 4) PATCH /atribucion cambiando de mercadolibre a local (sin tiendanube_order_id) -> origen vuelve a manual
        $this->actingAs($this->vendedor)
            ->patchJson("/api/pedidos/{$pedidoNormal->id}/atribucion", [
                'canal_marketing' => 'local',
            ])
            ->assertOk()
            ->assertJsonPath('data.origen', 'manual')
            ->assertJsonPath('data.canal_marketing', 'local');

        // 5) PATCH /api/pedidos/{id} cambiando origen a mercadolibre -> fuerza prioridad 'alta'
        $pedidoOtro = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-NORM-2',
            'prioridad' => 'normal',
            'fecha_entrega' => now()->addDays(7)->toDateString(),
            'precio' => 15000,
        ]);

        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoOtro->id}", [
                'origen' => 'mercadolibre',
            ])
            ->assertOk()
            ->assertJsonPath('data.origen', 'mercadolibre')
            ->assertJsonPath('data.canal_marketing', 'mercadolibre')
            ->assertJsonPath('data.prioridad', 'alta');
    }

    public function test_listado_de_pedidos_incluye_etapa_actual_y_operario_puede_completarla(): void
    {
        $producto = Producto::create(['nombre' => 'Banner Rollup', 'precio' => 12000]);
        $etapa1 = Etapa::create(['nombre' => 'Impresión']);
        $etapa2 = Etapa::create(['nombre' => 'Armado']);

        $ep1 = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $etapa1->id, 'orden' => 1]);
        $ep2 = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $etapa2->id, 'orden' => 2]);

        DB::table('etapa_producto_dependencias')->insert([
            'etapa_producto_id' => $ep2->id,
            'depende_de_etapa_producto_id' => $ep1->id,
        ]);

        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-OP-1',
            'prioridad' => 'normal',
            'estado' => 'en_progreso',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 12000,
        ]);
        $pedido->productos()->attach($producto->id, ['cantidad' => 1]);
        $pedido->generarTareas();

        // Operario lista pedidos y ve etapa_actual = Impresión (Armado está bloqueada)
        $listRes = $this->actingAs($this->operario)->getJson('/api/pedidos');
        $listRes->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.etapa_actual.nombre', 'Impresión')
            ->assertJsonPath('data.0.etapa_actual.estado', 'pendiente')
            ->assertJsonPath('data.0.etapa_actual.producto_nombre', 'Banner Rollup')
            ->assertJsonCount(1, 'data.0.etapas_activas');

        $task1Id = $listRes->json('data.0.etapa_actual.id');
        $this->assertNotNull($task1Id);

        // Operario completa la etapa 1 directamente desde el endpoint de tareas
        $this->actingAs($this->operario)
            ->postJson("/api/operario/tasks/{$task1Id}/complete")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.task.estado', 'completado');

        // Ahora etapa_actual es Armado (desbloqueada)
        $listRes2 = $this->actingAs($this->operario)->getJson('/api/pedidos');
        $listRes2->assertOk()
            ->assertJsonPath('data.0.etapa_actual.nombre', 'Armado')
            ->assertJsonPath('data.0.etapa_actual.estado', 'pendiente');

        $task2Id = $listRes2->json('data.0.etapa_actual.id');

        // Operario completa la etapa 2 -> pedido pasa a completado y etapa_actual es null
        $this->actingAs($this->operario)
            ->postJson("/api/operario/tasks/{$task2Id}/complete")
            ->assertOk();

        $this->actingAs($this->operario)
            ->getJson("/api/pedidos/{$pedido->id}")
            ->assertOk()
            ->assertJsonPath('data.estado', 'completado')
            ->assertJsonPath('data.etapa_actual', null)
            ->assertJsonCount(0, 'data.etapas_activas');
    }

    public function test_etapa_en_progreso_tiene_prioridad_sobre_pendiente_en_etapa_actual(): void
    {
        $producto = Producto::create(['nombre' => 'Taza Sublimada', 'precio' => 5000]);
        $etapaA = Etapa::create(['nombre' => 'Diseño']);
        $etapaB = Etapa::create(['nombre' => 'Sublimación']);

        $epA = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $etapaA->id, 'orden' => 1]);
        $epB = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $etapaB->id, 'orden' => 2]);

        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-OP-2',
            'prioridad' => 'normal',
            'estado' => 'en_progreso',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 5000,
        ]);
        $pedido->productos()->attach($producto->id, ['cantidad' => 1]);
        $pedido->generarTareas();

        // Marcar etapaB (orden 2) como en_progreso mientras etapaA (orden 1) sigue pendiente
        ResponsableEtapa::where('pedido_id', $pedido->id)
            ->where('etapa_producto_id', $epB->id)
            ->update(['estado' => 'en_progreso']);

        $this->actingAs($this->operario)
            ->getJson('/api/pedidos')
            ->assertOk()
            ->assertJsonPath('data.0.etapa_actual.nombre', 'Sublimación')
            ->assertJsonPath('data.0.etapa_actual.estado', 'en_progreso')
            ->assertJsonCount(2, 'data.0.etapas_activas');
    }

    public function test_multiproducto_filtra_etapas_por_categoria_del_operario_con_fallback_y_soporta_iniciar_etapa(): void
    {
        $catCorte = Categoria::create(['nombre' => 'Corte']);
        $catImpresion = Categoria::create(['nombre' => 'Impresión']);
        $catArmado = Categoria::create(['nombre' => 'Armado']);

        $etapaCorte = Etapa::create(['nombre' => 'Corte Láser']);
        $etapaCorte->categorias()->attach($catCorte->id);

        $etapaImpresion = Etapa::create(['nombre' => 'Impresión UV']);
        $etapaImpresion->categorias()->attach($catImpresion->id);

        $prodA = Producto::create(['nombre' => 'Acrílico A4', 'precio' => 8000]);
        $prodB = Producto::create(['nombre' => 'Lona Front', 'precio' => 15000]);

        EtapaProducto::create(['producto_id' => $prodA->id, 'etapa_id' => $etapaCorte->id, 'orden' => 1]);
        EtapaProducto::create(['producto_id' => $prodB->id, 'etapa_id' => $etapaImpresion->id, 'orden' => 1]);

        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-MULTI-1',
            'prioridad' => 'normal',
            'estado' => 'listo_para_produccion',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 23000,
        ]);
        $pedido->productos()->attach($prodA->id, ['cantidad' => 1]);
        $pedido->productos()->attach($prodB->id, ['cantidad' => 2]);
        $pedido->generarTareas();

        // Operario con categoría Impresión -> en pedido multiproducto ve solo Impresión UV (Lona Front)
        $this->operario->categorias()->sync([$catImpresion->id]);

        $res = $this->actingAs($this->operario)->getJson('/api/pedidos');
        $res->assertOk()
            ->assertJsonPath('data.0.productos_count', 2)
            ->assertJsonCount(1, 'data.0.etapas_activas')
            ->assertJsonPath('data.0.etapa_actual.nombre', 'Impresión UV')
            ->assertJsonPath('data.0.etapa_actual.producto_nombre', 'Lona Front')
            ->assertJsonPath('data.0.etapa_actual.categoria_id', $catImpresion->id)
            ->assertJsonPath('data.0.etapa_actual.categoria_nombre', 'Impresión')
            ->assertJsonPath('data.0.etapa_actual.es_mi_categoria', true)
            ->assertJsonPath('data.0.etapa_actual.puede_operar', true);

        $taskId = $res->json('data.0.etapa_actual.id');

        // Operario inicia la etapa -> pasa a en_progreso y el pedido pasa a en_progreso
        $this->actingAs($this->operario)
            ->postJson("/api/operario/tasks/{$taskId}/start")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.estado', 'en_progreso');

        // Intentar iniciar nuevamente devuelve 422
        $this->actingAs($this->operario)
            ->postJson("/api/operario/tasks/{$taskId}/start")
            ->assertStatus(422);

        $this->actingAs($this->operario)
            ->getJson('/api/pedidos')
            ->assertOk()
            ->assertJsonPath('data.0.estado', 'en_progreso')
            ->assertJsonPath('data.0.etapa_actual.estado', 'en_progreso');

        // Fallback: otro operario de categoría Armado sin etapas activas ni asignadas ve todas las activas como referencia
        $operarioArmado = User::create([
            'name' => 'Operario Armado',
            'email' => 'armado@example.com',
            'password' => bcrypt('password'),
            'role_id' => $this->operario->role_id,
        ]);
        $operarioArmado->categorias()->sync([$catArmado->id]);

        $this->actingAs($operarioArmado)
            ->getJson('/api/pedidos')
            ->assertOk()
            ->assertJsonPath('data.0.productos_count', 2)
            ->assertJsonCount(2, 'data.0.etapas_activas')
            ->assertJsonPath('data.0.etapa_actual.es_mi_categoria', false)
            ->assertJsonPath('data.0.etapa_actual.puede_operar', false);
    }

    public function test_pedido_un_solo_producto_mantiene_comportamiento_estandar_sin_filtrar_por_categoria(): void
    {
        $catCorte = Categoria::create(['nombre' => 'Corte']);
        $catArmado = Categoria::create(['nombre' => 'Armado']);

        $etapaCorte = Etapa::create(['nombre' => 'Corte']);
        $etapaCorte->categorias()->attach($catCorte->id);

        $prod = Producto::create(['nombre' => 'Cartel Único', 'precio' => 9000]);
        EtapaProducto::create(['producto_id' => $prod->id, 'etapa_id' => $etapaCorte->id, 'orden' => 1]);

        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-SINGLE-1',
            'prioridad' => 'normal',
            'estado' => 'en_progreso',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 9000,
        ]);
        $pedido->productos()->attach($prod->id, ['cantidad' => 1]);
        $pedido->generarTareas();

        $this->operario->categorias()->sync([$catArmado->id]);

        $this->actingAs($this->operario)
            ->getJson('/api/pedidos')
            ->assertOk()
            ->assertJsonPath('data.0.productos_count', 1)
            ->assertJsonPath('data.0.etapa_actual.nombre', 'Corte')
            ->assertJsonPath('data.0.etapa_actual.producto_nombre', 'Cartel Único');
    }

    public function test_todos_los_roles_ven_etapa_actual_pero_solo_operario_y_admin_pueden_completarla(): void
    {
        $rolEncargado = Role::firstOrCreate(['slug' => 'encargado'], ['name' => 'Encargado']);
        $rolDisenadora = Role::firstOrCreate(['slug' => 'disenadora'], ['name' => 'Diseñadora']);

        $encargado = User::create([
            'name' => 'Encargado',
            'email' => 'encargado@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolEncargado->id,
        ]);

        $disenadora = User::create([
            'name' => 'Diseñadora',
            'email' => 'disenadora@example.com',
            'password' => bcrypt('password'),
            'role_id' => $rolDisenadora->id,
        ]);

        $producto = Producto::create(['nombre' => 'Letrero Corpóreo', 'precio' => 25000]);
        $etapa1 = Etapa::create(['nombre' => 'Corte CNC']);
        $etapa2 = Etapa::create(['nombre' => 'Pintura']);
        $ep1 = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $etapa1->id, 'orden' => 1]);
        $ep2 = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $etapa2->id, 'orden' => 2]);
        DB::table('etapa_producto_dependencias')->insert([
            'etapa_producto_id' => $ep2->id,
            'depende_de_etapa_producto_id' => $ep1->id,
        ]);

        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PED-ROLES-1',
            'prioridad' => 'normal',
            'estado' => 'en_progreso',
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'precio' => 25000,
        ]);
        $pedido->productos()->attach($producto->id, ['cantidad' => 1]);
        $pedido->generarTareas();

        // Todos los roles ven etapa_actual; solo admin y operario tienen puede_operar = true
        foreach ([
            [$this->vendedor, false],
            [$encargado, false],
            [$disenadora, false],
            [$this->operario, true],
            [$this->admin, true],
        ] as [$user, $puedeOperarEsperado]) {
            $this->actingAs($user)
                ->getJson('/api/pedidos')
                ->assertOk()
                ->assertJsonPath('data.0.etapa_actual.nombre', 'Corte CNC')
                ->assertJsonPath('data.0.etapa_actual.puede_operar', $puedeOperarEsperado);
        }

        $task1Id = ResponsableEtapa::where('pedido_id', $pedido->id)
            ->where('etapa_producto_id', $ep1->id)
            ->value('id');
        $task2Id = ResponsableEtapa::where('pedido_id', $pedido->id)
            ->where('etapa_producto_id', $ep2->id)
            ->value('id');

        // Vendedor, encargado y diseñadora reciben 403 al intentar completar una etapa
        foreach ([$this->vendedor, $encargado, $disenadora] as $rolSinPermiso) {
            $this->actingAs($rolSinPermiso)
                ->postJson("/api/operario/tasks/{$task1Id}/complete")
                ->assertStatus(403);
        }

        // Operario puede completar la etapa 1
        $this->actingAs($this->operario)
            ->postJson("/api/operario/tasks/{$task1Id}/complete")
            ->assertOk()
            ->assertJsonPath('data.task.estado', 'completado');

        // Admin puede completar la etapa 2
        $this->actingAs($this->admin)
            ->postJson("/api/operario/tasks/{$task2Id}/complete")
            ->assertOk()
            ->assertJsonPath('data.task.estado', 'completado');
    }
}
