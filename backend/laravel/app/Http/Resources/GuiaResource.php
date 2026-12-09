<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Guía cargada en un pedido (respuesta de POST /pedidos/{id}/guia). No incluye la ruta del archivo.
 *
 * @mixin \App\Models\Guia
 */
class GuiaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'pedido_id' => $this->pedido_id,
            'subido_por' => $this->whenLoaded('subidoPor', fn() => $this->subidoPor?->name),
            'subido_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
