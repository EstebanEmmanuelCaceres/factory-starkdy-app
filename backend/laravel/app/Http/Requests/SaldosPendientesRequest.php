<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Valida permisos y parámetros de consulta para el listado de saldos pendientes de clientes.
 */
class SaldosPendientesRequest extends FormRequest
{
    public const ROLES_PERMITIDOS = ['vendedor', 'admin', 'encargado', 'encargada', 'supervisor'];

    public const CAMPOS_ORDEN = [
        'saldo_pendiente',
        'total_pedidos',
        'total_pagado',
        'porcentaje_pagado',
        'nombre_cliente',
        'nombre_empresa',
        'ultimo_pedido',
        'ultima_finalizacion',
    ];

    public function authorize(): bool
    {
        $roleSlug = $this->user()?->role?->slug;

        return $roleSlug !== null && in_array($roleSlug, self::ROLES_PERMITIDOS, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => 'nullable|string|max:100',
            'ordenar_por' => 'nullable|string|in:' . implode(',', self::CAMPOS_ORDEN),
            'direccion' => 'nullable|string|in:asc,desc',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'search.max' => 'La búsqueda no puede superar los 100 caracteres.',
            'ordenar_por.in' => 'El criterio de ordenamiento seleccionado no es válido.',
            'direccion.in' => 'La dirección de ordenamiento debe ser asc o desc.',
        ];
    }

    /**
     * Filtros validados y normalizados para ClienteService.
     *
     * @return array{search: ?string, ordenar_por: string, direccion: 'asc'|'desc'}
     */
    public function filtros(): array
    {
        $validated = $this->validated();
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        return [
            'search' => $search !== '' ? $search : null,
            'ordenar_por' => $validated['ordenar_por'] ?? 'saldo_pendiente',
            'direccion' => ($validated['direccion'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
        ];
    }
}
