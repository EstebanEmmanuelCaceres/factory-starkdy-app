<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MetaCampania extends Model
{
    protected $table = 'meta_campanias';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'nombre',
        'objetivo',
        'estado',
    ];

    public function anuncios(): HasMany
    {
        return $this->hasMany(MetaAnuncio::class, 'meta_campania_id', 'id');
    }
}
