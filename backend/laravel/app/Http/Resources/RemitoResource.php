<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Remito generado de un pedido (respuesta de POST /pedidos/{id}/remito). No incluye la ruta del archivo.
 *
 * @mixin \App\Models\Remito
 */
class RemitoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'pedido_id' => $this->pedido_id,
            'generado_por' => $this->whenLoaded('generadoPor', fn() => $this->generadoPor?->name),
            'generado_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
