<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Valida parámetros de consulta del buzón de notificaciones del usuario autenticado.
 */
class ListarNotificacionesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'limit' => 'nullable|integer|between:1,100',
            'solo_no_leidas' => 'nullable|boolean',
        ];
    }

    /**
     * @return array{limit: int, solo_no_leidas: bool}
     */
    public function filtros(): array
    {
        $validated = $this->validated();

        return [
            'limit' => isset($validated['limit']) ? (int) $validated['limit'] : 20,
            'solo_no_leidas' => filter_var($validated['solo_no_leidas'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
