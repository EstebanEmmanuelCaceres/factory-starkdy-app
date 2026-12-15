<?php

namespace App\Mcp\Tools;

use App\Models\MateriaPrima;
use App\Models\ProductoVariante;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('stock_productos')]
#[Title('Stock de productos')]
#[Description(<<<'TXT'
    Stock de variantes de productos, importado de Tiendanube, y de materias primas si hay cargadas.
    "stock": null significa que el ERP no tiene el dato, NO que haya cero.
    Sin "texto" lista solo las variantes con dato; con "texto" lista todas las que coinciden.
    Mirá "cobertura" antes de sacar conclusiones generales sobre el stock.
    TXT)]
class StockProductos extends HerramientaErp
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'texto' => $schema->string()->description('Parte del nombre del producto o SKU.'),
            'stock_hasta' => $schema->integer()->min(0)
                ->description('Solo variantes con dato y stock menor o igual a este número (0 = sin stock).'),
            'limite' => $this->parametroLimite($schema),
        ];
    }

    protected function consultar(Request $request): array
    {
        $datos = $this->validar($request, [
            'texto' => ['nullable', 'string', 'max:100'],
            'stock_hasta' => ['nullable', 'integer', 'min:0'],
            'limite' => $this->reglaLimite(),
        ]);
        $limite = (int) ($datos['limite'] ?? self::LIMITE_DEFECTO);
        $texto = trim($datos['texto'] ?? '');
        $like = '%' . mb_strtolower($texto) . '%';

        // whereHas excluye los productos dados de baja
        $activas = ProductoVariante::query()->where('activo', true)->whereHas('producto');

        $consulta = (clone $activas)->with('producto:id,nombre');
        if ($texto !== '') {
            $consulta->where(fn($q) => $q
                ->whereRaw('LOWER(sku) LIKE ?', [$like])
                ->orWhereHas('producto', fn($p) => $p->whereRaw('LOWER(nombre) LIKE ?', [$like])));
        }
        if (isset($datos['stock_hasta'])) {
            $consulta->where('stock', '<=', (int) $datos['stock_hasta']);
        } elseif ($texto === '') {
            $consulta->whereNotNull('stock');
        }
        $total = (clone $consulta)->count();

        $materias = MateriaPrima::query()->when($texto !== '', fn($q) => $q->where(fn($w) => $w
            ->whereRaw('LOWER(nombre) LIKE ?', [$like])
            ->orWhereRaw('LOWER(sku) LIKE ?', [$like])));

        return [
            'cobertura' => [
                'variantes_activas' => (clone $activas)->count(),
                'variantes_con_dato_de_stock' => (clone $activas)->whereNotNull('stock')->count(),
                'ultima_actualizacion' => $this->fechaHora((clone $activas)->max('updated_at')),
                'materias_primas_cargadas' => MateriaPrima::query()->count(),
            ],
            'total' => $total,
            'hay_mas' => $total > $limite,
            'variantes' => $consulta
                ->orderByRaw('CASE WHEN stock IS NULL THEN 1 ELSE 0 END')
                ->orderBy('stock')->orderBy('id')->limit($limite)->get()
                ->map(fn(ProductoVariante $variante) => [
                    'producto' => $variante->producto->nombre,
                    'variante' => implode(' / ', array_map('strval', array_values((array) $variante->valores))),
                    'sku' => $variante->sku,
                    'stock' => $variante->stock,
                ])->all(),
            'materias_primas' => $materias->orderBy('nombre')->limit($limite)->get()
                ->map(fn(MateriaPrima $materia) => [
                    'nombre' => $materia->nombre,
                    'stock' => (float) $materia->stock_actual,
                    'minimo' => (float) $materia->stock_minimo,
                    'unidad' => $materia->unidad_medida,
                    'bajo_minimo' => (float) $materia->stock_actual < (float) $materia->stock_minimo,
                ])->all(),
        ];
    }
}
