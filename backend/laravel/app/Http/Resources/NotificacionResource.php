<?php

namespace App\Http\Resources;

use App\Models\Notificacion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Formato de salida de una notificación entregada al usuario (`NotificacionUsuario` + `notificacion`).
 */
class NotificacionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $evento = $this->notificacion;
        $actor = $evento?->actor;
        $metadata = (array) ($evento?->metadata ?? []);

        $entidadTipo = $evento?->entidad_tipo ? (string) $evento->entidad_tipo : null;
        $entidadId = $evento?->entidad_id !== null ? (int) $evento->entidad_id : null;

        // Normalizar identificadores de referencia para compatibilidad con notificaciones históricas
        if ($entidadTipo === Notificacion::ENTIDAD_PAGO && $entidadId !== null) {
            $cobroId = isset($metadata['cobro_id'])
                ? (int) $metadata['cobro_id']
                : (isset($metadata['pago_id']) ? (int) $metadata['pago_id'] : $entidadId);
            $metadata['cobro_id'] = $cobroId;
            $metadata['pago_id'] = $cobroId;
        } elseif ($entidadTipo === Notificacion::ENTIDAD_PEDIDO && $entidadId !== null && !isset($metadata['pedido_id'])) {
            $metadata['pedido_id'] = $entidadId;
        }

        return [
            'id' => (int) $this->id,
            'notificacion_id' => (int) $this->notificacion_id,
            'tipo' => (string) ($evento?->tipo ?? ''),
            'titulo' => (string) ($evento?->titulo ?? ''),
            'mensaje' => (string) ($evento?->mensaje ?? ''),
            'entidad_tipo' => $entidadTipo,
            'entidad_id' => $entidadId,
            'actor' => $actor ? [
                'id' => (int) $actor->id,
                'name' => (string) $actor->name,
            ] : null,
            'metadata' => $metadata,
            'leida' => $this->leida_at !== null,
            'leida_at' => $this->leida_at?->toISOString(),
            'created_at' => ($evento?->created_at ?? $this->created_at)?->toISOString(),
        ];
    }
}
