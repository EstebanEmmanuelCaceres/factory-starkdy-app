<?php

namespace App\Http\Resources;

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

        return [
            'id' => (int) $this->id,
            'notificacion_id' => (int) $this->notificacion_id,
            'tipo' => (string) ($evento?->tipo ?? ''),
            'titulo' => (string) ($evento?->titulo ?? ''),
            'mensaje' => (string) ($evento?->mensaje ?? ''),
            'entidad_tipo' => $evento?->entidad_tipo ? (string) $evento->entidad_tipo : null,
            'entidad_id' => $evento?->entidad_id !== null ? (int) $evento->entidad_id : null,
            'actor' => $actor ? [
                'id' => (int) $actor->id,
                'name' => (string) $actor->name,
            ] : null,
            'metadata' => (array) ($evento?->metadata ?? []),
            'leida' => $this->leida_at !== null,
            'leida_at' => $this->leida_at?->toISOString(),
            'created_at' => ($evento?->created_at ?? $this->created_at)?->toISOString(),
        ];
    }
}
