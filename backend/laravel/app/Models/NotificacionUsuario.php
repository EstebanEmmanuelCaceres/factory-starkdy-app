<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotificacionUsuario extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'notificacion_usuarios';

    protected $fillable = [
        'notificacion_id',
        'user_id',
        'leida_at',
        'created_at',
    ];

    protected $casts = [
        'leida_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function notificacion(): BelongsTo
    {
        return $this->belongsTo(Notificacion::class, 'notificacion_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
