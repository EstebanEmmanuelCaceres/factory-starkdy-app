<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Lead;
use App\Models\LeadAtribucion;
use App\Models\WhatsappEvento;
use App\Models\WhatsappNumero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class WhatsappLeadService
{
    public function procesarPorId(int $eventoId): void
    {
        $evento = WhatsappEvento::find($eventoId);
        if (!$evento || $evento->procesado_at !== null) {
            return;
        }

        $this->procesar($evento);
    }

    public function procesar(WhatsappEvento $evento): void
    {
        if ($evento->procesado_at !== null) {
            return;
        }

        try {
            $payload = is_array($evento->payload) ? $evento->payload : [];
            $mensaje = $this->extraerMensaje($payload, $evento->wamid);

            if ($mensaje === null) {
                throw new RuntimeException('No se encontró el mensaje dentro del payload del evento.');
            }

            $whatsappNumero = $this->resolverNumero($evento, $payload);

            $waId = isset($mensaje['from']) ? (string) $mensaje['from'] : '';
            $telefonoE164 = TelefonoNormalizer::normalizar($waId);

            if ($telefonoE164 === null) {
                throw new RuntimeException("No se pudo normalizar el teléfono remitente: '{$waId}'.");
            }

            $recibidoAt = isset($mensaje['timestamp']) && is_numeric($mensaje['timestamp'])
                ? Carbon::createFromTimestamp((int) $mensaje['timestamp'])
                : now();

            $nombrePerfil = $this->extraerNombrePerfil($payload, $waId);

            $lead = Lead::where('telefono_e164', $telefonoE164)->first();
            $esPrimerContacto = $lead === null;

            if ($esPrimerContacto) {
                $lead = Lead::create([
                    'telefono_e164' => $telefonoE164,
                    'wa_id' => $waId !== '' ? $waId : null,
                    'nombre_perfil' => $nombrePerfil,
                    'whatsapp_numero_id' => $whatsappNumero?->id,
                    'estado' => Lead::ESTADO_NUEVO,
                    'primer_contacto_at' => $recibidoAt,
                    'ultimo_contacto_at' => $recibidoAt,
                ]);
            } else {
                $actualizaciones = [
                    'ultimo_contacto_at' => $recibidoAt,
                ];
                if ($waId !== '') {
                    $actualizaciones['wa_id'] = $waId;
                }
                if ($nombrePerfil !== null && $nombrePerfil !== '') {
                    $actualizaciones['nombre_perfil'] = $nombrePerfil;
                }
                if ($lead->whatsapp_numero_id === null && $whatsappNumero !== null) {
                    $actualizaciones['whatsapp_numero_id'] = $whatsappNumero->id;
                }
                $lead->update($actualizaciones);
            }

            // Vincular a cliente existente más reciente por teléfono normalizado si aún no está vinculado
            if ($lead->cliente_id === null) {
                $cliente = Cliente::where('telefono_e164', $telefonoE164)
                    ->orderByDesc('id')
                    ->first();

                if ($cliente !== null) {
                    $lead->update(['cliente_id' => $cliente->id]);
                }
            }

            // Registrar atribución
            $metaAdId = $this->registrarAtribucion(
                $lead,
                $whatsappNumero,
                $mensaje,
                $evento->wamid,
                $recibidoAt,
                $esPrimerContacto
            );

            // Asegurar catálogo de anuncio en Fase 2 (solo si está disponible y configurado)
            if ($metaAdId !== null) {
                $this->asegurarAnuncioMeta($metaAdId);
            }

            $evento->forceFill([
                'procesado_at' => now(),
                'error' => null,
            ])->save();
        } catch (Throwable $e) {
            $evento->increment('intentos');
            $evento->forceFill([
                'error' => $e->getMessage(),
            ])->save();

            Log::error('WhatsApp: error procesando evento #' . $evento->id, [
                'wamid' => $evento->wamid,
                'intentos' => $evento->intentos,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function extraerMensaje(array $payload, ?string $wamid): ?array
    {
        $mensajes = $payload['messages'] ?? null;
        if (!is_array($mensajes) || $mensajes === []) {
            return null;
        }

        if ($wamid !== null) {
            foreach ($mensajes as $mensaje) {
                if (is_array($mensaje) && ($mensaje['id'] ?? null) === $wamid) {
                    return $mensaje;
                }
            }
        }

        return is_array($mensajes[0] ?? null) ? $mensajes[0] : null;
    }

    private function resolverNumero(WhatsappEvento $evento, array $payload): ?WhatsappNumero
    {
        $phoneNumberId = $evento->phone_number_id
            ?? ($payload['metadata']['phone_number_id'] ?? null);

        if (!$phoneNumberId) {
            return null;
        }

        $displayPhone = isset($payload['metadata']['display_phone_number'])
            ? (string) $payload['metadata']['display_phone_number']
            : '';

        $numeroNormalizado = TelefonoNormalizer::normalizar($displayPhone)
            ?? ($displayPhone !== '' ? $displayPhone : (string) $phoneNumberId);

        return WhatsappNumero::firstOrCreate(
            ['phone_number_id' => (string) $phoneNumberId],
            [
                'numero' => $numeroNormalizado,
                'nombre' => null,
                'activo' => true,
            ]
        );
    }

    private function extraerNombrePerfil(array $payload, string $waId): ?string
    {
        $contacts = $payload['contacts'] ?? null;
        if (!is_array($contacts) || $contacts === []) {
            return null;
        }

        foreach ($contacts as $contact) {
            if (!is_array($contact)) {
                continue;
            }
            if ($waId !== '' && (string) ($contact['wa_id'] ?? '') === $waId) {
                return $contact['profile']['name'] ?? null;
            }
        }

        return $contacts[0]['profile']['name'] ?? null;
    }

    private function registrarAtribucion(
        Lead $lead,
        ?WhatsappNumero $whatsappNumero,
        array $mensaje,
        ?string $eventoWamid,
        Carbon $recibidoAt,
        bool $esPrimerContacto
    ): ?string {
        $referral = $mensaje['referral'] ?? null;
        $wamid = $mensaje['id'] ?? $eventoWamid;

        if (is_array($referral) && ($referral['source_type'] ?? null) === 'ad') {
            $metaAdId = isset($referral['source_id']) && $referral['source_id'] !== ''
                ? (string) $referral['source_id']
                : null;

            // Evitar duplicar si el mismo wamid ya creó atribución para este lead
            if ($wamid !== null && $lead->atribuciones()->where('wamid', $wamid)->exists()) {
                return $metaAdId;
            }

            LeadAtribucion::create([
                'lead_id' => $lead->id,
                'whatsapp_numero_id' => $whatsappNumero?->id,
                'canal' => LeadAtribucion::CANAL_CTWA,
                'meta_ad_id' => $metaAdId,
                'ctwa_clid' => $referral['ctwa_clid'] ?? null,
                'source_url' => $referral['source_url'] ?? null,
                'headline' => $referral['headline'] ?? null,
                'body' => $referral['body'] ?? null,
                'media_type' => $referral['media_type'] ?? null,
                'wamid' => $wamid,
                'recibido_at' => $recibidoAt,
            ]);

            return $metaAdId;
        }

        // Solo el primer mensaje del lead sin referral genera atribución orgánica
        if ($esPrimerContacto && !$lead->atribuciones()->exists()) {
            LeadAtribucion::create([
                'lead_id' => $lead->id,
                'whatsapp_numero_id' => $whatsappNumero?->id,
                'canal' => LeadAtribucion::CANAL_ORGANICO,
                'wamid' => $wamid,
                'recibido_at' => $recibidoAt,
            ]);
        }

        return null;
    }

    private function asegurarAnuncioMeta(string $metaAdId): void
    {
        if (
            empty(config('services.meta.system_user_token'))
            || empty(config('services.meta.ad_account_id'))
            || !class_exists(\App\Services\MetaAnuncioService::class)
        ) {
            return;
        }

        try {
            app(\App\Services\MetaAnuncioService::class)->asegurarAnuncio($metaAdId);
        } catch (Throwable $e) {
            Log::warning('WhatsApp: no se pudo asegurar anuncio Meta ' . $metaAdId, [
                'meta_ad_id' => $metaAdId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
