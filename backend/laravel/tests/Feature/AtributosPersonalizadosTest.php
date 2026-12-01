<?php

namespace Tests\Feature;

use App\Http\Resources\RemitoDatosResource;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use App\Rules\AtributosProducto;
use App\Services\TiendanubeProductImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class AtributosPersonalizadosTest extends TestCase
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
            'email' => 'admin-attr-custom@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);

        $this->cliente = Cliente::create([
            'nombre_cliente' => 'Cliente Custom',
            'nombre_empresa' => 'Empresa Custom',
            'telefono' => '1144556677',
            'email' => 'cliente-custom@example.com',
        ]);
    }

    public function test_api_productos_guarda_normaliza_y_valida_permite_personalizado_y_placeholder(): void
    {
        // Crear producto con permite_personalizado: true y placeholder con espacios
        $resCreate = $this->actingAs($this->admin)
            ->postJson('/api/productos', [
                'nombre' => 'Stickers UV',
                'precio' => 13500,
                'atributos' => [
                    [
                        'clave' => 'medida',
                        'etiqueta' => 'Medida',
                        'tipo' => 'opciones',
                        'permite_personalizado' => true,
                        'placeholder' => '  Ej: 6cm x 4cm  ',
                        'opciones' => [
                            ['valor' => '5x5', 'recargo' => 0, 'por_defecto' => true],
                            ['valor' => '10x10', 'recargo' => 2500],
                        ],
                    ],
                ],
            ])
            ->assertCreated();

        $productoId = $resCreate->json('data.id');
        $attrMedida = $resCreate->json('data.atributos.0');
        $this->assertTrue($attrMedida['permite_personalizado']);
        $this->assertSame('Ej: 6cm x 4cm', $attrMedida['placeholder']);

        // Actualizar con placeholder null → se omite placeholder pero mantiene permite_personalizado
        $resPatchNull = $this->actingAs($this->admin)
            ->patchJson("/api/productos/{$productoId}", [
                'atributos' => [
                    [
                        'clave' => 'medida',
                        'etiqueta' => 'Medida',
                        'tipo' => 'opciones',
                        'permite_personalizado' => true,
                        'placeholder' => null,
                        'opciones' => [
                            ['valor' => '5x5', 'recargo' => 0, 'por_defecto' => true],
                            ['valor' => '10x10', 'recargo' => 2500],
                        ],
                    ],
                ],
            ])
            ->assertOk();

        $attrSinPlaceholder = $resPatchNull->json('data.atributos.0');
        $this->assertTrue($attrSinPlaceholder['permite_personalizado']);
        $this->assertArrayNotHasKey('placeholder', $attrSinPlaceholder);

        // Desactivar permite_personalizado: false → normaliza omitiendo ambos campos
        $resPatchOff = $this->actingAs($this->admin)
            ->patchJson("/api/productos/{$productoId}", [
                'atributos' => [
                    [
                        'clave' => 'medida',
                        'etiqueta' => 'Medida',
                        'tipo' => 'opciones',
                        'permite_personalizado' => false,
                        'placeholder' => 'No debería guardarse',
                        'opciones' => [
                            ['valor' => '5x5', 'recargo' => 0, 'por_defecto' => true],
                            ['valor' => '10x10', 'recargo' => 2500],
                        ],
                    ],
                ],
            ])
            ->assertOk();

        $attrOff = $resPatchOff->json('data.atributos.0');
        $this->assertArrayNotHasKey('permite_personalizado', $attrOff);
        $this->assertArrayNotHasKey('placeholder', $attrOff);

        // Validaciones negativas: tipo no booleano, placeholder > 120 chars, permite_personalizado en tipo texto
        $this->actingAs($this->admin)
            ->patchJson("/api/productos/{$productoId}", [
                'atributos' => [
                    [
                        'clave' => 'medida',
                        'etiqueta' => 'Medida',
                        'tipo' => 'opciones',
                        'permite_personalizado' => 'si',
                        'opciones' => [['valor' => '5x5', 'recargo' => 0]],
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['atributos']);

        $this->actingAs($this->admin)
            ->patchJson("/api/productos/{$productoId}", [
                'atributos' => [
                    [
                        'clave' => 'medida',
                        'etiqueta' => 'Medida',
                        'tipo' => 'opciones',
                        'permite_personalizado' => true,
                        'placeholder' => str_repeat('a', 121),
                        'opciones' => [['valor' => '5x5', 'recargo' => 0]],
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['atributos']);

        $this->actingAs($this->admin)
            ->patchJson("/api/productos/{$productoId}", [
                'atributos' => [
                    [
                        'clave' => 'nota',
                        'etiqueta' => 'Nota',
                        'tipo' => 'texto',
                        'permite_personalizado' => true,
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['atributos']);
    }

    public function test_crear_y_editar_pedido_con_valor_personalizado_cuando_permite_personalizado_es_true(): void
    {
        $producto = Producto::create([
            'nombre' => 'Stickers UV',
            'precio' => 13500,
            'atributos' => [
                [
                    'clave' => 'medida',
                    'etiqueta' => 'Medida',
                    'tipo' => 'opciones',
                    'permite_personalizado' => true,
                    'placeholder' => 'Ej: 6cm x 4cm',
                    'opciones' => [
                        ['valor' => '5x5', 'recargo' => 0, 'por_defecto' => true],
                        ['valor' => '10x10', 'recargo' => 2500],
                    ],
                ],
                [
                    'clave' => 'terminacion',
                    'etiqueta' => 'Terminación',
                    'tipo' => 'opciones',
                    'opciones' => [
                        ['valor' => 'Mate', 'recargo' => 0, 'por_defecto' => true],
                        ['valor' => 'Brillante', 'recargo' => 0],
                    ],
                ],
            ],
        ]);

        // 1. Crear pedido con medida personalizada (con espacios para verificar trim)
        $resCrear = $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-CUSTOM-001',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 20000,
                'comentario' => 'Cliente pidió corte especial',
                'productos' => [
                    [
                        'id' => $producto->id,
                        'cantidad' => 50,
                        'atributos' => [
                            'medida' => '  6cm x 4cm  ',
                            'terminacion' => 'Brillante',
                        ],
                    ],
                ],
            ])
            ->assertCreated();

        $pedidoId = $resCrear->json('data.id');
        $this->assertSame('6cm x 4cm', $resCrear->json('data.productos.0.pivot.atributos.medida'));
        $this->assertSame('Brillante', $resCrear->json('data.productos.0.pivot.atributos.terminacion'));
        $this->assertStringContainsString(
            '• Stickers UV x50: Medida: 6cm x 4cm · Terminación: Brillante',
            (string) $resCrear->json('data.comentario')
        );

        // Verificar GET /api/pedidos/{id} y renderizado de RemitoDatosResource
        $this->actingAs($this->admin)
            ->getJson("/api/pedidos/{$pedidoId}")
            ->assertOk()
            ->assertJsonPath('data.productos.0.pivot.atributos.medida', '6cm x 4cm');

        $pedido = Pedido::with(['cliente', 'lineas.producto'])->findOrFail($pedidoId);
        $remitoData = (new RemitoDatosResource($pedido))->resolve(Request::create('/'));
        $this->assertSame(
            [
                ['clave' => 'medida', 'etiqueta' => 'Medida', 'valor' => '6cm x 4cm'],
                ['clave' => 'terminacion', 'etiqueta' => 'Terminación', 'valor' => 'Brillante'],
            ],
            $remitoData['lineas'][0]['atributos']
        );

        // 2. Editar pedido cambiando a otro valor personalizado + segunda línea con opción estándar
        $resEditar = $this->actingAs($this->admin)
            ->patchJson("/api/pedidos/{$pedidoId}", [
                'productos' => [
                    [
                        'id' => $producto->id,
                        'cantidad' => 50,
                        'atributos' => [
                            'medida' => '8cm x 3cm',
                            'terminacion' => 'Mate',
                        ],
                    ],
                    [
                        'id' => $producto->id,
                        'cantidad' => 20,
                        'atributos' => [
                            'medida' => '10x10',
                            'terminacion' => 'Brillante',
                        ],
                    ],
                ],
            ])
            ->assertOk();

        $comentarioEditado = (string) $resEditar->json('data.comentario');
        $this->assertStringContainsString('• Stickers UV x50: Medida: 8cm x 3cm · Terminación: Mate', $comentarioEditado);
        $this->assertStringContainsString('• Stickers UV x20: Medida: 10x10 · Terminación: Brillante', $comentarioEditado);
        $this->assertStringNotContainsString('6cm x 4cm', $comentarioEditado);

        // 3. Si llega vacío en un atributo con permite_personalizado: true, cae en por_defecto
        $resDefault = $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-CUSTOM-002',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 13500,
                'productos' => [
                    [
                        'id' => $producto->id,
                        'cantidad' => 10,
                        'atributos' => ['medida' => '   '],
                    ],
                ],
            ])
            ->assertCreated();

        $this->assertSame('5x5', $resDefault->json('data.productos.0.pivot.atributos.medida'));
        $this->assertSame('Mate', $resDefault->json('data.productos.0.pivot.atributos.terminacion'));

        // 4. Valor personalizado demasiado largo (> 1000 caracteres) se rechaza con 422
        $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-CUSTOM-003',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 13500,
                'productos' => [
                    [
                        'id' => $producto->id,
                        'cantidad' => 10,
                        'atributos' => ['medida' => str_repeat('x', 1001)],
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['productos']);
    }

    public function test_opciones_sin_permite_personalizado_rechaza_valor_desconocido_y_cae_en_defecto_si_vacio(): void
    {
        $producto = Producto::create([
            'nombre' => 'Domes Resina',
            'precio' => 72000,
            'atributos' => [
                [
                    'clave' => 'medida',
                    'etiqueta' => 'Medida',
                    'tipo' => 'opciones',
                    'permite_personalizado' => false,
                    'opciones' => [
                        ['valor' => '5x5', 'recargo' => 0, 'por_defecto' => true],
                        ['valor' => '10x10', 'recargo' => 0],
                    ],
                ],
            ],
        ]);

        // Valor fuera de opciones con permite_personalizado: false → 422 (comportamiento existente)
        $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-NOCUSTOM-001',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 72000,
                'productos' => [
                    [
                        'id' => $producto->id,
                        'cantidad' => 1,
                        'atributos' => ['medida' => '6cm x 4cm'],
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonValidationErrors(['productos']);

        // Valor vacío / ausente → cae en la opción por defecto ("5x5")
        $resDefault = $this->actingAs($this->admin)
            ->postJson('/api/pedidos', [
                'cliente_id' => $this->cliente->id,
                'codigo' => 'PED-NOCUSTOM-002',
                'prioridad' => 'normal',
                'fecha_entrega' => now()->addDays(7)->toDateString(),
                'precio' => 72000,
                'productos' => [
                    [
                        'id' => $producto->id,
                        'cantidad' => 1,
                        'atributos' => [],
                    ],
                ],
            ])
            ->assertCreated();

        $this->assertSame('5x5', $resDefault->json('data.productos.0.pivot.atributos.medida'));
    }

    public function test_tiendanube_importer_api_y_csv_preserva_permite_personalizado_y_placeholder_al_resincronizar(): void
    {
        $importer = app(TiendanubeProductImporter::class);

        // 1. Importación inicial vía API
        $producto = $importer->importarDesdeApi([
            'id' => 9001,
            'handle' => ['es' => 'stickers-uv-custom'],
            'name' => ['es' => 'Stickers UV'],
            'published' => true,
            'attributes' => [
                ['es' => 'Medida'],
                ['es' => 'Cantidad'],
            ],
            'variants' => [
                [
                    'id' => 90011,
                    'price' => '13500.00',
                    'sku' => 'STK-5-100',
                    'values' => [['es' => '5x5'], ['es' => 'Pack 100']],
                ],
                [
                    'id' => 90012,
                    'price' => '24000.00',
                    'sku' => 'STK-10-100',
                    'values' => [['es' => '10x10'], ['es' => 'Pack 100']],
                ],
            ],
        ]);
        $this->assertNotNull($producto);

        // 2. En la fábrica habilitan permite_personalizado + placeholder en 'medida' y suman atributo 'texto' interno
        $atributosEditados = $producto->atributos;
        foreach ($atributosEditados as &$attr) {
            if ($attr['clave'] === 'medida') {
                $attr['permite_personalizado'] = true;
                $attr['placeholder'] = 'Ej: 6cm x 4cm';
            }
        }
        unset($attr);
        $atributosEditados[] = [
            'clave' => 'nota_taller',
            'etiqueta' => 'Nota de taller',
            'tipo' => 'texto',
            'placeholder' => 'Ej: Troquel redondo',
        ];

        $this->actingAs($this->admin)
            ->patchJson("/api/productos/{$producto->id}", ['atributos' => $atributosEditados])
            ->assertOk();

        // 3. Re-sincronización vía API con nuevas opciones y precios
        $resyncApi = $importer->importarDesdeApi([
            'id' => 9001,
            'handle' => ['es' => 'stickers-uv-custom'],
            'name' => ['es' => 'Stickers UV Actualizados'],
            'published' => true,
            'attributes' => [
                ['es' => 'Medida'],
                ['es' => 'Cantidad'],
            ],
            'variants' => [
                [
                    'id' => 90011,
                    'price' => '15000.00',
                    'sku' => 'STK-5-100',
                    'values' => [['es' => '5x5'], ['es' => 'Pack 100']],
                ],
                [
                    'id' => 90013,
                    'price' => '31000.00',
                    'sku' => 'STK-15-100',
                    'values' => [['es' => '15x15'], ['es' => 'Pack 100']],
                ],
            ],
        ]);

        $this->assertNotNull($resyncApi);
        $this->assertSame($producto->id, $resyncApi->id);
        $this->assertEquals(15000.0, (float) $resyncApi->precio);

        $medidaApi = collect($resyncApi->atributos)->firstWhere('clave', 'medida');
        $cantidadApi = collect($resyncApi->atributos)->firstWhere('clave', 'cantidad');
        $notaApi = collect($resyncApi->atributos)->firstWhere('clave', 'nota_taller');

        $this->assertTrue($medidaApi['permite_personalizado'] ?? false);
        $this->assertSame('Ej: 6cm x 4cm', $medidaApi['placeholder'] ?? null);
        $this->assertSame(['5x5', '15x15'], array_column($medidaApi['opciones'], 'valor'));
        $this->assertArrayNotHasKey('permite_personalizado', $cantidadApi);
        $this->assertNotNull($notaApi);

        $valApi = Validator::make(['atributos' => $resyncApi->atributos], ['atributos' => [new AtributosProducto()]]);
        $this->assertFalse($valApi->fails(), json_encode($valApi->errors()->all()));

        // 4. Re-sincronización vía CSV (por handle) también preserva permite_personalizado y placeholder
        $resyncCsv = $importer->importarGrupoCsv([
            [
                'Identificador de URL' => 'stickers-uv-custom',
                'Nombre' => 'Stickers UV CSV',
                'Mostrar en tienda' => 'SI',
                'Visibilidad' => 'Visible',
                'Nombre de propiedad 1' => 'Medida',
                'Valor de propiedad 1' => '5x5',
                'Nombre de propiedad 2' => 'Cantidad',
                'Valor de propiedad 2' => 'Pack 200',
                'Precio' => '28,000.00',
            ],
            [
                'Identificador de URL' => 'stickers-uv-custom',
                'Nombre de propiedad 1' => 'Medida',
                'Valor de propiedad 1' => '20x20',
                'Nombre de propiedad 2' => 'Cantidad',
                'Valor de propiedad 2' => 'Pack 200',
                'Precio' => '45,000.00',
            ],
        ]);

        $this->assertNotNull($resyncCsv);
        $this->assertSame($producto->id, $resyncCsv->id);
        $this->assertEquals(28000.0, (float) $resyncCsv->precio);

        $medidaCsv = collect($resyncCsv->atributos)->firstWhere('clave', 'medida');
        $this->assertTrue($medidaCsv['permite_personalizado'] ?? false);
        $this->assertSame('Ej: 6cm x 4cm', $medidaCsv['placeholder'] ?? null);
        $this->assertSame(['5x5', '20x20'], array_column($medidaCsv['opciones'], 'valor'));

        $valCsv = Validator::make(['atributos' => $resyncCsv->atributos], ['atributos' => [new AtributosProducto()]]);
        $this->assertFalse($valCsv->fails(), json_encode($valCsv->errors()->all()));
    }

    public function test_tiendanube_importer_migra_atributo_texto_existente_con_misma_clave_a_opciones_personalizables(): void
    {
        $producto = Producto::create([
            'nombre' => 'Calcos Especiales',
            'tiendanube_handle' => 'calcos-especiales',
            'precio' => 10000,
            'atributos' => [
                [
                    'clave' => 'medida',
                    'etiqueta' => 'Medida',
                    'tipo' => 'texto',
                    'placeholder' => 'Ej: 7cm x 5cm',
                ],
            ],
        ]);

        $importer = app(TiendanubeProductImporter::class);
        $actualizado = $importer->importarDesdeApi([
            'id' => 9002,
            'handle' => ['es' => 'calcos-especiales'],
            'name' => ['es' => 'Calcos Especiales'],
            'published' => true,
            'attributes' => [['es' => 'Medida']],
            'variants' => [
                ['id' => 90021, 'price' => '12000.00', 'values' => [['es' => '5x5']]],
                ['id' => 90022, 'price' => '18000.00', 'values' => [['es' => '10x10']]],
            ],
        ]);

        $this->assertNotNull($actualizado);
        $this->assertSame($producto->id, $actualizado->id);

        $medida = collect($actualizado->atributos)->firstWhere('clave', 'medida');
        $this->assertSame('opciones', $medida['tipo']);
        $this->assertTrue($medida['permite_personalizado'] ?? false);
        $this->assertSame('Ej: 7cm x 5cm', $medida['placeholder'] ?? null);
        $this->assertSame(['5x5', '10x10'], array_column($medida['opciones'], 'valor'));
    }
}
