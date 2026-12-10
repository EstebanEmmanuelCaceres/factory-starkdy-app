<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lead extends Model
{
    protected $table = 'leads';

    public const ESTADO_NUEVO = 'nuevo';
    public const ESTADO_GANADO = 'ganado';

    protected $fillable = [
        'telefono_e164',
        'wa_id',
        'nombre_perfil',
        'cliente_id',
        'whatsapp_numero_id',
        'estado',
        'primer_contacto_at',
        'ultimo_contacto_at',
    ];

    protected $casts = [
        'primer_contacto_at' => 'datetime',
        'ultimo_contacto_at' => 'datetime',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function whatsappNumero(): BelongsTo
    {
        return $this->belongsTo(WhatsappNumero::class, 'whatsapp_numero_id');
    }

    public function atribuciones(): HasMany
    {
        return $this->hasMany(LeadAtribucion::class);
    }
}
