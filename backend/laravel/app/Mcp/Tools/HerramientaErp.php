<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\SoloLectura;
use App\Models\Pedido;
use App\Services\Produccion\DiasHabiles;
use App\Services\Produccion\RegistroProduccion;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Base de las herramientas del MCP: toda consulta pasa por SoloLectura y se anuncia como de solo lectura.
 * No expone los campos de contacto de los clientes (teléfono, email, DNI, dirección).
 */
abstract class HerramientaErp extends Tool
{
    protected const LIMITE_DEFECTO = 25;
    protected const LIMITE_MAXIMO = 100;

    protected const ESTADOS = [
        'pendiente', 'listo_para_produccion', 'en_progreso', 'completado', 'enviado', 'enviado_faltante', 'cancelado',
    ];

    /**
     * @return array<string, mixed>|Response
     */
    abstract protected function consultar(Request $request): array|Response;

    final public function handle(Request $request): Response|ResponseFactory
    {
        $resultado = SoloLectura::ejecutar(fn() => $this->consultar($request));

        return $resultado instanceof Response ? $resultado : Response::structured($resultado);
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];
    }

    protected function parametroLimite(JsonSchema $schema): mixed
    {
        return $schema->integer()->min(1)->max(self::LIMITE_MAXIMO)->default(self::LIMITE_DEFECTO)
            ->description('Cantidad máxima de resultados.');
    }

    /**
     * @return list<string>
     */
    protected function reglaLimite(): array
    {
        return ['nullable', 'integer', 'min:1', 'max:' . self::LIMITE_MAXIMO];
    }

    /**
     * Mensajes propios: el proyecto no tiene archivos de idioma y saldría "validation.max.numeric".
     *
     * @param array<string, mixed> $reglas
     * @return array<string, mixed>
     */
    protected function validar(Request $request, array $reglas): array
    {
        return $request->validate($reglas, [
            'required' => 'Falta el parámetro ":attribute".',
            'string' => '":attribute" tiene que ser texto.',
            'integer' => '":attribute" tiene que ser un número entero.',
            'min' => '":attribute" tiene que ser como mínimo :min.',
            'max' => '":attribute" supera el máximo permitido (:max).',
            'in' => '":attribute" tiene un valor que no existe. Valores posibles: :values.',
            'date_format' => '":attribute" tiene que ser una fecha AAAA-MM-DD.',
        ]);
    }

    protected function fecha(mixed $valor): ?string
    {
        return app(DiasHabiles::class)->local($valor)?->toDateString();
    }

    protected function fechaHora(mixed $valor): ?string
    {
        return app(DiasHabiles::class)->local($valor)?->format('Y-m-d H:i');
    }

    protected function pedidos(): Builder
    {
        return Pedido::query()->with(['cliente', 'user:id,name', 'productos', 'pagos']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function resumir(Pedido $pedido): array
    {
        return [
            'id' => $pedido->id,
            'codigo' => $pedido->codigo,
            'cliente' => RegistroProduccion::nombreCliente(
                $pedido->cliente?->nombre_empresa,
                $pedido->cliente?->nombre_cliente,
                $pedido->id
            ),
            'estado' => $pedido->estado,
            'prioridad' => $pedido->prioridad,
            'tipo' => $pedido->tipo,
            'vendedor' => $pedido->user?->name,
            'creado' => $this->fecha($pedido->created_at),
            // Columna date, sin hora: no se convierte de zona horaria
            'fecha_entrega' => $pedido->fecha_entrega ? substr((string) $pedido->fecha_entrega, 0, 10) : null,
            'productos' => $pedido->productos
                ->map(fn($p) => ['nombre' => $p->nombre, 'cantidad' => (int) $p->pivot->cantidad])
                ->values()->all(),
            'precio' => round((float) $pedido->precio, 2),
            'saldo' => round($pedido->saldo_pendiente, 2),
        ];
    }
}
