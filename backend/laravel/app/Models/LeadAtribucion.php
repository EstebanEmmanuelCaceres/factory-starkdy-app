<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeadAtribucion extends Model
{
    protected $table = 'lead_atribuciones';

    public const CANAL_CTWA = 'ctwa';
    public const CANAL_ORGANICO = 'organico';
    public const CANAL_MANUAL = 'manual';

    protected $fillable = [
        'lead_id',
        'whatsapp_numero_id',
        'canal',
        'meta_ad_id',
        'ctwa_clid',
        'source_url',
        'headline',
        'body',
        'media_type',
        'wamid',
        'recibido_at',
    ];

    protected $casts = [
        'recibido_at' => 'datetime',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function whatsappNumero(): BelongsTo
    {
        return $this->belongsTo(WhatsappNumero::class, 'whatsapp_numero_id');
    }
}
