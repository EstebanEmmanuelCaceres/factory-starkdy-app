<?php

namespace Tests\Feature;

use App\Models\MercadoLibreCuenta;
use App\Models\Role;
use App\Models\User;
use App\Services\MercadoLibreClient;
use App\Services\MercadoLibreTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MercadoLibreOAuthTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendedor;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.mercadolibre', [
            'app_id' => '1234567890',
            'client_secret' => 'ml-secret-test',
            'redirect_uri' => 'https://api.test/api/mercadolibre/oauth/callback',
            'frontend_url' => 'https://app.test',
            'webhook_secret' => 'wh-secret-test',
            'user_id' => null,
            'site_id' => 'MLA',
        ]);

        $adminRole = Role::create(['name' => 'Admin', 'slug' => 'admin']);
        $vendedorRole = Role::create(['name' => 'Vendedor', 'slug' => 'vendedor']);

        $this->admin = User::create([
            'name' => 'Admin Test',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role_id' => $adminRole->id,
        ]);

        $this->vendedor = User::create([
            'name' => 'Vendedor Test',
            'email' => 'vendedor@example.com',
            'password' => bcrypt('password'),
            'role_id' => $vendedorRole->id,
        ]);
    }

    public function test_estado_sin_configurar_devuelve_configurado_y_conectado_en_false(): void
    {
        config()->set('services.mercadolibre.app_id', null);
        config()->set('services.mercadolibre.client_secret', null);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/mercadolibre/estado')
            ->assertOk()
            ->assertExactJson([
                'configurado' => false,
                'conectado' => false,
                'cuenta' => null,
            ]);
    }

    public function test_estado_configurado_pero_desconectado_devuelve_conectado_false(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/mercadolibre/estado')
            ->assertOk()
            ->assertExactJson([
                'configurado' => true,
                'conectado' => false,
                'cuenta' => null,
            ]);
    }

    public function test_estado_conectado_devuelve_datos_de_cuenta_sin_exponer_tokens(): void
    {
        MercadoLibreCuenta::create([
            'ml_user_id' => '99887766',
            'nickname' => 'STARKDY_OFICIAL',
            'site_id' => 'MLA',
            'access_token' => 'APP_USR-super-secret-access',
            'refresh_token' => 'TG-super-secret-refresh',
            'expires_at' => now()->addHours(5),
            'activo' => true,
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/mercadolibre/estado')
            ->assertOk()
            ->assertJsonPath('configurado', true)
            ->assertJsonPath('conectado', true)
            ->assertJsonPath('cuenta.ml_user_id', '99887766')
            ->assertJsonPath('cuenta.nickname', 'STARKDY_OFICIAL')
            ->assertJsonPath('cuenta.site_id', 'MLA')
            ->assertJsonMissingPath('cuenta.access_token')
            ->assertJsonMissingPath('cuenta.refresh_token');

        $raw = $response->getContent();
        $this->assertStringNotContainsString('APP_USR-super-secret-access', $raw);
        $this->assertStringNotContainsString('TG-super-secret-refresh', $raw);
    }

    public function test_solo_admin_puede_acceder_a_endpoints_oauth(): void
    {
        $this->actingAs($this->vendedor, 'sanctum')
            ->getJson('/api/admin/mercadolibre/estado')
            ->assertForbidden();

        $this->actingAs($this->vendedor, 'sanctum')
            ->getJson('/api/admin/mercadolibre/auth-url')
            ->assertForbidden();

        $this->actingAs($this->vendedor, 'sanctum')
            ->deleteJson('/api/admin/mercadolibre/desconectar')
            ->assertForbidden();
    }

    public function test_auth_url_genera_url_de_autorizacion_con_state_en_cache(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/mercadolibre/auth-url')
            ->assertOk();

        $url = (string) $response->json('url');
        $this->assertStringStartsWith('https://auth.mercadolibre.com.ar/authorization?', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('code', $query['response_type'] ?? null);
        $this->assertSame('1234567890', $query['client_id'] ?? null);
        $this->assertSame('https://api.test/api/mercadolibre/oauth/callback', $query['redirect_uri'] ?? null);
        $this->assertNotEmpty($query['state'] ?? '');
        $this->assertSame($this->admin->id, Cache::get('ml_oauth_state:' . $query['state']));
    }

    public function test_callback_intercambia_codigo_guarda_tokens_encriptados_y_redirige_connected(): void
    {
        $state = 'state-valido-1234567890';
        Cache::put("ml_oauth_state:{$state}", $this->admin->id, now()->addMinutes(10));

        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/oauth/token' => Http::response([
                'access_token' => 'APP_USR-token-inicial',
                'token_type' => 'bearer',
                'expires_in' => 21600,
                'scope' => 'offline_access read write',
                'user_id' => 55443322,
                'refresh_token' => 'TG-refresh-inicial',
            ]),
            'api.mercadolibre.com/users/me' => Http::response([
                'id' => 55443322,
                'nickname' => 'STARKDY_ML',
                'site_id' => 'MLA',
            ]),
        ]);

        $this->get("/api/mercadolibre/oauth/callback?code=TG-auth-code-123&state={$state}")
            ->assertRedirect('https://app.test/dashboard/comandos?ml=connected');

        $cuenta = MercadoLibreCuenta::where('ml_user_id', '55443322')->first();
        $this->assertNotNull($cuenta);
        $this->assertTrue($cuenta->activo);
        $this->assertSame('STARKDY_ML', $cuenta->nickname);
        $this->assertSame('MLA', $cuenta->site_id);
        $this->assertSame('APP_USR-token-inicial', $cuenta->access_token);
        $this->assertSame('TG-refresh-inicial', $cuenta->refresh_token);

        // Verificar que los tokens en la base de datos estén cifrados (no en texto plano)
        $rawRow = DB::table('mercadolibre_cuentas')->where('id', $cuenta->id)->first();
        $this->assertNotSame('APP_USR-token-inicial', $rawRow->access_token);
        $this->assertNotSame('TG-refresh-inicial', $rawRow->refresh_token);

        // El state se consumió y no puede reutilizarse
        $this->assertNull(Cache::get("ml_oauth_state:{$state}"));
    }

    public function test_callback_rechaza_state_invalido_y_redirige_con_error(): void
    {
        Http::swap(new Factory());
        Http::fake();

        $response = $this->get('/api/mercadolibre/oauth/callback?code=TG-code&state=state-inexistente');
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://app.test/dashboard/comandos?ml=error&reason=', $location);

        $this->assertSame(0, MercadoLibreCuenta::count());
        Http::assertNothingSent();
    }

    public function test_desconectar_marca_cuenta_como_inactiva(): void
    {
        $cuenta = MercadoLibreCuenta::create([
            'ml_user_id' => '99887766',
            'nickname' => 'STARKDY_OFICIAL',
            'site_id' => 'MLA',
            'access_token' => 'APP_USR-abc',
            'refresh_token' => 'TG-xyz',
            'expires_at' => now()->addHours(4),
            'activo' => true,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson('/api/admin/mercadolibre/desconectar')
            ->assertOk();

        $this->assertFalse($cuenta->fresh()->activo);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/mercadolibre/estado')
            ->assertOk()
            ->assertJsonPath('conectado', false)
            ->assertJsonPath('cuenta', null);
    }

    public function test_refresh_proactivo_cuando_token_esta_por_vencer_rota_refresh_token(): void
    {
        $cuenta = MercadoLibreCuenta::create([
            'ml_user_id' => '99887766',
            'nickname' => 'STARKDY_OFICIAL',
            'site_id' => 'MLA',
            'access_token' => 'APP_USR-viejo',
            'refresh_token' => 'TG-refresh-1',
            'expires_at' => now()->addMinutes(5), // menor al margen de 10 min
            'activo' => true,
        ]);

        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/oauth/token' => Http::response([
                'access_token' => 'APP_USR-nuevo',
                'refresh_token' => 'TG-refresh-2',
                'expires_in' => 21600,
            ]),
        ]);

        $tokenService = app(MercadoLibreTokenService::class);
        $token = $tokenService->obtenerTokenValido($cuenta);

        $this->assertSame('APP_USR-nuevo', $token);

        $cuenta->refresh();
        $this->assertSame('APP_USR-nuevo', $cuenta->access_token);
        $this->assertSame('TG-refresh-2', $cuenta->refresh_token);
        $this->assertNull($cuenta->ultimo_error);
        $this->assertTrue($cuenta->expires_at->gt(now()->addHours(5)));
    }

    public function test_cliente_reintenta_una_vez_ante_401_forzando_refresh_y_rotando_refresh_token(): void
    {
        $cuenta = MercadoLibreCuenta::create([
            'ml_user_id' => '99887766',
            'nickname' => 'STARKDY_OFICIAL',
            'site_id' => 'MLA',
            'access_token' => 'APP_USR-revocado',
            'refresh_token' => 'TG-refresh-anterior',
            'expires_at' => now()->addHours(4), // aparentemente vigente, pero ML devuelve 401
            'activo' => true,
        ]);

        Http::swap(new Factory());
        Http::fake([
            'api.mercadolibre.com/orders/200001' => Http::sequence()
                ->push(['message' => 'invalid_token'], 401)
                ->push(['id' => 200001, 'status' => 'paid'], 200),
            'api.mercadolibre.com/oauth/token' => Http::response([
                'access_token' => 'APP_USR-rotado',
                'refresh_token' => 'TG-refresh-rotado',
                'expires_in' => 21600,
            ]),
        ]);

        $client = app(MercadoLibreClient::class);
        $orden = $client->obtenerOrden(200001, $cuenta);

        $this->assertSame(200001, $orden['id']);
        $this->assertSame('paid', $orden['status']);

        $cuenta->refresh();
        $this->assertSame('APP_USR-rotado', $cuenta->access_token);
        $this->assertSame('TG-refresh-rotado', $cuenta->refresh_token);

        Http::assertSent(fn ($r) => $r->url() === 'https://api.mercadolibre.com/oauth/token'
            && ($r['grant_type'] ?? null) === 'refresh_token'
            && ($r['refresh_token'] ?? null) === 'TG-refresh-anterior');

        Http::assertSent(fn ($r) => $r->url() === 'https://api.mercadolibre.com/orders/200001'
            && $r->hasHeader('Authorization', 'Bearer APP_USR-rotado'));
    }
}
