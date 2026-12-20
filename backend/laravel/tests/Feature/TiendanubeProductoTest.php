<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Rules\AtributosProducto;
use App\Services\TiendanubeProductImporter;
use Illuminate\Console\Scheduling\Schedule;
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
        $this->assertCount(0, $botella->etapasProductos);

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

    public function test_importar_csv_windows_1252_convierte_a_utf8_y_reemplaza_catalogo(): void
    {
        $viejo = Producto::create(['nombre' => 'Producto Anterior', 'precio' => 500]);

        $csvUtf8 = implode("\r\n", [
            '"Identificador de URL";Nombre;Categorías;"Nombre de propiedad 1";"Valor de propiedad 1";"Nombre de propiedad 2";"Valor de propiedad 2";"Nombre de propiedad 3";"Valor de propiedad 3";Precio;"Precio promocional";"Peso (kg)";"Alto (cm)";"Ancho (cm)";"Profundidad (cm)";Stock;SKU;"Código de barras";"Mostrar en tienda";"Envío sin cargo";Descripción;Tags;"Título para SEO";"Descripción para SEO";Marca;"Producto Físico";"MPN (Número de pieza del fabricante)";Sexo;"Rango de edad";Costo;Visibilidad',
            'banderas-100x70;"Banderas Publicitarias (100 × 70 · Full Color)";"Banderas";Cantidad;"Pack 3 unidades";Terminación;"Brillante · Mate";;;0.00;;;;;;;;;SI;NO;;;"SEO";"Banderas de acetato en 100 × 70 cm con diseño único y terminación premium.";"Stark Dy";SI;;;;0.00;Visible',
            'banderas-100x70;;;Cantidad;"Pack 3 unidades";Terminación;"Mate";;;115,000.00;;;;;;;;;;;;;;;;;;;;0.00;',
            'banderas-100x70;;;Cantidad;"Pack 10 unidades";Terminación;"Brillante · Mate";;;350,000.00;;;;;;;;;;;;;;;;;;;;0.00;',
            'oculto-latin1;"Producto Oculto ñ";"Cat";;;;;;;10,000.00;;;;;;;;;NO;NO;;;;;;;;;;;Oculto',
        ]);

        $csvWin1252 = mb_convert_encoding($csvUtf8, 'Windows-1252', 'UTF-8');
        $this->assertFalse(mb_check_encoding($csvWin1252, 'UTF-8'));

        $tmp = tempnam(sys_get_temp_dir(), 'tn_csv_win1252_');
        file_put_contents($tmp, $csvWin1252);

        try {
            $this->artisan('tiendanube:importar-csv', [
                'archivo' => $tmp,
                '--reemplazar' => true,
            ])->assertExitCode(0);
        } finally {
            @unlink($tmp);
        }

        $this->assertSoftDeleted('productos', ['id' => $viejo->id]);
        $this->assertDatabaseMissing('productos', ['tiendanube_handle' => 'oculto-latin1']);

        $bandera = Producto::with('variantes')->where('tiendanube_handle', 'banderas-100x70')->firstOrFail();
        $this->assertSame('Banderas Publicitarias (100 × 70 · Full Color)', $bandera->nombre);
        $this->assertSame('Banderas de acetato en 100 × 70 cm con diseño único y terminación premium.', $bandera->descripcion);
        $this->assertNull($bandera->sku);
        $this->assertEquals(115000.0, (float) $bandera->precio);
        $this->assertCount(3, $bandera->variantes);

        $terminacion = collect($bandera->atributos)->firstWhere('clave', 'terminacion');
        $this->assertNotNull($terminacion);
        $this->assertSame('Terminación', $terminacion['etiqueta']);
        $valoresTerminacion = array_column($terminacion['opciones'], 'valor');
        $this->assertContains('Brillante · Mate', $valoresTerminacion);
        $this->assertContains('Mate', $valoresTerminacion);

        $validator = Validator::make(['atributos' => $bandera->atributos], ['atributos' => [new AtributosProducto()]]);
        $this->assertFalse($validator->fails(), json_encode($validator->errors()->all()));
    }

    public function test_importar_csv_vacio_o_solo_ocultos_con_reemplazar_no_da_de_baja_productos_activos(): void
    {
        $activo = Producto::create(['nombre' => 'Producto Activo', 'precio' => 2500]);

        $cabecera = '"Identificador de URL";Nombre;Categorías;"Nombre de propiedad 1";"Valor de propiedad 1";"Nombre de propiedad 2";"Valor de propiedad 2";"Nombre de propiedad 3";"Valor de propiedad 3";Precio;"Precio promocional";"Peso (kg)";"Alto (cm)";"Ancho (cm)";"Profundidad (cm)";Stock;SKU;"Código de barras";"Mostrar en tienda";"Envío sin cargo";Descripción;Tags;"Título para SEO";"Descripción para SEO";Marca;"Producto Físico";"MPN (Número de pieza del fabricante)";Sexo;"Rango de edad";Costo;Visibilidad';

        // Caso 1: CSV con solo productos ocultos
        $csvSoloOcultos = implode("\n", [
            $cabecera,
            'solo-oculto;"Oculto";"Cat";;;;;;;10,000.00;;;;;;;;;NO;NO;;;;;;;;;;;Oculto',
        ]);

        $tmpOcultos = tempnam(sys_get_temp_dir(), 'tn_csv_ocultos_');
        file_put_contents($tmpOcultos, $csvSoloOcultos);

        try {
            $this->artisan('tiendanube:importar-csv', [
                'archivo' => $tmpOcultos,
                '--reemplazar' => true,
            ])->expectsOutputToContain('se omitió --reemplazar')->assertExitCode(0);
        } finally {
            @unlink($tmpOcultos);
        }

        $this->assertNotSoftDeleted('productos', ['id' => $activo->id]);

        // Caso 2: CSV solo con cabeceras (sin filas)
        $tmpSinFilas = tempnam(sys_get_temp_dir(), 'tn_csv_sin_filas_');
        file_put_contents($tmpSinFilas, $cabecera . "\n");

        try {
            $this->artisan('tiendanube:importar-csv', [
                'archivo' => $tmpSinFilas,
                '--reemplazar' => true,
            ])->expectsOutputToContain('se omitió --reemplazar')->assertExitCode(0);
        } finally {
            @unlink($tmpSinFilas);
        }

        $this->assertNotSoftDeleted('productos', ['id' => $activo->id]);
    }

    public function test_importer_reutiliza_sku_de_producto_dado_de_baja_y_restaura_sin_colision(): void
    {
        $importer = app(TiendanubeProductImporter::class);

        $viejo = Producto::create([
            'nombre' => 'Producto Dado de Baja',
            'sku' => 'SKU-REUTILIZABLE',
            'tiendanube_product_id' => '501',
            'tiendanube_handle' => 'prod-501',
            'precio' => 1000,
        ]);
        $viejo->delete();

        // Un producto nuevo puede tomar el SKU de un producto dado de baja
        $nuevo = $importer->importarDesdeApi([
            'id' => 502,
            'handle' => ['es' => 'prod-502'],
            'name' => ['es' => 'Producto Nuevo'],
            'published' => true,
            'attributes' => [],
            'variants' => [
                ['id' => 5021, 'price' => '2000.00', 'sku' => 'SKU-REUTILIZABLE', 'values' => []],
            ],
        ]);

        $this->assertNotNull($nuevo);
        $this->assertSame('SKU-REUTILIZABLE', $nuevo->sku);

        // Si el viejo vuelve a publicarse, se restaura limpiando su SKU conflictivo sin fallar
        $restaurado = $importer->importarDesdeApi([
            'id' => 501,
            'handle' => ['es' => 'prod-501-reactivo'],
            'name' => ['es' => 'Producto Restaurado'],
            'published' => true,
            'attributes' => [],
            'variants' => [
                ['id' => 5011, 'price' => '1500.00', 'sku' => 'SKU-REUTILIZABLE', 'values' => []],
            ],
        ]);

        $this->assertNotNull($restaurado);
        $this->assertSame($viejo->id, $restaurado->id);
        $this->assertNull($restaurado->deleted_at);
        $this->assertNull($restaurado->sku);
        $this->assertSame('prod-501-reactivo', $restaurado->tiendanube_handle);
        $this->assertSame('SKU-REUTILIZABLE', $nuevo->fresh()->sku);
    }

    public function test_scheduler_registra_sincronizacion_diaria_de_productos_sin_reemplazar(): void
    {
        $eventos = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'tiendanube:sincronizar-productos'));

        $this->assertCount(1, $eventos);

        $evento = $eventos->first();
        $this->assertSame('0 12 * * *', $evento->expression);
        $this->assertSame('America/Argentina/Buenos_Aires', $evento->timezone);
        $this->assertTrue($evento->runInBackground);
        $this->assertStringNotContainsString('--reemplazar', (string) $evento->command);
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
