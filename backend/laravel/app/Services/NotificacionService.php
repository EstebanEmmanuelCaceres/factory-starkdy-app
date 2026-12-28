<?php

namespace App\Services;

use App\Models\ComentarioPedido;
use App\Models\Notificacion;
use App\Models\NotificacionUsuario;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\User;
use App\Repositories\NotificacionRepository;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Lógica de negocio del módulo de notificaciones internas.
 *
 * Precedencia de configuración efectiva (3 niveles):
 * 1. Override individual en `notificacion_user_configs` (`user_id`, `tipo`).
 * 2. Default de rol persistido en `notificacion_role_configs` (`role_id`, `tipo`).
 * 3. Fallback en código `ROLES_DESTINATARIOS[$tipo]`.
 *
 * Reglas generales:
 * - El usuario que dispara la acción (`$actorId`) nunca se auto-notifica, cualquiera sea su rol.
 * - Si el evento proviene de Tiendanube (`$actorId = null`), les llega a todos los destinatarios habilitados.
 * - Las reposiciones no disparan `pedido_creado`, `cobro_registrado` ni `venta_asignada`.
 */
class NotificacionService
{
    /** @var array<string, list<string>> */
    public const ROLES_DESTINATARIOS = [
        Notificacion::TIPO_PEDIDO_CREADO => ['admin', 'encargado', 'encargada'],
        Notificacion::TIPO_COBRO_REGISTRADO => ['admin'],
        Notificacion::TIPO_VENTA_ASIGNADA => ['vendedor'],
        Notificacion::TIPO_VENCIMIENTO_PROXIMO => ['vendedor', 'encargado', 'encargada'],
        Notificacion::TIPO_COMENTARIO_MENCION => [
            'admin',
            'encargado',
            'encargada',
            'supervisor',
            'vendedor',
            'disenador',
            'disenadora',
            'operario',
            'operator',
            'user',
        ],
    ];

    /**
     * Roles con visibilidad global para `vencimiento_proximo` (reciben avisos de todos los pedidos activos
     * si tienen el tipo habilitado; el resto solo recibe avisos de sus pedidos asignados).
     *
     * @var list<string>
     */
    public const ROLES_VENCIMIENTO_GLOBAL = [
        'admin',
        'encargado',
        'encargada',
        'supervisor',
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
     * Configuración efectiva (tipo => bool) para un rol combinando DB y fallback en código.
     *
     * @param array<string, bool>|null $roleConfigs
     * @return array<string, bool>
     */
    public function configEfectivaParaRol(Role $role, ?array $roleConfigs = null): array
    {
        $roleConfigs ??= $this->notificaciones->obtenerConfigsDeRol($role->id);

        $config = [];
        foreach (Notificacion::tiposValidos() as $tipo) {
            if (array_key_exists($tipo, $roleConfigs)) {
                $config[$tipo] = (bool) $roleConfigs[$tipo];
            } else {
                $rolesDefault = self::ROLES_DESTINATARIOS[$tipo] ?? [];
                $config[$tipo] = in_array($role->slug, $rolesDefault, true);
            }
        }

        return $config;
    }

    /**
     * Configuración efectiva (tipo => bool) para un usuario aplicando precedencia en 3 niveles:
     * user override -> role DB config -> ROLES_DESTINATARIOS fallback.
     *
     * @param array<string, bool>|null $overrides
     * @param array<string, bool>|null $roleConfigs
     * @return array<string, bool>
     */
    public function configEfectivaParaUsuario(
        User $user,
        ?array $overrides = null,
        ?array $roleConfigs = null
    ): array {
        $user->loadMissing('role:id,name,slug');
        $role = $user->role;
        $overrides ??= $this->notificaciones->obtenerConfigsDeUsuario($user->id);

        if ($role !== null && $roleConfigs === null) {
            $roleConfigs = $this->notificaciones->obtenerConfigsDeRol($role->id);
        }
        $roleConfigs ??= [];

        $config = [];
        foreach (Notificacion::tiposValidos() as $tipo) {
            if (array_key_exists($tipo, $overrides)) {
                $config[$tipo] = (bool) $overrides[$tipo];
            } elseif ($role !== null && array_key_exists($tipo, $roleConfigs)) {
                $config[$tipo] = (bool) $roleConfigs[$tipo];
            } else {
                $rolesDefault = self::ROLES_DESTINATARIOS[$tipo] ?? [];
                $config[$tipo] = $role !== null && in_array($role->slug, $rolesDefault, true);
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
     * Lista el catálogo de tipos, todos los roles con su configuración efectiva y
     * todos los usuarios con su configuración efectiva y mapa de overrides explícitos.
     *
     * @return array{
     *     tipos: list<array{tipo: string, label: string, descripcion: string}>,
     *     roles: list<array<string, mixed>>,
     *     usuarios: list<array<string, mixed>>
     * }
     */
    public function listarConfiguracionUsuarios(): array
    {
        $roles = Role::query()
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        $usuarios = User::query()
            ->with('role:id,name,slug')
            ->orderBy('name')
            ->get();

        $configsPorRol = $this->notificaciones->obtenerTodasLasConfigsPorRol();
        $overridesPorUsuario = $this->notificaciones->obtenerTodasLasConfigsPorUsuario();

        return [
            'tipos' => $this->tiposCatalogo(),
            'roles' => $roles->map(function (Role $role) use ($configsPorRol) {
                return $this->formatearRolConfig($role, $configsPorRol[$role->id] ?? []);
            })->values()->all(),
            'usuarios' => $usuarios->map(function (User $u) use ($overridesPorUsuario, $configsPorRol) {
                $overrides = $overridesPorUsuario[$u->id] ?? [];
                $roleConfigs = $u->role_id ? ($configsPorRol[$u->role_id] ?? []) : [];

                return $this->formatearUsuarioConfig($u, $overrides, $roleConfigs);
            })->values()->all(),
        ];
    }

    /**
     * Actualiza (parcial o totalmente) la configuración de notificaciones de un rol.
     *
     * @param array<string, bool> $config
     * @return array<string, mixed>
     */
    public function actualizarConfiguracionRol(Role $role, array $config): array
    {
        $normalizado = [];
        foreach ($config as $tipo => $habilitado) {
            if (in_array($tipo, Notificacion::tiposValidos(), true)) {
                $normalizado[$tipo] = (bool) $habilitado;
            }
        }

        if (!empty($normalizado)) {
            $this->notificaciones->guardarConfigsRol($role->id, $normalizado);
        }

        return $this->formatearRolConfig($role);
    }

    /**
     * Actualiza (parcial o totalmente) la configuración de notificaciones de un usuario.
     * Enviar `null` para un tipo elimina su override explícito para heredar el rol.
     *
     * @param array<string, bool|null> $config
     * @return array<string, mixed>
     */
    public function actualizarConfiguracionUsuario(User $user, array $config): array
    {
        $normalizado = [];
        foreach ($config as $tipo => $habilitado) {
            if (in_array($tipo, Notificacion::tiposValidos(), true)) {
                $normalizado[$tipo] = $habilitado === null ? null : (bool) $habilitado;
            }
        }

        if (!empty($normalizado)) {
            $this->notificaciones->guardarConfigsUsuario($user->id, $normalizado);
        }

        $user->loadMissing('role:id,name,slug');

        return $this->formatearUsuarioConfig($user);
    }

    /**
     * Elimina todos los overrides explícitos de un usuario y devuelve su configuración recalculada.
     *
     * @return array<string, mixed>
     */
    public function restablecerOverridesUsuario(User $user): array
    {
        $this->notificaciones->eliminarOverridesUsuario($user->id);
        $user->loadMissing('role:id,name,slug');

        return $this->formatearUsuarioConfig($user, []);
    }

    public function notificarPedidoCreado(Pedido $pedido, ?int $actorId = null): ?Notificacion
    {
        if ($pedido->esReposicion()) {
            return null;
        }

        $pedido->loadMissing(['cliente:id,nombre_cliente,nombre_empresa', 'user:id,name']);

        $esTiendanube = $pedido->origen === TiendanubeOrderImporter::ORIGEN;
        $actorEfectivoId = $esTiendanube ? null : $actorId;
        $empresa = $this->nombreEmpresa($pedido);
        $clienteNombre = $this->nombreCliente($pedido);
        $montoFormateado = $this->formatearMonto((float) ($pedido->precio ?? 0));

        if ($esTiendanube) {
            $mensaje = "Pedido de {$empresa} ingresado desde Tiendanube por {$montoFormateado}.";
        } else {
            $actorNombre = $this->nombreActor($actorEfectivoId, $pedido->user?->name);
            $mensaje = "{$actorNombre} cargó el pedido de {$empresa} por {$montoFormateado}.";
        }

        return $this->despachar(Notificacion::TIPO_PEDIDO_CREADO, [
            'titulo' => "Nuevo pedido {$empresa}",
            'mensaje' => $mensaje,
            'entidad_tipo' => Notificacion::ENTIDAD_PEDIDO,
            'entidad_id' => $pedido->id,
            'actor_id' => $actorEfectivoId,
            'metadata' => [
                'pedido_id' => (int) $pedido->id,
                'pedido_codigo' => (string) $pedido->codigo,
                'empresa_nombre' => $empresa,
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
        $empresa = $this->nombreEmpresa($pedido);
        $clienteNombre = $this->nombreCliente($pedido);
        $montoFormateado = $this->formatearMonto((float) $pago->monto);
        $medio = (string) ($pago->medio_pago ?: $pago->medio ?: 'sin especificar');

        if ($esTiendanube) {
            $mensaje = "Cobro desde Tiendanube de {$montoFormateado} en {$empresa}.";
        } else {
            $actorNombre = $this->nombreActor($actorEfectivoId);
            $mensaje = "{$actorNombre} registró un cobro de {$montoFormateado} ({$medio}) en {$empresa}.";
        }

        return $this->despachar(Notificacion::TIPO_COBRO_REGISTRADO, [
            'titulo' => "Nuevo cobro en {$empresa}",
            'mensaje' => $mensaje,
            'entidad_tipo' => Notificacion::ENTIDAD_PAGO,
            'entidad_id' => $pago->id,
            'actor_id' => $actorEfectivoId,
            'metadata' => [
                'pago_id' => (int) $pago->id,
                'cobro_id' => (int) $pago->id,
                'pedido_id' => (int) $pedido->id,
                'pedido_codigo' => (string) $pedido->codigo,
                'empresa_nombre' => $empresa,
                'cliente_nombre' => $clienteNombre,
                'monto' => round((float) $pago->monto, 2),
                'medio_pago' => $medio,
                'tipo_cobro' => (string) ($pago->tipo_cobro ?? ''),
                'origen' => $esTiendanube ? TiendanubeOrderImporter::ORIGEN : 'sistema',
            ],
        ], $actorEfectivoId);
    }

    /**
     * Notifica al vendedor/usuario asignado (`$pedido->user_id`) cuando otra persona le asigna una venta.
     */
    public function notificarVentaAsignada(Pedido $pedido, ?int $actorId = null): ?Notificacion
    {
        try {
            if ($pedido->esReposicion() || !$pedido->user_id) {
                return null;
            }

            $destinatarioId = (int) $pedido->user_id;
            if ($actorId !== null && $destinatarioId === $actorId) {
                return null;
            }

            $destinatario = User::query()
                ->with('role:id,name,slug')
                ->find($destinatarioId);

            if (!$destinatario || !$this->tieneTipoHabilitado($destinatario, Notificacion::TIPO_VENTA_ASIGNADA)) {
                return null;
            }

            $pedido->loadMissing(['cliente:id,nombre_cliente,nombre_empresa']);
            $empresa = $this->nombreEmpresa($pedido);
            $clienteNombre = $this->nombreCliente($pedido);
            $montoFormateado = $this->formatearMonto((float) ($pedido->precio ?? 0));
            $actorNombre = $this->nombreActor($actorId);

            return $this->notificaciones->crearConDestinatarios([
                'tipo' => Notificacion::TIPO_VENTA_ASIGNADA,
                'titulo' => "Venta asignada {$empresa}",
                'mensaje' => "{$actorNombre} te asignó el pedido de {$empresa} por {$montoFormateado}.",
                'entidad_tipo' => Notificacion::ENTIDAD_PEDIDO,
                'entidad_id' => $pedido->id,
                'actor_id' => $actorId,
                'metadata' => [
                    'pedido_id' => (int) $pedido->id,
                    'pedido_codigo' => (string) $pedido->codigo,
                    'empresa_nombre' => $empresa,
                    'cliente_nombre' => $clienteNombre,
                    'monto' => round((float) ($pedido->precio ?? 0), 2),
                ],
            ], [$destinatarioId]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar la notificación de venta asignada', [
                'pedido_id' => $pedido->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Notifica a usuarios mencionados en un comentario de pedido combinando IDs explícitos
     * y parser fallback `@Nombre` sobre el texto. En edición, solo notifica menciones nuevas.
     *
     * @param list<int> $mencionadosIds
     */
    public function notificarComentarioMenciones(
        Pedido $pedido,
        ComentarioPedido $comentario,
        array $mencionadosIds = [],
        ?int $actorId = null,
        ?string $cuerpoPrevio = null
    ): ?Notificacion {
        try {
            $usuarios = User::query()
                ->with('role:id,name,slug')
                ->get(['id', 'name', 'role_id']);

            if ($usuarios->isEmpty()) {
                return null;
            }

            $usuariosPorId = $usuarios->keyBy('id');

            $idsExplicitos = array_values(array_filter(
                array_unique(array_map('intval', $mencionadosIds)),
                fn (int $id) => $usuariosPorId->has($id)
            ));

            $idsPorTextoActual = $this->extraerMencionadosDeTexto((string) $comentario->cuerpo, $usuarios);
            $candidatos = array_values(array_unique(array_merge($idsExplicitos, $idsPorTextoActual)));

            if ($cuerpoPrevio !== null) {
                $idsPrevios = $this->extraerMencionadosDeTexto($cuerpoPrevio, $usuarios);
                $candidatos = array_values(array_diff($candidatos, $idsPrevios));
            }

            if ($actorId !== null) {
                $candidatos = array_values(array_filter(
                    $candidatos,
                    fn (int $id) => $id !== $actorId
                ));
            }

            if (empty($candidatos)) {
                return null;
            }

            $destinatarios = [];
            foreach ($candidatos as $userId) {
                /** @var User|null $usuario */
                $usuario = $usuariosPorId->get($userId);
                if ($usuario && $this->tieneTipoHabilitado($usuario, Notificacion::TIPO_COMENTARIO_MENCION)) {
                    $destinatarios[] = $userId;
                }
            }

            if (empty($destinatarios)) {
                return null;
            }

            $pedido->loadMissing(['cliente:id,nombre_cliente,nombre_empresa']);
            $empresa = $this->nombreEmpresa($pedido);
            $clienteNombre = $this->nombreCliente($pedido);
            $actorNombre = $this->nombreActor($actorId);
            $extracto = Str::limit(trim((string) $comentario->cuerpo), 140);

            return $this->notificaciones->crearConDestinatarios([
                'tipo' => Notificacion::TIPO_COMENTARIO_MENCION,
                'titulo' => "Te mencionaron en {$empresa}",
                'mensaje' => "{$actorNombre} te mencionó en un comentario de {$empresa}: \"{$extracto}\"",
                'entidad_tipo' => Notificacion::ENTIDAD_PEDIDO,
                'entidad_id' => $pedido->id,
                'actor_id' => $actorId,
                'metadata' => [
                    'pedido_id' => (int) $pedido->id,
                    'pedido_codigo' => (string) $pedido->codigo,
                    'empresa_nombre' => $empresa,
                    'cliente_nombre' => $clienteNombre,
                    'comentario_id' => (int) $comentario->id,
                    'extracto' => $extracto,
                ],
            ], $destinatarios);
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar la notificación de mención en comentario', [
                'pedido_id' => $pedido->id,
                'comentario_id' => $comentario->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Notifica sobre un pedido próximo a su `fecha_entrega`, deduplicando por
     * `clave_unica = "vencimiento:{pedido_id}:{YYYY-MM-DD}"`.
     *
     * Destinatarios:
     * - Roles globales (`admin`, `encargado`, `encargada`, `supervisor`) con `vencimiento_proximo` habilitado.
     * - El usuario asignado al pedido (`$pedido->user_id`) si tiene `vencimiento_proximo` habilitado.
     */
    public function notificarVencimientoProximo(Pedido $pedido, int $diasRestantes): ?Notificacion
    {
        try {
            if (empty($pedido->fecha_entrega)) {
                return null;
            }

            $fechaEntregaYmd = Carbon::parse($pedido->fecha_entrega)->toDateString();
            $claveUnica = "vencimiento:{$pedido->id}:{$fechaEntregaYmd}";

            if ($this->notificaciones->existeClaveUnica($claveUnica)) {
                return null;
            }

            $destinatarios = $this->notificaciones->obtenerDestinatariosParaTipo(
                Notificacion::TIPO_VENCIMIENTO_PROXIMO,
                self::ROLES_DESTINATARIOS[Notificacion::TIPO_VENCIMIENTO_PROXIMO] ?? [],
                null,
                self::ROLES_VENCIMIENTO_GLOBAL
            );

            if ($pedido->user_id !== null) {
                $asignado = User::query()
                    ->with('role:id,name,slug')
                    ->find($pedido->user_id);

                if ($asignado && $this->tieneTipoHabilitado($asignado, Notificacion::TIPO_VENCIMIENTO_PROXIMO)) {
                    $destinatarios[] = (int) $asignado->id;
                }
            }

            $destinatarios = array_values(array_unique($destinatarios));
            if (empty($destinatarios)) {
                return null;
            }

            $pedido->loadMissing(['cliente:id,nombre_cliente,nombre_empresa']);
            $empresa = $this->nombreEmpresa($pedido);
            $clienteNombre = $this->nombreCliente($pedido);
            $fechaFormateada = Carbon::parse($fechaEntregaYmd)->format('d/m/Y');
            $textoPlazo = match (true) {
                $diasRestantes <= 0 => 'vence hoy',
                $diasRestantes === 1 => 'vence mañana',
                default => "vence en {$diasRestantes} días",
            };

            return $this->notificaciones->crearConDestinatarios([
                'tipo' => Notificacion::TIPO_VENCIMIENTO_PROXIMO,
                'titulo' => "Vencimiento próximo {$empresa}",
                'mensaje' => "El pedido de {$empresa} {$textoPlazo} ({$fechaFormateada}).",
                'entidad_tipo' => Notificacion::ENTIDAD_PEDIDO,
                'entidad_id' => $pedido->id,
                'actor_id' => null,
                'clave_unica' => $claveUnica,
                'metadata' => [
                    'pedido_id' => (int) $pedido->id,
                    'pedido_codigo' => (string) $pedido->codigo,
                    'empresa_nombre' => $empresa,
                    'cliente_nombre' => $clienteNombre,
                    'fecha_entrega' => $fechaEntregaYmd,
                    'dias_restantes' => $diasRestantes,
                ],
            ], $destinatarios);
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar la notificación de vencimiento próximo', [
                'pedido_id' => $pedido->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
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
     * Resuelve destinatarios según la precedencia de 3 niveles (usuario -> rol -> fallback código)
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
     * Parser fallback de menciones `@Nombre` en texto plano (case-insensitive,
     * ordenando usuarios por largo de nombre descendente para soportar espacios).
     *
     * @param Collection<int, User> $usuarios
     * @return list<int>
     */
    private function extraerMencionadosDeTexto(string $texto, Collection $usuarios): array
    {
        if (trim($texto) === '' || !str_contains($texto, '@')) {
            return [];
        }

        $ordenados = $usuarios
            ->filter(fn (User $u) => trim((string) $u->name) !== '')
            ->sortByDesc(fn (User $u) => mb_strlen(trim((string) $u->name)));

        $trabajo = $texto;
        $encontrados = [];

        foreach ($ordenados as $usuario) {
            $nombre = trim((string) $usuario->name);
            $patron = '/(?<![\p{L}\p{N}_])@' . preg_quote($nombre, '/') . '(?![\p{L}\p{N}_])/iu';

            if (preg_match($patron, $trabajo) === 1) {
                $encontrados[] = (int) $usuario->id;
                $trabajo = (string) preg_replace($patron, ' ', $trabajo);
            }
        }

        return array_values(array_unique($encontrados));
    }

    /**
     * @param array<string, bool>|null $roleConfigs
     * @return array<string, mixed>
     */
    private function formatearRolConfig(Role $role, ?array $roleConfigs = null): array
    {
        return [
            'id' => (int) $role->id,
            'name' => (string) $role->name,
            'slug' => (string) $role->slug,
            'config' => $this->configEfectivaParaRol($role, $roleConfigs),
        ];
    }

    /**
     * @param array<string, bool>|null $overrides
     * @param array<string, bool>|null $roleConfigs
     * @return array<string, mixed>
     */
    private function formatearUsuarioConfig(
        User $user,
        ?array $overrides = null,
        ?array $roleConfigs = null
    ): array {
        $overridesEfectivos = $overrides ?? $this->notificaciones->obtenerConfigsDeUsuario($user->id);
        $tiposValidos = Notificacion::tiposValidos();
        $overridesFiltrados = [];
        foreach ($overridesEfectivos as $tipo => $valor) {
            if (in_array($tipo, $tiposValidos, true)) {
                $overridesFiltrados[(string) $tipo] = (bool) $valor;
            }
        }

        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'role' => $user->role ? [
                'id' => (int) $user->role->id,
                'name' => (string) $user->role->name,
                'slug' => (string) $user->role->slug,
            ] : null,
            'config' => $this->configEfectivaParaUsuario($user, $overridesFiltrados, $roleConfigs),
            'overrides' => (object) $overridesFiltrados,
        ];
    }

    private function nombreEmpresa(Pedido $pedido): string
    {
        $empresa = trim((string) ($pedido->cliente?->nombre_empresa ?? ''));
        if ($empresa !== '') {
            return $empresa;
        }

        $cliente = trim((string) ($pedido->cliente?->nombre_cliente ?? ''));
        if ($cliente !== '') {
            return $cliente;
        }

        $codigo = trim((string) ($pedido->codigo ?? ''));

        return $codigo !== '' ? $codigo : 'Sin empresa';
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
