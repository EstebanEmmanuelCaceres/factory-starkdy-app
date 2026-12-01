<?php

namespace Tests\Feature;

use App\Http\Resources\RemitoDatosResource;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Remito;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RemitoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $encargado;
    private User $vendedor;
    private Pedido $pedido;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $crearUsuario = fn(string $slug) => User::create([
            'name' => ucfirst($slug),
            'email' => "{$slug}@example.com",
            'password' => bcrypt('password'),
            'role_id' => Role::create(['name' => ucfirst($slug), 'slug' => $slug])->id,
        ]);
        $this->admin = $crearUsuario('admin');
        $this->encargado = $crearUsuario('encargado');
        $this->vendedor = $crearUsuario('vendedor');

        $cliente = Cliente::create(['nombre_cliente' => '-', 'nombre_empresa' => 'Kiosco Ñandú', 'telefono' => '1']);
        $this->pedido = Pedido::create([
            'cliente_id' => $cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PD-473612',
            'prioridad' => 'normal',
            'precio' => 5000,
            'estado' => 'completado',
        ]);

        $llavero = Producto::create([
            'nombre' => 'Llavero',
            'precio' => 10,
            'atributos' => [['clave' => 'tamano', 'etiqueta' => 'Tamaño', 'tipo' => 'opciones', 'opciones' => [['valor' => 'Chico', 'recargo' => 0]]]],
        ]);
        $mate = Producto::create(['nombre' => 'Mate', 'precio' => 20]);
        $this->pedido->productos()->attach($llavero->id, ['cantidad' => 250, 'atributos' => ['tamano' => 'Chico']]);
        $this->pedido->productos()->attach($mate->id, ['cantidad' => 25, 'atributos' => []]);
    }

    private function generar(?User $usuario = null, ?Pedido $pedido = null)
    {
        return $this->actingAs($usuario ?? $this->admin)->postJson('/api/pedidos/' . ($pedido ?? $this->pedido)->id . '/remito');
    }

    private function descargar(?User $usuario = null, ?Pedido $pedido = null)
    {
        return $this->actingAs($usuario ?? $this->admin)->get('/api/pedidos/' . ($pedido ?? $this->pedido)->id . '/remito', ['Accept' => 'application/json']);
    }

    private function archivo(): string
    {
        return Remito::where('pedido_id', $this->pedido->id)->value('ruta');
    }

    public function test_genera_el_remito_y_lo_guarda_en_el_disco_privado(): void
    {
        $this->generar()
            ->assertCreated()
            ->assertJsonPath('data.pedido_id', $this->pedido->id)
            ->assertJsonPath('data.generado_por', 'Admin')
            ->assertJsonMissingPath('data.ruta'); // la ubicación del archivo no se expone

        $ruta = $this->archivo();
        $this->assertSame("remitos/{$this->pedido->id}-pd-473612.pdf", $ruta);
        Storage::disk('local')->assertExists($ruta);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($ruta));
        $this->assertSame($this->admin->id, Remito::first()->generado_por);
    }

    public function test_si_ya_existe_no_lo_regenera(): void
    {
        $this->generar()->assertCreated();
        $remitoId = Remito::first()->id;

        // Si se regenerara, esta marca desaparecería
        Storage::disk('local')->put($this->archivo(), 'ARCHIVO ORIGINAL');

        $this->generar($this->encargado)->assertOk()->assertJsonPath('data.id', $remitoId);

        $this->assertSame(1, Remito::count());
        $this->assertSame('ARCHIVO ORIGINAL', Storage::disk('local')->get($this->archivo()));
    }

    public function test_descarga_el_pdf_guardado(): void
    {
        $this->generar();

        $respuesta = $this->descargar($this->encargado)->assertOk();

        $respuesta->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('remito-PD-473612.pdf', $respuesta->headers->get('Content-Disposition'));
        $this->assertSame(Storage::disk('local')->get($this->archivo()), $respuesta->getContent());
    }

    public function test_no_se_puede_descargar_si_todavia_no_se_genero(): void
    {
        $this->descargar()
            ->assertNotFound()
            ->assertJsonPath('message', 'Este pedido todavía no tiene remito generado.');
    }

    public function test_si_falta_el_archivo_se_rehace_al_descargar(): void
    {
        $this->generar();
        Storage::disk('local')->delete($this->archivo());

        $respuesta = $this->descargar()->assertOk();

        $this->assertStringStartsWith('%PDF', $respuesta->getContent());
        Storage::disk('local')->assertExists($this->archivo());
        $this->assertSame(1, Remito::count());
    }

    public function test_solo_para_pedidos_completados(): void
    {
        foreach (['pendiente', 'en_progreso', 'enviado', 'cancelado'] as $estado) {
            $this->pedido->update(['estado' => $estado]);

            $this->generar()->assertStatus(422)->assertJsonValidationErrors('pedido');
            $this->descargar()->assertStatus(422);
        }

        $this->assertSame(0, Remito::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_solo_admin_y_encargado_pueden_generar_y_descargar(): void
    {
        $this->generar($this->vendedor)->assertForbidden();
        $this->descargar($this->vendedor)->assertForbidden();

        $this->generar($this->admin)->assertCreated();
        $this->descargar($this->vendedor)->assertForbidden();

        auth()->forgetGuards();
        $this->getJson("/api/pedidos/{$this->pedido->id}/remito")->assertUnauthorized();
        $this->assertSame(1, Remito::count());
    }

    public function test_el_listado_y_el_detalle_indican_si_ya_tiene_remito(): void
    {
        $this->actingAs($this->admin)->getJson('/api/pedidos?estado=todos')->assertOk()->assertJsonPath('data.0.remito_exists', false);
        $this->actingAs($this->admin)->getJson("/api/pedidos/{$this->pedido->id}")->assertOk()->assertJsonPath('data.remito_exists', false);

        $this->generar();

        $this->actingAs($this->admin)->getJson('/api/pedidos?estado=todos')->assertOk()->assertJsonPath('data.0.remito_exists', true);
        $this->actingAs($this->admin)->getJson("/api/pedidos/{$this->pedido->id}")->assertOk()->assertJsonPath('data.remito_exists', true);
    }

    public function test_los_datos_del_remito_son_solo_producto_cantidad_y_cliente(): void
    {
        $pedido = app(\App\Repositories\PedidoRepository::class)->buscarParaRemito($this->pedido->id);

        $this->assertSame([
            'codigo' => 'PD-473612',
            // "-" es el relleno que queda en la base cuando no se cargó el contacto
            'cliente' => ['empresa' => 'Kiosco Ñandú', 'contacto' => null],
            'lineas' => [
                ['cantidad' => 250, 'producto' => 'Llavero', 'atributos' => [['clave' => 'tamano', 'etiqueta' => 'Tamaño', 'valor' => 'Chico']]],
                ['cantidad' => 25, 'producto' => 'Mate', 'atributos' => []],
            ],
        ], (new RemitoDatosResource($pedido))->resolve());
    }

    private function crearSegundoPedidoCompletado(): Pedido
    {
        $cliente = Cliente::create(['nombre_cliente' => 'Ana', 'nombre_empresa' => 'Tienda Sur', 'telefono' => '2']);
        $segundo = Pedido::create([
            'cliente_id' => $cliente->id,
            'user_id' => $this->vendedor->id,
            'codigo' => 'PD-998877',
            'prioridad' => 'normal',
            'precio' => 3000,
            'estado' => 'completado',
        ]);
        $mate = Producto::where('nombre', 'Mate')->first();
        $segundo->productos()->attach($mate->id, ['cantidad' => 10, 'atributos' => []]);

        return $segundo;
    }

    public function test_descarga_lote_genera_los_faltantes_y_devuelve_pdf_combinado(): void
    {
        $segundo = $this->crearSegundoPedidoCompletado();

        $respuesta = $this->actingAs($this->encargado)
            ->post('/api/pedidos/remitos/descargar', [
                'pedido_ids' => [$this->pedido->id, $segundo->id],
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $respuesta->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('remitos-', $respuesta->headers->get('Content-Disposition'));
        $contenido = $respuesta->getContent();
        $this->assertStringStartsWith('%PDF', $contenido);
        $this->assertStringContainsString('/Count 2', $contenido);

        // Ambos quedaron generados y guardados individualmente
        $this->assertSame(2, Remito::count());
        foreach (Remito::all() as $remito) {
            Storage::disk('local')->assertExists($remito->ruta);
        }
    }

    public function test_descarga_lote_no_sobrescribe_remitos_ya_existentes(): void
    {
        $segundo = $this->crearSegundoPedidoCompletado();
        $this->generar()->assertCreated();
        Storage::disk('local')->put($this->archivo(), 'ARCHIVO ORIGINAL');

        $this->actingAs($this->admin)
            ->post('/api/pedidos/remitos/descargar', [
                'pedido_ids' => [$this->pedido->id, $segundo->id],
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertSame(2, Remito::count());
        $this->assertSame('ARCHIVO ORIGINAL', Storage::disk('local')->get($this->archivo()));
    }

    public function test_descarga_lote_con_un_solo_pedido_devuelve_su_nombre_individual(): void
    {
        $respuesta = $this->actingAs($this->admin)
            ->post('/api/pedidos/remitos/descargar', [
                'pedido_ids' => [$this->pedido->id],
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertStringContainsString('remito-PD-473612.pdf', $respuesta->headers->get('Content-Disposition'));
        $this->assertSame(1, Remito::count());
    }

    public function test_descarga_lote_valida_estado_permisos_y_seleccion(): void
    {
        $this->actingAs($this->vendedor)
            ->postJson('/api/pedidos/remitos/descargar', ['pedido_ids' => [$this->pedido->id]])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->postJson('/api/pedidos/remitos/descargar', ['pedido_ids' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pedido_ids');

        $noCompletado = $this->crearSegundoPedidoCompletado();
        $noCompletado->update(['estado' => 'en_progreso']);

        $this->actingAs($this->admin)
            ->postJson('/api/pedidos/remitos/descargar', ['pedido_ids' => [$this->pedido->id, $noCompletado->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pedido_ids');

        $this->assertSame(0, Remito::count());
    }

    public function test_despacho_informa_si_el_pedido_ya_tiene_remito(): void
    {
        $this->pedido->pagos()->create([
            'monto' => 5000,
            'estado' => 'pagado',
            'medio_pago' => 'transferencia',
            'tipo_cobro' => 'unico',
        ]);

        $this->actingAs($this->admin)
            ->getJson('/api/pedidos/despacho')
            ->assertOk()
            ->assertJsonPath('data.0.remito_exists', false);

        $this->generar()->assertCreated();

        $this->actingAs($this->admin)
            ->getJson('/api/pedidos/despacho')
            ->assertOk()
            ->assertJsonPath('data.0.remito_exists', true);
    }
}
