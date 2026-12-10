<?php

namespace App\Http\Requests;

use Carbon\Carbon;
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

    public const CAMPOS_FECHA = [
        'creacion',
        'finalizacion',
    ];

    public const ESTADOS_VALIDOS = [
        'activos',
        'pendiente',
        'listo_para_produccion',
        'en_progreso',
        'completado',
        'enviado',
        'enviado_faltante',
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
            'vendedor_id' => 'nullable|integer|exists:users,id',
            'ordenar_por' => 'nullable|string|in:' . implode(',', self::CAMPOS_ORDEN),
            'direccion' => 'nullable|string|in:asc,desc',
            'fecha_desde' => 'nullable|date',
            'fecha_hasta' => $this->filled('fecha_desde')
                ? 'nullable|date|after_or_equal:fecha_desde'
                : 'nullable|date',
            'campo_fecha' => 'nullable|string|in:' . implode(',', self::CAMPOS_FECHA),
            'estado' => 'nullable|string|in:' . implode(',', self::ESTADOS_VALIDOS),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'search.max' => 'La búsqueda no puede superar los 100 caracteres.',
            'vendedor_id.integer' => 'El vendedor seleccionado no es válido.',
            'vendedor_id.exists' => 'El vendedor seleccionado no existe.',
            'ordenar_por.in' => 'El criterio de ordenamiento seleccionado no es válido.',
            'direccion.in' => 'La dirección de ordenamiento debe ser asc o desc.',
            'fecha_desde.date' => 'La fecha desde no tiene un formato válido.',
            'fecha_hasta.date' => 'La fecha hasta no tiene un formato válido.',
            'fecha_hasta.after_or_equal' => 'La fecha hasta debe ser igual o posterior a la fecha desde.',
            'campo_fecha.in' => 'El tipo de fecha seleccionado no es válido.',
            'estado.in' => 'El estado seleccionado no es válido.',
        ];
    }

    /**
     * Filtros validados y normalizados para ClienteService.
     *
     * @return array{
     *     search: ?string,
     *     vendedor_id: ?int,
     *     ordenar_por: string,
     *     direccion: 'asc'|'desc',
     *     fecha_desde: ?string,
     *     fecha_hasta: ?string,
     *     campo_fecha: 'creacion'|'finalizacion',
     *     estado: ?string
     * }
     */
    public function filtros(): array
    {
        $validated = $this->validated();
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $fechaDesde = !empty($validated['fecha_desde'])
            ? Carbon::parse((string) $validated['fecha_desde'])->toDateString()
            : null;
        $fechaHasta = !empty($validated['fecha_hasta'])
            ? Carbon::parse((string) $validated['fecha_hasta'])->toDateString()
            : null;

        return [
            'search' => $search !== '' ? $search : null,
            'vendedor_id' => isset($validated['vendedor_id']) ? (int) $validated['vendedor_id'] : null,
            'ordenar_por' => $validated['ordenar_por'] ?? 'saldo_pendiente',
            'direccion' => ($validated['direccion'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
            'fecha_desde' => $fechaDesde,
            'fecha_hasta' => $fechaHasta,
            'campo_fecha' => ($validated['campo_fecha'] ?? 'creacion') === 'finalizacion' ? 'finalizacion' : 'creacion',
            'estado' => !empty($validated['estado']) ? (string) $validated['estado'] : null,
        ];
    }
}
