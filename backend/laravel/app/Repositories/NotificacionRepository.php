<?php

namespace App\Repositories;

use App\Models\Notificacion;
use App\Models\NotificacionUsuario;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Acceso a datos del módulo de notificaciones (`notificaciones` y `notificacion_usuarios`).
 */
class NotificacionRepository
{
    /**
     * IDs de usuarios cuyos roles reciben el evento, excluyendo opcionalmente al actor.
     *
     * @param list<string> $rolesSlugs
     * @return list<int>
     */
    public function obtenerDestinatariosPorRoles(array $rolesSlugs, ?int $excluirUserId = null): array
    {
        if (empty($rolesSlugs)) {
            return [];
        }

        return User::query()
            ->whereHas('role', fn ($q) => $q->whereIn('slug', $rolesSlugs))
            ->when($excluirUserId !== null, fn ($q) => $q->where('users.id', '!=', $excluirUserId))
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
     * Últimas notificaciones entregadas a un usuario, de la más nueva a la más vieja (sin N+1).
     *
     * @return Collection<int, NotificacionUsuario>
     */
    public function listarParaUsuario(int $userId, int $limit = 20, bool $soloNoLeidas = false): Collection
    {
        return NotificacionUsuario::query()
            ->with(['notificacion.actor:id,name'])
            ->where('user_id', $userId)
            ->when($soloNoLeidas, fn ($q) => $q->whereNull('leida_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function contarNoLeidas(int $userId): int
    {
        return NotificacionUsuario::query()
            ->where('user_id', $userId)
            ->whereNull('leida_at')
            ->count();
    }

    /**
     * Marca como leída una entrega puntual perteneciente al usuario.
     */
    public function marcarLeida(int $notificacionUsuarioId, int $userId): ?NotificacionUsuario
    {
        $entrega = NotificacionUsuario::query()
            ->with(['notificacion.actor:id,name'])
            ->where('id', $notificacionUsuarioId)
            ->where('user_id', $userId)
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
     * Marca todas las notificaciones no leídas del usuario como leídas.
     */
    public function marcarTodasLeidas(int $userId): int
    {
        return NotificacionUsuario::query()
            ->where('user_id', $userId)
            ->whereNull('leida_at')
            ->update(['leida_at' => now()]);
    }
}
