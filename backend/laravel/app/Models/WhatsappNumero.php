<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsappNumero extends Model
{
    protected $table = 'whatsapp_numeros';

    protected $fillable = [
        'phone_number_id',
        'numero',
        'nombre',
        'vendedor_id',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendedor_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'whatsapp_numero_id');
    }

    public function atribuciones(): HasMany
    {
        return $this->hasMany(LeadAtribucion::class, 'whatsapp_numero_id');
    }
}
