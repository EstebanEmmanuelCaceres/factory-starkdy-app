<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Almacenamiento de las guías de envío
    |--------------------------------------------------------------------------
    |
    | Los PDF se guardan en el disco "local" (storage/app/private), que no se sirve por HTTP:
    | solo se pueden bajar con GET /api/pedidos/{id}/guia, que exige sesión y acceso al pedido.
    |
    */

    'disco' => 'local',
    'carpeta' => 'guias',

    // Tamaño máximo del PDF, en KB (10 MB)
    'max_kb' => 10240,
];
