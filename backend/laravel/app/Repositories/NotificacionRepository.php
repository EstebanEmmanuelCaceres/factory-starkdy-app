<?php

namespace App\Repositories;

use App\Models\Notificacion;
use App\Models\NotificacionUserConfig;
use App\Models\NotificacionUsuario;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Acceso a datos del módulo de notificaciones (`notificaciones`, `notificacion_usuarios`
 * y `notificacion_user_configs`).
 */
class NotificacionRepository
{
    /**
     * IDs de usuarios que deben recibir un tipo de notificación según configuración por usuario
     * y fallback por rol por defecto, excluyendo opcionalmente al actor.
     *
     * @param list<string> $rolesPorDefecto
     * @return list<int>
     */
    public function obtenerDestinatariosParaTipo(
        string $tipo,
        array $rolesPorDefecto,
        ?int $excluirUserId = null
    ): array {
        return User::query()
            ->when($excluirUserId !== null, fn ($q) => $q->where('users.id', '!=', $excluirUserId))
            ->where(function ($q) use ($tipo, $rolesPorDefecto) {
                $q->whereHas('notificacionConfigs', function ($cfg) use ($tipo) {
                    $cfg->where('tipo', $tipo)->where('habilitado', true);
                });

                if (!empty($rolesPorDefecto)) {
                    $q->orWhere(function ($fallback) use ($tipo, $rolesPorDefecto) {
                        $fallback->whereHas('role', fn ($r) => $r->whereIn('slug', $rolesPorDefecto))
                            ->whereDoesntHave('notificacionConfigs', function ($cfg) use ($tipo) {
                                $cfg->where('tipo', $tipo)->where('habilitado', false);
                            });
                    });
                }
            })
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Crea el evento en `notificaciones` y sus entregas en `notificacion_usuarios` en una transacción.
     *
     * @param array<string, mixed> $datos
     * @param list<int> $destinatarioIds
     */
    public function crearConDestinatarios(array $datos, array $destinatarioIds): Notificacion
    {
        return DB::transaction(function () use ($datos, $destinatarioIds) {
            $ahora = now();

            $notificacion = Notificacion::create($datos + [
                'created_at' => $ahora,
            ]);

            $filas = array_map(fn (int $userId) => [
                'notificacion_id' => $notificacion->id,
                'user_id' => $userId,
                'leida_at' => null,
                'created_at' => $ahora,
            ], $destinatarioIds);

            NotificacionUsuario::insert($filas);

            return $notificacion;
        });
    }

    /**
     * Últimas notificaciones entregadas a un usuario filtradas por sus tipos habilitados (sin N+1).
     *
     * @param list<string> $tiposHabilitados
     * @return Collection<int, NotificacionUsuario>
     */
    public function listarParaUsuario(
        int $userId,
        array $tiposHabilitados,
        int $limit = 20,
        bool $soloNoLeidas = false
    ): Collection {
        if (empty($tiposHabilitados)) {
            return new Collection();
        }

        return NotificacionUsuario::query()
            ->with(['notificacion.actor:id,name'])
            ->where('user_id', $userId)
            ->whereHas('notificacion', fn ($q) => $q->whereIn('tipo', $tiposHabilitados))
            ->when($soloNoLeidas, fn ($q) => $q->whereNull('leida_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @param list<string> $tiposHabilitados
     */
    public function contarNoLeidas(int $userId, array $tiposHabilitados): int
    {
        if (empty($tiposHabilitados)) {
            return 0;
        }

        return NotificacionUsuario::query()
            ->where('user_id', $userId)
            ->whereNull('leida_at')
            ->whereHas('notificacion', fn ($q) => $q->whereIn('tipo', $tiposHabilitados))
            ->count();
    }

    /**
     * Marca como leída una entrega puntual perteneciente al usuario (si su tipo está habilitado).
     *
     * @param list<string> $tiposHabilitados
     */
    public function marcarLeida(
        int $notificacionUsuarioId,
        int $userId,
        array $tiposHabilitados
    ): ?NotificacionUsuario {
        if (empty($tiposHabilitados)) {
            return null;
        }

        $entrega = NotificacionUsuario::query()
            ->with(['notificacion.actor:id,name'])
            ->where('id', $notificacionUsuarioId)
            ->where('user_id', $userId)
            ->whereHas('notificacion', fn ($q) => $q->whereIn('tipo', $tiposHabilitados))
            ->first();

        if (!$entrega) {
            return null;
        }

        if ($entrega->leida_at === null) {
            $entrega->update(['leida_at' => now()]);
        }

        return $entrega;
    }

    /**
     * Marca todas las notificaciones no leídas (de los tipos habilitados) del usuario como leídas.
     *
     * @param list<string> $tiposHabilitados
     */
    public function marcarTodasLeidas(int $userId, array $tiposHabilitados): int
    {
        if (empty($tiposHabilitados)) {
            return 0;
        }

        return NotificacionUsuario::query()
            ->where('user_id', $userId)
            ->whereNull('leida_at')
            ->whereHas('notificacion', fn ($q) => $q->whereIn('tipo', $tiposHabilitados))
            ->update(['leida_at' => now()]);
    }

    /**
     * Verifica si el usuario recibió alguna notificación asociada a una entidad puntual.
     */
    public function usuarioRecibioNotificacionDeEntidad(
        int $userId,
        string $entidadTipo,
        int $entidadId
    ): bool {
        return NotificacionUsuario::query()
            ->where('user_id', $userId)
            ->whereHas('notificacion', function ($q) use ($entidadTipo, $entidadId) {
                $q->where('entidad_tipo', $entidadTipo)
                    ->where('entidad_id', $entidadId);
            })
            ->exists();
    }

    /**
     * Overrides explícitos de configuración de notificaciones para un usuario.
     *
     * @return array<string, bool>
     */
    public function obtenerConfigsDeUsuario(int $userId): array
    {
        return NotificacionUserConfig::query()
            ->where('user_id', $userId)
            ->pluck('habilitado', 'tipo')
            ->map(fn ($v) => (bool) $v)
            ->all();
    }

    /**
     * Todos los overrides explícitos agrupados por user_id.
     *
     * @return array<int, array<string, bool>>
     */
    public function obtenerTodasLasConfigsPorUsuario(): array
    {
        $resultado = [];

        $filas = NotificacionUserConfig::query()
            ->select(['user_id', 'tipo', 'habilitado'])
            ->get();

        foreach ($filas as $fila) {
            $resultado[(int) $fila->user_id][(string) $fila->tipo] = (bool) $fila->habilitado;
        }

        return $resultado;
    }

    /**
     * Guarda (upsert) los tipos configurados para un usuario.
     *
     * @param array<string, bool> $configs
     */
    public function guardarConfigsUsuario(int $userId, array $configs): void
    {
        DB::transaction(function () use ($userId, $configs) {
            foreach ($configs as $tipo => $habilitado) {
                NotificacionUserConfig::updateOrCreate(
                    [
                        'user_id' => $userId,
                        'tipo' => $tipo,
                    ],
                    [
                        'habilitado' => (bool) $habilitado,
                    ]
                );
            }
        });
    }
}
