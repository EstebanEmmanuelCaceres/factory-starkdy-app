<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FamiliaProducto;
use App\Services\Produccion\ConfiguracionProduccion;
use App\Services\Produccion\DiasHabiles;
use App\Services\Produccion\HistorialProduccion;
use App\Services\Produccion\TableroProduccion;
use App\Services\Produccion\TiemposProduccion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Vista de Producción: Tablero (en vivo), Tiempos (últimos 90 días) e Historial (por pedido).
 */
class ProduccionController extends Controller
{
    /** Mismos roles que ven "Producción" en el menú */
    private const ROLES_CON_ACCESO = ['admin', 'supervisor', 'encargado', 'operario', 'operator', 'disenador', 'disenadora'];

    /** Roles sin acceso a información financiera (no ven saldos) */
    private const ROLES_SIN_SALDOS = ['operario', 'operator'];

    /** Roles autorizados a modificar la configuración de Producción */
    private const ROLES_CON_EDICION_CONFIG = ['admin', 'supervisor', 'encargado'];

    public function tablero(TableroProduccion $tablero, ConfiguracionProduccion $configuracion): JsonResponse
    {
        if ($error = $this->sinAcceso()) {
            return $error;
        }
        $conSaldos = !in_array($this->rol(), self::ROLES_SIN_SALDOS, true);
        $diasVencimiento = $configuracion->diasVencimiento();

        return response()->json([
            'status' => 'success',
            'data' => [
                'pedidos' => $tablero->pedidosActivos($conSaldos, $diasVencimiento),
                'con_saldos' => $conSaldos,
                'dias_vencimiento' => $diasVencimiento,
                'puede_editar_configuracion' => $this->puedeEditarConfiguracion(),
                'generado_at' => now()->toIso8601String(),
            ],
        ]);
    }

    public function configuracion(ConfiguracionProduccion $configuracion): JsonResponse
    {
        if ($error = $this->sinAcceso()) {
            return $error;
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'dias_vencimiento' => $configuracion->diasVencimiento(),
                'puede_editar' => $this->puedeEditarConfiguracion(),
            ],
        ]);
    }

    public function actualizarConfiguracion(Request $request, ConfiguracionProduccion $configuracion): JsonResponse
    {
        if ($error = $this->sinAcceso()) {
            return $error;
        }

        if (!$this->puedeEditarConfiguracion()) {
            return response()->json([
                'status' => 'error',
                'message' => 'No autorizado para modificar la configuración de producción.',
            ], 403);
        }

        $validated = $request->validate([
            'dias_vencimiento' => [
                'required',
                'integer',
                'min:' . ConfiguracionProduccion::MIN_DIAS_VENCIMIENTO,
                'max:' . ConfiguracionProduccion::MAX_DIAS_VENCIMIENTO,
            ],
        ]);

        $dias = $configuracion->actualizarDiasVencimiento((int) $validated['dias_vencimiento']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'dias_vencimiento' => $dias,
                'puede_editar' => true,
            ],
        ]);
    }

    public function movimiento(Request $request, TableroProduccion $tablero): JsonResponse
    {
        if ($error = $this->sinAcceso()) {
            return $error;
        }
        $validated = $request->validate(['dias' => 'nullable|integer|in:7,30,90']);

        return response()->json([
            'status' => 'success',
            'data' => $tablero->movimientoDiario((int) ($validated['dias'] ?? 30)),
        ]);
    }

    public function actividad(Request $request, TableroProduccion $tablero): JsonResponse
    {
        if ($error = $this->sinAcceso()) {
            return $error;
        }
        $validated = $request->validate([
            'limite' => 'nullable|integer|min:1|max:100',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $tablero->actividad((int) ($validated['limite'] ?? 20)),
        ]);
    }

    public function tiempos(TiemposProduccion $tiempos): JsonResponse
    {
        if ($error = $this->sinAcceso()) {
            return $error;
        }

        return response()->json([
            'status' => 'success',
            'data' => $tiempos->paraApi(),
        ]);
    }

    /**
     * Pedidos completados entre dos fechas (por defecto los últimos 30 días; como mucho un año).
     */
    public function historial(Request $request, HistorialProduccion $historial, DiasHabiles $dias): JsonResponse
    {
        if ($error = $this->sinAcceso()) {
            return $error;
        }
        $hoy = $dias->hoy();
        $validated = $request->validate([
            'desde' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::when(!$request->filled('hasta'), ['before_or_equal:' . $hoy->toDateString()]),
            ],
            'hasta' => [
                'nullable',
                'date_format:Y-m-d',
                Rule::when($request->filled('desde'), ['after_or_equal:desde']),
            ],
        ]);

        $hasta = isset($validated['hasta'])
            ? CarbonImmutable::parse($validated['hasta'], DiasHabiles::TZ)
            : $hoy;
        $desde = isset($validated['desde'])
            ? CarbonImmutable::parse($validated['desde'], DiasHabiles::TZ)
            : $hasta->subDays(29);
        if ($desde->lessThan($hasta->subYear())) {
            $desde = $hasta->subYear();
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
                'pedidos' => $historial->pedidos($desde, $hasta),
            ],
        ]);
    }

    /**
     * Familias de producto (para filtros y para asignarlas en Productos).
     */
    public function familias(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => FamiliaProducto::query()->orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    private function rol(): ?string
    {
        return auth()->user()?->role?->slug;
    }

    private function puedeEditarConfiguracion(): bool
    {
        return in_array($this->rol(), self::ROLES_CON_EDICION_CONFIG, true);
    }

    private function sinAcceso(): ?JsonResponse
    {
        if (in_array($this->rol(), self::ROLES_CON_ACCESO, true)) {
            return null;
        }

        return response()->json([
            'status' => 'error',
            'message' => 'No autorizado para ver producción.',
        ], 403);
    }
}
