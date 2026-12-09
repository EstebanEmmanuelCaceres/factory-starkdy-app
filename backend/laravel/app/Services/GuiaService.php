<?php

namespace App\Services;

use App\Models\Guia;
use App\Models\Pedido;
use App\Models\User;
use App\Repositories\GuiaRepository;
use App\Repositories\PedidoRepository;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Guía de envío en PDF de un pedido: se carga (o reemplaza) en el disco privado y solo la baja quien tiene acceso al pedido.
 *
 * Quién puede qué:
 *  - Cargar, reemplazar y quitar: admin y encargado.
 *  - Descargar: admin, encargado y diseñador/a en cualquier pedido; el vendedor, solo en los suyos.
 */
class GuiaService
{
    public const ROLES_GESTION = ['admin', 'encargado'];
    public const ROLES_VEN_TODOS = ['admin', 'encargado', 'disenador', 'disenadora'];

    public function __construct(
        private readonly PedidoRepository $pedidos,
        private readonly GuiaRepository $guias,
    ) {
    }

    public static function puedeGestionar(?User $usuario): bool
    {
        return in_array($usuario?->role?->slug, self::ROLES_GESTION, true);
    }

    // Regla única de acceso a la guía: la usan la descarga y, vía el front, el botón
    public function puedeVer(User $usuario, Pedido $pedido): bool
    {
        $rol = $usuario->role?->slug;

        return in_array($rol, self::ROLES_VEN_TODOS, true)
            || ($rol === 'vendedor' && $pedido->user_id === $usuario->id);
    }

    /**
     * Carga la guía del pedido. Si ya tenía una la reemplaza (Guia::$wasRecentlyCreated indica cuál fue el caso).
     */
    public function subir(int $pedidoId, UploadedFile $archivo, User $usuario): Guia
    {
        $this->exigirGestion($usuario);
        $pedido = $this->pedido($pedidoId);

        // Una sola ruta por pedido: reemplazar pisa el archivo anterior
        $ruta = $this->disco()->putFileAs(config('guia.carpeta'), $archivo, "{$pedido->id}.pdf");
        if ($ruta === false) {
            throw new RuntimeException('No se pudo guardar la guía en el servidor.');
        }

        return $this->guias->guardar($pedido->id, $ruta, $usuario->id);
    }

    /**
     * PDF de la guía, listo para descargar. Devuelve null si el pedido no tiene guía.
     *
     * @return array{nombre: string, contenido: string}|null
     */
    public function descargar(int $pedidoId, User $usuario): ?array
    {
        $pedido = $this->pedido($pedidoId);

        if (! $this->puedeVer($usuario, $pedido)) {
            throw new AuthorizationException('No tenés acceso a la guía de este pedido.');
        }

        $guia = $this->guias->buscarPorPedido($pedido->id);
        if (! $guia) {
            return null;
        }

        // Si alguien borró el archivo del servidor, la guía se da por no cargada para poder subirla de nuevo
        if (! $this->disco()->exists($guia->ruta)) {
            $this->guias->eliminar($guia);

            return null;
        }

        return ['nombre' => "guia-{$pedido->codigo}.pdf", 'contenido' => $this->disco()->get($guia->ruta)];
    }

    /**
     * Quita la guía del pedido (archivo y registro). Devuelve false si no tenía.
     */
    public function eliminar(int $pedidoId, User $usuario): bool
    {
        $this->exigirGestion($usuario);
        $pedido = $this->pedido($pedidoId);

        $guia = $this->guias->buscarPorPedido($pedido->id);
        if (! $guia) {
            return false;
        }

        $this->disco()->delete($guia->ruta);
        $this->guias->eliminar($guia);

        return true;
    }

    private function exigirGestion(User $usuario): void
    {
        if (! self::puedeGestionar($usuario)) {
            throw new AuthorizationException('Solo administración o encargados pueden cargar la guía del pedido.');
        }
    }

    private function pedido(int $pedidoId): Pedido
    {
        return $this->pedidos->buscarParaGuia($pedidoId)
            ?? throw (new ModelNotFoundException())->setModel(Pedido::class, [$pedidoId]);
    }

    private function disco(): Filesystem
    {
        return Storage::disk(config('guia.disco'));
    }
}
