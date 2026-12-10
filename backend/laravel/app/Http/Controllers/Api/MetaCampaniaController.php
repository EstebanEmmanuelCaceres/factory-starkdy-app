<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetaCampania;
use Illuminate\Http\JsonResponse;

class MetaCampaniaController extends Controller
{
    public function index(): JsonResponse
    {
        $campanias = MetaCampania::select('id', 'nombre', 'estado')
            ->orderByRaw("CASE WHEN estado = 'ACTIVE' THEN 0 ELSE 1 END")
            ->orderBy('nombre')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $campanias,
        ]);
    }
}
