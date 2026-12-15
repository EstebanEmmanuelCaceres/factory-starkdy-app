<?php

namespace App\Mcp\Tools;

use App\Services\ClienteService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('saldos_pendientes')]
#[Title('Saldos pendientes de clientes')]
#[Description('Clientes que deben plata, de mayor a menor saldo, con los pedidos adeudados. Mismo cálculo que la pantalla de saldos: solo ventas no canceladas y pagos confirmados. "total_adeudado" suma a todos los clientes encontrados, no solo a los listados.')]
class SaldosPendientes extends HerramientaErp
{
    private const ESTADOS_FILTRO = [
        'activos', 'pendiente', 'listo_para_produccion', 'en_progreso', 'completado', 'enviado', 'enviado_faltante',
    ];

    public function __construct(private ClienteService $clientes)
    {
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cliente' => $schema->string()->description('Parte del nombre del cliente o de la empresa.'),
            'estado' => $schema->string()->enum(self::ESTADOS_FILTRO)
                ->description('Considerar solo pedidos en este estado. "enviado" = ya despachado y sin cobrar del todo.'),
            'limite' => $this->parametroLimite($schema),
        ];
    }

    protected function consultar(Request $request): array
    {
        $datos = $this->validar($request, [
            'cliente' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', 'in:' . implode(',', self::ESTADOS_FILTRO)],
            'limite' => $this->reglaLimite(),
        ]);
        $limite = (int) ($datos['limite'] ?? self::LIMITE_DEFECTO);

        $resultado = $this->clientes->obtenerSaldosPendientes([
            'search' => trim($datos['cliente'] ?? '') ?: null,
            'ordenar_por' => 'saldo_pendiente',
            'direccion' => 'desc',
            'estado' => $datos['estado'] ?? null,
        ]);
        $total = $resultado['resumen']['total_clientes'];

        return [
            'total' => $total,
            'hay_mas' => $total > $limite,
            'total_adeudado' => $resultado['resumen']['total_saldo_pendiente'],
            // Campo por campo: el servicio también trae email y teléfono
            'clientes' => array_map(fn(array $cliente) => [
                'cliente' => trim((string) ($cliente['nombre_empresa'] ?: $cliente['nombre_cliente'])),
                'saldo' => $cliente['saldo_pendiente'],
                'pagado' => $cliente['total_pagado'],
                'pedidos_con_saldo' => collect($cliente['pedidos'])
                    ->filter(fn($pedido) => (float) $pedido->saldo_pendiente > 0.009)
                    ->map(fn($pedido) => [
                        'codigo' => $pedido->codigo,
                        'estado' => $pedido->estado,
                        'saldo' => round((float) $pedido->saldo_pendiente, 2),
                        'creado' => $this->fecha($pedido->created_at),
                    ])->values()->all(),
            ], array_slice($resultado['clientes'], 0, $limite)),
        ];
    }
}
