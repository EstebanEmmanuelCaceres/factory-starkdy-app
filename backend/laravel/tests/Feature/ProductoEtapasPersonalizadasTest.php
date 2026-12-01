<?php

namespace Tests\Feature;

use App\Models\Etapa;
use App\Models\EtapaProducto;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductoEtapasPersonalizadasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin-etapas-custom@example.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);
    }

    public function test_producto_nuevo_sin_etapas_retorna_false_y_count_0(): void
    {
        $producto = Producto::create([
            'nombre' => 'Producto Sin Etapas',
            'precio' => 1000,
        ]);

        $this->assertFalse($producto->tieneEtapasPersonalizadas());

        $response = $this->actingAs($this->admin)
            ->getJson('/api/productos')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $producto->id)
            ->assertJsonPath('data.0.tiene_etapas_personalizadas', false)
            ->assertJsonPath('data.0.etapas_count', 0);

        $this->assertArrayNotHasKey('etapas_productos', $response->json('data.0'));
    }

    public function test_producto_con_solo_etapas_por_defecto_retorna_false_y_count_3(): void
    {
        $producto = Producto::create([
            'nombre' => 'Producto Default',
            'precio' => 1000,
        ]);
        $producto->asignarEtapasPorDefecto();

        $this->assertFalse($producto->tieneEtapasPersonalizadas());

        $response = $this->actingAs($this->admin)
            ->getJson('/api/productos')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $producto->id)
            ->assertJsonPath('data.0.tiene_etapas_personalizadas', false)
            ->assertJsonPath('data.0.etapas_count', 3);

        $this->assertArrayNotHasKey('etapas_productos', $response->json('data.0'));
    }

    public function test_normalizacion_trata_variantes_con_o_sin_tilde_y_mayusculas_como_por_defecto(): void
    {
        $producto = Producto::create([
            'nombre' => 'Producto Variantes Default',
            'precio' => 1500,
        ]);

        // Reemplazar sus etapas por variantes con distinta capitalización, espacios y tilde
        EtapaProducto::where('producto_id', $producto->id)->delete();

        $disenoSinTilde = Etapa::create(['nombre' => '  DISENO  ']);
        $produccionConTilde = Etapa::create(['nombre' => 'Producción']);
        $finalizadoUpper = Etapa::create(['nombre' => 'FINALIZADO ']);

        EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $disenoSinTilde->id, 'orden' => 1]);
        EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $produccionConTilde->id, 'orden' => 2]);
        EtapaProducto::create(['producto_id' => $producto->id, 'etapa_id' => $finalizadoUpper->id, 'orden' => 3]);

        $this->assertFalse($producto->fresh()->tieneEtapasPersonalizadas());

        $this->actingAs($this->admin)
            ->getJson("/api/productos/{$producto->id}")
            ->assertOk()
            ->assertJsonPath('data.tiene_etapas_personalizadas', false)
            ->assertJsonPath('data.etapas_count', 3);
    }

    public function test_producto_con_etapa_personalizada_retorna_true_y_count_4(): void
    {
        $producto = Producto::create([
            'nombre' => 'Sticker DTF UV',
            'precio' => 3500,
        ]);
        $producto->asignarEtapasPorDefecto();

        $etapaCustom = Etapa::create(['nombre' => 'Impresión DTF UV']);
        $epCustom = EtapaProducto::create([
            'producto_id' => $producto->id,
            'etapa_id' => $etapaCustom->id,
            'orden' => 4,
        ]);

        $this->assertTrue($producto->fresh()->tieneEtapasPersonalizadas());

        $this->actingAs($this->admin)
            ->getJson('/api/productos')
            ->assertOk()
            ->assertJsonPath('data.0.id', $producto->id)
            ->assertJsonPath('data.0.tiene_etapas_personalizadas', true)
            ->assertJsonPath('data.0.etapas_count', 4);

        // Si la etapa personalizada se elimina (soft delete), vuelve a false y count 3
        $epCustom->delete();

        $this->assertFalse($producto->fresh()->tieneEtapasPersonalizadas());

        $this->actingAs($this->admin)
            ->getJson('/api/productos')
            ->assertOk()
            ->assertJsonPath('data.0.tiene_etapas_personalizadas', false)
            ->assertJsonPath('data.0.etapas_count', 3);
    }

    public function test_listado_excluye_archivados_por_defecto_y_los_incluye_con_incluir_archivados(): void
    {
        $activo = Producto::create([
            'nombre' => 'Producto Activo Sin Etapas',
            'precio' => 2000,
        ]);

        $archivado = Producto::create([
            'nombre' => 'Producto Legacy Configurado',
            'precio' => 4500,
        ]);
        $archivado->asignarEtapasPorDefecto();

        $etapaCustom = Etapa::create(['nombre' => 'Corte Láser']);
        EtapaProducto::create([
            'producto_id' => $archivado->id,
            'etapa_id' => $etapaCustom->id,
            'orden' => 4,
        ]);

        $archivado->delete();

        // Por defecto solo devuelve activos
        $defaultResponse = $this->actingAs($this->admin)
            ->getJson('/api/productos')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activo->id)
            ->assertJsonPath('data.0.tiene_etapas_personalizadas', false)
            ->assertJsonPath('data.0.etapas_count', 0);

        $this->assertNull($defaultResponse->json('data.0.deleted_at'));

        // Con incluir_archivados=1 incluye ambos con sus flags y deleted_at
        $withArchivedResponse = $this->actingAs($this->admin)
            ->getJson('/api/productos?incluir_archivados=1')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $byId = collect($withArchivedResponse->json('data'))->keyBy('id');

        $this->assertTrue($byId->has($activo->id));
        $this->assertNull($byId[$activo->id]['deleted_at']);
        $this->assertFalse($byId[$activo->id]['tiene_etapas_personalizadas']);
        $this->assertSame(0, $byId[$activo->id]['etapas_count']);

        $this->assertTrue($byId->has($archivado->id));
        $this->assertNotNull($byId[$archivado->id]['deleted_at']);
        $this->assertTrue($byId[$archivado->id]['tiene_etapas_personalizadas']);
        $this->assertSame(4, $byId[$archivado->id]['etapas_count']);
        $this->assertArrayNotHasKey('etapas_productos', $byId[$archivado->id]);
    }

    public function test_etapas_de_producto_archivado_retorna_etapas_y_dependencias(): void
    {
        $archivado = Producto::create([
            'nombre' => 'Llavero Acrílico Legacy',
            'precio' => 1200,
        ]);
        $archivado->asignarEtapasPorDefecto();

        $etapasIniciales = EtapaProducto::where('producto_id', $archivado->id)
            ->orderBy('orden')
            ->get();
        $epDiseno = $etapasIniciales[0];
        $epProduccion = $etapasIniciales[1];

        $etapaCorte = Etapa::create(['nombre' => 'Corte Acrílico']);
        $epCorte = EtapaProducto::create([
            'producto_id' => $archivado->id,
            'etapa_id' => $etapaCorte->id,
            'orden' => 2,
        ]);
        $epCorte->dependencias()->attach($epDiseno->id);
        $epProduccion->dependencias()->sync([$epCorte->id]);

        $archivado->delete();

        $response = $this->actingAs($this->admin)
            ->getJson("/api/productos/{$archivado->id}/etapas")
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(4, 'data');

        $stagesByEtapaId = collect($response->json('data'))->keyBy('etapa_id');

        $this->assertTrue($stagesByEtapaId->has($etapaCorte->id));
        $corteData = $stagesByEtapaId[$etapaCorte->id];
        $this->assertSame($etapaCorte->id, $corteData['etapa_id']);
        $this->assertSame('Corte Acrílico', $corteData['etapa']['nombre']);
        $this->assertSame([$epDiseno->id], collect($corteData['dependencias'])->pluck('id')->all());

        $prodData = $stagesByEtapaId[$epProduccion->etapa_id];
        $this->assertSame([$epCorte->id], collect($prodData['dependencias'])->pluck('id')->all());
    }

    public function test_store_show_y_update_incluyen_atributos_de_etapas_sin_exponer_relacion_temporal(): void
    {
        $storeResponse = $this->actingAs($this->admin)
            ->postJson('/api/productos', [
                'nombre' => 'Nuevo Producto API',
                'precio' => 5000,
            ])
            ->assertCreated()
            ->assertJsonPath('data.tiene_etapas_personalizadas', false)
            ->assertJsonPath('data.etapas_count', 0);

        $this->assertArrayNotHasKey('etapas_productos', $storeResponse->json('data'));

        $productId = $storeResponse->json('data.id');

        $etapaCustom = Etapa::create(['nombre' => 'Sublimación']);
        EtapaProducto::create([
            'producto_id' => $productId,
            'etapa_id' => $etapaCustom->id,
            'orden' => 1,
        ]);

        $showResponse = $this->actingAs($this->admin)
            ->getJson("/api/productos/{$productId}")
            ->assertOk()
            ->assertJsonPath('data.tiene_etapas_personalizadas', true)
            ->assertJsonPath('data.etapas_count', 1);

        $this->assertArrayNotHasKey('etapas_productos', $showResponse->json('data'));

        $updateResponse = $this->actingAs($this->admin)
            ->patchJson("/api/productos/{$productId}", [
                'nombre' => 'Nuevo Producto API Editado',
            ])
            ->assertOk()
            ->assertJsonPath('data.tiene_etapas_personalizadas', true)
            ->assertJsonPath('data.etapas_count', 1);

        $this->assertArrayNotHasKey('etapas_productos', $updateResponse->json('data'));
    }

    public function test_index_no_produce_consultas_n_mas_1(): void
    {
        $etapaCustom = Etapa::create(['nombre' => 'Estampado']);

        for ($i = 1; $i <= 5; $i++) {
            $p = Producto::create([
                'nombre' => "Producto {$i}",
                'precio' => 1000 * $i,
            ]);
            if ($i % 2 === 0) {
                EtapaProducto::create([
                    'producto_id' => $p->id,
                    'etapa_id' => $etapaCustom->id,
                    'orden' => 4,
                ]);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($this->admin)
            ->getJson('/api/productos')
            ->assertOk()
            ->assertJsonCount(5, 'data');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // 1 productos + 1 imagenes + 1 imagenPrincipal + 1 variantes + 1 etapas_productos + 1 etapas (+ auth)
        $this->assertLessThanOrEqual(8, count($queries), 'GET /api/productos ejecutó demasiadas consultas (posible N+1).');
    }
}
