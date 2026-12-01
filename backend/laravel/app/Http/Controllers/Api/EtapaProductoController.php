<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Etapa;
use App\Models\EtapaProducto;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use App\Http\Resources\EtapaProductoResource;
use App\Services\PedidoWorkflowService;

class EtapaProductoController extends Controller
{
    public function __construct(private PedidoWorkflowService $workflowService)
    {
    }

    /**
     * Listar las etapas configuradas para un producto.
     * Incluye productos con soft delete para no romper la consulta desde pedidos históricos o en curso.
     */
    public function index($productId): JsonResponse
    {
        $producto = Producto::withTrashed()->find($productId);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        // Solo lectura: el orden se recalcula al guardar las etapas (sync), no al consultarlas
        $etapasProductos = EtapaProducto::query()->where('producto_id', $productId)
            ->with(['etapa.categorias', 'dependencias.etapa.categorias'])
            ->orderBy('orden', 'asc')
            ->get();

        // dd(EtapaProductoResource::collection($etapasProductos));
        return response()->json([
            'status' => 'success',
            'data' => EtapaProductoResource::collection($etapasProductos)
        ]);
    }

    /**
     * Sincronizar en lote las etapas de un producto (Crear, Editar, Eliminar y Vincular Dependencias).
     */
    public function sync(Request $request, $productId): JsonResponse
    {
        $producto = Producto::find($productId);

        if (!$producto) {
            return response()->json([
                'status' => 'error',
                'message' => 'Producto no encontrado'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'etapas' => 'required|array',
            'etapas.*.id' => 'nullable',
            'etapas.*.temp_id' => 'nullable|string',
            'etapas.*.etapa_id' => 'nullable|integer|exists:etapas,id',
            'etapas.*.nombre' => 'nullable|string|max:255',
            'etapas.*.orden' => 'required|integer|min:1',
            'etapas.*.depende_de_ids' => 'nullable|array',
            'etapas.*.categoria_ids' => 'nullable|array',
            'etapas.*.categoria_ids.*' => 'integer|exists:categorias,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $items = $request->input('etapas', []);

        // Validar detección de ciclos en dependencias
        if ($this->hasCycle($items)) {
            return response()->json([
                'status' => 'error',
                'message' => 'La configuración generaría un ciclo infinito en el proceso de fabricación'
            ], 422);
        }

        DB::beginTransaction();
        try {
            // Mapeo de (id existente o temp_id) -> instancia de EtapaProducto creada/actualizada
            $stageMap = [];
            $keptIds = [];

            // 1. Crear o actualizar registros en etapas_productos
            foreach ($items as $item) {
                $nombre = isset($item['nombre']) ? trim($item['nombre']) : null;
                $etapaCatalogId = $item['etapa_id'] ?? null;

                // Si no viene etapa_id pero sí el nombre, buscar o crear la etapa en el catálogo maestro
                if (!$etapaCatalogId && $nombre) {
                    $catalogItem = Etapa::whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->first();
                    if (!$catalogItem) {
                        $catalogItem = Etapa::create(['nombre' => $nombre]);
                    }
                    $etapaCatalogId = $catalogItem->id;
                }

                if (!$etapaCatalogId) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Cada etapa debe tener un nombre o etapa_id válido'
                    ], 422);
                }

                // Si vienen categoria_ids, sincronizarlas en la etapa global
                /**
                 * Utiliza sync a traves de la relación belongsToMany() de Etapa con Categoria lo que hace que para la etapa global se asocien las categorías que vienen en categoria_ids , si vienen asociaciones existentes las mantiene y si no vienen se eliminan y solo quedan las que vienen en categoria_ids
                 */
                if (isset($item['categoria_ids']) && is_array($item['categoria_ids'])) {
                    $catalogItem = Etapa::find($etapaCatalogId);
                    if ($catalogItem) {
                        $catalogItem->categorias()->sync($item['categoria_ids']);
                    }
                }

                $etapaProducto = null;
                $existingId = isset($item['id']) && is_numeric($item['id']) ? (int)$item['id'] : null;

                if ($existingId) {
                    $etapaProducto = EtapaProducto::where('producto_id', $productId)->find($existingId);
                }

                if ($etapaProducto) {
                    $etapaProducto->update([
                        'etapa_id' => $etapaCatalogId,
                        'orden' => $item['orden'],
                    ]);
                } else {
                    $etapaProducto = EtapaProducto::create([
                        'producto_id' => $productId,
                        'etapa_id' => $etapaCatalogId,
                        'orden' => $item['orden'],
                    ]);
                }

                $keptIds[] = $etapaProducto->id;

                // Registrar en el mapa por ID real y por temp_id si existe
                if ($existingId) {
                    $stageMap[(string)$existingId] = $etapaProducto->id;
                }
                if (!empty($item['temp_id'])) {
                    $stageMap[(string)$item['temp_id']] = $etapaProducto->id;
                }
                $stageMap[(string)$etapaProducto->id] = $etapaProducto->id;
            }

            // 2. Eliminar (soft-delete) etapas_productos que fueron removidas
            EtapaProducto::where('producto_id', $productId)
                ->whereNotIn('id', $keptIds)
                ->delete();

            // 3. Sincronizar dependencias en etapa_producto_dependencias
            foreach ($items as $item) {
                $itemKey = !empty($item['id']) && is_numeric($item['id']) ? (string)$item['id'] : (!empty($item['temp_id']) ? (string)$item['temp_id'] : null);
                if (!$itemKey || !isset($stageMap[$itemKey])) {
                    continue;
                }

                $realEtapaProductoId = $stageMap[$itemKey];
                $depIds = [];

                if (!empty($item['depende_de_ids'])) {
                    foreach ($item['depende_de_ids'] as $depRef) {
                        $refStr = (string)$depRef;
                        if (isset($stageMap[$refStr])) {
                            $depIds[] = $stageMap[$refStr];
                        }
                    }
                }

                $epModel = EtapaProducto::find($realEtapaProductoId);
                if ($epModel) {
                    $epModel->dependencias()->sync($depIds);
                }
            }

            // Reordenar topológicamente según dependencias
            EtapaProducto::reordenarTopologicamentePorProducto((int) $productId);

            // Los pedidos activos (pendiente, en progreso, listo para producción) reciben los cambios;
            // el resto conserva las etapas que tenía (no es retroactivo)
            $pedidosActualizados = $this->workflowService->aplicarEtapasDeProductoAPedidosActivos((int) $productId);

            DB::commit();

            $result = EtapaProducto::where('producto_id', $productId)
                ->with(['etapa.categorias', 'dependencias.etapa.categorias'])
                ->orderBy('orden', 'asc')
                ->get();

            return response()->json([
                'status' => 'success',
                'message' => 'Etapas sincronizadas correctamente',
                'pedidos_actualizados' => $pedidosActualizados,
                'data' => $result
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Error al sincronizar las etapas: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Algoritmo de detección de ciclos en dependencias.
     */
    private function hasCycle(array $items): bool
    {
        $adj = [];
        $nodes = [];

        foreach ($items as $index => $item) {
            $key = !empty($item['id']) && is_numeric($item['id']) ? (string)$item['id'] : (!empty($item['temp_id']) ? (string)$item['temp_id'] : "idx_$index");
            $nodes[] = $key;
            $adj[$key] = [];

            if (!empty($item['depende_de_ids'])) {
                foreach ($item['depende_de_ids'] as $dep) {
                    $adj[$key][] = (string)$dep;
                }
            }
        }

        $visited = [];
        $recStack = [];

        foreach ($nodes as $node) {
            if (!isset($visited[$node])) {
                if ($this->detectCycleDfs($node, $adj, $visited, $recStack)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function detectCycleDfs(string $node, array &$adj, array &$visited, array &$recStack): bool
    {
        $visited[$node] = true;
        $recStack[$node] = true;

        if (isset($adj[$node])) {
            foreach ($adj[$node] as $neighbor) {
                if (!isset($visited[$neighbor])) {
                    if ($this->detectCycleDfs($neighbor, $adj, $visited, $recStack)) {
                        return true;
                    }
                } elseif (!empty($recStack[$neighbor])) {
                    return true;
                }
            }
        }

        $recStack[$node] = false;
        return false;
    }
}
