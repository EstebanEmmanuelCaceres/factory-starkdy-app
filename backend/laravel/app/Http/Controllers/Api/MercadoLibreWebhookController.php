<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ImportarOrdenMercadoLibre;
use App\Services\MercadoLibreTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhooks de Mercado Libre (topic: orders_v2).
 * Payload: {"resource": "/orders/200000...", "user_id": 123456, "topic": "orders_v2", "application_id": 7890, ...}.
 * Responde HTTP 200 rápido y despacha la importación con dispatchAfterResponse().
 */
class MercadoLibreWebhookController extends Controller
{
    public function __invoke(Request $request, MercadoLibreTokenService $tokenService): JsonResponse
    {
        $webhookSecret = (string) config('services.mercadolibre.webhook_secret');
        if ($webhookSecret !== '') {
            $token = (string) $request->query('token', '');
            if ($token === '' || !hash_equals($webhookSecret, $token)) {
                Log::warning('MercadoLibre webhook: token inválido');

                return response()->json(['status' => 'error', 'message' => 'Token inválido'], 401);
            }
        }

        $appIdConfigurado = (string) config('services.mercadolibre.app_id');
        if ($appIdConfigurado !== '') {
            $applicationId = (string) $request->input('application_id', '');
            if ($applicationId === '' || !hash_equals($appIdConfigurado, $applicationId)) {
                Log::warning('MercadoLibre webhook: application_id no coincide', [
                    'application_id' => $applicationId,
                ]);

                return response()->json(['status' => 'error', 'message' => 'Application ID inválido'], 401);
            }
        }

        $topic = (string) $request->input('topic', '');
        if ($topic !== 'orders_v2') {
            return response()->json(['status' => 'ignored']);
        }

        $resource = (string) $request->input('resource', '');
        if (!preg_match('/^\/orders\/(\d+)$/', $resource, $matches)) {
            Log::warning('MercadoLibre webhook: resource inválido', ['resource' => $resource]);

            return response()->json(['status' => 'ignored']);
        }

        $orderId = $matches[1];
        $userId = (string) $request->input('user_id', '');
        if ($userId === '') {
            Log::warning('MercadoLibre webhook: user_id ausente', ['order_id' => $orderId]);

            return response()->json(['status' => 'ignored']);
        }

        $cuenta = $tokenService->obtenerCuentaActiva($userId);
        if (!$cuenta) {
            Log::warning('MercadoLibre webhook: cuenta activa no encontrada para user_id', [
                'ml_user_id' => $userId,
                'order_id' => $orderId,
            ]);

            return response()->json(['status' => 'ignored']);
        }

        ImportarOrdenMercadoLibre::dispatchAfterResponse($orderId, $userId);

        return response()->json(['status' => 'ok']);
    }
}
