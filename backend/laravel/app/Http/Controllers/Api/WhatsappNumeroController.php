<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WhatsappNumero;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsappNumeroController extends Controller
{
    public function index(): JsonResponse
    {
        $numeros = WhatsappNumero::query()
            ->with('vendedor:id,name')
            ->orderBy('id')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $numeros,
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $numero = WhatsappNumero::findOrFail($id);

        $validated = $request->validate([
            'nombre' => 'sometimes|nullable|string|max:120',
            'vendedor_id' => 'sometimes|nullable|integer|exists:users,id',
            'activo' => 'sometimes|boolean',
        ]);

        $numero->fill($validated);
        $numero->save();

        return response()->json([
            'status' => 'success',
            'data' => $numero->load('vendedor:id,name'),
        ]);
    }
}
