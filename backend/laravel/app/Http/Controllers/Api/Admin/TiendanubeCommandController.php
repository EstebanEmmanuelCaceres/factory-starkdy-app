<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Permite a administradores consultar el estado de las integraciones y ejecutar
 * comandos Artisan de Tiendanube y Mercado Libre desde el panel web (lista blanca estricta).
 */
class TiendanubeCommandController extends Controller
{
    private const COMANDOS_PERMITIDOS = [
        'tiendanube:sincronizar-productos' => 'tiendanube',
        'tiendanube:sincronizar' => 'tiendanube',
        'tiendanube:importar' => 'tiendanube',
        'tiendanube:webhooks' => 'tiendanube',
        'tiendanube:importar-csv' => 'tiendanube',
        'mercadolibre:sincronizar' => 'mercadolibre',
        'mercadolibre:importar' => 'mercadolibre',
        'mercadolibre:renovar-token' => 'mercadolibre',
    ];

    public function index(): JsonResponse
    {
        $config = config('services.tiendanube', []);

        return response()->json([
            'estado' => [
                'api_configurada' => !empty($config['store_id']) && !empty($config['access_token']),
                'store_id' => !empty($config['store_id']) ? (string) $config['store_id'] : null,
                'webhook_url' => !empty($config['webhook_url']) ? (string) $config['webhook_url'] : null,
                'client_secret_configurado' => !empty($config['client_secret']),
            ],
            'scheduler' => [
                [
                    'comando' => 'tiendanube:sincronizar',
                    'plataforma' => 'tiendanube',
                    'frecuencia' => 'Cada 30 minutos',
                    'descripcion' => 'Importa ventas pagadas y cancelaciones de las últimas 24 h.',
                ],
                [
                    'comando' => 'tiendanube:sincronizar-productos',
                    'plataforma' => 'tiendanube',
                    'frecuencia' => 'Todos los días a las 12:00 (Argentina)',
                    'descripcion' => 'Sincroniza el catálogo visible de productos y variantes.',
                ],
            ],
            'scheduler_mercadolibre' => [
                [
                    'comando' => 'mercadolibre:sincronizar',
                    'plataforma' => 'mercadolibre',
                    'frecuencia' => 'Cada 30 minutos',
                    'descripcion' => 'Importa ventas pagadas y cancelaciones de Mercado Libre de las últimas 24 h.',
                ],
                [
                    'comando' => 'mercadolibre:renovar-token',
                    'plataforma' => 'mercadolibre',
                    'frecuencia' => 'Cada 4 horas',
                    'descripcion' => 'Renueva preventivamente el token OAuth de Mercado Libre.',
                ],
            ],
            'comandos' => collect(self::COMANDOS_PERMITIDOS)
                ->map(fn (string $plataforma, string $comando) => [
                    'comando' => $comando,
                    'plataforma' => $plataforma,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function ejecutar(Request $request): JsonResponse
    {
        $request->validate([
            'comando' => ['required', 'string', Rule::in(array_keys(self::COMANDOS_PERMITIDOS))],
        ]);

        $comando = (string) $request->input('comando');
        $plataforma = self::COMANDOS_PERMITIDOS[$comando];
        $argumentos = $this->validarYConstruirArgumentos($request, $comando);

        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $inicio = microtime(true);

        try {
            $exitCode = Artisan::call($comando, $argumentos);
            $output = trim((string) Artisan::output());
            $duracionMs = (int) round((microtime(true) - $inicio) * 1000);

            return response()->json([
                'ok' => $exitCode === 0,
                'comando' => $comando,
                'plataforma' => $plataforma,
                'exit_code' => $exitCode,
                'output' => $output !== '' ? $output : ($exitCode === 0 ? 'Comando ejecutado correctamente.' : 'El comando finalizó con errores.'),
                'duracion_ms' => $duracionMs,
            ]);
        } catch (Throwable $e) {
            $duracionMs = (int) round((microtime(true) - $inicio) * 1000);
            $outputPrevio = trim((string) Artisan::output());

            Log::error("Admin comando {$comando}: error de ejecución", [
                'user_id' => $request->user()?->id,
                'error' => $e->getMessage(),
            ]);

            $salida = $outputPrevio !== ''
                ? $outputPrevio . "\nError: " . $e->getMessage()
                : $e->getMessage();

            return response()->json([
                'ok' => false,
                'comando' => $comando,
                'plataforma' => $plataforma,
                'exit_code' => 1,
                'output' => $salida,
                'message' => $e->getMessage(),
                'duracion_ms' => $duracionMs,
            ]);
        }
    }

    /**
     * Valida parámetros específicos de cada comando y devuelve el array para Artisan::call().
     *
     * @return array<string, mixed>
     */
    private function validarYConstruirArgumentos(Request $request, string $comando): array
    {
        return match ($comando) {
            'tiendanube:sincronizar-productos' => $this->argsSincronizarProductos($request),
            'tiendanube:sincronizar' => $this->argsSincronizarVentas($request),
            'tiendanube:importar' => $this->argsImportarOrden($request),
            'tiendanube:webhooks' => $this->argsWebhooks($request),
            'tiendanube:importar-csv' => $this->argsImportarCsv($request),
            'mercadolibre:sincronizar' => $this->argsMercadoLibreSincronizar($request),
            'mercadolibre:importar' => $this->argsMercadoLibreImportar($request),
            'mercadolibre:renovar-token' => [],
        };
    }

    /** @return array<string, mixed> */
    private function argsSincronizarProductos(Request $request): array
    {
        $data = $request->validate([
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
            'incluir_ocultos' => ['nullable', 'boolean'],
            'reemplazar' => ['nullable', 'boolean'],
        ]);

        return [
            '--por-pagina' => $data['por_pagina'] ?? 100,
            '--incluir-ocultos' => $request->boolean('incluir_ocultos'),
            '--reemplazar' => $request->boolean('reemplazar'),
        ];
    }

    /** @return array<string, mixed> */
    private function argsSincronizarVentas(Request $request): array
    {
        $data = $request->validate([
            'horas' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return [
            '--horas' => $data['horas'] ?? 24,
            '--por-pagina' => $data['por_pagina'] ?? 100,
        ];
    }

    /** @return array<string, mixed> */
    private function argsImportarOrden(Request $request): array
    {
        $data = $request->validate([
            'orden' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [
            'orden.required' => 'Indicá el ID de la orden de Tiendanube.',
            'orden.regex' => 'El ID de orden solo puede contener letras, números, guiones y guiones bajos.',
        ]);

        return [
            'orden' => $data['orden'],
        ];
    }

    /** @return array<string, mixed> */
    private function argsWebhooks(Request $request): array
    {
        $data = $request->validate([
            'accion' => ['required', 'string', Rule::in(['listar', 'registrar', 'borrar'])],
            'id' => ['required_if:accion,borrar', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [
            'id.required_if' => 'Indicá el ID del webhook a borrar.',
        ]);

        $args = ['accion' => $data['accion']];
        if (!empty($data['id'])) {
            $args['id'] = $data['id'];
        }

        return $args;
    }

    /** @return array<string, mixed> */
    private function argsImportarCsv(Request $request): array
    {
        $request->validate([
            'archivo' => ['required', 'file', 'max:20480'],
            'incluir_ocultos' => ['nullable'],
            'reemplazar' => ['nullable'],
        ], [
            'archivo.required' => 'Seleccioná un archivo CSV exportado de Tiendanube.',
            'archivo.max' => 'El archivo CSV no puede superar los 20 MB.',
        ]);

        $archivo = $request->file('archivo');
        $extension = strtolower((string) $archivo->getClientOriginalExtension());
        if (!in_array($extension, ['csv', 'txt'], true)) {
            abort(422, 'El archivo debe tener extensión .csv o .txt.');
        }

        return [
            'archivo' => $archivo->getRealPath(),
            '--incluir-ocultos' => $request->boolean('incluir_ocultos'),
            '--reemplazar' => $request->boolean('reemplazar'),
        ];
    }

    /** @return array<string, mixed> */
    private function argsMercadoLibreSincronizar(Request $request): array
    {
        $data = $request->validate([
            'horas' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return [
            '--horas' => $data['horas'] ?? 24,
            '--por-pagina' => $data['por_pagina'] ?? 50,
        ];
    }

    /** @return array<string, mixed> */
    private function argsMercadoLibreImportar(Request $request): array
    {
        $data = $request->validate([
            'orden' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [
            'orden.required' => 'Indicá el ID de la orden de Mercado Libre.',
            'orden.regex' => 'El ID de orden solo puede contener letras, números, guiones y guiones bajos.',
        ]);

        return [
            'orden' => $data['orden'],
        ];
    }
}
