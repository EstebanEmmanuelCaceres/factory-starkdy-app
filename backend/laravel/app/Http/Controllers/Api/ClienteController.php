<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaldosPendientesRequest;
use App\Http\Resources\ClienteSaldoPendienteResource;
use App\Models\Cliente;
use App\Services\ClienteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

class ClienteController extends Controller
{
    public function __construct(
        private readonly ClienteService $clienteService
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Cliente::query()->withSum([
            'pedidos as total_pedidos_calculado' => function ($q) {
                $q->whereDoesntHave('ultimoEstado', function ($uq) {
                    $uq->where('estado', 'cancelado');
                });
            }
        ], 'precio');

        // Búsqueda opcional por nombre de empresa, nombre de cliente, email o término general (search)
        if ($request->has('search') && !empty($request->input('search'))) {
            $searchTerm = mb_strtolower(trim($request->input('search')));
            $query->where(function ($q) use ($searchTerm) {
                $q->whereRaw('LOWER(nombre_empresa) LIKE ?', ['%' . $searchTerm . '%'])
                    ->orWhereRaw('LOWER(nombre_cliente) LIKE ?', ['%' . $searchTerm . '%'])
                    ->orWhereRaw('LOWER(email) LIKE ?', ['%' . $searchTerm . '%']);
            });
        } elseif ($request->has('nombre_empresa') && !empty($request->input('nombre_empresa'))) {
            $term = mb_strtolower(trim($request->input('nombre_empresa')));
            $query->whereRaw('LOWER(nombre_empresa) LIKE ?', ['%' . $term . '%']);
        } elseif ($request->has('nombre_cliente') && !empty($request->input('nombre_cliente'))) {
            $term = mb_strtolower(trim($request->input('nombre_cliente')));
            $query->whereRaw('LOWER(nombre_cliente) LIKE ?', ['%' . $term . '%']);
        }

        if ($request->has('with_pedidos') && ($request->input('with_pedidos') === 'true' || $request->input('with_pedidos') == 1 || $request->input('with_pedidos') === true)) {
            $query->with(['pedidos', 'pedidos.pagos', 'pedidos.pagos.vendedor']);
        }

        $clientes = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $clientes
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'nombre_cliente' => 'required|string|max:255',
            'nombre_empresa' => 'required|string|max:255',
            'rubro' => ['required', 'string', 'max:100', Rule::in(Cliente::RUBROS)],
            'email' => 'nullable|email|max:255|unique:clientes,email',
            'telefono' => 'required|string|max:50',
            'dni' => 'nullable|string|max:50',
            'direccion' => 'nullable|string|max:255',
            'provincia' => 'nullable|string|max:100',
            'cp' => 'nullable|string|max:20',
            'localidad' => 'nullable|string|max:100',
            'ingreso' => 'nullable|numeric|min:0',
            'valor_total' => 'nullable|numeric|min:0',
            'saldo' => 'nullable|numeric',
            'observaciones' => 'nullable|string',
        ], [
            'rubro.required' => 'Debe seleccionar un rubro.',
            'rubro.in' => 'El rubro seleccionado no es válido.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $cliente = Cliente::create($request->all());

        return response()->json([
            'status' => 'success',
            'message' => 'Cliente creado correctamente',
            'data' => $cliente
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show($id): JsonResponse
    {
        $cliente = Cliente::find($id);

        if (!$cliente) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $cliente
        ]);
    }

    /**
     * Update the specified resource in storage (PATCH).
     */
    public function update(Request $request, $id): JsonResponse
    {
        $cliente = Cliente::find($id);

        if (!$cliente) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'nombre_cliente' => 'sometimes|required|string|max:255',
            'nombre_empresa' => 'sometimes|required|string|max:255',
            'rubro' => ['sometimes', 'nullable', 'string', 'max:100', Rule::in(Cliente::RUBROS)],
            'email' => 'sometimes|nullable|email|max:255|unique:clientes,email,' . $cliente->id,
            'telefono' => 'sometimes|required|string|max:50',
            'dni' => 'sometimes|nullable|string|max:50',
            'direccion' => 'sometimes|nullable|string|max:255',
            'provincia' => 'sometimes|nullable|string|max:100',
            'cp' => 'sometimes|nullable|string|max:20',
            'localidad' => 'sometimes|nullable|string|max:100',
            'ingreso' => 'sometimes|nullable|numeric|min:0',
            'valor_total' => 'sometimes|nullable|numeric|min:0',
            'saldo' => 'sometimes|nullable|numeric',
            'observaciones' => 'sometimes|nullable|string',
        ], [
            'rubro.in' => 'El rubro seleccionado no es válido.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422);
        }

        $cliente->update($request->all());

        return response()->json([
            'status' => 'success',
            'message' => 'Cliente actualizado correctamente',
            'data' => $cliente
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id): JsonResponse
    {
        $cliente = Cliente::find($id);

        if (!$cliente) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cliente no encontrado'
            ], 404);
        }

        $cliente->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Cliente eliminado correctamente'
        ]);
    }

    /**
     * Display a listing of the resource with related pedidos.
     */
    public function clientesWithPedidos(Request $request): JsonResponse
    {
        $query = Cliente::query()->withSum([
            'pedidos as total_pedidos_calculado' => function ($q) {
                $q->whereDoesntHave('ultimoEstado', function ($uq) {
                    $uq->where('estado', 'cancelado');
                });
            }
        ], 'precio');

        if ($request->has('search') && !empty($request->input('search'))) {
            $searchTerm = mb_strtolower(trim($request->input('search')));
            $query->where(function ($q) use ($searchTerm) {
                $q->whereRaw('LOWER(nombre_empresa) LIKE ?', ['%' . $searchTerm . '%'])
                    ->orWhereRaw('LOWER(nombre_cliente) LIKE ?', ['%' . $searchTerm . '%'])
                    ->orWhereRaw('LOWER(email) LIKE ?', ['%' . $searchTerm . '%']);
            });
        }

        $clientes = $query->with(['pedidos' => function ($q) {
            $q->select('id', 'cliente_id', 'codigo', 'fecha_entrega', 'created_at');
        }])->get();

        $clientes->each(function ($cliente) {
            $cliente->pedidos->makeHidden([
                'monto_pagado',
                'saldo_pendiente',
                'porcentaje_pagado',
                'estado_pago',
                'ultimo_estado'
            ]);
        });

        return response()->json([
            'status' => 'success',
            'data' => $clientes
        ]);
    }

    /**
     * Listado de clientes con saldo pendiente real (filtrado por rol y ordenable).
     * GET /api/clientes/saldos-pendientes
     */
    public function saldosPendientes(SaldosPendientesRequest $request): JsonResponse
    {
        $resultado = $this->clienteService->obtenerSaldosPendientes(
            $request->filtros(),
            $request->user()
        );

        return response()->json([
            'status' => 'success',
            'data' => ClienteSaldoPendienteResource::collection(collect($resultado['clientes']))->resolve($request),
            'meta' => [
                'resumen' => $resultado['resumen'],
            ],
        ]);
    }
}
