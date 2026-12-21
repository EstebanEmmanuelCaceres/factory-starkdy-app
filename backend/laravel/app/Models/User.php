<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /** @var array<int, string> */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
    ];

    /** @var array<int, string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password'          => 'hashed',
    ];

    /**
     * Relación: Un usuario pertenece a un rol.
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Relación Muchos a Muchos con Responsabilidades (skills).
     */
    public function responsabilidades(): BelongsToMany
    {
        return $this->belongsToMany(Responsabilidad::class, 'user_responsabilidades', 'user_id', 'responsabilidad_id')
            ->withTimestamps();
    }

    /**
     * Relación Muchos a Muchos con Categorías.
     */
    public function categorias(): BelongsToMany
    {
        return $this->belongsToMany(Categoria::class, 'categoria_user', 'user_id', 'categoria_id');
    }

    /**
     * Pedidos asignados/creados por el usuario.
     */
    public function pedidos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Pedido::class, 'user_id');
    }

    /**
     * Relación: Tareas (etapas de pedidos) asignadas a este operario.
     */
    public function tareasAsignadas()
    {
        return $this->hasMany(ResponsableEtapa::class, 'user_id');
    }

    /**
     * Configuración de tipos de notificaciones habilitados/deshabilitados para este usuario.
     */
    public function notificacionConfigs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(NotificacionUserConfig::class, 'user_id');
    }

    // ── Helpers de rol ────────────────────────────────────────────
    public function isAdmin(): bool
    {
        return $this->role?->slug === 'admin';
    }

    public function isSupervisor(): bool
    {
        return $this->role?->slug === 'supervisor';
    }

    public function isEncargado(): bool
    {
        return in_array($this->role?->slug, ['encargado', 'supervisor']);
    }

    public function isAdminOrEncargado(): bool
    {
        return $this->isAdmin() || $this->isEncargado();
    }

    public function isOperator(): bool
    {
        return in_array($this->role?->slug, ['operario', 'operator']);
    }

    public function isDisenador(): bool
    {
        return in_array($this->role?->slug, ['disenador', 'disenadora']);
    }

    public function isVendedor(): bool
    {
        return $this->role?->slug === 'vendedor';
    }

    public function hasRole(string $roleSlug): bool
    {
        return $this->role?->slug === $roleSlug;
    }

    public function getRoleLabel(): string
    {
        return $this->role?->name ?? 'Desconocido';
    }
}
