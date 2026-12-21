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
 * - Por defecto reciben notificaciones los roles definidos en ROLES_DESTINATARIOS (`admin`),
 *   pero un administrador puede habilitar o deshabilitar cada tipo para cualquier usuario
 *   desde `notificacion_user_configs`.
 * - El usuario que dispara la acción (`$actorId`) nunca se auto-notifica, cualquiera sea su rol.
 * - Si el evento proviene de Tiendanube (`$actorId = null`), les llega a todos los destinatarios habilitados.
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

    /**
     * Catálogo de tipos de notificaciones disponibles.
     *
     * @return list<array{tipo: string, label: string, descripcion: string}>
     */
    public function tiposCatalogo(): array
    {
        return array_values(Notificacion::CATALOGO_TIPOS);
    }

    /**
     * Configuración efectiva (tipo => bool) para un usuario combinando overrides explícitos
     * con el valor por defecto de su rol.
     *
     * @param array<string, bool>|null $overrides
     * @return array<string, bool>
     */
    public function configEfectivaParaUsuario(User $user, ?array $overrides = null): array
    {
        $user->loadMissing('role:id,name,slug');
        $roleSlug = $user->role?->slug;
        $overrides ??= $this->notificaciones->obtenerConfigsDeUsuario($user->id);

        $config = [];
        foreach (Notificacion::tiposValidos() as $tipo) {
            if (array_key_exists($tipo, $overrides)) {
                $config[$tipo] = (bool) $overrides[$tipo];
            } else {
                $rolesDefault = self::ROLES_DESTINATARIOS[$tipo] ?? [];
                $config[$tipo] = $roleSlug !== null && in_array($roleSlug, $rolesDefault, true);
            }
        }

        return $config;
    }

    /**
     * Lista de claves de tipos de notificación habilitados para un usuario.
     *
     * @return list<string>
     */
    public function tiposHabilitadosParaUsuario(User $user): array
    {
        $config = $this->configEfectivaParaUsuario($user);

        return array_values(array_keys(array_filter($config)));
    }

    public function tieneTipoHabilitado(User $user, string $tipo): bool
    {
        $config = $this->configEfectivaParaUsuario($user);

        return (bool) ($config[$tipo] ?? false);
    }

    public function usuarioRecibioNotificacionDeCobro(User $user, int $cobroId): bool
    {
        return $this->notificaciones->usuarioRecibioNotificacionDeEntidad(
            $user->id,
            Notificacion::ENTIDAD_PAGO,
            $cobroId
        );
    }

    /**
     * Lista el catálogo de tipos y todos los usuarios con su configuración efectiva de notificaciones.
     *
     * @return array{
     *     tipos: list<array{tipo: string, label: string, descripcion: string}>,
     *     usuarios: list<array<string, mixed>>
     * }
     */
    public function listarConfiguracionUsuarios(): array
    {
        $usuarios = User::query()
            ->with('role:id,name,slug')
            ->orderBy('name')
            ->get();

        $overridesPorUsuario = $this->notificaciones->obtenerTodasLasConfigsPorUsuario();

        return [
            'tipos' => $this->tiposCatalogo(),
            'usuarios' => $usuarios->map(function (User $u) use ($overridesPorUsuario) {
                $overrides = $overridesPorUsuario[$u->id] ?? [];
                return $this->formatearUsuarioConfig($u, $overrides);
            })->values()->all(),
        ];
    }

    /**
     * Actualiza (parcial o totalmente) la configuración de notificaciones de un usuario.
     *
     * @param array<string, bool> $config
     * @return array<string, mixed>
     */
    public function actualizarConfiguracionUsuario(User $user, array $config): array
    {
        $normalizado = [];
        foreach ($config as $tipo => $habilitado) {
            if (in_array($tipo, Notificacion::tiposValidos(), true)) {
                $normalizado[$tipo] = (bool) $habilitado;
            }
        }

        if (!empty($normalizado)) {
            $this->notificaciones->guardarConfigsUsuario($user->id, $normalizado);
        }

        $user->loadMissing('role:id,name,slug');

        return $this->formatearUsuarioConfig($user);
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
                'cobro_id' => (int) $pago->id,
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
     * @return array{
     *     notificaciones: Collection<int, NotificacionUsuario>,
     *     no_leidas: int,
     *     tipos_habilitados: list<string>
     * }
     */
    public function listarParaUsuario(User $user, int $limit = 20, bool $soloNoLeidas = false): array
    {
        $tiposHabilitados = $this->tiposHabilitadosParaUsuario($user);

        return [
            'notificaciones' => $this->notificaciones->listarParaUsuario(
                $user->id,
                $tiposHabilitados,
                $limit,
                $soloNoLeidas
            ),
            'no_leidas' => $this->notificaciones->contarNoLeidas($user->id, $tiposHabilitados),
            'tipos_habilitados' => $tiposHabilitados,
        ];
    }

    public function contarNoLeidas(User $user): int
    {
        $tiposHabilitados = $this->tiposHabilitadosParaUsuario($user);

        return $this->notificaciones->contarNoLeidas($user->id, $tiposHabilitados);
    }

    public function marcarLeida(User $user, int $notificacionUsuarioId): ?NotificacionUsuario
    {
        $tiposHabilitados = $this->tiposHabilitadosParaUsuario($user);

        return $this->notificaciones->marcarLeida($notificacionUsuarioId, $user->id, $tiposHabilitados);
    }

    public function marcarTodasLeidas(User $user): int
    {
        $tiposHabilitados = $this->tiposHabilitadosParaUsuario($user);

        return $this->notificaciones->marcarTodasLeidas($user->id, $tiposHabilitados);
    }

    /**
     * Resuelve destinatarios según la configuración por usuario (con fallback por rol)
     * excluyendo al actor y persiste el evento.
     * Nunca propaga excepciones para no interrumpir la creación de pedidos o cobros.
     *
     * @param array<string, mixed> $datos
     */
    private function despachar(string $tipo, array $datos, ?int $actorId): ?Notificacion
    {
        try {
            $rolesPorDefecto = self::ROLES_DESTINATARIOS[$tipo] ?? [];
            $destinatarios = $this->notificaciones->obtenerDestinatariosParaTipo(
                $tipo,
                $rolesPorDefecto,
                $actorId
            );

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

    /**
     * @param array<string, bool>|null $overrides
     * @return array<string, mixed>
     */
    private function formatearUsuarioConfig(User $user, ?array $overrides = null): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'role' => $user->role ? [
                'id' => (int) $user->role->id,
                'name' => (string) $user->role->name,
                'slug' => (string) $user->role->slug,
            ] : null,
            'config' => $this->configEfectivaParaUsuario($user, $overrides),
        ];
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
