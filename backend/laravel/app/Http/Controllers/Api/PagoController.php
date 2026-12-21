<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CobroResource;
use App\Models\Notificacion;
use App\Models\Pago;
use App\Models\Pedido;
use App\Services\CobroService;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PagoController extends Controller
{
    public function __construct(
        private readonly NotificacionService $notificacionService
    ) {
    }
    /**
     * Verificar si el usuario autenticado tiene permisos para gestionar pagos.
     */
    private function authorizePaymentAction()
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        // Permitimos registrar pagos a admin, encargado y vendedor
        $allowedRoles = ['admin', 'encargado', 'vendedor'];
        return in_array($user->role?->slug, $allowedRoles);
    }

    /**
     * Detalle de un cobro puntual (mismo formato que GET /api/admin/cobros/{cobro}).
     * Accesible para admin o cualquier usuario con notificaciones de cobro habilitadas
     * o que haya recibido una notificación de ese cobro.
     */
    public function show(Request $request, Pago $cobro, CobroService $cobroService): JsonResponse
    {
        $user = $request->user();
        $puedeVer = $user && (
            $user->isAdmin()
            || $this->notificacionService->tieneTipoHabilitado($user, Notificacion::TIPO_COBRO_REGISTRADO)
            || $this->notificacionService->usuarioRecibioNotificacionDeCobro($user, (int) $cobro->id)
        );

        if (!$puedeVer) {
            return response()->json([
                'status' => 'error',
                'message' => 'No autorizado para ver este cobro.',
            ], 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => new CobroResource($cobroService->obtener($cobro)),
        ]);
    }

    /**
     * Listar pagos de un pedido.
     */
    public function index(Pedido $pedido)
    {
        if (!$this->authorizePaymentAction()) {
            return response()->json(['message' => 'No autorizado para ver pagos.'], 403);
        }

        $pagos = $pedido->pagos()
            ->with(['vendedor', 'user'])
            ->orderBy('fecha_pago', 'asc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $pagos
        ]);
    }

    /**
     * Subir el comprobante de un cobro (PDF o imagen). Devuelve la URL para mandarla
     * después como `comprobante_url` al crear / editar el cobro.
     */
    public function uploadComprobante(Request $request)
    {
        if (!$this->authorizePaymentAction()) {
            return response()->json(['message' => 'No autorizado para subir comprobantes.'], 403);
        }

        $request->validate([
            'comprobante' => 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240',
        ], [
            'comprobante.required' => 'Elegí un archivo.',
            'comprobante.mimes' => 'El comprobante debe ser un PDF o una imagen (JPG, PNG, WEBP).',
            'comprobante.max' => 'El comprobante no puede pesar más de 10 MB.',
        ]);

        $path = $request->file('comprobante')->store('comprobantes', 'public');

        return response()->json([
            'status' => 'success',
            'data' => ['url' => Storage::disk('public')->url($path)],
        ], 201);
    }

    /**
     * Registrar un nuevo pago (parcial o único) para un pedido.
     */
    public function store(Request $request, Pedido $pedido)
    {
        if (!$this->authorizePaymentAction()) {
            return response()->json(['message' => 'No autorizado para registrar pagos.'], 403);
        }

        $validated = $request->validate([
            'monto' => 'required|numeric|min:0.01',
            'medio_pago' => 'required|string',
            'tipo_cobro' => 'required|in:seña,parcial,saldo,unico',
            'observaciones' => 'nullable|string',
            'fecha_pago' => 'nullable|date',
            'comprobante_url' => 'nullable|url|max:255',
        ]);

        // Una reposición no es una venta: no se cobra
        if ($pedido->esReposicion()) {
            return response()->json(['message' => 'El pedido es una reposición: no se le registran pagos.'], 422);
        }

        // Regla 2: El monto del pago no puede superar el saldo pendiente del pedido
        // Redondeamos los flotantes para evitar discrepancias de precisión de punto flotante
        $montoPago = round((float) $validated['monto'], 2);
        $saldoPendiente = round($pedido->saldo_pendiente, 2);
        
        if ($montoPago > $saldoPendiente) {
            return response()->json([
                'message' => 'El monto ingresado ($' . $montoPago . ') excede el saldo pendiente del pedido ($' . $saldoPendiente . ').',
                'saldo_pendiente' => $saldoPendiente
            ], 422);
        }

        $pago = $pedido->pagos()->create([
            'monto' => $validated['monto'],
            'medio_pago' => $validated['medio_pago'],
            'medio' => $validated['medio_pago'], // por compatibilidad
            'tipo_cobro' => $validated['tipo_cobro'],
            'observaciones' => $validated['observaciones'] ?? null,
            'comprobante_url' => $validated['comprobante_url'] ?? null,
            'fecha_pago' => $validated['fecha_pago'] ?? now(),
            'pagado_at' => $validated['fecha_pago'] ?? now(), // por compatibilidad
            'estado' => 'pagado', // por defecto cobrado exitosamente
            'registrado_por' => auth()->id(),
            'vendedor_id' => $pedido->user_id ?? auth()->id(),
            'moneda' => 'ARS',
        ]);

        $this->notificacionService->notificarCobroRegistrado($pago, $pedido, auth()->id());

        return response()->json([
            'status' => 'success',
            'message' => 'Pago registrado con éxito.',
            'data' => $pago,
            'pedido' => $pedido->fresh(['pagos'])
        ], 201);
    }

    /**
     * Actualizar los datos de un pago.
     */
    public function update(Request $request, Pago $pago)
    {
        if (!$this->authorizePaymentAction()) {
            return response()->json(['message' => 'No autorizado para editar pagos.'], 403);
        }

        $validated = $request->validate([
            'monto' => 'nullable|numeric|min:0.01',
            'medio_pago' => 'nullable|string',
            'tipo_cobro' => 'nullable|in:seña,parcial,saldo,unico',
            'observaciones' => 'nullable|string',
            'fecha_pago' => 'nullable|date',
            'estado' => 'nullable|string|in:pendiente,pagado,anulado',
            'comprobante_url' => 'nullable|url|max:255',
        ]);

        $pedido = $pago->pedido;

        if (isset($validated['monto']) && $pago->estado !== 'anulado') {
            // Validar que el nuevo monto no exceda el saldo pendiente sin contar este pago
            $montoAnterior = (float) $pago->monto;
            $montoNuevo = (float) $validated['monto'];
            $saldoSinEstePago = $pedido->saldo_pendiente + $montoAnterior;

            if (round($montoNuevo, 2) > round($saldoSinEstePago, 2)) {
                return response()->json([
                    'message' => 'El nuevo monto excede el saldo máximo disponible para este pedido.',
                    'saldo_disponible' => round($saldoSinEstePago, 2)
                ], 422);
            }
        }

        // Actualizar por compatibilidad
        if (isset($validated['medio_pago'])) {
            $pago->medio = $validated['medio_pago'];
        }
        if (isset($validated['fecha_pago'])) {
            $pago->pagado_at = $validated['fecha_pago'];
        }

        $pago->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Pago actualizado con éxito.',
            'data' => $pago,
            'pedido' => $pedido->fresh(['pagos'])
        ]);
    }

    /**
     * Anular un pago (Soft Delete).
     */
    public function destroy(Pago $pago)
    {
        if (!$this->authorizePaymentAction()) {
            return response()->json(['message' => 'No autorizado para anular pagos.'], 403);
        }

        // Cambiar el estado a 'anulado' en lugar de un borrado físico para trazabilidad
        $pago->update(['estado' => 'anulado']);

        return response()->json([
            'status' => 'success',
            'message' => 'Pago anulado con éxito.',
            'data' => $pago,
            'pedido' => $pago->pedido->fresh(['pagos'])
        ]);
    }
}
