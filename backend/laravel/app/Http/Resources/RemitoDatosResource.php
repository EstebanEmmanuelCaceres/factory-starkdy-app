<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Datos de un pedido para armar su remito en PDF: código, cliente y los productos con su cantidad.
 * No lleva precios, pagos ni nada más del pedido.
 *
 * @mixin \App\Models\Pedido
 */
class RemitoDatosResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'codigo' => $this->codigo,
            'cliente' => [
                'empresa' => self::texto($this->cliente?->nombre_empresa),
                'contacto' => self::texto($this->cliente?->nombre_cliente),
            ],
            'lineas' => $this->lineas->map(fn($linea) => [
                'cantidad' => (int) $linea->cantidad,
                'producto' => $linea->producto?->nombre ?? 'Producto eliminado',
                'atributos' => $linea->producto?->etiquetarAtributos((array) $linea->atributos) ?? [],
            ])->all(),
        ];
    }

    // En la base hay clientes con "-" o "." como relleno cuando no se cargó el dato
    private static function texto(?string $valor): ?string
    {
        $valor = trim((string) $valor);

        return in_array($valor, ['', '-', '.'], true) ? null : $valor;
    }
}
