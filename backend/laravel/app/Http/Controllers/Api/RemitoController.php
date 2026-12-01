<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RemitoResource;
use App\Services\RemitoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Remito en PDF de un pedido completado. Solo admin y encargado/a.
 */
class RemitoController extends Controller
{
    private const ROLES_PERMITIDOS = ['admin', 'encargado'];

    public function __construct(private readonly RemitoService $remitos)
    {
    }

    /**
     * Genera el remito si todavía no existe (201); si ya existe devuelve el guardado sin regenerarlo (200).
     */
    public function store(Request $request, int $id): JsonResponse
    {
        $this->autorizar($request);

        $remito = $this->remitos->generar($id, $request->user());

        return response()->json([
            'status' => 'success',
            'data' => (new RemitoResource($remito))->resolve($request),
        ], $remito->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Descarga el PDF guardado. Si el pedido no tiene remito todavía, hay que generarlo antes (404).
     */
    public function show(Request $request, int $id): Response
    {
        $this->autorizar($request);

        $remito = $this->remitos->descargar($id);
        abort_if($remito === null, 404, 'Este pedido todavía no tiene remito generado.');

        return response($remito['contenido'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $remito['nombre'] . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Genera los remitos faltantes para los pedidos indicados y descarga un único PDF combinado.
     */
    public function lote(Request $request): Response
    {
        $this->autorizar($request);

        $validated = $request->validate([
            'pedido_ids' => ['required', 'array', 'min:1'],
            'pedido_ids.*' => ['integer', 'distinct', 'exists:pedidos,id'],
        ], [
            'pedido_ids.required' => 'Seleccioná al menos un pedido para descargar remitos.',
            'pedido_ids.min' => 'Seleccioná al menos un pedido para descargar remitos.',
        ]);

        $remito = $this->remitos->generarYDescargarLote($validated['pedido_ids'], $request->user());

        return response($remito['contenido'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $remito['nombre'] . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function autorizar(Request $request): void
    {
        abort_unless(
            in_array($request->user()?->role?->slug, self::ROLES_PERMITIDOS, true),
            403,
            'No autorizado. Solo administradores o encargados pueden generar y descargar remitos.'
        );
    }
}
