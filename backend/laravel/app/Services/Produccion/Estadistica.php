<?php

namespace App\Services\Produccion;

/**
 * Resumen estadístico de una lista de duraciones.
 */
class Estadistica
{
    /** Pedidos mínimos para usar el tiempo propio de un producto en vez del de su familia */
    public const MINIMO_PRODUCTO = 4;

    /**
     * Confianza del P75 según cuántos pedidos lo respaldan.
     */
    public static function confianza(int $n): string
    {
        return match (true) {
            $n >= 10 => 'alta',
            $n >= 4 => 'media',
            default => 'baja',
        };
    }

    /**
     * Percentil con interpolación lineal (mismo método que la planilla y que numpy por defecto).
     *
     * @param list<float|int> $ordenados valores ordenados de menor a mayor
     */
    public static function percentil(array $ordenados, float $q): float
    {
        $n = count($ordenados);
        if ($n === 0) {
            return 0.0;
        }
        $k = ($n - 1) * $q;
        $f = (int) floor($k);
        $c = min($f + 1, $n - 1);

        return $ordenados[$f] + ($ordenados[$c] - $ordenados[$f]) * ($k - $f);
    }

    /**
     * Resumen de días hábiles enteros por pedido: el P75 se redondea para arriba porque es el plazo
     * que se promete. El rango sugerido va de la mediana (redondeada) al P75.
     *
     * @param list<int> $valores
     * @return array{n:int,min:int,promedio:float,mediana:float,p75:int,max:int,rango:array{0:int,1:int},confianza:string}|null
     */
    public static function resumenDias(array $valores): ?array
    {
        if (empty($valores)) {
            return null;
        }
        sort($valores);
        $n = count($valores);
        $mediana = self::percentil($valores, 0.5);
        $p75 = (int) ceil(round(self::percentil($valores, 0.75), 6));
        $desde = min((int) round($mediana, 0, PHP_ROUND_HALF_UP), $p75);

        return [
            'n' => $n,
            'min' => $valores[0],
            'promedio' => round(array_sum($valores) / $n, 1),
            'mediana' => round($mediana, 1),
            'p75' => $p75,
            'max' => $valores[$n - 1],
            'rango' => [$desde, $p75],
            'confianza' => self::confianza($n),
        ];
    }

    /**
     * Resumen de duraciones con decimales (días hábiles por etapa).
     *
     * @param list<float> $valores
     * @return array{n:int,promedio:float,mediana:float,p75:float,max:float}|null
     */
    public static function resumenDecimal(array $valores): ?array
    {
        if (empty($valores)) {
            return null;
        }
        sort($valores);
        $n = count($valores);

        return [
            'n' => $n,
            'promedio' => round(array_sum($valores) / $n, 1),
            'mediana' => round(self::percentil($valores, 0.5), 1),
            'p75' => round(self::percentil($valores, 0.75), 1),
            'max' => round($valores[$n - 1], 1),
        ];
    }
}
