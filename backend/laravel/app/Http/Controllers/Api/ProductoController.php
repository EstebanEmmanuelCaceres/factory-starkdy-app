<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Producto;
use App\Rules\AtributosProducto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\JsonResponse;

class ProductoController extends Controller
{
    private const PRODUCTO_RELATIONS = [
        'imagenes',
        'imagenPrincipal',
        'variantes',
        'etapasProductos:id,producto_id,etapa_id,orden',
        'etapasProductos.etapa:id,nombre',
    ];

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $query = $request->boolean('incluir_archivados')
            ? Producto::withTrashed()
            : Producto::query();

        $query->with(self::PRODUCTO_RELATIONS);

        // Búsqueda opcional por nombre, SKU o término general
        if ($request->has('nombre') && !empty($request->input('nombre'))) {
            $term = mb_strtolower(trim($request->input('nombre')));
            $query->whereRaw('LOWER(nombre) LIKE ?', ['%' . $term . '%']);
        } elseif ($request->has('sku') && !empty($request->input('sku'))) {
            $sku = trim($request->input('sku'));
            $query->where('sku', $sku);
        } elseif ($request->has('search') && !empty($request->input('search'))) {
            $term = mb_strtolower(trim($request->input('search')));
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(nombre) LIKE ?', ['%' . $term . '%'])
                    ->orWhereRaw('LOWER(sku) LIKE ?', ['%' . $term . '%']);
            });
        }

        $productos = $query->get()->each(fn (Producto $producto) => $this->attachEtapasMeta($producto));

        return response()->json([
            'status' => 'success',
            'data' => $productos
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'nombre' => 'required|string|max:255',
            'sku' => 'nullable|string|max:100|unique:productos,sku,NULL,id,deleted_at,NULL',
            'familia_id' => 'nullable|integer|exists:familias_producto,id',
            'descripcion' => 'nullable|string',
            'precio' => 'sometimes|numeric|min:0',
            'atributos' => ['sometimes', 'array', new AtributosProducto()],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $validated = $validator->validated();
        if (array_key_exists('atributos', $validated)) {
            $validated['atributos'] = AtributosProducto::normalizar($validated['atributos']);
        }

        $producto = Producto::create($validated);
        $producto->load(self::PRODUCTO_RELATIONS);
        $this->attachEtapasMeta($producto);

        return response()->json([
            'status' => 'success',
            'message' => 'Producto creado correctamente',
            'data' => $producto
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show($id): JsonResponse
    {
        $producto = Producto::with(self::PRODUCTO_RELATIONS)->find($id);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        $this->attachEtapasMeta($producto);

        return response()->json([
            'status' => 'success',
            'data' => $producto
        ]);
    }

    /**
     * Update the specified resource in storage (PATCH).
     */
    public function update(Request $request, $id): JsonResponse
    {
        $producto = Producto::find($id);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'nombre' => 'sometimes|required|string|max:255',
            'sku' => 'sometimes|nullable|string|max:100|unique:productos,sku,' . $id . ',id,deleted_at,NULL',
            'familia_id' => 'sometimes|nullable|integer|exists:familias_producto,id',
            'descripcion' => 'sometimes|nullable|string',
            'precio' => 'sometimes|numeric|min:0',
            // Se manda la lista completa: reemplaza los atributos que tenía el producto
            'atributos' => ['sometimes', 'array', new AtributosProducto()],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $validated = $validator->validated();
        if (array_key_exists('atributos', $validated)) {
            $validated['atributos'] = AtributosProducto::normalizar($validated['atributos']);
        }

        $producto->update($validated);
        $producto->load(self::PRODUCTO_RELATIONS);
        $this->attachEtapasMeta($producto);

        return response()->json([
            'status' => 'success',
            'message' => 'Producto actualizado correctamente',
            'data' => $producto
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id): JsonResponse
    {
        $producto = Producto::find($id);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        $producto->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Producto eliminado correctamente'
        ]);
    }

    private function attachEtapasMeta(Producto $producto): Producto
    {
        $producto->loadMissing([
            'etapasProductos:id,producto_id,etapa_id,orden',
            'etapasProductos.etapa:id,nombre',
        ]);

        $producto->setAttribute('tiene_etapas_personalizadas', $producto->tieneEtapasPersonalizadas());
        $producto->setAttribute('etapas_count', $producto->etapasProductos->count());
        $producto->unsetRelation('etapasProductos');

        return $producto;
    }
}
