<?php

namespace App\Services;

use App\Models\MercadoLibreCuenta;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Gestiona el ciclo de vida OAuth 2.0 de Mercado Libre (autorización, intercambio de código y refresh con lock).
 * Los refresh_token de Mercado Libre son de un solo uso y rotan en cada renovación.
 */
class MercadoLibreTokenService
{
    private const AUTH_URL = 'https://auth.mercadolibre.com.ar/authorization';
    private const API_BASE_URL = 'https://api.mercadolibre.com';
    private const STATE_TTL_MINUTES = 10;
    private const REFRESH_MARGIN_MINUTES = 10;

    public function estaConfigurado(): bool
    {
        return !empty(config('services.mercadolibre.app_id'))
            && !empty(config('services.mercadolibre.client_secret'));
    }

    public function generarUrlAutorizacion(int $adminUserId): string
    {
        $appId = (string) config('services.mercadolibre.app_id');
        $redirectUri = (string) config('services.mercadolibre.redirect_uri');

        if ($appId === '' || $redirectUri === '') {
            throw new RuntimeException('Faltan MERCADOLIBRE_APP_ID y/o MERCADOLIBRE_REDIRECT_URI en la configuración.');
        }

        $state = Str::random(40);
        Cache::put("ml_oauth_state:{$state}", $adminUserId, now()->addMinutes(self::STATE_TTL_MINUTES));

        return self::AUTH_URL . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $appId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);
    }

    public function intercambiarCodigo(string $code, ?string $state = null, bool $validarState = true): MercadoLibreCuenta
    {
        $appId = (string) config('services.mercadolibre.app_id');
        $clientSecret = (string) config('services.mercadolibre.client_secret');
        $redirectUri = (string) config('services.mercadolibre.redirect_uri');

        if ($appId === '' || $clientSecret === '' || $redirectUri === '') {
            throw new RuntimeException('Faltan credenciales OAuth de Mercado Libre (MERCADOLIBRE_APP_ID, MERCADOLIBRE_CLIENT_SECRET, MERCADOLIBRE_REDIRECT_URI).');
        }

        if ($validarState) {
            if ($state === null || trim($state) === '') {
                throw new RuntimeException('Falta el parámetro state en el callback OAuth de Mercado Libre.');
            }

            $adminId = Cache::pull("ml_oauth_state:{$state}");
            if ($adminId === null) {
                throw new RuntimeException('El parámetro state de Mercado Libre es inválido o expiró.');
            }
        }

        $respuesta = Http::asForm()
            ->acceptJson()
            ->timeout(15)
            ->post(self::API_BASE_URL . '/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => $appId,
                'client_secret' => $clientSecret,
                'code' => $code,
                'redirect_uri' => $redirectUri,
            ]);

        if ($respuesta->failed()) {
            $detalle = $this->extraerErrorRespuesta($respuesta->status(), $respuesta->json(), $respuesta->body());
            Log::error('Mercado Libre: error al intercambiar código OAuth', ['error' => $detalle]);
            throw new RuntimeException("Error al intercambiar código OAuth con Mercado Libre: {$detalle}");
        }

        $data = $respuesta->json() ?? [];
        $accessToken = (string) ($data['access_token'] ?? '');
        $refreshToken = (string) ($data['refresh_token'] ?? '');
        $mlUserId = (string) ($data['user_id'] ?? '');
        $expiresIn = max(60, (int) ($data['expires_in'] ?? 21600));

        if ($accessToken === '' || $refreshToken === '') {
            throw new RuntimeException('Respuesta OAuth de Mercado Libre incompleta (faltan access_token o refresh_token).');
        }

        $nickname = null;
        $siteId = (string) config('services.mercadolibre.site_id', 'MLA');

        try {
            $me = Http::baseUrl(self::API_BASE_URL)
                ->acceptJson()
                ->timeout(15)
                ->withToken($accessToken)
                ->get('/users/me');

            if ($me->successful()) {
                $meData = $me->json() ?? [];
                $nickname = $meData['nickname'] ?? null;
                $siteId = (string) ($meData['site_id'] ?? $siteId);
                if ($mlUserId === '' && !empty($meData['id'])) {
                    $mlUserId = (string) $meData['id'];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Mercado Libre: no se pudo consultar /users/me tras OAuth', [
                'ml_user_id' => $mlUserId,
                'error' => $e->getMessage(),
            ]);
        }

        if ($mlUserId === '') {
            throw new RuntimeException('No se pudo determinar el user_id de la cuenta de Mercado Libre.');
        }

        return MercadoLibreCuenta::updateOrCreate(
            ['ml_user_id' => $mlUserId],
            [
                'nickname' => $nickname,
                'site_id' => $siteId ?: 'MLA',
                'access_token' => $accessToken,
                'refresh_token' => $refreshToken,
                'expires_at' => now()->addSeconds($expiresIn),
                'scope' => isset($data['scope']) ? (string) $data['scope'] : null,
                'activo' => true,
                'ultimo_error' => null,
            ]
        );
    }

    public function obtenerTokenValido(MercadoLibreCuenta $cuenta, bool $forzarRefresh = false): string
    {
        if (!$forzarRefresh && !$this->necesitaRefresh($cuenta)) {
            return (string) $cuenta->access_token;
        }

        return Cache::lock("ml_token_refresh:{$cuenta->id}", 15)->block(10, function () use ($cuenta, $forzarRefresh): string {
            $cuenta->refresh();

            if (!$forzarRefresh && !$this->necesitaRefresh($cuenta)) {
                return (string) $cuenta->access_token;
            }

            $this->ejecutarRefresh($cuenta);

            return (string) $cuenta->access_token;
        });
    }

    public function renovarCuenta(MercadoLibreCuenta $cuenta): MercadoLibreCuenta
    {
        $this->obtenerTokenValido($cuenta, forzarRefresh: true);

        return $cuenta->fresh();
    }

    public function obtenerCuentaActiva(?string $mlUserId = null): ?MercadoLibreCuenta
    {
        $query = MercadoLibreCuenta::activas();

        if ($mlUserId !== null && trim($mlUserId) !== '') {
            return $query->where('ml_user_id', trim($mlUserId))->first();
        }

        return $query->orderByDesc('updated_at')->orderByDesc('id')->first();
    }

    private function necesitaRefresh(MercadoLibreCuenta $cuenta): bool
    {
        if ($cuenta->expires_at === null) {
            return true;
        }

        return now()->addMinutes(self::REFRESH_MARGIN_MINUTES)->gte($cuenta->expires_at);
    }

    private function ejecutarRefresh(MercadoLibreCuenta $cuenta): void
    {
        $appId = (string) config('services.mercadolibre.app_id');
        $clientSecret = (string) config('services.mercadolibre.client_secret');

        if ($appId === '' || $clientSecret === '') {
            throw new RuntimeException('Faltan MERCADOLIBRE_APP_ID y/o MERCADOLIBRE_CLIENT_SECRET en la configuración.');
        }

        try {
            $respuesta = Http::asForm()
                ->acceptJson()
                ->timeout(15)
                ->post(self::API_BASE_URL . '/oauth/token', [
                    'grant_type' => 'refresh_token',
                    'client_id' => $appId,
                    'client_secret' => $clientSecret,
                    'refresh_token' => (string) $cuenta->refresh_token,
                ]);
        } catch (\Throwable $e) {
            $mensaje = 'Error de red al renovar token de Mercado Libre: ' . $e->getMessage();
            $this->registrarErrorRefresh($cuenta, $mensaje);
            throw new RuntimeException($mensaje, 0, $e);
        }

        if ($respuesta->failed()) {
            $detalle = $this->extraerErrorRespuesta($respuesta->status(), $respuesta->json(), $respuesta->body());
            $mensaje = "Error al renovar token de Mercado Libre: {$detalle}";
            $this->registrarErrorRefresh($cuenta, $mensaje);
            throw new RuntimeException($mensaje);
        }

        $data = $respuesta->json() ?? [];
        $nuevoAccess = (string) ($data['access_token'] ?? '');
        $nuevoRefresh = (string) ($data['refresh_token'] ?? '');
        $expiresIn = max(60, (int) ($data['expires_in'] ?? 21600));

        if ($nuevoAccess === '' || $nuevoRefresh === '') {
            $mensaje = 'Respuesta de refresh de Mercado Libre sin access_token o refresh_token.';
            $this->registrarErrorRefresh($cuenta, $mensaje);
            throw new RuntimeException($mensaje);
        }

        DB::transaction(function () use ($cuenta, $nuevoAccess, $nuevoRefresh, $expiresIn, $data): void {
            $cuenta->forceFill([
                'access_token' => $nuevoAccess,
                'refresh_token' => $nuevoRefresh,
                'expires_at' => now()->addSeconds($expiresIn),
                'scope' => isset($data['scope']) ? (string) $data['scope'] : $cuenta->scope,
                'ultimo_error' => null,
            ])->save();
        });
    }

    private function registrarErrorRefresh(MercadoLibreCuenta $cuenta, string $mensaje): void
    {
        Log::critical('Mercado Libre: fallo al renovar token OAuth', [
            'cuenta_id' => $cuenta->id,
            'ml_user_id' => $cuenta->ml_user_id,
            'error' => $mensaje,
        ]);

        // No sobrescribir access_token ni refresh_token en caso de fallo
        $cuenta->ultimo_error = mb_substr($mensaje, 0, 2000);
        $cuenta->save();
    }

    /**
     * @param array<string, mixed>|null $json
     */
    private function extraerErrorRespuesta(int $status, ?array $json, string $body): string
    {
        $partes = ["HTTP {$status}"];
        if (!empty($json['error'])) {
            $partes[] = (string) $json['error'];
        }
        if (!empty($json['message'])) {
            $partes[] = (string) $json['message'];
        } elseif (!empty($json['error_description'])) {
            $partes[] = (string) $json['error_description'];
        } elseif (empty($json['error']) && trim($body) !== '') {
            $partes[] = mb_substr(trim($body), 0, 300);
        }

        return implode(' - ', $partes);
    }
}
