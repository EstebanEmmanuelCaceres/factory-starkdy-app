<?php

namespace App\Mcp\Tools;

use App\Models\Pedido;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('detalle_pedido')]
#[Title('Detalle de un pedido')]
#[Description('Detalle de un pedido por su código exacto: productos con atributos, etapas de producción con su operario, historial de estados y pagos. Si no sabés el código, usá antes buscar_pedidos.')]
class DetallePedido extends HerramientaErp
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'codigo' => $schema->string()->required()
                ->description('Código del pedido, tal como lo devuelven las otras herramientas.'),
        ];
    }

    protected function consultar(Request $request): array|Response
    {
        $datos = $this->validar($request, ['codigo' => ['required', 'string', 'max:100']]);

        // Consulta propia: GET /api/pedidos/{id} desbloquea tareas, o sea que escribe
        /** @var Pedido|null $pedido */
        $pedido = $this->pedidos()
            ->with([
                'historialEstados',
                'tareas.etapaProducto.etapa',
                'tareas.etapaProducto.producto',
                'tareas.user:id,name',
                'pedidoOrigen:id,codigo',
            ])
            ->whereRaw('LOWER(codigo) = ?', [mb_strtolower(trim($datos['codigo']))])
            ->first();

        if (! $pedido) {
            return Response::error('No hay ningún pedido con ese código.');
        }

        return [
            ...$this->resumir($pedido),
            'descripcion' => $pedido->descripcion,
            'origen' => $pedido->origen,
            'repone_al_pedido' => $pedido->pedidoOrigen?->codigo,
            'motivo_reposicion' => $pedido->etiquetaMotivoReposicion(),
            'estado_pago' => $pedido->estado_pago,
            'pagado' => round($pedido->monto_pagado, 2),
            'productos' => $pedido->productos->map(fn($producto) => [
                'nombre' => $producto->nombre,
                'cantidad' => (int) $producto->pivot->cantidad,
                'atributos' => array_map(
                    fn(array $atributo) => $atributo['etiqueta'] . ': ' . $atributo['valor'],
                    $producto->etiquetarAtributos((array) ($producto->pivot->atributos ?? []))
                ),
            ])->values()->all(),
            'etapas' => $pedido->tareas
                ->sortBy(fn($t) => [$t->etapaProducto?->producto_id, $t->etapaProducto?->orden])
                ->map(fn($tarea) => [
                    'producto' => $tarea->etapaProducto?->producto?->nombre,
                    'etapa' => $tarea->etapaProducto?->etapa?->nombre,
                    'estado' => $tarea->estado,
                    'operario' => $tarea->user?->name,
                    'inicio' => $this->fechaHora($tarea->fecha_inicio),
                    'fin' => $this->fechaHora($tarea->fecha_fin),
                ])->values()->all(),
            'historial' => $pedido->historialEstados
                ->sortBy(fn($h) => [(string) $h->created_at, $h->id])
                ->map(fn($h) => ['estado' => $h->estado, 'fecha' => $this->fechaHora($h->created_at)])
                ->values()->all(),
            'pagos' => $pedido->pagos->map(fn($pago) => [
                'monto' => round((float) $pago->monto, 2),
                'estado' => $pago->estado,
                'tipo' => $pago->tipo_cobro,
                'medio' => $pago->medio_pago ?: $pago->medio,
                'fecha' => $this->fecha($pago->fecha_pago ?? $pago->pagado_at ?? $pago->created_at),
            ])->values()->all(),
        ];
    }
}
