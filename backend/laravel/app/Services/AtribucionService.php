<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\Lead;
use App\Models\LeadAtribucion;
use App\Models\MetaAnuncio;
use App\Models\Pedido;

class AtribucionService
{
    /**
     * Calcula y guarda la atribución de marketing de un pedido.
     * Si el pedido tiene atribución manual, no se modifica.
     */
    public function atribuir(Pedido $pedido): void
    {
        if ($pedido->atribucion_tipo === 'manual') {
            return;
        }

        $cliente = $pedido->cliente_id
            ? Cliente::withTrashed()->find($pedido->cliente_id)
            : null;

        $telefonoE164 = $cliente?->telefono_e164
            ?: TelefonoNormalizer::normalizar($cliente?->telefono);

        $lead = $telefonoE164 !== null
            ? Lead::where('telefono_e164', $telefonoE164)->first()
            : null;

        $atribucion = null;

        if ($lead !== null) {
            $ventanaDias = (int) config('services.meta.ventana_atribucion_dias', 30);
            $hasta = $pedido->created_at ? $pedido->created_at->copy() : now();
            $desde = $hasta->copy()->subDays($ventanaDias);

            // Preferir último toque pagado (ctwa) dentro de la ventana; si no hay, último toque disponible (ej. organico)
            $atribucion = $lead->atribuciones()
                ->where('canal', LeadAtribucion::CANAL_CTWA)
                ->whereBetween('recibido_at', [$desde, $hasta])
                ->orderByDesc('recibido_at')
                ->orderByDesc('id')
                ->first();

            if ($atribucion === null) {
                $atribucion = $lead->atribuciones()
                    ->whereBetween('recibido_at', [$desde, $hasta])
                    ->orderByDesc('recibido_at')
                    ->orderByDesc('id')
                    ->first();
            }
        }

        if ($atribucion !== null) {
            $metaCampaniaId = $atribucion->meta_ad_id
                ? MetaAnuncio::where('id', $atribucion->meta_ad_id)->value('meta_campania_id')
                : null;

            $pedido->forceFill([
                'lead_atribucion_id' => $atribucion->id,
                'canal_marketing' => $atribucion->canal,
                'meta_campania_id' => $metaCampaniaId,
                'atribucion_tipo' => 'auto',
            ])->saveQuietly();

            $cambiosLead = [];
            if ($lead->cliente_id === null && $pedido->cliente_id !== null) {
                $cambiosLead['cliente_id'] = $pedido->cliente_id;
            }
            if ($lead->estado !== Lead::ESTADO_GANADO) {
                $cambiosLead['estado'] = Lead::ESTADO_GANADO;
            }
            if ($cambiosLead !== []) {
                $lead->update($cambiosLead);
            }

            return;
        }

        if ($pedido->origen === Pedido::ORIGEN_TIENDANUBE) {
            $pedido->forceFill([
                'canal_marketing' => 'tiendanube',
                'atribucion_tipo' => 'auto',
                'lead_atribucion_id' => null,
                'meta_campania_id' => null,
            ])->saveQuietly();

            return;
        }

        if ($pedido->origen === Pedido::ORIGEN_MERCADOLIBRE) {
            $pedido->forceFill([
                'canal_marketing' => 'mercadolibre',
                'atribucion_tipo' => 'auto',
                'lead_atribucion_id' => null,
                'meta_campania_id' => null,
            ])->saveQuietly();

            return;
        }

        $pedido->forceFill([
            'atribucion_tipo' => 'sin_dato',
            'lead_atribucion_id' => null,
            'canal_marketing' => null,
            'meta_campania_id' => null,
        ])->saveQuietly();
    }
}
