<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Notificacion extends Model
{
    public const TIPO_PEDIDO_CREADO = 'pedido_creado';
    public const TIPO_COBRO_REGISTRADO = 'cobro_registrado';

    public const ENTIDAD_PEDIDO = 'pedido';
    public const ENTIDAD_PAGO = 'pago';

    public const UPDATED_AT = null;

    protected $table = 'notificaciones';

    protected $fillable = [
        'tipo',
        'titulo',
        'mensaje',
        'entidad_tipo',
        'entidad_id',
        'actor_id',
        'metadata',
        'created_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function destinatarios(): HasMany
    {
        return $this->hasMany(NotificacionUsuario::class, 'notificacion_id');
    }
}
