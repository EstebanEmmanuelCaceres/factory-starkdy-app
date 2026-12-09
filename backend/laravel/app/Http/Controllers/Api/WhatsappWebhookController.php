<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcesarEventoWhatsapp;
use App\Models\WhatsappEvento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsappWebhookController extends Controller
{
    /**
     * Verificación inicial del webhook por Meta (GET /api/webhooks/whatsapp).
     */
    public function verify(Request $request): Response
    {
        $mode = (string) $request->query('hub_mode', '');
        $token = (string) $request->query('hub_verify_token', '');
        $challenge = (string) $request->query('hub_challenge', '');
        $esperado = (string) config('services.meta.verify_token', '');

        if ($mode === 'subscribe' && $esperado !== '' && hash_equals($esperado, $token)) {
            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403, ['Content-Type' => 'text/plain']);
    }

    /**
     * Recepción de eventos de WhatsApp Cloud API (POST /api/webhooks/whatsapp).
     */
    public function handle(Request $request): JsonResponse
    {
        if (!$this->firmaValida($request)) {
            Log::warning('WhatsApp webhook: firma X-Hub-Signature-256 inválida o app_secret ausente');

            return response()->json(['status' => 'error', 'message' => 'Firma inválida'], 401);
        }

        $entries = $request->input('entry', []);
        if (!is_array($entries)) {
            return response()->json(['status' => 'ok']);
        }

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $changes = $entry['changes'] ?? [];
            if (!is_array($changes)) {
                continue;
            }

            foreach ($changes as $change) {
                if (!is_array($change) || ($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? null;
                if (!is_array($value)) {
                    continue;
                }

                // Ignorar statuses (no guardar)
                $messages = $value['messages'] ?? null;
                if (!is_array($messages) || $messages === []) {
                    continue;
                }

                $phoneNumberId = isset($value['metadata']['phone_number_id'])
                    ? (string) $value['metadata']['phone_number_id']
                    : null;

                foreach ($messages as $message) {
                    if (!is_array($message)) {
                        continue;
                    }

                    $wamid = isset($message['id']) && $message['id'] !== ''
                        ? (string) $message['id']
                        : null;

                    try {
                        if ($wamid !== null && WhatsappEvento::where('wamid', $wamid)->exists()) {
                            continue;
                        }

                        $evento = WhatsappEvento::create([
                            'wamid' => $wamid,
                            'phone_number_id' => $phoneNumberId,
                            'tipo' => 'message',
                            'payload' => $value,
                        ]);

                        ProcesarEventoWhatsapp::dispatchAfterResponse($evento->id);
                    } catch (Throwable $e) {
                        Log::error('WhatsApp webhook: error guardando evento', [
                            'wamid' => $wamid,
                            'phone_number_id' => $phoneNumberId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        return response()->json(['status' => 'ok']);
    }

    private function firmaValida(Request $request): bool
    {
        $secret = (string) config('services.meta.app_secret', '');
        $firma = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret === '' || $firma === '') {
            return false;
        }

        $esperada = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($esperada, $firma);
    }
}
