<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Guia;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GuiaTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, User> */
    private array $usuarios = [];
    private User $otroVendedor;
    private Pedido $pedido;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        foreach (['admin', 'encargado', 'vendedor', 'disenador', 'disenadora', 'operario'] as $slug) {
            $this->usuarios[$slug] = User::create([
                'name' => ucfirst($slug),
                'email' => "{$slug}@example.com",
                'password' => bcrypt('password'),
                // Algunos roles (diseñador/a) ya los siembra una migración
                'role_id' => Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)])->id,
            ]);
        }
        $this->otroVendedor = User::create([
            'name' => 'Otro vendedor',
            'email' => 'otro@example.com',
            'password' => bcrypt('password'),
            'role_id' => $this->usuarios['vendedor']->role_id,
        ]);

        $cliente = Cliente::create(['nombre_cliente' => 'Ana', 'nombre_empresa' => 'Kiosco', 'telefono' => '1']);
        // Pedido del vendedor, en cualquier estado: la guía no depende del estado
        $this->pedido = Pedido::create([
            'cliente_id' => $cliente->id,
            'user_id' => $this->usuarios['vendedor']->id,
            'codigo' => 'PD-473612',
            'prioridad' => 'normal',
            'precio' => 5000,
            'estado' => 'pendiente',
        ]);
    }

    private function pdf(string $nombre = 'guia.pdf', int $kb = 100): UploadedFile
    {
        return UploadedFile::fake()->create($nombre, $kb, 'application/pdf');
    }

    private function subir(string $rol = 'admin', ?UploadedFile $archivo = null)
    {
        return $this->actingAs($this->usuarios[$rol])
            ->postJson("/api/pedidos/{$this->pedido->id}/guia", ['archivo' => $archivo ?? $this->pdf()]);
    }

    private function descargar(User $usuario, ?Pedido $pedido = null)
    {
        return $this->actingAs($usuario)->get('/api/pedidos/' . ($pedido ?? $this->pedido)->id . '/guia', ['Accept' => 'application/json']);
    }

    private function ruta(): string
    {
        return Guia::where('pedido_id', $this->pedido->id)->value('ruta');
    }

    public function test_admin_y_encargado_cargan_la_guia_en_el_disco_privado(): void
    {
        foreach (['admin', 'encargado'] as $rol) {
            Guia::query()->delete();

            $this->subir($rol)
                ->assertCreated()
                ->assertJsonPath('data.pedido_id', $this->pedido->id)
                ->assertJsonPath('data.subido_por', ucfirst($rol))
                ->assertJsonMissingPath('data.ruta'); // la ubicación del archivo no se expone
        }

        Storage::disk('local')->assertExists("guias/{$this->pedido->id}.pdf");
        $this->assertSame("guias/{$this->pedido->id}.pdf", $this->ruta());
    }

    public function test_los_demas_roles_no_pueden_cargarla(): void
    {
        foreach (['vendedor', 'disenador', 'disenadora', 'operario'] as $rol) {
            $this->subir($rol)->assertForbidden();
        }

        $this->assertSame(0, Guia::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_solo_acepta_un_pdf_de_hasta_10_mb(): void
    {
        $this->subir('admin', UploadedFile::fake()->create('foto.png', 100, 'image/png'))
            ->assertStatus(422)->assertJsonValidationErrors('archivo');
        $this->subir('admin', UploadedFile::fake()->create('guia.pdf', 10241, 'application/pdf'))
            ->assertStatus(422)->assertJsonPath('errors.archivo.0', 'La guía no puede pesar más de 10 MB.');
        $this->actingAs($this->usuarios['admin'])->postJson("/api/pedidos/{$this->pedido->id}/guia", [])
            ->assertStatus(422)->assertJsonPath('errors.archivo.0', 'Elegí el PDF de la guía.');

        // 10 MB justos entran
        $this->subir('admin', UploadedFile::fake()->create('guia.pdf', 10240, 'application/pdf'))->assertCreated();
    }

    public function test_cargar_otra_guia_reemplaza_la_anterior(): void
    {
        $this->subir('admin', UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 PRIMERA'))->assertCreated();
        $this->assertSame('%PDF-1.4 PRIMERA', Storage::disk('local')->get($this->ruta()));

        $this->subir('encargado', UploadedFile::fake()->createWithContent('b.pdf', '%PDF-1.4 SEGUNDA'))
            ->assertOk()
            ->assertJsonPath('data.subido_por', 'Encargado');

        $this->assertSame(1, Guia::count());
        $this->assertSame(['guias/' . $this->pedido->id . '.pdf'], Storage::disk('local')->allFiles());
        $this->assertSame('%PDF-1.4 SEGUNDA', Storage::disk('local')->get($this->ruta()));
    }

    public function test_quien_tiene_acceso_al_pedido_puede_descargarla(): void
    {
        $this->subir('admin', UploadedFile::fake()->createWithContent('guia.pdf', '%PDF-1.4 CONTENIDO'));

        // Admin, encargado y diseñador/a: cualquier pedido. El vendedor: el suyo
        foreach (['admin', 'encargado', 'disenador', 'disenadora', 'vendedor'] as $rol) {
            $respuesta = $this->descargar($this->usuarios[$rol])->assertOk();

            $respuesta->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringContainsString('guia-PD-473612.pdf', $respuesta->headers->get('Content-Disposition'));
            $this->assertSame('%PDF-1.4 CONTENIDO', $respuesta->getContent());
        }
    }

    public function test_quien_no_tiene_acceso_no_puede_descargarla(): void
    {
        $this->subir('admin');

        // Otro vendedor (el pedido es de otro) y el operario
        $this->descargar($this->otroVendedor)->assertForbidden()
            ->assertJsonPath('message', 'No tenés acceso a la guía de este pedido.');
        $this->descargar($this->usuarios['operario'])->assertForbidden();

        auth()->forgetGuards();
        $this->getJson("/api/pedidos/{$this->pedido->id}/guia")->assertUnauthorized();
    }

    public function test_no_se_puede_descargar_si_el_pedido_no_tiene_guia(): void
    {
        $this->descargar($this->usuarios['admin'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Este pedido todavía no tiene guía cargada.');
    }

    public function test_si_falta_el_archivo_la_guia_se_da_por_no_cargada(): void
    {
        $this->subir('admin');
        Storage::disk('local')->delete($this->ruta());

        $this->descargar($this->usuarios['admin'])->assertNotFound();

        // Se limpió el registro: se puede cargar de nuevo
        $this->assertSame(0, Guia::count());
        $this->subir('admin')->assertCreated();
    }

    public function test_admin_y_encargado_pueden_quitarla_y_los_demas_no(): void
    {
        $this->subir('admin');

        $this->actingAs($this->usuarios['vendedor'])->deleteJson("/api/pedidos/{$this->pedido->id}/guia")->assertForbidden();
        $this->actingAs($this->usuarios['disenador'])->deleteJson("/api/pedidos/{$this->pedido->id}/guia")->assertForbidden();
        $this->assertSame(1, Guia::count());

        $this->actingAs($this->usuarios['encargado'])->deleteJson("/api/pedidos/{$this->pedido->id}/guia")->assertOk();

        $this->assertSame(0, Guia::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->actingAs($this->usuarios['admin'])->deleteJson("/api/pedidos/{$this->pedido->id}/guia")->assertNotFound();
    }

    public function test_un_pedido_inexistente_da_404(): void
    {
        $this->actingAs($this->usuarios['admin'])
            ->postJson('/api/pedidos/999999/guia', ['archivo' => $this->pdf()])->assertNotFound();
        $this->actingAs($this->usuarios['admin'])->getJson('/api/pedidos/999999/guia')->assertNotFound();
    }

    public function test_el_listado_y_el_detalle_indican_si_ya_tiene_guia(): void
    {
        $admin = $this->usuarios['admin'];
        $this->actingAs($admin)->getJson('/api/pedidos?estado=todos')->assertOk()->assertJsonPath('data.0.guia_exists', false);
        $this->actingAs($admin)->getJson("/api/pedidos/{$this->pedido->id}")->assertOk()->assertJsonPath('data.guia_exists', false);

        $this->subir('admin');

        $this->actingAs($admin)->getJson('/api/pedidos?estado=todos')->assertOk()->assertJsonPath('data.0.guia_exists', true);
        $this->actingAs($admin)->getJson("/api/pedidos/{$this->pedido->id}")->assertOk()->assertJsonPath('data.guia_exists', true);
    }
}
