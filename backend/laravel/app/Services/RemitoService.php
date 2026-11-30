<?php

namespace App\Services;

use App\Http\Resources\RemitoDatosResource;
use App\Models\Pedido;
use App\Models\Remito;
use App\Models\User;
use App\Repositories\PedidoRepository;
use App\Repositories\RemitoRepository;
use App\Services\Remito\RemitoPdf;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Remito en PDF de un pedido completado: se genera una sola vez, queda guardado en el disco privado
 * y las siguientes veces solo se descarga.
 */
class RemitoService
{
    public const ESTADO_REQUERIDO = 'completado';

    public function __construct(
        private readonly PedidoRepository $pedidos,
        private readonly RemitoRepository $remitos,
    ) {}

    /**
     * Genera el remito del pedido. Si ya existe no lo vuelve a generar: devuelve el que está guardado
     * (Remito::$wasRecentlyCreated indica si se creó ahora).
     */
    public function generar(int $pedidoId, User $usuario): Remito
    {
        $pedido = $this->pedidoCompletado($pedidoId);

        if ($existente = $this->remitos->buscarPorPedido($pedido->id)) {
            $this->restaurarArchivoSiFalta($existente, $pedido);

            return $existente;
        }

        $ruta = $this->guardarPdf($pedido);

        try {
            return $this->remitos->crear($pedido->id, $ruta, $usuario->id);
        } catch (UniqueConstraintViolationException) {
            // Otra persona lo generó en el mismo instante (la ruta es la misma): se usa ese
            return $this->remitos->buscarPorPedido($pedido->id);
        }
    }

    /**
     * PDF ya generado, listo para descargar. Devuelve null si el pedido todavía no tiene remito.
     *
     * @return array{nombre: string, contenido: string}|null
     */
    public function descargar(int $pedidoId): ?array
    {
        $pedido = $this->pedidoCompletado($pedidoId);

        $remito = $this->remitos->buscarPorPedido($pedido->id);
        if (! $remito) {
            return null;
        }

        $this->restaurarArchivoSiFalta($remito, $pedido);

        return ['nombre' => "remito-{$pedido->codigo}.pdf", 'contenido' => $this->disco()->get($remito->ruta)];
    }

    private function pedidoCompletado(int $pedidoId): Pedido
    {
        $pedido = $this->pedidos->buscarParaRemito($pedidoId)
            ?? throw (new ModelNotFoundException())->setModel(Pedido::class, [$pedidoId]);

        if ($pedido->estado !== self::ESTADO_REQUERIDO) {
            throw ValidationException::withMessages([
                'pedido' => 'El remito solo está disponible para pedidos en estado Completado.',
            ]);
        }

        return $pedido;
    }

    // Si alguien borró el archivo del servidor, se rehace en el mismo lugar en vez de fallar
    private function restaurarArchivoSiFalta(Remito $remito, Pedido $pedido): void
    {
        if (! $this->disco()->exists($remito->ruta)) {
            $this->disco()->put($remito->ruta, $this->renderizar($pedido));
        }
    }

    private function guardarPdf(Pedido $pedido): string
    {
        $ruta = config('remito.carpeta') . "/{$pedido->id}-" . Str::slug($pedido->codigo) . '.pdf';
        $this->disco()->put($ruta, $this->renderizar($pedido));

        return $ruta;
    }

    private function disco(): Filesystem
    {
        return Storage::disk(config('remito.disco'));
    }

    private function renderizar(Pedido $pedido): string
    {
        $datos = (new RemitoDatosResource($pedido))->resolve() + ['emisor' => config('remito.emisor')];

        return RemitoPdf::generar($datos, config('remito.logo'), config('remito.marca_agua'));
    }
}
