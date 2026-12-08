<?php

namespace App\Http\Requests;

use App\Services\GuiaService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Contrato para cargar la guía de envío de un pedido (POST /api/pedidos/{id}/guia).
 *
 * Solo admin y encargado/a. El archivo debe ser un PDF de verdad (se mira el contenido, no la extensión)
 * y no superar el tamaño de config/guia.php.
 */
class SubirGuiaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return GuiaService::puedeGestionar($this->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'archivo' => ['required', 'file', 'mimes:pdf', 'max:' . config('guia.max_kb')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $mb = config('guia.max_kb') / 1024;

        return [
            'archivo.required' => 'Elegí el PDF de la guía.',
            'archivo.file' => 'El archivo de la guía no se pudo subir.',
            'archivo.mimes' => 'La guía tiene que ser un archivo PDF.',
            'archivo.max' => "La guía no puede pesar más de {$mb} MB.",
            'archivo.uploaded' => "No se pudo subir el archivo: revisá que no pese más de {$mb} MB.",
        ];
    }

    protected function failedAuthorization(): void
    {
        abort(403, 'Solo administración o encargados pueden cargar la guía del pedido.');
    }
}
