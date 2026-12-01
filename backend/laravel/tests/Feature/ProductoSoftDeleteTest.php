<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoImagen;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductoSoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin-softdelete@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);

        $this->cliente = Cliente::create([
            'nombre_cliente' => 'Cliente Test',
            'nombre_empresa' => 'Empresa Test',
            'telefono' => '1122334455',
            'email' => 'cliente-softdelete@example.com',
        ]);
    }

    public function test_etapas_index_permite_consultar_producto_con_soft_delete_y_sync_lo_rechaza(): void
    {
        $producto = Producto::create([
            'nombre' => 'Producto Legacy',
            'precio' => 1000,
        ]);
        $producto->asignarEtapasPorDefecto();

        $this->assertCount(3, $producto->etapasProductos);

        $producto->delete();

        $this->actingAs($this->admin)
            ->getJson("/api/productos/{$producto->id}/etapas")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(3, 'data');

        $this->actingAs($this->admin)
            ->postJson("/api/productos/{$producto->id}/etapas/sync", [
                'etapas' => [
                    ['nombre' => 'diseño', 'orden' => 1],
                ],
            ])
            ->assertStatus(404);
    }

    public function test_crear_pedido_rechaza_producto_con_soft_delete(): void
    {
        $activo = Producto::create(['nombre' => 'Producto Activo', 'precio' => 5000]);
        $eliminado = Producto::create(['nombre' => 'Producto Eliminado', 'precio' => 3000]);
        $eliminado->delete();

        $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-SD-001',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 3000,
                'productos' => [
                    ['id' => $eliminado->id, 'cantidad' => 1],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['productos.0.id']);

        $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-SD-002',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 5000,
                'productos' => [
                    ['id' => $activo->id, 'cantidad' => 2],
                ],
            ])
            ->assertCreated();
    }

    public function test_editar_pedido_permite_mantener_producto_con_soft_delete_y_rechaza_agregar_uno_ajeno(): void
    {
        $prodAdjunto = Producto::create([
            'nombre' => 'Sticker DTF UV',
            'precio' => 4500,
            'atributos' => [
                [
                    'clave' => 'medida',
                    'etiqueta' => 'Medida',
                    'tipo' => 'texto',
                    'placeholder' => 'Escribir en formato 5x5',
                ],
            ],
        ]);
        $prodAdjunto->asignarEtapasPorDefecto();
        $prodAjeno = Producto::create(['nombre' => 'Otro Producto Legacy', 'precio' => 2000]);
        $prodNuevoActivo = Producto::create(['nombre' => 'Producto Nuevo TN', 'precio' => 8000]);

        $crearRes = $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-SD-010',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(10)->toDateString(),
                'precio' => 9000,
                'comentario' => 'Pedido inicial',
                'productos' => [
                    [
                        'id' => $prodAdjunto->id,
                        'cantidad' => 2,
                        'atributos' => ['medida' => '5x5'],
                    ],
                ],
            ])
            ->assertCreated();

        $pedidoId = $crearRes->json('data.id');
        $pedido = Pedido::findOrFail($pedidoId);
        $this->assertSame(3, $pedido->tareas()->count());

        // Soft-delete de ambos productos legacy
        $prodAdjunto->delete();
        $prodAjeno->delete();

        // 1. Mantener el producto ya asociado (con cambio de cantidad y comentario) debe funcionar y conservar tareas/atributos
        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoId}", [
                'comentario' => 'Comentario editado',
                'productos' => [
                    [
                        'id' => $prodAdjunto->id,
                        'cantidad' => 3,
                        'atributos' => ['medida' => '5x5'],
                    ],
                ],
            ])
            ->assertOk();

        $pedido->refresh();
        $pedido->load('productos');
        $this->assertCount(1, $pedido->productos);
        $this->assertSame($prodAdjunto->id, $pedido->productos->first()->id);
        $this->assertSame(3, (int) $pedido->productos->first()->pivot->cantidad);
        $this->assertSame('5x5', $pedido->productos->first()->pivot->atributos->medida);
        $this->assertStringContainsString('Sticker DTF UV x3: Medida: 5x5', (string) $pedido->comentario);
        $this->assertSame(3, $pedido->tareas()->count());

        // 2. Intentar agregar un producto soft-deleted que NO estaba en el pedido debe rechazarse con 422
        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoId}", [
                'productos' => [
                    [
                        'id' => $prodAdjunto->id,
                        'cantidad' => 3,
                        'atributos' => ['medida' => '5x5'],
                    ],
                    [
                        'id' => $prodAjeno->id,
                        'cantidad' => 1,
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['productos.1.id']);

        // 3. Mantener el producto legacy ya asociado + agregar un producto activo nuevo debe funcionar
        $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoId}", [
                'productos' => [
                    [
                        'id' => $prodAdjunto->id,
                        'cantidad' => 3,
                        'atributos' => ['medida' => '5x5'],
                    ],
                    [
                        'id' => $prodNuevoActivo->id,
                        'cantidad' => 1,
                    ],
                ],
            ])
            ->assertOk();

        $this->assertCount(2, $pedido->fresh('productos')->productos);
    }

    public function test_producto_imagen_conserva_relacion_producto_con_soft_delete(): void
    {
        $producto = Producto::create(['nombre' => 'Producto Con Foto', 'precio' => 1500]);
        $imagen = ProductoImagen::create([
            'producto_id' => $producto->id,
            'url' => 'https://example.test/foto.jpg',
            'orden' => 1,
            'es_principal' => true,
        ]);

        $producto->delete();

        $imagen->refresh();
        $this->assertNotNull($imagen->producto);
        $this->assertSame($producto->id, $imagen->producto->id);
    }

    public function test_reutilizar_sku_y_claves_tiendanube_tras_soft_delete_funciona_en_db_y_api(): void
    {
        $original = Producto::create([
            'nombre' => 'Producto Original TN',
            'sku' => 'SKU-REUTILIZABLE',
            'tiendanube_product_id' => '777001',
            'tiendanube_handle' => 'producto-reutilizable',
            'precio' => 10000,
        ]);

        $original->delete();

        // Debe permitir crear un nuevo producto activo reutilizando las 3 claves únicas
        $reemplazo = Producto::create([
            'nombre' => 'Producto Reemplazo TN',
            'sku' => 'SKU-REUTILIZABLE',
            'tiendanube_product_id' => '777001',
            'tiendanube_handle' => 'producto-reutilizable',
            'precio' => 12000,
        ]);

        $this->assertNotSame($original->id, $reemplazo->id);
        $this->assertSame('SKU-REUTILIZABLE', $reemplazo->sku);
        $this->assertSame('777001', $reemplazo->tiendanube_product_id);
        $this->assertSame('producto-reutilizable', $reemplazo->tiendanube_handle);

        // Entre productos activos la unicidad sigue aplicándose en BD
        $this->expectException(QueryException::class);
        Producto::create([
            'nombre' => 'Duplicado Activo',
            'sku' => 'SKU-REUTILIZABLE',
            'precio' => 1000,
        ]);
    }

    public function test_api_productos_permite_reutilizar_sku_de_producto_eliminado_y_rechaza_duplicado_activo(): void
    {
        $original = Producto::create([
            'nombre' => 'Viejo SKU',
            'sku' => 'API-SKU-01',
            'precio' => 1000,
        ]);
        $original->delete();

        $this->actingAs($this->admin)
            ->postJson('/api/productos', [
                'nombre' => 'Nuevo Con Mismo SKU',
                'sku' => 'API-SKU-01',
                'precio' => 2500,
            ])
            ->assertCreated()
            ->assertJsonPath('data.sku', 'API-SKU-01');

        $this->actingAs($this->admin)
            ->postJson('/api/productos', [
                'nombre' => 'Otro Duplicado Activo',
                'sku' => 'API-SKU-01',
                'precio' => 2500,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);
    }
}
