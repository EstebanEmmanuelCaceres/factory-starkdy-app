<?php

namespace App\Mcp\Tools;

use App\Services\Produccion\DiasHabiles;
use App\Services\Produccion\TableroProduccion;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('pedidos_atrasados')]
#[Title('Pedidos atrasados')]
#[Description(<<<'TXT'
    Pedidos atrasados, del más atrasado al menos. Hay dos criterios:
    - "produccion" (por defecto): los "Vencidos" del Tablero de Producción, todavía sin completar. Atraso en días hábiles.
    - "fecha_entrega": pasó la fecha de entrega del pedido y no fue enviado (incluye los completados sin enviar). Atraso en días corridos.
    Aclará siempre qué criterio usaste.
    TXT)]
class PedidosAtrasados extends HerramientaErp
{
    public function __construct(private TableroProduccion $tablero, private DiasHabiles $dias)
    {
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'criterio' => $schema->string()->enum(['produccion', 'fecha_entrega'])->default('produccion')
                ->description('Cómo se decide que un pedido está atrasado.'),
            'limite' => $this->parametroLimite($schema),
        ];
    }

    protected function consultar(Request $request): array
    {
        $datos = $this->validar($request, [
            'criterio' => ['nullable', 'in:produccion,fecha_entrega'],
            'limite' => $this->reglaLimite(),
        ]);
        $limite = (int) ($datos['limite'] ?? self::LIMITE_DEFECTO);

        return ($datos['criterio'] ?? 'produccion') === 'fecha_entrega'
            ? $this->porFechaEntrega($limite)
            : $this->porProduccion($limite);
    }

    /**
     * @return array<string, mixed>
     */
    private function porProduccion(int $limite): array
    {
        $activos = collect($this->tablero->pedidosActivos(false));
        // El tablero ya viene ordenado por urgencia
        $vencidos = $activos->filter(fn(array $fila) => $fila['plazo']['estado'] === 'vencido')->values();
        $pagina = $vencidos->take($limite);
        $pedidos = $this->pedidos()->whereIn('id', $pagina->pluck('id'))->get()->keyBy('id');

        return [
            'criterio' => 'produccion',
            'total' => $vencidos->count(),
            'hay_mas' => $vencidos->count() > $limite,
            'activos_por_plazo' => $activos->countBy(fn(array $fila) => $fila['plazo']['estado'])->all(),
            'pedidos' => $pagina->map(fn(array $fila) => [
                ...$this->resumir($pedidos[$fila['id']]),
                'dias_habiles_de_atraso' => abs($fila['plazo']['dias']),
                'etapa_actual' => $fila['etapas']['actual'],
                'etapas_completadas' => $fila['etapas']['completadas'] . '/' . $fila['etapas']['total'],
                'encargados' => array_column($fila['encargados'], 'nombre'),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function porFechaEntrega(int $limite): array
    {
        $hoy = $this->dias->hoy()->toDateString();
        $consulta = $this->pedidos()
            ->whereDate('fecha_entrega', '<', $hoy)
            ->whereHas('ultimoEstado', fn($q) => $q->whereNotIn('estado', ['enviado', 'enviado_faltante', 'cancelado']));
        $total = (clone $consulta)->count();

        return [
            'criterio' => 'fecha_entrega',
            'total' => $total,
            'hay_mas' => $total > $limite,
            'pedidos' => $consulta->orderBy('fecha_entrega')->orderBy('id')->limit($limite)->get()
                ->map(function ($pedido) use ($hoy) {
                    $resumen = $this->resumir($pedido);
                    $segundos = strtotime($hoy . ' UTC') - strtotime($resumen['fecha_entrega'] . ' UTC');

                    return [...$resumen, 'dias_corridos_de_atraso' => intdiv($segundos, 86400)];
                })->all(),
        ];
    }
}
