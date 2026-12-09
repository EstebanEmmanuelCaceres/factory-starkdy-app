<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MetaAnuncio extends Model
{
    protected $table = 'meta_anuncios';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'nombre',
        'adset_id',
        'adset_nombre',
        'meta_campania_id',
        'estado',
    ];

    public function campania(): BelongsTo
    {
        return $this->belongsTo(MetaCampania::class, 'meta_campania_id', 'id');
    }

    public function insights(): HasMany
    {
        return $this->hasMany(MetaInsightDiario::class, 'meta_ad_id', 'id');
    }
}
