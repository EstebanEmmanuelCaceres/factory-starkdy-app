<?php

namespace App\Mcp\Tools;

use App\Services\Produccion\DiasHabiles;
use App\Services\Produccion\TableroProduccion;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('buscar_pedidos')]
#[Title('Buscar pedidos')]
#[Description('Busca pedidos por texto (código, cliente, empresa o producto), estado, prioridad y fecha de creación. Devuelve los más nuevos primero y el total encontrado. Sin filtros, incluye pedidos de todos los estados.')]
class BuscarPedidos extends HerramientaErp
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'texto' => $schema->string()->description('Parte del código, cliente, empresa o producto.'),
            'estado' => $schema->string()->enum(['activos', ...self::ESTADOS])
                ->description('"activos" = pendiente, listo para producción y en progreso. "completado" = terminado sin enviar.'),
            'prioridad' => $schema->string()->enum(['normal', 'alta']),
            'desde' => $schema->string()->description('Creados desde esta fecha, AAAA-MM-DD.'),
            'hasta' => $schema->string()->description('Creados hasta esta fecha inclusive, AAAA-MM-DD.'),
            'limite' => $this->parametroLimite($schema),
        ];
    }

    protected function consultar(Request $request): array
    {
        $datos = $this->validar($request, [
            'texto' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', 'in:activos,' . implode(',', self::ESTADOS)],
            'prioridad' => ['nullable', 'in:normal,alta'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'limite' => $this->reglaLimite(),
        ]);
        $limite = (int) ($datos['limite'] ?? self::LIMITE_DEFECTO);
        $consulta = $this->pedidos();

        $texto = trim($datos['texto'] ?? '');
        if ($texto !== '') {
            $like = '%' . mb_strtolower($texto) . '%';
            $consulta->where(fn($q) => $q
                ->whereRaw('LOWER(codigo) LIKE ?', [$like])
                ->orWhereHas('cliente', fn($c) => $c->where(fn($n) => $n
                    ->whereRaw('LOWER(nombre_empresa) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(nombre_cliente) LIKE ?', [$like])))
                ->orWhereHas('productos', fn($p) => $p->whereRaw('LOWER(productos.nombre) LIKE ?', [$like])));
        }
        if ($estado = $datos['estado'] ?? null) {
            $estados = $estado === 'activos' ? TableroProduccion::ESTADOS_ACTIVOS : [$estado];
            $consulta->whereHas('ultimoEstado', fn($q) => $q->whereIn('estado', $estados));
        }
        if ($prioridad = $datos['prioridad'] ?? null) {
            $consulta->where('prioridad', $prioridad);
        }
        // created_at se guarda en UTC; los días se piden en hora de Argentina
        if ($desde = $datos['desde'] ?? null) {
            $consulta->where('created_at', '>=', CarbonImmutable::parse($desde, DiasHabiles::TZ)->utc());
        }
        if ($hasta = $datos['hasta'] ?? null) {
            $consulta->where('created_at', '<', CarbonImmutable::parse($hasta, DiasHabiles::TZ)->addDay()->utc());
        }

        $total = (clone $consulta)->count();

        return [
            'total' => $total,
            'hay_mas' => $total > $limite,
            'pedidos' => $consulta->latest()->orderByDesc('id')->limit($limite)->get()
                ->map(fn($pedido) => $this->resumir($pedido))->all(),
        ];
    }
}
