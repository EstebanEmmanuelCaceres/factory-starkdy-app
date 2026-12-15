<?php

namespace App\Services\Produccion;

use App\Models\Configuracion;

/**
 * Parámetros configurables del módulo de Producción (persistidos en BD con fallback a config/.env).
 */
class ConfiguracionProduccion
{
    public const CLAVE_DIAS_VENCIMIENTO = 'produccion_dias_vencimiento';
    public const DEFAULT_DIAS_VENCIMIENTO = 13;
    public const MIN_DIAS_VENCIMIENTO = 1;
    public const MAX_DIAS_VENCIMIENTO = 365;

    /**
     * Cantidad de días hábiles transcurridos a partir de los cuales un pedido en producción
     * se considera vencido (estrictamente mayor: > N).
     */
    public function diasVencimiento(): int
    {
        $valor = Configuracion::query()
            ->where('clave', self::CLAVE_DIAS_VENCIMIENTO)
            ->value('valor');

        if ($valor !== null && is_numeric($valor)) {
            $dias = (int) $valor;
            if ($dias >= self::MIN_DIAS_VENCIMIENTO && $dias <= self::MAX_DIAS_VENCIMIENTO) {
                return $dias;
            }
        }

        $fallback = (int) config('produccion.dias_vencimiento', self::DEFAULT_DIAS_VENCIMIENTO);

        return max(self::MIN_DIAS_VENCIMIENTO, min(self::MAX_DIAS_VENCIMIENTO, $fallback));
    }

    public function actualizarDiasVencimiento(int $dias): int
    {
        $dias = max(self::MIN_DIAS_VENCIMIENTO, min(self::MAX_DIAS_VENCIMIENTO, $dias));

        Configuracion::query()->updateOrCreate(
            ['clave' => self::CLAVE_DIAS_VENCIMIENTO],
            ['valor' => (string) $dias]
        );

        return $dias;
    }
}
