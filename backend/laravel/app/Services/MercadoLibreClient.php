<?php

namespace App\Services;

use App\Models\MercadoLibreCuenta;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente HTTP de la API de Mercado Libre (https://api.mercadolibre.com).
 * Gestiona Bearer token vía MercadoLibreTokenService y reintenta 1 vez con refresh forzado ante HTTP 401.
 */
class MercadoLibreClient
{
    private const BASE_URL = 'https://api.mercadolibre.com';

    public function __construct(private readonly MercadoLibreTokenService $tokenService)
    {
    }

    public function estaConfigurado(): bool
    {
        return $this->tokenService->estaConfigurado()
            && $this->tokenService->obtenerCuentaActiva() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function obtenerOrden(string|int $orderId, ?MercadoLibreCuenta $cuenta = null): array
    {
        return $this->get("/orders/{$orderId}", [], [], $cuenta);
    }

    /**
     * @return array<string, mixed>
     */
    public function obtenerPack(string|int $packId, ?MercadoLibreCuenta $cuenta = null): array
    {
        return $this->get("/packs/{$packId}", [], [], $cuenta);
    }

    /**
     * @return array<string, mixed>
     */
    public function obtenerEnvio(string|int $shippingId, ?MercadoLibreCuenta $cuenta = null): array
    {
        return $this->get("/shipments/{$shippingId}", [], [], $cuenta);
    }

    /**
     * @return array<string, mixed>
     */
    public function obtenerDatosFacturacion(string|int $orderId, ?MercadoLibreCuenta $cuenta = null): array
    {
        return $this->get("/orders/{$orderId}/billing_info", [], ['x-version' => '2'], $cuenta);
    }

    /**
     * @return array<string, mixed>
     */
    public function listarOrdenesRecientes(
        string|int $sellerId,
        CarbonInterface $desde,
        int $offset = 0,
        int $limit = 50,
        ?MercadoLibreCuenta $cuenta = null
    ): array {
        return $this->get('/orders/search', [
            'seller' => (string) $sellerId,
            'order.date_last_updated.from' => $desde->toIso8601String(),
            'sort' => 'date_desc',
            'offset' => $offset,
            'limit' => $limit,
        ], [], $cuenta);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = [], array $headers = [], ?MercadoLibreCuenta $cuenta = null): array
    {
        $cuenta = $cuenta ?? $this->tokenService->obtenerCuentaActiva();
        if (!$cuenta) {
            throw new RuntimeException('No hay ninguna cuenta activa de Mercado Libre conectada.');
        }

        $token = $this->tokenService->obtenerTokenValido($cuenta);
        $respuesta = $this->http($token, $headers)->get($path, $query);

        if ($respuesta->status() === 401) {
            $token = $this->tokenService->obtenerTokenValido($cuenta, forzarRefresh: true);
            $respuesta = $this->http($token, $headers)->get($path, $query);
        }

        return $respuesta->throw()->json() ?? [];
    }

    /**
     * @param array<string, string> $headers
     */
    private function http(string $token, array $headers = []): PendingRequest
    {
        $request = Http::baseUrl(self::BASE_URL)
            ->acceptJson()
            ->timeout(15)
            ->withToken($token)
            ->retry(
                2,
                500,
                fn ($e) => !($e instanceof RequestException) || $e->response->serverError(),
                throw: false
            );

        if (!empty($headers)) {
            $request = $request->withHeaders($headers);
        }

        return $request;
    }
}
