<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Rules\AtributosProducto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class TiendanubeProductoTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETO = 'secreto-test-tn';
    private const TIENDA = '999999';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.tiendanube.store_id' => self::TIENDA,
            'services.tiendanube.access_token' => 'token-test',
            'services.tiendanube.client_secret' => self::SECRETO,
            'services.tiendanube.user_agent' => 'StarkDY-Test',
        ]);
    }

    public function test_importar_csv_crea_atributos_variantes_y_da_de_baja_productos_viejos(): void
    {
        $viejo = Producto::create(['nombre' => 'Producto Viejo', 'precio' => 1000]);

        $csv = implode("\n", [
            '"Identificador de URL";Nombre;Categorías;"Nombre de propiedad 1";"Valor de propiedad 1";"Nombre de propiedad 2";"Valor de propiedad 2";"Nombre de propiedad 3";"Valor de propiedad 3";Precio;"Precio promocional";"Peso (kg)";"Alto (cm)";"Ancho (cm)";"Profundidad (cm)";Stock;SKU;"Código de barras";"Mostrar en tienda";"Envío sin cargo";Descripción;Tags;"Título para SEO";"Descripción para SEO";Marca;"Producto Físico";"MPN (Número de pieza del fabricante)";Sexo;"Rango de edad";Costo;Visibilidad',
            'botella-750;"Botella 750ml";"Botellas";Cantidad;"Pack 10";Estampado;"Serigrafia";;;0.00;;;;;;;;;SI;NO;;;"SEO";"Desc SEO";"Stark Dy";SI;;;;0.00;Visible',
            'botella-750;;;Cantidad;"Pack 10";Estampado;"Dtf full color";;;95,000.00;;;;;;;;;;;;;;;;;;;;0.00;',
            'botella-750;;;Cantidad;"Pack 50";Estampado;"Dtf full color";;;425,000.00;;;;;;;;;;;;;;;;;;;;0.00;',
            'producto-oculto;"Producto Oculto";"Cat";;;;;;;10,000.00;;;;;;;;;NO;NO;;;;;;;;;;;Oculto',
        ]);

        $tmp = tempnam(sys_get_temp_dir(), 'tn_csv_');
        file_put_contents($tmp, $csv);

        try {
            $this->artisan('tiendanube:importar-csv', [
                'archivo' => $tmp,
                '--reemplazar' => true,
            ])->assertExitCode(0);
        } finally {
            @unlink($tmp);
        }

        // Producto viejo dado de baja lógica
        $this->assertSoftDeleted('productos', ['id' => $viejo->id]);
        // Oculto omitido
        $this->assertDatabaseMissing('productos', ['tiendanube_handle' => 'producto-oculto']);

        $botella = Producto::with('variantes', 'etapasProductos')->where('tiendanube_handle', 'botella-750')->firstOrFail();
        $this->assertSame('Botella 750ml', $botella->nombre);
        $this->assertSame('Desc SEO', $botella->descripcion);
        $this->assertEquals(95000.0, (float) $botella->precio);
        $this->assertCount(3, $botella->variantes);
        $this->assertCount(3, $botella->etapasProductos);

        // Los atributos generados cumplen la regla AtributosProducto
        $validator = Validator::make(['atributos' => $botella->atributos], ['atributos' => [new AtributosProducto()]]);
        $this->assertFalse($validator->fails(), json_encode($validator->errors()->all()));

        // Opción por defecto apunta a la primera variante con precio > 0 (Dtf full color)
        $estampado = collect($botella->atributos)->firstWhere('clave', 'estampado');
        $dtf = collect($estampado['opciones'])->firstWhere('valor', 'Dtf full color');
        $this->assertTrue($dtf['por_defecto'] ?? false);
    }

    public function test_webhook_product_updated_actualiza_por_handle_preserva_atributos_texto_y_borra_con_deleted(): void
    {
        // Producto importado inicialmente por CSV (solo tiene handle y un atributo texto agregado en fábrica)
        $producto = Producto::create([
            'nombre' => 'Banderas Old',
            'tiendanube_handle' => 'banderas-100x70',
            'precio' => 100000,
            'atributos' => [
                ['clave' => 'texto_logo', 'etiqueta' => 'Nota de diseño', 'tipo' => 'texto'],
            ],
        ]);

        Http::fake([
            'api.tiendanube.com/v1/' . self::TIENDA . '/products/777' => Http::response([
                'id' => 777,
                'handle' => ['es' => 'banderas-100x70'],
                'name' => ['es' => 'Banderas Actualizadas'],
                'description' => ['es' => '<p>Descripción nueva</p>'],
                'published' => true,
                'attributes' => [
                    ['es' => 'Cantidad'],
                    ['es' => 'Medida'],
                ],
                'variants' => [
                    [
                        'id' => 7771,
                        'price' => '115000.00',
                        'promotional_price' => null,
                        'sku' => 'BAND-3-100',
                        'stock' => 10,
                        'values' => [['es' => 'Pack 3'], ['es' => '100x70']],
                    ],
                    [
                        'id' => 7772,
                        'price' => '460000.00',
                        'promotional_price' => null,
                        'sku' => 'BAND-3-200',
                        'stock' => 5,
                        'values' => [['es' => 'Pack 3'], ['es' => '200x140']],
                    ],
                ],
            ], 200),
        ]);

        $this->enviarWebhook('product/updated', 777)->assertOk();

        $producto->refresh();
        $this->assertSame('777', $producto->tiendanube_product_id);
        $this->assertSame('Banderas Actualizadas', $producto->nombre);
        $this->assertEquals(115000.0, (float) $producto->precio);
        $this->assertCount(2, $producto->variantes);

        // Conservó el atributo interno de tipo texto
        $claves = array_column($producto->atributos, 'clave');
        $this->assertContains('cantidad', $claves);
        $this->assertContains('medida', $claves);
        $this->assertContains('texto_logo', $claves);

        // Ahora llega product/deleted → soft-delete
        $this->enviarWebhook('product/deleted', 777)->assertOk();
        $this->assertSoftDeleted('productos', ['id' => $producto->id]);
    }

    private function enviarWebhook(string $evento, int $id)
    {
        $body = json_encode([
            'store_id' => (int) self::TIENDA,
            'event' => $evento,
            'id' => $id,
        ]);
        $firma = hash_hmac('sha256', $body, self::SECRETO);

        return $this->call(
            'POST',
            '/api/webhooks/tiendanube',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_LINKEDSTORE_HMAC_SHA256' => $firma,
            ],
            $body
        );
    }
}
