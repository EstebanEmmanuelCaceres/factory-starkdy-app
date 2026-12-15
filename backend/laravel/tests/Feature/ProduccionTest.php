<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Etapa;
use App\Models\EtapaProducto;
use App\Models\FamiliaProducto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ResponsableEtapa;
use App\Models\Role;
use App\Models\User;
use App\Services\Produccion\ClasificadorFamilia;
use App\Services\Produccion\DiasHabiles;
use App\Services\Produccion\TableroProduccion;
use App\Services\Produccion\TiemposProduccion;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProduccionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();

        // Jueves 10/12/2026 12:00 en Argentina
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 12:00', DiasHabiles::TZ)->utc());

        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);
        $this->cliente = Cliente::create(['nombre_cliente' => 'Juan', 'nombre_empresa' => 'dynotest', 'email' => 'j@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utc(string $local): string
    {
        return CarbonImmutable::parse($local, DiasHabiles::TZ)->utc()->toDateTimeString();
    }

    /**
     * Pedido con fechas de estado controladas (hora de Argentina).
     *
     * @param list<Producto> $productos
     */
    private function crearPedido(array $productos, string $creado, ?string $listo = null, ?string $completado = null, float $precio = 0): Pedido
    {
        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id,
            'user_id' => $this->admin->id,
            'codigo' => 'PD-' . random_int(100000, 999999),
            'prioridad' => 'normal',
            'estado' => 'pendiente',
            'precio' => $precio,
        ]);
        foreach ($productos as $producto) {
            $pedido->productos()->attach($producto->id, ['cantidad' => 10]);
        }
        DB::table('pedidos')->where('id', $pedido->id)->update(['created_at' => $this->utc($creado)]);
        DB::table('pedido_historial_estado')->where('pedido_id', $pedido->id)->update(['created_at' => $this->utc($creado)]);
        if ($listo) {
            DB::table('pedido_historial_estado')->insert(['pedido_id' => $pedido->id, 'estado' => 'listo_para_produccion', 'created_at' => $this->utc($listo), 'updated_at' => $this->utc($listo)]);
        }
        if ($completado) {
            DB::table('pedido_historial_estado')->insert(['pedido_id' => $pedido->id, 'estado' => 'completado', 'created_at' => $this->utc($completado), 'updated_at' => $this->utc($completado)]);
        }

        return $pedido;
    }

    public function test_dias_habiles_saltean_fines_de_semana_y_feriados(): void
    {
        $dias = app(DiasHabiles::class);

        // 17/11 (mar) → 09/12 (mié): 16 días de lunes a viernes, menos el feriado del 23/11 y del 08/12
        $this->assertSame(14, $dias->entre(CarbonImmutable::parse('2026-11-17', DiasHabiles::TZ), CarbonImmutable::parse('2026-12-09', DiasHabiles::TZ)));
        // Viernes 04/12 + 2 días hábiles: lunes 07/12 y miércoles 09/12 (el 08/12 es feriado)
        $this->assertSame('2026-12-09', $dias->sumar(CarbonImmutable::parse('2026-12-04', DiasHabiles::TZ), 2)->toDateString());
        // Viernes 18:00 → lunes 06:00: 6 h del viernes + 6 h del lunes = medio día hábil
        $this->assertEqualsWithDelta(0.5, $dias->fraccion(
            CarbonImmutable::parse('2026-12-04 18:00', DiasHabiles::TZ),
            CarbonImmutable::parse('2026-12-07 06:00', DiasHabiles::TZ),
        ), 0.001);
    }

    public function test_los_productos_nuevos_se_clasifican_en_su_familia(): void
    {
        $this->assertSame(16, FamiliaProducto::count());

        $producto = Producto::create(['nombre' => 'Starter Pack Agencias: 2 Tapa Patentes + 20 Llaveros Premium', 'precio' => 10]);
        $this->assertSame(ClasificadorFamilia::STARTER_PACK, $producto->familia->nombre);

        $otro = Producto::create(['nombre' => 'Llaveros Promocionales 15cm x 2cm', 'precio' => 10]);
        $this->assertSame(ClasificadorFamilia::LLAVEROS_CINTA_15, $otro->familia->nombre);
    }

    public function test_estimacion_usa_el_producto_con_4_pedidos_o_si_no_la_familia(): void
    {
        $sticker = Producto::create(['nombre' => 'Sticker DTF UV', 'precio' => 10]);
        $flexible = Producto::create(['nombre' => 'Sticker DTF UV Flexible', 'precio' => 10]);

        // 4 pedidos del sticker que tardaron 5, 6, 7 y 9 días hábiles (creados un lunes)
        $this->crearPedido([$sticker], '2026-11-02 10:00', null, '2026-11-09 10:00');
        $this->crearPedido([$sticker], '2026-11-02 10:00', null, '2026-11-10 10:00');
        $this->crearPedido([$sticker], '2026-11-02 10:00', null, '2026-11-11 10:00');
        $this->crearPedido([$sticker], '2026-11-02 10:00', null, '2026-11-13 10:00');
        // 1 solo pedido del flexible: 2 días hábiles
        $this->crearPedido([$flexible], '2026-11-02 10:00', null, '2026-11-04 10:00');

        $tiempos = app(TiemposProduccion::class);
        $stats = $tiempos->paraApi();

        $porNombre = collect($stats['productos'])->keyBy('nombre');
        $this->assertSame(4, $porNombre['Sticker DTF UV']['n']);
        // percentil 75 de [5,6,7,9] = 7.5 → se promete 8
        $this->assertSame(8, $porNombre['Sticker DTF UV']['p75']);
        $this->assertSame([7, 8], $porNombre['Sticker DTF UV']['rango']);
        $this->assertSame('media', $porNombre['Sticker DTF UV']['confianza']);

        $familia = collect($stats['familias'])->firstWhere('nombre', ClasificadorFamilia::DTF);
        $this->assertSame(5, $familia['n']);

        // El flexible tiene 1 pedido: se estima con la familia
        $estimacion = $tiempos->estimar([['producto_id' => $flexible->id, 'nombre' => $flexible->nombre, 'familia_id' => $flexible->familia_id]]);
        $this->assertSame('familia', $estimacion['fuente']);
        $this->assertSame($familia['p75'], $estimacion['dias']);
    }

    public function test_el_plazo_marca_vencidos_hoy_proximos_y_en_plazo(): void
    {
        $tablero = app(TableroProduccion::class);
        $hoy = app(DiasHabiles::class)->hoy();

        $this->assertSame('vencido', $tablero->plazo($hoy, CarbonImmutable::parse('2026-12-07', DiasHabiles::TZ))['estado']);
        $this->assertSame(-2, $tablero->plazo($hoy, CarbonImmutable::parse('2026-12-07', DiasHabiles::TZ))['dias']);
        $this->assertSame('vence_hoy', $tablero->plazo($hoy, CarbonImmutable::parse('2026-12-10', DiasHabiles::TZ))['estado']);
        $this->assertSame('proximo', $tablero->plazo($hoy, CarbonImmutable::parse('2026-12-14', DiasHabiles::TZ))['estado']);
        $this->assertSame('en_plazo', $tablero->plazo($hoy, CarbonImmutable::parse('2026-12-16', DiasHabiles::TZ))['estado']);
    }

    public function test_una_etapa_sin_iniciar_se_mide_desde_el_fin_de_la_anterior(): void
    {
        $producto = Producto::create(['nombre' => 'Sticker DTF UV', 'precio' => 10]);
        $diseno = Etapa::firstOrCreate(['nombre' => 'Diseño']);
        $impresion = Etapa::firstOrCreate(['nombre' => 'Impresión DTF']);
        $ep1 = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $diseno->id, 'orden' => 1]);
        $ep2 = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $impresion->id, 'orden' => 2]);
        DB::table('etapa_producto_dependencias')->insert(['etapa_producto_id' => $ep2->id, 'depende_de_etapa_producto_id' => $ep1->id]);

        $pedido = $this->crearPedido([$producto], '2026-12-01 09:00');
        $t1 = ResponsableEtapa::create(['pedido_id' => $pedido->id, 'etapa_producto_id' => $ep1->id, 'user_id' => $this->admin->id, 'estado' => 'completado',
            'fecha_inicio' => $this->utc('2026-12-01 10:00'), 'fecha_fin' => $this->utc('2026-12-02 10:00')]);
        // Sin "Iniciar": se cuenta desde el fin del diseño (02/12 10:00) hasta el 03/12 22:00
        $t2 = ResponsableEtapa::create(['pedido_id' => $pedido->id, 'etapa_producto_id' => $ep2->id, 'user_id' => $this->admin->id, 'estado' => 'completado',
            'fecha_inicio' => null, 'fecha_fin' => $this->utc('2026-12-03 22:00')]);

        $duraciones = collect(app(TiemposProduccion::class)->duracionesDeTareas([$t1->id, $t2->id]))->keyBy('id');

        $this->assertTrue($duraciones[$t1->id]['inicio_real']);
        $this->assertEqualsWithDelta(1.0, $duraciones[$t1->id]['dias'], 0.001);
        $this->assertFalse($duraciones[$t2->id]['inicio_real']);
        $this->assertEqualsWithDelta(1.5, $duraciones[$t2->id]['dias'], 0.001);

        $etapas = collect(app(TiemposProduccion::class)->paraApi()['etapas']['todas'])->keyBy('etapa');
        $this->assertSame(0, $etapas['Impresión DTF']['con_inicio_pct']);
        $this->assertSame(1.5, $etapas['Impresión DTF']['promedio']);
    }

    public function test_historial_separa_diseno_y_produccion(): void
    {
        $producto = Producto::create(['nombre' => 'Starter Pack', 'precio' => 10]);
        // Creado lunes 30/11, listo jueves 03/12 (3 días hábiles), completado jueves 10/12 (4 días hábiles: 4, 7, 9, 10)
        $this->crearPedido([$producto], '2026-11-30 10:00', '2026-12-03 10:00', '2026-12-10 09:00');

        $respuesta = $this->actingAs($this->admin)->getJson('/api/produccion/historial')->assertOk();
        $fila = $respuesta->json('data.pedidos.0');

        $this->assertSame(3, $fila['dias_diseno']);
        $this->assertSame(4, $fila['dias_produccion']);
        $this->assertSame(7, $fila['dias_total']);
        $this->assertSame('dynotest', $fila['cliente']);
    }

    public function test_tablero_lista_activos_con_saldo_y_los_operarios_no_ven_saldos(): void
    {
        $producto = Producto::create(['nombre' => 'Starter Pack', 'precio' => 10]);
        $pedido = $this->crearPedido([$producto], '2026-12-01 10:00', null, null, 150000);
        DB::table('pagos')->insert(['pedido_id' => $pedido->id, 'estado' => 'pagado', 'monto' => 50000, 'created_at' => now(), 'updated_at' => now()]);
        // Un pedido completado no aparece
        $this->crearPedido([$producto], '2026-11-20 10:00', null, '2026-12-02 10:00');

        $datos = $this->actingAs($this->admin)->getJson('/api/produccion/tablero')->assertOk()->json('data');
        $this->assertCount(1, $datos['pedidos']);
        $this->assertSame($pedido->id, $datos['pedidos'][0]['id']);
        $this->assertEquals(100000, $datos['pedidos'][0]['saldo']);
        $this->assertNotEmpty($datos['pedidos'][0]['fecha_estimada']);

        $rolOperario = Role::create(['name' => 'Operario', 'slug' => 'operario']);
        $operario = User::create(['name' => 'Ivan', 'email' => 'ivan@example.com', 'password' => bcrypt('x'), 'role_id' => $rolOperario->id]);
        $datosOperario = $this->actingAs($operario)->getJson('/api/produccion/tablero')->assertOk()->json('data');
        $this->assertFalse($datosOperario['con_saldos']);
        $this->assertNull($datosOperario['pedidos'][0]['saldo']);

        $this->actingAs($operario)->getJson('/api/produccion/actividad')->assertOk();
        $this->actingAs($operario)->getJson('/api/produccion/movimiento?dias=7')->assertOk();
        $this->actingAs($operario)->getJson('/api/produccion/tiempos')->assertOk();
    }

    public function test_los_vendedores_no_acceden(): void
    {
        $rol = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);
        $vendedor = User::create(['name' => 'V', 'email' => 'v@example.com', 'password' => bcrypt('x'), 'role_id' => $rol->id]);

        $this->actingAs($vendedor)->getJson('/api/produccion/tablero')->assertForbidden();
    }

    public function test_movimiento_cuenta_nuevos_y_enviados_por_dia(): void
    {
        $producto = Producto::create(['nombre' => 'Starter Pack', 'precio' => 10]);
        $pedido = $this->crearPedido([$producto], '2026-12-09 10:00');
        DB::table('pedido_historial_estado')->insert(['pedido_id' => $pedido->id, 'estado' => 'enviado', 'created_at' => $this->utc('2026-12-10 09:00'), 'updated_at' => $this->utc('2026-12-10 09:00')]);

        $datos = $this->actingAs($this->admin)->getJson('/api/produccion/movimiento?dias=7')->assertOk()->json('data');
        $dias = collect($datos['dias'])->keyBy('fecha');

        $this->assertSame(1, $dias['2026-12-09']['nuevos']);
        $this->assertSame(1, $dias['2026-12-10']['enviados']);
        // El feriado del 08/12 no aparece si no tuvo movimiento
        $this->assertFalse($dias->has('2026-12-08'));
    }

    public function test_historial_acepta_solo_hasta_y_rechaza_desde_futuro_sin_hasta(): void
    {
        $respuesta = $this->actingAs($this->admin)
            ->getJson('/api/produccion/historial?hasta=2026-12-01')
            ->assertOk();

        $this->assertSame('2026-11-02', $respuesta->json('data.desde'));
        $this->assertSame('2026-12-01', $respuesta->json('data.hasta'));

        // Hoy es 2026-12-10: desde en el futuro sin hasta debe fallar validación
        $this->actingAs($this->admin)
            ->getJson('/api/produccion/historial?desde=2026-12-15')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['desde']);

        // Rango invertido explícito sigue fallando validación
        $this->actingAs($this->admin)
            ->getJson('/api/produccion/historial?desde=2026-12-10&hasta=2026-12-05')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['hasta']);
    }

    public function test_cancelados_y_borrados_se_excluyen_de_movimiento_tiempos_y_actividad(): void
    {
        $producto = Producto::create(['nombre' => 'Sticker DTF UV', 'precio' => 10]);
        $etapa = Etapa::firstOrCreate(['nombre' => 'Impresión DTF']);
        $ep = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $etapa->id, 'orden' => 1]);

        $rolOperario = Role::create(['name' => 'Operario', 'slug' => 'operario']);
        $operario = User::create([
            'name' => 'Leo',
            'email' => 'leo@example.com',
            'password' => bcrypt('x'),
            'role_id' => $rolOperario->id,
        ]);

        // Pedido enviado y luego cancelado: no debe contar en movimiento ni en tiempos por etapa
        $cancelado = $this->crearPedido([$producto], '2026-12-09 10:00');
        DB::table('pedido_historial_estado')->insert([
            ['pedido_id' => $cancelado->id, 'estado' => 'enviado', 'created_at' => $this->utc('2026-12-10 09:00'), 'updated_at' => $this->utc('2026-12-10 09:00')],
            ['pedido_id' => $cancelado->id, 'estado' => 'cancelado', 'created_at' => $this->utc('2026-12-10 10:00'), 'updated_at' => $this->utc('2026-12-10 10:00')],
        ]);
        ResponsableEtapa::create([
            'pedido_id' => $cancelado->id,
            'etapa_producto_id' => $ep->id,
            'user_id' => $operario->id,
            'estado' => 'completado',
            'fecha_inicio' => $this->utc('2026-12-09 11:00'),
            'fecha_fin' => $this->utc('2026-12-09 15:00'),
        ]);

        $mov = $this->actingAs($this->admin)->getJson('/api/produccion/movimiento?dias=7')->assertOk()->json('data');
        $this->assertSame(0, $mov['totales']['nuevos']);
        $this->assertSame(0, $mov['totales']['enviados']);

        $tiemposResp = $this->actingAs($this->admin)->getJson('/api/produccion/tiempos')->assertOk();
        $this->assertSame([], $tiemposResp->json('data.etapas.todas'));
        $this->assertStringContainsString('"por_familia":{}', $tiemposResp->getContent());

        // Tarea en pedido válido vs tarea más reciente en pedido borrado (soft-delete):
        // la borrada no debe tapar la última tarea válida del operario en actividad()
        $valido = $this->crearPedido([$producto], '2026-12-08 09:00');
        ResponsableEtapa::create([
            'pedido_id' => $valido->id,
            'etapa_producto_id' => $ep->id,
            'user_id' => $operario->id,
            'estado' => 'completado',
            'fecha_inicio' => $this->utc('2026-12-09 15:30'),
            'fecha_fin' => $this->utc('2026-12-09 16:30'),
        ]);
        $borrado = $this->crearPedido([$producto], '2026-12-10 08:00');
        ResponsableEtapa::create([
            'pedido_id' => $borrado->id,
            'etapa_producto_id' => $ep->id,
            'user_id' => $operario->id,
            'estado' => 'completado',
            'fecha_inicio' => $this->utc('2026-12-10 09:00'),
            'fecha_fin' => $this->utc('2026-12-10 11:00'),
        ]);
        $borrado->delete();

        $actividad = $this->actingAs($this->admin)->getJson('/api/produccion/actividad')->assertOk()->json('data');
        $leo = collect($actividad['sin_tarea'])->firstWhere('usuario_id', $operario->id);
        $this->assertNotNull($leo);
        $this->assertNotNull($leo['ultima']);
        $this->assertSame($valido->id, $leo['ultima']['pedido_id']);
    }

    public function test_familias_producto_devuelve_catalogo_ordenado(): void
    {
        $rol = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);
        $vendedor = User::create(['name' => 'V2', 'email' => 'v2@example.com', 'password' => bcrypt('x'), 'role_id' => $rol->id]);

        $datos = $this->actingAs($vendedor)
            ->getJson('/api/familias-producto')
            ->assertOk()
            ->json('data');

        $this->assertCount(16, $datos);
        $this->assertArrayHasKey('id', $datos[0]);
        $this->assertArrayHasKey('nombre', $datos[0]);
    }

    public function test_tablero_incluye_miniatura_con_prioridad_pedido_y_fallback_producto(): void
    {
        $prodConImagen = Producto::create(['nombre' => 'Starter Pack', 'precio' => 10]);
        $prodSinImagen = Producto::create(['nombre' => 'Lapicera', 'precio' => 10]);

        DB::table('producto_imagenes')->insert([
            ['producto_id' => $prodConImagen->id, 'url' => '/storage/productos/secundaria.jpg', 'orden' => 0, 'es_principal' => false, 'created_at' => now(), 'updated_at' => now()],
            ['producto_id' => $prodConImagen->id, 'url' => '/storage/productos/principal.jpg', 'orden' => 1, 'es_principal' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 1. Pedido con imagen propia (principal gana sobre orden menor)
        $pedidoPropio = $this->crearPedido([$prodConImagen], '2026-12-01 10:00');
        DB::table('pedido_imagenes')->insert([
            ['pedido_id' => $pedidoPropio->id, 'url' => '/storage/pedidos/otra.jpg', 'orden' => 0, 'es_principal' => false, 'created_at' => now(), 'updated_at' => now()],
            ['pedido_id' => $pedidoPropio->id, 'url' => '/storage/pedidos/portada.jpg', 'orden' => 1, 'es_principal' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 2. Pedido sin imagen propia: usa la imagen principal del producto
        $pedidoFallback = $this->crearPedido([$prodSinImagen, $prodConImagen], '2026-12-02 10:00');

        // 3. Pedido sin imágenes ni en pedido ni en producto: null
        $pedidoVacio = $this->crearPedido([$prodSinImagen], '2026-12-03 10:00');

        $pedidos = collect(
            $this->actingAs($this->admin)->getJson('/api/produccion/tablero')->assertOk()->json('data.pedidos')
        )->keyBy('id');

        $this->assertSame('/storage/pedidos/portada.jpg', $pedidos[$pedidoPropio->id]['imagen_url']);
        $this->assertSame('/storage/productos/principal.jpg', $pedidos[$pedidoFallback->id]['imagen_url']);
        $this->assertNull($pedidos[$pedidoVacio->id]['imagen_url']);
    }

    public function test_tablero_toma_como_vencido_solo_con_mas_de_13_dias_habiles_y_permite_configurar_umbral(): void
    {
        $producto = Producto::create(['nombre' => 'Starter Pack', 'precio' => 10]);

        // Con hoy = jue 10/12/2026 (feriados: lun 23/11 y mar 08/12):
        // - mié 18/11 -> 14 días hábiles (> 13) => vencido (-1)
        // - jue 19/11 -> 13 días hábiles (= 13) => vence_hoy (0), NO vencido
        // - mar 24/11 -> 11 días hábiles (faltan 2) => proximo (2)
        // - mié 25/11 -> 10 días hábiles (faltan 3) => en_plazo (3)
        $p14 = $this->crearPedido([$producto], '2026-11-18 10:00');
        $p13 = $this->crearPedido([$producto], '2026-11-19 10:00');
        $p11 = $this->crearPedido([$producto], '2026-11-24 10:00');
        $p10 = $this->crearPedido([$producto], '2026-11-25 10:00');

        $tablero = $this->actingAs($this->admin)->getJson('/api/produccion/tablero')->assertOk()->json('data');
        $this->assertSame(13, $tablero['dias_vencimiento']);
        $this->assertTrue($tablero['puede_editar_configuracion']);

        $porId = collect($tablero['pedidos'])->keyBy('id');
        $this->assertSame(14, $porId[$p14->id]['dias_transcurridos']);
        $this->assertSame('vencido', $porId[$p14->id]['plazo']['estado']);
        $this->assertSame(-1, $porId[$p14->id]['plazo']['dias']);

        $this->assertSame(13, $porId[$p13->id]['dias_transcurridos']);
        $this->assertSame('vence_hoy', $porId[$p13->id]['plazo']['estado']);
        $this->assertSame(0, $porId[$p13->id]['plazo']['dias']);
        $this->assertSame('2026-12-10', $porId[$p13->id]['fecha_vencimiento']);

        $this->assertSame(11, $porId[$p11->id]['dias_transcurridos']);
        $this->assertSame('proximo', $porId[$p11->id]['plazo']['estado']);
        $this->assertSame(2, $porId[$p11->id]['plazo']['dias']);

        $this->assertSame(10, $porId[$p10->id]['dias_transcurridos']);
        $this->assertSame('en_plazo', $porId[$p10->id]['plazo']['estado']);
        $this->assertSame(3, $porId[$p10->id]['plazo']['dias']);

        // Cambiar el umbral configurable a 10 días hábiles
        $this->actingAs($this->admin)
            ->patchJson('/api/produccion/configuracion', ['dias_vencimiento' => 10])
            ->assertOk()
            ->assertJsonPath('data.dias_vencimiento', 10)
            ->assertJsonPath('data.puede_editar', true);

        $this->actingAs($this->admin)
            ->getJson('/api/produccion/configuracion')
            ->assertOk()
            ->assertJsonPath('data.dias_vencimiento', 10);

        $tableroActualizado = $this->actingAs($this->admin)->getJson('/api/produccion/tablero')->assertOk()->json('data');
        $this->assertSame(10, $tableroActualizado['dias_vencimiento']);

        $porIdNuevo = collect($tableroActualizado['pedidos'])->keyBy('id');
        // 11 días hábiles ahora supera 10 => vencido (-1)
        $this->assertSame('vencido', $porIdNuevo[$p11->id]['plazo']['estado']);
        $this->assertSame(-1, $porIdNuevo[$p11->id]['plazo']['dias']);
        // 10 días hábiles ahora es exactamente el umbral => vence_hoy (0), NO vencido
        $this->assertSame('vence_hoy', $porIdNuevo[$p10->id]['plazo']['estado']);
        $this->assertSame(0, $porIdNuevo[$p10->id]['plazo']['dias']);
    }

    public function test_configuracion_produccion_valida_valores_y_permisos(): void
    {
        $this->actingAs($this->admin)
            ->patchJson('/api/produccion/configuracion', ['dias_vencimiento' => 0])
            ->assertStatus(422);

        $this->actingAs($this->admin)
            ->patchJson('/api/produccion/configuracion', ['dias_vencimiento' => 400])
            ->assertStatus(422);

        $rolOperario = Role::create(['name' => 'Operario', 'slug' => 'operario']);
        $operario = User::create([
            'name' => 'Op',
            'email' => 'op-config@example.com',
            'password' => bcrypt('x'),
            'role_id' => $rolOperario->id,
        ]);

        $this->actingAs($operario)
            ->getJson('/api/produccion/configuracion')
            ->assertOk()
            ->assertJsonPath('data.dias_vencimiento', 13)
            ->assertJsonPath('data.puede_editar', false);

        $this->actingAs($operario)
            ->patchJson('/api/produccion/configuracion', ['dias_vencimiento' => 15])
            ->assertForbidden();
    }

    public function test_actividad_recientes_incluye_todos_los_tipos_de_tareas_en_curso_y_completadas_ordenadas(): void
    {
        $producto = Producto::create(['nombre' => 'Llavero Grabado', 'precio' => 10]);
        $eDiseno = Etapa::firstOrCreate(['nombre' => 'Diseño']);
        $eImpresion = Etapa::firstOrCreate(['nombre' => 'Impresión DTF']);
        $eLaser = Etapa::firstOrCreate(['nombre' => 'Grabado láser']);
        $eArmado = Etapa::firstOrCreate(['nombre' => 'Armado']);

        $epDiseno = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $eDiseno->id, 'orden' => 1]);
        $epImpresion = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $eImpresion->id, 'orden' => 2]);
        $epLaser = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $eLaser->id, 'orden' => 3]);
        $epArmado = EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $eArmado->id, 'orden' => 4]);

        $rolOperario = Role::create(['name' => 'Operario', 'slug' => 'operario']);
        $op1 = User::create(['name' => 'Ana', 'email' => 'ana@example.com', 'password' => bcrypt('x'), 'role_id' => $rolOperario->id]);
        $op2 = User::create(['name' => 'Bruno', 'email' => 'bruno@example.com', 'password' => bcrypt('x'), 'role_id' => $rolOperario->id]);

        $pedido = $this->crearPedido([$producto], '2026-12-09 09:00');

        // 1. Completada más antigua (10/12 09:30)
        $t1 = ResponsableEtapa::create([
            'pedido_id' => $pedido->id,
            'etapa_producto_id' => $epDiseno->id,
            'user_id' => $op1->id,
            'estado' => 'completado',
            'fecha_inicio' => $this->utc('2026-12-10 08:30'),
            'fecha_fin' => $this->utc('2026-12-10 09:30'),
        ]);

        // 2. En curso intermedia (iniciada 10/12 10:30 -> 90 min en curso respecto a 12:00)
        $t2 = ResponsableEtapa::create([
            'pedido_id' => $pedido->id,
            'etapa_producto_id' => $epImpresion->id,
            'user_id' => $op2->id,
            'estado' => 'en_progreso',
            'fecha_inicio' => $this->utc('2026-12-10 10:30'),
            'fecha_fin' => null,
        ]);

        // 3. Completada sin fecha_fin explícita (fallback a updated_at = 10/12 11:00)
        $t3 = ResponsableEtapa::create([
            'pedido_id' => $pedido->id,
            'etapa_producto_id' => $epLaser->id,
            'user_id' => $op1->id,
            'estado' => 'completado',
            'fecha_inicio' => null,
            'fecha_fin' => null,
        ]);
        DB::table('responsables_etapas')->where('id', $t3->id)->update(['updated_at' => $this->utc('2026-12-10 11:00')]);

        // 4. En curso más reciente (iniciada 10/12 11:45 -> 15 min en curso)
        $t4 = ResponsableEtapa::create([
            'pedido_id' => $pedido->id,
            'etapa_producto_id' => $epArmado->id,
            'user_id' => $this->admin->id,
            'estado' => 'en_progreso',
            'fecha_inicio' => $this->utc('2026-12-10 11:45'),
            'fecha_fin' => null,
        ]);

        // 5. Pendiente y bloqueada NO deben aparecer en recientes
        ResponsableEtapa::create([
            'pedido_id' => $pedido->id,
            'etapa_producto_id' => $epArmado->id,
            'user_id' => $op2->id,
            'estado' => 'pendiente',
        ]);
        ResponsableEtapa::create([
            'pedido_id' => $pedido->id,
            'etapa_producto_id' => $epArmado->id,
            'user_id' => $op2->id,
            'estado' => 'bloqueada',
        ]);

        $data = $this->actingAs($this->admin)
            ->getJson('/api/produccion/actividad')
            ->assertOk()
            ->json('data');

        $this->assertSame([$t4->id, $t3->id, $t2->id, $t1->id], array_column($data['recientes'], 'id'));
        $this->assertSame(['en_progreso', 'completado', 'en_progreso', 'completado'], array_column($data['recientes'], 'estado'));
        $this->assertSame(['Armado', 'Grabado láser', 'Impresión DTF', 'Diseño'], array_column($data['recientes'], 'etapa'));

        // Verificar campos detallados en tarea en curso y completada
        $rec0 = $data['recientes'][0];
        $this->assertSame($pedido->codigo, $rec0['pedido_codigo']);
        $this->assertSame($eArmado->id, $rec0['etapa_id']);
        $this->assertSame('dynotest', $rec0['cliente']);
        $this->assertSame('Llavero Grabado', $rec0['producto']);
        $this->assertSame(10, $rec0['cantidad']);
        $this->assertSame(15, $rec0['minutos_en_curso']);
        $this->assertSame(15, $rec0['minutos']);
        $this->assertNull($rec0['fin']);
        $this->assertNotNull($rec0['inicio']);
        $this->assertSame($rec0['inicio'], $rec0['actividad_at']);

        $rec3 = $data['recientes'][3];
        $this->assertSame('completado', $rec3['estado']);
        $this->assertSame(60, $rec3['minutos']);
        $this->assertNull($rec3['minutos_en_curso']);
        $this->assertTrue($rec3['inicio_real']);
        $this->assertNotNull($rec3['fin']);
        $this->assertSame($rec3['fin'], $rec3['actividad_at']);

        // Resumen exacto
        $this->assertSame([
            'en_curso' => 2,
            'recientes_total' => 4,
            'recientes_en_curso' => 2,
            'recientes_completadas' => 2,
            'limite' => 20,
        ], $data['resumen']);

        // Límite configurable y validación
        $limitado = $this->actingAs($this->admin)
            ->getJson('/api/produccion/actividad?limite=2')
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $limitado['recientes']);
        $this->assertSame([$t4->id, $t3->id], array_column($limitado['recientes'], 'id'));
        $this->assertSame(2, $limitado['resumen']['limite']);
        $this->assertSame(2, $limitado['resumen']['en_curso']);

        $this->actingAs($this->admin)
            ->getJson('/api/produccion/actividad?limite=0')
            ->assertUnprocessable();
    }
}
