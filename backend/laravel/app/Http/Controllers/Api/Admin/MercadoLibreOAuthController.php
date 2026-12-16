<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\MercadoLibreTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gestión OAuth 2.0 de Mercado Libre desde el panel de administración y callback público.
 */
class MercadoLibreOAuthController extends Controller
{
    public function estado(MercadoLibreTokenService $tokenService): JsonResponse
    {
        $configurado = $tokenService->estaConfigurado();
        $cuenta = $tokenService->obtenerCuentaActiva();

        return response()->json([
            'configurado' => $configurado,
            'conectado' => $cuenta !== null,
            'cuenta' => $cuenta ? [
                'ml_user_id' => (string) $cuenta->ml_user_id,
                'nickname' => $cuenta->nickname,
                'site_id' => (string) ($cuenta->site_id ?? 'MLA'),
                'expires_at' => $cuenta->expires_at?->toIso8601String(),
                'ultimo_error' => $cuenta->ultimo_error,
            ] : null,
        ]);
    }

    public function authUrl(Request $request, MercadoLibreTokenService $tokenService): JsonResponse
    {
        if (!$tokenService->estaConfigurado()) {
            return response()->json([
                'message' => 'Mercado Libre no está configurado. Verificá MERCADOLIBRE_APP_ID, MERCADOLIBRE_CLIENT_SECRET y MERCADOLIBRE_REDIRECT_URI.',
            ], 422);
        }

        $url = $tokenService->generarUrlAutorizacion((int) $request->user()->id);

        return response()->json([
            'url' => $url,
        ]);
    }

    public function callback(Request $request, MercadoLibreTokenService $tokenService): RedirectResponse
    {
        $frontendUrl = rtrim(
            (string) (config('services.mercadolibre.frontend_url') ?: config('app.url', 'http://localhost:3000')),
            '/'
        );
        $destino = $frontendUrl . '/dashboard/comandos';

        if ($request->filled('error')) {
            $reason = (string) ($request->query('error_description') ?: $request->query('error'));

            return redirect()->away($destino . '?ml=error&reason=' . urlencode($reason));
        }

        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        if ($code === '' || $state === '') {
            return redirect()->away($destino . '?ml=error&reason=' . urlencode('Faltan parámetros de autorización (code o state).'));
        }

        try {
            $tokenService->intercambiarCodigo($code, $state, true);

            return redirect()->away($destino . '?ml=connected');
        } catch (Throwable $e) {
            Log::error('MercadoLibre OAuth callback: error al intercambiar código', [
                'error' => $e->getMessage(),
            ]);

            return redirect()->away($destino . '?ml=error&reason=' . urlencode($e->getMessage()));
        }
    }

    public function desconectar(MercadoLibreTokenService $tokenService): JsonResponse
    {
        $cuenta = $tokenService->obtenerCuentaActiva();

        if ($cuenta) {
            $cuenta->activo = false;
            $cuenta->save();
        }

        return response()->json([
            'message' => $cuenta
                ? 'Cuenta de Mercado Libre desconectada correctamente.'
                : 'No había una cuenta de Mercado Libre conectada.',
        ]);
    }
}
