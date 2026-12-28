<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Notificacion extends Model
{
    public const TIPO_PEDIDO_CREADO = 'pedido_creado';
    public const TIPO_COBRO_REGISTRADO = 'cobro_registrado';
    public const TIPO_VENTA_ASIGNADA = 'venta_asignada';
    public const TIPO_VENCIMIENTO_PROXIMO = 'vencimiento_proximo';
    public const TIPO_COMENTARIO_MENCION = 'comentario_mencion';

    /**
     * Catálogo central de tipos de notificaciones configurables por rol y por usuario.
     *
     * @var array<string, array{tipo: string, label: string, descripcion: string}>
     */
    public const CATALOGO_TIPOS = [
        self::TIPO_PEDIDO_CREADO => [
            'tipo' => self::TIPO_PEDIDO_CREADO,
            'label' => 'Nuevo pedido',
            'descripcion' => 'Notifica cuando se carga un nuevo pedido.',
        ],
        self::TIPO_COBRO_REGISTRADO => [
            'tipo' => self::TIPO_COBRO_REGISTRADO,
            'label' => 'Nuevo cobro',
            'descripcion' => 'Notifica cuando se registra un nuevo cobro.',
        ],
        self::TIPO_VENTA_ASIGNADA => [
            'tipo' => self::TIPO_VENTA_ASIGNADA,
            'label' => 'Venta asignada',
            'descripcion' => 'Notifica cuando te asignan un pedido/venta que no cargaste vos.',
        ],
        self::TIPO_VENCIMIENTO_PROXIMO => [
            'tipo' => self::TIPO_VENCIMIENTO_PROXIMO,
            'label' => 'Vencimiento próximo',
            'descripcion' => 'Avisa cuando un pedido está próximo a su fecha de entrega.',
        ],
        self::TIPO_COMENTARIO_MENCION => [
            'tipo' => self::TIPO_COMENTARIO_MENCION,
            'label' => 'Mención en comentario',
            'descripcion' => 'Notifica cuando te etiquetan con @usuario en un comentario de pedido.',
        ],
    ];

    public const ENTIDAD_PEDIDO = 'pedido';
    public const ENTIDAD_PAGO = 'pago';

    /**
     * @return list<string>
     */
    public static function tiposValidos(): array
    {
        return array_keys(self::CATALOGO_TIPOS);
    }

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
        'clave_unica',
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
