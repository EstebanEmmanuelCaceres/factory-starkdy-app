<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Guía de envío en PDF de un pedido. El archivo queda en el disco privado y solo se baja por la API.
 */
class Guia extends Model
{
    protected $table = 'guias';

    protected $fillable = ['pedido_id', 'ruta', 'subido_por'];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_id');
    }

    public function subidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por');
    }
}
