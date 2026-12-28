<?php

namespace App\Http\Requests;

use App\Models\Notificacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Valida la actualización de configuración de notificaciones de un usuario (solo admin).
 */
class ActualizarNotificacionConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'config' => 'required|array|min:1',
            'config.*' => 'nullable|boolean',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'config.required' => 'Indicá la configuración de notificaciones.',
            'config.array' => 'El formato de configuración no es válido.',
            'config.min' => 'Debés enviar al menos un tipo de notificación.',
            'config.*.boolean' => 'Cada tipo de notificación debe ser verdadero o falso.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $config = $this->input('config');
            if (!is_array($config)) {
                return;
            }

            $tiposValidos = Notificacion::tiposValidos();
            foreach (array_keys($config) as $tipo) {
                if (!in_array($tipo, $tiposValidos, true)) {
                    $validator->errors()->add(
                        "config.{$tipo}",
                        "El tipo de notificación '{$tipo}' no es válido."
                    );
                }
            }
        });
    }

    /**
     * @return array<string, bool|null>
     */
    public function configuracionNormalizada(): array
    {
        $config = $this->validated()['config'];
        $normalizada = [];

        foreach ($config as $tipo => $valor) {
            $normalizada[(string) $tipo] = $valor === null
                ? null
                : filter_var($valor, FILTER_VALIDATE_BOOLEAN);
        }

        return $normalizada;
    }
}
