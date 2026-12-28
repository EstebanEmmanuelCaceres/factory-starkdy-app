<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
    ];

    /**
     * Relación: Un rol puede tener muchos usuarios.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Configuración de tipos de notificaciones habilitados/deshabilitados por defecto para este rol.
     */
    public function notificacionConfigs(): HasMany
    {
        return $this->hasMany(NotificacionRoleConfig::class, 'role_id');
    }
}
