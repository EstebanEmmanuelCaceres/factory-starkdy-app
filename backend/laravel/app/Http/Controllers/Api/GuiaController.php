<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SubirGuiaRequest;
use App\Http\Resources\GuiaResource;
use App\Services\GuiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Guía de envío en PDF de un pedido. Cargar y quitar: admin y encargado. Descargar: quien tenga acceso al pedido.
 */
class GuiaController extends Controller
{
    public function __construct(private readonly GuiaService $guias)
    {
    }

    /**
     * Carga la guía (201) o reemplaza la que ya había (200).
     */
    public function store(SubirGuiaRequest $request, int $id): JsonResponse
    {
        $guia = $this->guias->subir($id, $request->file('archivo'), $request->user());

        return response()->json([
            'status' => 'success',
            'data' => (new GuiaResource($guia))->resolve($request),
        ], $guia->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Descarga el PDF. Sin sesión da 401; sin acceso al pedido, 403; sin guía cargada, 404.
     */
    public function show(Request $request, int $id): Response
    {
        $guia = $this->guias->descargar($id, $request->user());
        abort_if($guia === null, 404, 'Este pedido todavía no tiene guía cargada.');

        return response($guia['contenido'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $guia['nombre'] . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        abort_unless($this->guias->eliminar($id, $request->user()), 404, 'Este pedido no tiene guía cargada.');

        return response()->json(['status' => 'success', 'message' => 'Guía quitada del pedido']);
    }
}
