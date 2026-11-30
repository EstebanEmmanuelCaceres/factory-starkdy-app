<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Almacenamiento de los remitos
    |--------------------------------------------------------------------------
    |
    | Los PDF se guardan en el disco "local" (storage/app/private), que no se sirve por HTTP:
    | solo se pueden bajar con GET /api/pedidos/{id}/remito, que exige sesión y rol.
    |
    */

    'disco' => 'local',
    'carpeta' => 'remitos',

    /*
    |--------------------------------------------------------------------------
    | Datos del emisor (encabezado del remito)
    |--------------------------------------------------------------------------
    */

    'emisor' => [
        'razon_social' => 'Modena Software & Co SRL',
        'cuit' => '30-71700359-0',
        'lugar' => 'Buenos Aires, Argentina',
        'web' => 'WWW.STARKDY.COM.AR',
    ],

    // Logo (sobre blanco) y marca de agua ya aplanados: FPDF no soporta PNG con transparencia
    'logo' => resource_path('remito/logo.png'),
    'marca_agua' => resource_path('remito/marca-agua.png'),
];
