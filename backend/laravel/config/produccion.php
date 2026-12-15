<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Días hábiles para considerar vencido un pedido en Producción
    |--------------------------------------------------------------------------
    |
    | Valor por defecto si no existe en la tabla `configuraciones`.
    | Un pedido con más de N días hábiles transcurridos se considera vencido.
    |
    */
    'dias_vencimiento' => (int) env('PRODUCCION_DIAS_VENCIMIENTO', 13),
];
