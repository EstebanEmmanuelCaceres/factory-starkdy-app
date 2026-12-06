<?php

namespace App\Services;

use App\Models\Notificacion;
use App\Models\NotificacionUsuario;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\User;
use App\Repositories\NotificacionRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Lógica de negocio del módulo de notificaciones internas.
 *
 * Reglas:
 * - Por el momento solo reciben notificaciones los usuarios con rol `admin` (extensible por tipo).
 * - El usuario que dispara la acción (`$actorId`) nunca se auto-notifica, cualquiera sea su rol.
 * - Si el evento proviene de Tiendanube (`$actorId = null`), les llega a todos los destinatarios.
 * - Las reposiciones no disparan notificaciones por el momento.
 */
class NotificacionService
{
    /** @var array<string, list<string>> */
    public const ROLES_DESTINATARIOS = [
        Notificacion::TIPO_PEDIDO_CREADO => ['admin'],
        Notificacion::TIPO_COBRO_REGISTRADO => ['admin'],
    ];

    public function __construct(
        private readonly NotificacionRepository $notificaciones
    ) {
    }

    public function notificarPedidoCreado(Pedido $pedido, ?int $actorId = null): ?Notificacion
    {
        if ($pedido->esReposicion()) {
            return null;
        }

        $pedido->loadMissing(['cliente:id,nombre_cliente,nombre_empresa', 'user:id,name']);

        $esTiendanube = $pedido->origen === TiendanubeOrderImporter::ORIGEN;
        $actorEfectivoId = $esTiendanube ? null : $actorId;
        $clienteNombre = $this->nombreCliente($pedido);
        $montoFormateado = $this->formatearMonto((float) ($pedido->precio ?? 0));

        if ($esTiendanube) {
            $mensaje = "Pedido {$pedido->codigo} ingresado desde Tiendanube ({$clienteNombre}) por {$montoFormateado}.";
        } else {
            $actorNombre = $this->nombreActor($actorEfectivoId, $pedido->user?->name);
            $mensaje = "{$actorNombre} cargó el pedido {$pedido->codigo} de {$clienteNombre} por {$montoFormateado}.";
        }

        return $this->despachar(Notificacion::TIPO_PEDIDO_CREADO, [
            'titulo' => "Nuevo pedido {$pedido->codigo}",
            'mensaje' => $mensaje,
            'entidad_tipo' => Notificacion::ENTIDAD_PEDIDO,
            'entidad_id' => $pedido->id,
            'actor_id' => $actorEfectivoId,
            'metadata' => [
                'pedido_id' => (int) $pedido->id,
                'pedido_codigo' => (string) $pedido->codigo,
                'cliente_nombre' => $clienteNombre,
                'monto' => round((float) ($pedido->precio ?? 0), 2),
                'origen' => $pedido->origen ?: 'sistema',
            ],
        ], $actorEfectivoId);
    }

    public function notificarCobroRegistrado(Pago $pago, Pedido $pedido, ?int $actorId = null): ?Notificacion
    {
        if ($pago->estado !== Pago::ESTADO_PAGADO || $pedido->esReposicion()) {
            return null;
        }

        $pedido->loadMissing(['cliente:id,nombre_cliente,nombre_empresa']);

        $esTiendanube = $actorId === null && str_starts_with((string) ($pago->referencia_externa ?? ''), 'tiendanube:');
        $actorEfectivoId = $esTiendanube ? null : $actorId;
        $clienteNombre = $this->nombreCliente($pedido);
        $montoFormateado = $this->formatearMonto((float) $pago->monto);
        $medio = (string) ($pago->medio_pago ?: $pago->medio ?: 'sin especificar');

        if ($esTiendanube) {
            $mensaje = "Cobro desde Tiendanube de {$montoFormateado} en {$pedido->codigo} ({$clienteNombre}).";
        } else {
            $actorNombre = $this->nombreActor($actorEfectivoId);
            $mensaje = "{$actorNombre} registró un cobro de {$montoFormateado} ({$medio}) en {$pedido->codigo} ({$clienteNombre}).";
        }

        return $this->despachar(Notificacion::TIPO_COBRO_REGISTRADO, [
            'titulo' => "Nuevo cobro en {$pedido->codigo}",
            'mensaje' => $mensaje,
            'entidad_tipo' => Notificacion::ENTIDAD_PAGO,
            'entidad_id' => $pago->id,
            'actor_id' => $actorEfectivoId,
            'metadata' => [
                'pago_id' => (int) $pago->id,
                'pedido_id' => (int) $pedido->id,
                'pedido_codigo' => (string) $pedido->codigo,
                'cliente_nombre' => $clienteNombre,
                'monto' => round((float) $pago->monto, 2),
                'medio_pago' => $medio,
                'tipo_cobro' => (string) ($pago->tipo_cobro ?? ''),
                'origen' => $esTiendanube ? TiendanubeOrderImporter::ORIGEN : 'sistema',
            ],
        ], $actorEfectivoId);
    }

    /**
     * @return array{notificaciones: Collection<int, NotificacionUsuario>, no_leidas: int}
     */
    public function listarParaUsuario(User $user, int $limit = 20, bool $soloNoLeidas = false): array
    {
        return [
            'notificaciones' => $this->notificaciones->listarParaUsuario($user->id, $limit, $soloNoLeidas),
            'no_leidas' => $this->notificaciones->contarNoLeidas($user->id),
        ];
    }

    public function contarNoLeidas(User $user): int
    {
        return $this->notificaciones->contarNoLeidas($user->id);
    }

    public function marcarLeida(User $user, int $notificacionUsuarioId): ?NotificacionUsuario
    {
        return $this->notificaciones->marcarLeida($notificacionUsuarioId, $user->id);
    }

    public function marcarTodasLeidas(User $user): int
    {
        return $this->notificaciones->marcarTodasLeidas($user->id);
    }

    /**
     * Resuelve destinatarios excluyendo al actor y persiste el evento.
     * Nunca propaga excepciones para no interrumpir la creación de pedidos o cobros.
     *
     * @param array<string, mixed> $datos
     */
    private function despachar(string $tipo, array $datos, ?int $actorId): ?Notificacion
    {
        try {
            $roles = self::ROLES_DESTINATARIOS[$tipo] ?? [];
            $destinatarios = $this->notificaciones->obtenerDestinatariosPorRoles($roles, $actorId);

            if (empty($destinatarios)) {
                return null;
            }

            return $this->notificaciones->crearConDestinatarios(
                ['tipo' => $tipo] + $datos,
                $destinatarios
            );
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar la notificación interna', [
                'tipo' => $tipo,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function nombreCliente(Pedido $pedido): string
    {
        $empresa = trim((string) ($pedido->cliente?->nombre_empresa ?? ''));
        $cliente = trim((string) ($pedido->cliente?->nombre_cliente ?? ''));

        if ($empresa !== '' && $cliente !== '' && mb_strtolower($empresa) !== mb_strtolower($cliente)) {
            return "{$cliente} ({$empresa})";
        }

        return $empresa !== '' ? $empresa : ($cliente !== '' ? $cliente : 'Cliente sin nombre');
    }

    private function nombreActor(?int $actorId, ?string $fallback = null): string
    {
        if ($actorId !== null) {
            $nombre = User::whereKey($actorId)->value('name');
            if ($nombre) {
                return (string) $nombre;
            }
        }

        return $fallback ?: 'Sistema';
    }

    private function formatearMonto(float $monto): string
    {
        return '$' . number_format($monto, 2, ',', '.');
    }
}
