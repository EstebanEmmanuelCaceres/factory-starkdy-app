<?php

namespace Tests\Feature;

use App\Mcp\Servers\ErpServer;
use App\Mcp\Support\SoloLectura;
use App\Mcp\Support\TokenMcp;
use App\Mcp\Tools\BuscarPedidos;
use App\Mcp\Tools\DetallePedido;
use App\Mcp\Tools\HerramientaErp;
use App\Mcp\Tools\PedidosAtrasados;
use App\Mcp\Tools\SaldosPendientes;
use App\Mcp\Tools\StockProductos;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoVariante;
use App\Models\Role;
use App\Models\User;
use App\Services\Produccion\DiasHabiles;
use App\Services\Produccion\TableroProduccion;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use ReflectionClass;
use Tests\TestCase;

class McpErpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Cliente $cliente;
    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();

        // Jueves 10/12/2026 12:00 en Argentina
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 12:00', DiasHabiles::TZ)->utc());

        $this->admin = $this->crearUsuario('admin');
        $this->cliente = Cliente::create([
            'nombre_cliente' => 'Juan', 'nombre_empresa' => 'Dynotest',
            'email' => 'contacto@dynotest.test', 'telefono' => '1155554444', 'dni' => '30111222',
        ]);
        $this->producto = Producto::create(['nombre' => 'Llavero', 'precio' => 100]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function crearUsuario(string $rol): User
    {
        $role = Role::firstOrCreate(['slug' => $rol], ['name' => ucfirst($rol)]);

        return User::create([
            'name' => "Usuario {$rol}", 'email' => "{$rol}@example.com",
            'password' => bcrypt('password'), 'role_id' => $role->id,
        ]);
    }

    private function crearPedido(string $codigo, string $creado, string $entrega, string $estado = 'pendiente', float $precio = 1000): Pedido
    {
        $pedido = Pedido::create([
            'cliente_id' => $this->cliente->id, 'user_id' => $this->admin->id, 'codigo' => $codigo,
            'prioridad' => 'normal', 'estado' => $estado, 'precio' => $precio, 'fecha_entrega' => $entrega,
        ]);
        $pedido->productos()->attach($this->producto->id, ['cantidad' => 10]);
        $utc = CarbonImmutable::parse($creado, DiasHabiles::TZ)->utc()->toDateTimeString();
        DB::table('pedidos')->where('id', $pedido->id)->update(['created_at' => $utc]);
        DB::table('pedido_historial_estado')->where('pedido_id', $pedido->id)->update(['created_at' => $utc]);

        return $pedido;
    }

    private function tokenMcp(?User $usuario = null): string
    {
        return ($usuario ?? $this->admin)->createToken('mcp-test', [TokenMcp::PERMISO], now()->addDay())->plainTextToken;
    }

    private function llamarMcp(?string $token, array $cabeceras = ['Accept' => 'application/json, text/event-stream']): TestResponse
    {
        $this->app['auth']->forgetGuards(); // cada llamada se autentica de cero, como en un request real

        return $this->call('POST', '/api/mcp', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            ...$cabeceras,
            ...($token ? ['Authorization' => "Bearer {$token}"] : []),
        ]), json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));
    }

    // ── Acceso ──────────────────────────────────────────────────────

    public function test_sin_token_o_con_token_invalido_responde_401_aunque_no_pida_json(): void
    {
        $this->llamarMcp(null)->assertStatus(401)->assertHeader('WWW-Authenticate');
        $this->llamarMcp('1|inventado')->assertStatus(401);
        $this->llamarMcp(null, ['Accept' => 'text/html'])->assertStatus(401);
    }

    public function test_el_token_mcp_entra_al_mcp_y_el_de_la_app_no(): void
    {
        $this->llamarMcp($this->tokenMcp())->assertOk()->assertSee('pedidos_atrasados');

        $tokenApp = $this->admin->createToken('factory-app-token')->plainTextToken;
        $this->llamarMcp($tokenApp)->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenApp)->getJson('/api/auth/me')->assertOk();
    }

    public function test_el_token_mcp_no_sirve_en_el_resto_de_la_api(): void
    {
        $pedido = $this->crearPedido('PD-1', '2026-12-09 10:00', '2026-12-20');
        $token = $this->tokenMcp();

        foreach ([['GET', '/api/pedidos'], ['DELETE', "/api/pedidos/{$pedido->id}"], ['POST', '/api/admin/users']] as [$metodo, $ruta]) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->json($metodo, $ruta)->assertStatus(401);
        }
        $this->assertNotSoftDeleted($pedido);
    }

    public function test_token_vencido_o_de_quien_dejo_de_ser_admin_no_entra(): void
    {
        $vencido = $this->admin->createToken('mcp-test', [TokenMcp::PERMISO], now()->subMinute())->plainTextToken;
        $this->llamarMcp($vencido)->assertStatus(401);

        $this->llamarMcp($this->tokenMcp($this->crearUsuario('vendedor')))->assertStatus(403);
    }

    public function test_comando_crea_y_revoca_solo_tokens_mcp(): void
    {
        $this->artisan('mcp:token', ['accion' => 'crear', 'valor' => $this->crearUsuario('operario')->email])->assertFailed();
        $this->artisan('mcp:token', ['accion' => 'crear', 'valor' => $this->admin->email, '--dias' => 9999])->assertFailed();

        Artisan::call('mcp:token', ['accion' => 'crear', 'valor' => $this->admin->email]);
        preg_match('/^\d+\|\S+$/m', Artisan::output(), $salida);
        $this->llamarMcp($salida[0])->assertOk();

        $tokenApp = $this->admin->createToken('factory-app-token')->accessToken;
        $this->artisan('mcp:token', ['accion' => 'revocar', 'valor' => $tokenApp->id])->assertFailed();
        $this->artisan('mcp:token', ['accion' => 'revocar', 'valor' => (int) $salida[0]])->assertSuccessful();
        $this->llamarMcp($salida[0])->assertStatus(401);
    }

    // ── Solo lectura ────────────────────────────────────────────────

    public function test_la_base_rechaza_escrituras_y_despues_vuelve_a_aceptarlas(): void
    {
        try {
            SoloLectura::ejecutar(fn() => Producto::create(['nombre' => 'No debería', 'precio' => 1]));
            $this->fail('La escritura tendría que haber fallado.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('productos', ['nombre' => 'No debería']);
        }

        Producto::create(['nombre' => 'Ahora sí', 'precio' => 1]);
        $this->assertDatabaseHas('productos', ['nombre' => 'Ahora sí']);
    }

    public function test_todas_las_herramientas_son_de_solo_lectura(): void
    {
        $clases = (new ReflectionClass(ErpServer::class))->getDefaultProperties()['tools'];
        $this->assertCount(5, $clases);

        foreach ($clases as $clase) {
            $this->assertTrue(is_subclass_of($clase, HerramientaErp::class), $clase);
            $this->assertTrue(app($clase)->toArray()['annotations']['readOnlyHint'], $clase);
        }
    }

    // ── Consultas ───────────────────────────────────────────────────

    public function test_atrasados_por_produccion_coincide_con_el_tablero(): void
    {
        $this->crearPedido('PD-VIEJO', '2026-06-01 10:00', '2026-12-30');
        $this->crearPedido('PD-NUEVO', '2026-12-10 10:00', '2026-12-30');
        $this->crearPedido('PD-ENVIADO', '2026-06-01 10:00', '2026-06-15', 'enviado');

        $vencidos = collect(app(TableroProduccion::class)->pedidosActivos(false))->where('plazo.estado', 'vencido');
        $this->assertSame(['PD-VIEJO'], $vencidos->pluck('codigo')->values()->all());

        ErpServer::tool(PedidosAtrasados::class)->assertOk()
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('pedidos.0.codigo', 'PD-VIEJO')
            ->assertStructuredContentPath('pedidos.0.dias_habiles_de_atraso', abs($vencidos->first()['plazo']['dias']));
    }

    public function test_atrasados_por_fecha_de_entrega(): void
    {
        $this->crearPedido('PD-HOY', '2026-12-01 10:00', '2026-12-10');
        $this->crearPedido('PD-AYER', '2026-12-01 10:00', '2026-12-09');
        $this->crearPedido('PD-SIN-ENVIAR', '2026-12-01 10:00', '2026-12-05', 'completado');
        $this->crearPedido('PD-ENVIADO', '2026-12-01 10:00', '2026-12-05', 'enviado');
        $this->crearPedido('PD-CANCELADO', '2026-12-01 10:00', '2026-12-05', 'cancelado');

        ErpServer::tool(PedidosAtrasados::class, ['criterio' => 'fecha_entrega', 'limite' => 1])->assertOk()
            ->assertStructuredContentPath('total', 2)
            ->assertStructuredContentPath('hay_mas', true)
            ->assertStructuredContentCount(1, 'pedidos')
            ->assertStructuredContentPath('pedidos.0.codigo', 'PD-SIN-ENVIAR')
            ->assertStructuredContentPath('pedidos.0.dias_corridos_de_atraso', 5);
    }

    public function test_buscar_filtra_por_texto_estado_y_dia_de_argentina(): void
    {
        $this->crearPedido('PD-NOCHE', '2026-12-08 23:30', '2026-12-20'); // ya es 9/12 en UTC
        $this->crearPedido('PD-ENVIADO', '2026-12-08 10:00', '2026-12-20', 'enviado');

        ErpServer::tool(BuscarPedidos::class, ['texto' => 'dyno', 'estado' => 'activos', 'desde' => '2026-12-08', 'hasta' => '2026-12-08'])
            ->assertOk()
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('pedidos.0.codigo', 'PD-NOCHE')
            ->assertStructuredContentPath('pedidos.0.creado', '2026-12-08');

        ErpServer::tool(BuscarPedidos::class, ['limite' => 5000])
            ->assertHasErrors(['"limite" supera el máximo permitido (100).']);
        ErpServer::tool(BuscarPedidos::class, ['estado' => 'inventado'])->assertHasErrors(['Valores posibles: activos, pendiente']);
    }

    public function test_detalle_y_saldos_sin_datos_de_contacto(): void
    {
        $pedido = $this->crearPedido('PD-7', '2026-12-08 10:00', '2026-12-20');
        $pedido->pagos()->create(['monto' => 400, 'estado' => 'pagado', 'tipo_cobro' => 'seña']);
        $contacto = ['contacto@dynotest.test', '1155554444', '30111222'];

        ErpServer::tool(DetallePedido::class, ['codigo' => 'pd-7'])->assertOk()->assertDontSee($contacto)
            ->assertStructuredContentPath('cliente', 'Dynotest')
            ->assertStructuredContentPath('productos.0.cantidad', 10)
            ->assertStructuredContentPath('historial.0.estado', 'pendiente')
            ->assertStructuredContentPath('saldo', fn($saldo) => (float) $saldo === 600.0);

        ErpServer::tool(SaldosPendientes::class)->assertOk()->assertDontSee($contacto)
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('total_adeudado', fn($total) => (float) $total === 600.0)
            ->assertStructuredContentPath('clientes.0.pedidos_con_saldo.0.codigo', 'PD-7');

        ErpServer::tool(DetallePedido::class, ['codigo' => 'NO-EXISTE'])->assertHasErrors(['No hay ningún pedido con ese código.']);
    }

    public function test_stock_distingue_cero_de_sin_dato(): void
    {
        ProductoVariante::create(['producto_id' => $this->producto->id, 'sku' => 'LL-R', 'valores' => ['color' => 'Rojo'], 'stock' => 0]);
        ProductoVariante::create(['producto_id' => $this->producto->id, 'sku' => 'LL-A', 'valores' => ['color' => 'Azul'], 'stock' => null]);

        ErpServer::tool(StockProductos::class)->assertOk()
            ->assertStructuredContentPath('cobertura.variantes_activas', 2)
            ->assertStructuredContentPath('cobertura.variantes_con_dato_de_stock', 1)
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('variantes.0.variante', 'Rojo');

        ErpServer::tool(StockProductos::class, ['texto' => 'llavero'])->assertOk()
            ->assertStructuredContentPath('total', 2)
            ->assertStructuredContentPath('variantes.1.stock', null);
    }

    // ── OAuth 2.1 (Claude.ai / Claude Desktop) ──────────────────────

    public function test_rutas_oauth_discovery_y_www_authenticate(): void
    {
        $wwwAuth = $this->llamarMcp(null)
            ->assertStatus(401)
            ->headers->get('WWW-Authenticate');

        $this->assertIsString($wwwAuth);
        $this->assertStringContainsString('resource_metadata=', $wwwAuth);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/api/mcp', $wwwAuth);

        $this->getJson('/.well-known/oauth-protected-resource/api/mcp')
            ->assertOk()
            ->assertJsonPath('scopes_supported', ['mcp:use']);

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('scopes_supported', ['mcp:use'])
            ->assertJsonStructure(['issuer', 'authorization_endpoint', 'token_endpoint', 'registration_endpoint']);
    }

    public function test_flujo_oauth_pkce_completo_y_restriccion_solo_admin(): void
    {
        // 1. Registro dinámico del cliente (como hace Claude)
        $registro = $this->postJson('/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ])->assertCreated();

        $clientId = $registro->json('client_id');
        $this->assertNotEmpty($clientId);

        // 2. Inicio del flujo PKCE S256 sin sesión -> redirige a /oauth/login
        $verifier = str_repeat('a', 64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'estado-prueba-123',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        $this->get("/oauth/authorize?{$query}")
            ->assertRedirect(route('login'));

        // 3. Un usuario no-admin no puede iniciar sesión en /oauth/login
        $vendedor = $this->crearUsuario('vendedor');
        $this->from('/oauth/login')->post('/oauth/login', [
            '_token' => session()->token(),
            'email' => $vendedor->email,
            'password' => 'password',
        ])->assertRedirect('/oauth/login')->assertSessionHasErrors('email');
        $this->assertGuest('web');

        // 4. Un admin sí inicia sesión y ve la pantalla de autorización
        $loginRedirect = $this->post('/oauth/login', [
            '_token' => session()->token(),
            'email' => $this->admin->email,
            'password' => 'password',
        ])->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/oauth/authorize?', (string) $loginRedirect);

        $vista = $this->get((string) $loginRedirect)
            ->assertOk()
            ->assertSee('Autorizar acceso al ERP')
            ->assertSee('Claude');

        preg_match('/name="auth_token"\s+value="([^"]+)"/', $vista->getContent(), $match);
        $this->assertNotEmpty($match[1] ?? null);

        // 5. Aprueba la autorización y obtiene el authorization code
        $aprobacion = $this->post('/oauth/authorize', [
            '_token' => session()->token(),
            'state' => 'estado-prueba-123',
            'client_id' => $clientId,
            'auth_token' => $match[1],
        ])->assertRedirect();

        $location = $aprobacion->headers->get('Location');
        $this->assertIsString($location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
        $this->assertSame('estado-prueba-123', $params['state'] ?? null);
        $this->assertNotEmpty($params['code'] ?? null);

        // 6. Intercambia el code + verifier por access_token y refresh_token
        $tokenResp = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'code_verifier' => $verifier,
            'code' => $params['code'],
        ])->assertOk();

        $accessToken = $tokenResp->json('access_token');
        $this->assertNotEmpty($accessToken);
        $this->assertNotEmpty($tokenResp->json('refresh_token'));

        // 7. Sin sesión web, el token OAuth entra al MCP, pero NO al resto de la API Sanctum
        $this->app['auth']->guard('web')->logout();
        $this->flushSession();

        $this->llamarMcp($accessToken)->assertOk()->assertSee('pedidos_atrasados');

        $this->app['auth']->forgetGuards();
        $this->withToken($accessToken)->getJson('/api/pedidos')->assertStatus(401);

        // 8. Si el usuario deja de ser admin, el token OAuth deja de entrar (403)
        $this->admin->update(['role_id' => $vendedor->role_id]);
        $this->llamarMcp($accessToken)->assertStatus(403);
    }
}
